<?php
declare(strict_types=1);

/**
 * Canjear puntos por descuento.
 *
 * Es la única operación del sistema que escribe en dos tablas a la vez y que
 * depende de un saldo que otro podría estar gastando al mismo tiempo. Por eso
 * va entera dentro de una transacción con FOR UPDATE.
 */
final class Canje
{
    private function __construct()
    {
    }

    /**
     * Descuenta $puntos del cliente consumiendo sus lotes en orden FIFO
     * (primero los que están más cerca de vencer).
     *
     * @return array{id_canje:int, puntos:int, pesos:int, lotes:array}
     * @throws ErrorDeNegocio si no alcanza el saldo o los datos son inválidos.
     */
    public static function registrar(string $runCliente, int $puntos, string $runAdmin): array
    {
        if ($puntos < Puntos::CANJE_MINIMO) {
            throw new ErrorDeNegocio(
                'El canje mínimo es de ' . Puntos::CANJE_MINIMO . ' puntos.'
            );
        }

        $cliente = Cliente::buscar($runCliente);
        if ($cliente === null) {
            throw new ErrorDeNegocio('No hay ningún cliente registrado con ese RUN.');
        }

        return Db::transaccion(static function (PDO $pdo) use ($runCliente, $puntos, $runAdmin): array {
            // 1. Bloquear los lotes del cliente. Desde aquí y hasta el COMMIT,
            //    ninguna otra caja puede leer estos lotes para gastarlos.
            $lotes = Puntos::lotesVigentes($pdo, $runCliente, true);

            $disponible = 0;
            foreach ($lotes as $lote) {
                $disponible += $lote['saldo'];
            }

            // 2. ¿Alcanza? Se comprueba DESPUÉS del bloqueo, no antes: si se
            //    comprobara antes, el saldo podría cambiar en el intertanto.
            if ($disponible < $puntos) {
                throw new ErrorDeNegocio(
                    "El cliente tiene $disponible puntos vigentes y se intentan canjear $puntos."
                );
            }

            $pesos = Puntos::aPesos($puntos);

            // 3. Cabecera del canje. El INSERT ... SELECT vuelve a hacer de
            //    guardia sobre el rol de quien lo registra.
            $sentencia = $pdo->prepare(
                'INSERT INTO canje (run_cliente, run_admin, fecha, puntos_total, valor_pesos)
                 SELECT ?, run, NOW(), ?, ?
                   FROM usuario
                  WHERE run = ? AND rol = \'admin\' AND activo = TRUE'
            );
            $sentencia->execute([$runCliente, $puntos, $pesos, $runAdmin]);

            if ($sentencia->rowCount() === 0) {
                throw new ErrorDeNegocio('La cuenta que registra el canje no tiene permisos de vendedor.');
            }

            $idCanje = (int) $pdo->lastInsertId();

            // 4. Repartir el gasto entre los lotes, en orden FIFO.
            $insertar = $pdo->prepare(
                'INSERT INTO consumo_puntos (id_compra, id_canje, puntos) VALUES (?, ?, ?)'
            );

            $porRepartir = $puntos;
            $detalle     = [];

            foreach ($lotes as $lote) {
                if ($porRepartir === 0) {
                    break;
                }

                $tomar = min($porRepartir, $lote['saldo']);
                $insertar->execute([$lote['id_compra'], $idCanje, $tomar]);

                $detalle[] = [
                    'id_compra'         => (int) $lote['id_compra'],
                    'puntos'            => $tomar,
                    'fecha_vencimiento' => $lote['fecha_vencimiento'],
                ];

                $porRepartir -= $tomar;
            }

            // 5. Red de seguridad: si el reparto no cuadra, la transacción se
            //    deshace entera. No debería ocurrir nunca; si ocurre, es un
            //    error de programación y es preferible no escribir nada.
            if ($porRepartir !== 0) {
                throw new RuntimeException("Reparto FIFO inconsistente: quedaron $porRepartir puntos sin asignar.");
            }

            return [
                'id_canje' => $idCanje,
                'puntos'   => $puntos,
                'pesos'    => $pesos,
                'lotes'    => $detalle,
            ];
        });
    }

    /**
     * Anula un canje y devuelve los puntos a sus lotes de origen.
     *
     * No hay que "devolver" nada a mano: el ON DELETE CASCADE de
     * consumo_puntos borra los consumos, y al desaparecer esas filas los
     * lotes vuelven a tener su saldo. Si el lote ya venció mientras tanto,
     * los puntos quedan vencidos, que es lo correcto.
     *
     * @throws ErrorDeNegocio si el canje no existe.
     */
    public static function anular(int $idCanje): void
    {
        Db::transaccion(static function (PDO $pdo) use ($idCanje): void {
            $sentencia = $pdo->prepare('SELECT run_cliente FROM canje WHERE id_canje = ? FOR UPDATE');
            $sentencia->execute([$idCanje]);
            $canje = $sentencia->fetch();

            if ($canje === false) {
                throw new ErrorDeNegocio('Ese canje no existe o ya fue anulado.');
            }

            // Se toma el mismo bloqueo que el canje, para que anular y canjear
            // no puedan cruzarse sobre los lotes del mismo cliente.
            Puntos::lotesVigentes($pdo, $canje['run_cliente'], true);

            $pdo->prepare('DELETE FROM canje WHERE id_canje = ?')->execute([$idCanje]);
        });
    }

    /**
     * Últimos canjes, para la pantalla de movimientos.
     */
    public static function ultimos(int $limite = 50): array
    {
        return Db::ejecutar(
            'SELECT k.id_canje, k.fecha, k.puntos_total, k.valor_pesos,
                    k.run_cliente, u.nombre, u.apellido
               FROM canje k
               JOIN usuario u ON u.run = k.run_cliente
              ORDER BY k.fecha DESC
              LIMIT ' . (int) $limite
        )->fetchAll();
    }
}
