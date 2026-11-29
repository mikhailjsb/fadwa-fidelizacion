<?php
declare(strict_types=1);

/**
 * Consultas sobre clientes.
 */
final class Cliente
{
    private function __construct()
    {
    }

    /**
     * Busca un cliente activo por RUN ya normalizado. null si no existe.
     */
    public static function buscar(string $run): ?array
    {
        $fila = Db::ejecutar(
            'SELECT run, nombre, apellido, telefono, email, fecha_registro
               FROM usuario
              WHERE run = ? AND rol = \'cliente\' AND activo = TRUE',
            [$run]
        )->fetch();

        return $fila === false ? null : $fila;
    }

    /**
     * Listado con el saldo vigente y la última visita de cada uno, calculados
     * en la BD.
     *
     * El saldo sale del mismo criterio que Puntos::saldo(): puntos del lote
     * menos lo consumido, contando solo lotes no vencidos.
     *
     * La última visita es la fecha del movimiento más reciente del cliente,
     * sea compra o canje: los dos momentos en que estuvo en el mesón. Llega
     * NULL si nunca hizo ninguno, que es exactamente "todavía no viene".
     *
     * Se calcula aquí y no se guarda en una columna de `usuario` a propósito:
     * así definida es un dato derivado de compra y canje, y una copia guardada
     * habría que mantenerla en sincronía en cada escritura, con el riesgo de
     * quedar mintiendo. La contrapartida es que anular un canje puede mover la
     * visita hacia atrás, si ese canje era el movimiento más reciente; es lo
     * coherente, porque anular deshace el movimiento.
     *
     * (Si algún día hiciera falta registrar visitas que NO dejan compra ni
     * canje —el cliente que pasa solo a preguntar su saldo— entonces sí haría
     * falta la columna, porque eso ya no sería derivable.)
     *
     * @param string $filtro Texto libre: RUN, nombre o apellido.
     */
    public static function listar(string $filtro = '', int $limite = 200): array
    {
        // El MAX() sobre vis.ultima_visita no es decorativo: la consulta ya
        // agrupa por u.run para sumar el saldo, y vis aporta a lo más una fila
        // por cliente, así que MAX() es la identidad y de paso satisface el
        // ONLY_FULL_GROUP_BY sin depender de que el motor deduzca la
        // dependencia funcional. Por lo mismo tampoco altera el SUM(v.saldo):
        // una sola fila no multiplica nada.
        $sql = 'SELECT u.run, u.nombre, u.apellido, u.telefono, u.email, u.fecha_registro,
                       u.acepta_whatsapp,
                       COALESCE(SUM(v.saldo), 0) AS puntos,
                       MAX(vis.ultima_visita) AS ultima_visita
                  FROM usuario u
                  LEFT JOIN (
                        SELECT c.run_cliente,
                               c.puntos - COALESCE(SUM(cp.puntos), 0) AS saldo
                          FROM compra c
                          LEFT JOIN consumo_puntos cp ON cp.id_compra = c.id_compra
                         WHERE c.fecha_vencimiento > NOW()
                         GROUP BY c.id_compra
                  ) v ON v.run_cliente = u.run
                  LEFT JOIN (
                        SELECT run_cliente, MAX(fecha) AS ultima_visita
                          FROM (
                                SELECT run_cliente, fecha FROM compra
                                UNION ALL
                                SELECT run_cliente, fecha FROM canje
                          ) t
                         GROUP BY run_cliente
                  ) vis ON vis.run_cliente = u.run
                 WHERE u.rol = \'cliente\' AND u.activo = TRUE';

        $params = [];

        if ($filtro !== '') {
            $sql .= ' AND (u.run LIKE ? OR u.nombre LIKE ? OR u.apellido LIKE ?)';
            $como   = '%' . $filtro . '%';
            $params = [$como, $como, $como];
        }

        $sql .= ' GROUP BY u.run
                  ORDER BY u.nombre, u.apellido
                  LIMIT ' . (int) $limite;

        return Db::ejecutar($sql, $params)->fetchAll();
    }
}
