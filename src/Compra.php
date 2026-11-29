<?php
declare(strict_types=1);

/**
 * Registrar una compra: acreditar puntos al cliente.
 */
final class Compra
{
    private function __construct()
    {
    }

    /**
     * Registra la compra y devuelve los puntos acreditados.
     *
     * @throws ErrorDeNegocio si el monto o el cliente no sirven.
     */
    public static function registrar(string $runCliente, int $monto, string $runAdmin): int
    {
        if ($monto <= 0) {
            throw new ErrorDeNegocio('El monto de la compra debe ser mayor que cero.');
        }
        if ($monto > 99_999_999) {
            throw new ErrorDeNegocio('El monto es demasiado alto. Revisa lo que escribiste.');
        }

        $cliente = Cliente::buscar($runCliente);
        if ($cliente === null) {
            throw new ErrorDeNegocio('No hay ningún cliente registrado con ese RUN.');
        }

        $puntos = Puntos::porCompra($monto);

        // El INSERT ... SELECT hace de guardia: solo inserta si run_admin
        // apunta de verdad a un usuario con rol 'admin' y activo. Es la
        // regla 4 del pie de schema.sql, que el DDL no podía expresar.
        //
        // NOW() es constante dentro de una misma sentencia, así que `fecha` y
        // la base de `fecha_vencimiento` son exactamente el mismo instante.
        //
        // El vencimiento se calcula con DATE_ADD y no en PHP porque los dos
        // difieren en fin de mes: 29-feb + 12 meses da 28-feb en MySQL y
        // 1-mar en PHP.
        $sentencia = Db::ejecutar(
            'INSERT INTO compra (run_cliente, run_admin, fecha, monto, puntos, fecha_vencimiento)
             SELECT ?, run, NOW(), ?, ?, DATE_ADD(NOW(), INTERVAL ' . Puntos::MESES_VIGENCIA . ' MONTH)
               FROM usuario
              WHERE run = ? AND rol = \'admin\' AND activo = TRUE',
            [$runCliente, $monto, $puntos, $runAdmin]
        );

        if ($sentencia->rowCount() === 0) {
            throw new ErrorDeNegocio('La cuenta que registra la compra no tiene permisos de vendedor.');
        }

        return $puntos;
    }

    /**
     * Últimas compras de un cliente, con lo que le queda a cada lote.
     */
    public static function historial(string $runCliente, int $limite = 50): array
    {
        return Db::ejecutar(
            'SELECT c.id_compra, c.fecha, c.monto, c.puntos, c.fecha_vencimiento,
                    c.puntos - COALESCE(SUM(cp.puntos), 0) AS saldo,
                    c.fecha_vencimiento <= NOW() AS vencido
               FROM compra c
               LEFT JOIN consumo_puntos cp ON cp.id_compra = c.id_compra
              WHERE c.run_cliente = ?
              GROUP BY c.id_compra
              ORDER BY c.fecha DESC
              LIMIT ' . (int) $limite,
            [$runCliente]
        )->fetchAll();
    }
}
