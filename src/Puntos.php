<?php
declare(strict_types=1);

/**
 * Reglas de puntos y consultas de saldo.
 *
 * Cada compra es un LOTE de puntos con su propio vencimiento. El saldo de un
 * lote es lo que acumuló menos lo que ya se le consumió en canjes, y solo
 * cuenta si el lote todavía no vence. No existe ningún proceso que "limpie"
 * los puntos vencidos: simplemente se filtran al consultar, y el histórico
 * queda intacto.
 */
final class Puntos
{
    /** $100 de compra = 1 punto (se redondea hacia abajo). */
    public const PESOS_POR_PUNTO = 100;

    /** 1 punto = $5 de descuento. */
    public const VALOR_PUNTO = 5;

    /** No se puede canjear menos que esto (lo replica ck_canje_minimo). */
    public const CANJE_MINIMO = 200;

    /** Los puntos de una compra vencen a los 12 meses de esa compra. */
    public const MESES_VIGENCIA = 12;

    private function __construct()
    {
    }

    /**
     * Puntos que gana una compra.
     */
    public static function porCompra(int $monto): int
    {
        return intdiv($monto, self::PESOS_POR_PUNTO);
    }

    /**
     * Valor en pesos de una cantidad de puntos.
     */
    public static function aPesos(int $puntos): int
    {
        return $puntos * self::VALOR_PUNTO;
    }

    /**
     * Lotes vigentes con saldo, del más próximo a vencer al más lejano.
     * Este orden ES el FIFO.
     *
     * Con $bloquear = true toma un FOR UPDATE sobre las compras del cliente:
     * obligatorio dentro de la transacción del canje, para que dos cajas no
     * puedan gastar el mismo saldo al mismo tiempo.
     *
     * OJO: el bloqueo es sobre `compra`, no sobre `consumo_puntos`. Funciona
     * porque TODO el código que inserta o borra consumos pasa antes por este
     * mismo bloqueo. Si algún día escribes consumos por otro camino, ese
     * camino también tiene que tomarlo.
     *
     * @return array<int, array{id_compra:int, fecha:string, fecha_vencimiento:string, puntos:int, usados:int, saldo:int}>
     */
    public static function lotesVigentes(PDO $pdo, string $run, bool $bloquear = false): array
    {
        $sql = 'SELECT id_compra, fecha, fecha_vencimiento, puntos
                  FROM compra
                 WHERE run_cliente = ?
                   AND fecha_vencimiento > NOW()
                 ORDER BY fecha_vencimiento, id_compra';

        if ($bloquear) {
            $sql .= ' FOR UPDATE';
        }

        $sentencia = $pdo->prepare($sql);
        $sentencia->execute([$run]);
        $lotes = $sentencia->fetchAll();

        if ($lotes === []) {
            return [];
        }

        $usados = self::consumoPorLote($pdo, array_column($lotes, 'id_compra'));

        $conSaldo = [];
        foreach ($lotes as $lote) {
            $gastado = $usados[$lote['id_compra']] ?? 0;
            $saldo   = $lote['puntos'] - $gastado;

            if ($saldo > 0) {
                $lote['usados'] = $gastado;
                $lote['saldo']  = $saldo;
                $conSaldo[]     = $lote;
            }
        }

        return $conSaldo;
    }

    /**
     * Puntos disponibles hoy.
     */
    public static function saldo(string $run): int
    {
        $total = 0;
        foreach (self::lotesVigentes(Db::conexion(), $run) as $lote) {
            $total += $lote['saldo'];
        }

        return $total;
    }

    /**
     * Lotes que vencen dentro de $dias días. Alimenta la alerta naranja.
     */
    public static function porVencer(string $run, int $dias = 30): array
    {
        $limite = (new DateTimeImmutable())->modify("+{$dias} days");
        $aviso  = [];

        foreach (self::lotesVigentes(Db::conexion(), $run) as $lote) {
            if (new DateTimeImmutable($lote['fecha_vencimiento']) <= $limite) {
                $aviso[] = $lote;
            }
        }

        return $aviso;
    }

    /**
     * Historial de movimientos para mostrar al cliente. Los canjes salen con
     * puntos en negativo. No descuenta vencimientos: sirve para el historial,
     * NO para calcular el saldo (para eso está saldo()).
     */
    public static function cartola(string $run, int $limite = 100): array
    {
        return Db::ejecutar(
            'SELECT fecha, tipo, valor, puntos
               FROM v_cartola
              WHERE run_cliente = ?
              ORDER BY fecha DESC
              LIMIT ' . (int) $limite,
            [$run]
        )->fetchAll();
    }

    /**
     * Puntos ya consumidos de cada lote.
     *
     * @param  array<int, int> $idsCompra
     * @return array<int, int> id_compra => puntos consumidos
     */
    private static function consumoPorLote(PDO $pdo, array $idsCompra): array
    {
        // Los marcadores se generan a partir de la CANTIDAD de ids, no de su
        // contenido: nada de lo que escribió el usuario entra en el SQL.
        $marcadores = implode(',', array_fill(0, count($idsCompra), '?'));

        $sentencia = $pdo->prepare(
            "SELECT id_compra, SUM(puntos) AS usados
               FROM consumo_puntos
              WHERE id_compra IN ($marcadores)
              GROUP BY id_compra"
        );
        $sentencia->execute($idsCompra);

        $usados = [];
        foreach ($sentencia->fetchAll() as $fila) {
            $usados[(int) $fila['id_compra']] = (int) $fila['usados'];
        }

        return $usados;
    }
}
