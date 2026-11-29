<?php
declare(strict_types=1);

/**
 * Conexión a la base de datos del sistema de fidelización.
 *
 * Una sola conexión por request (PHP-FPM destruye el proceso al terminar,
 * así que no hay pooling que aprovechar) y perezosa: no se conecta hasta la
 * primera consulta, para que las páginas que no tocan la BD no abran nada.
 *
 * Requiere PHP 8.0+ y el esquema de schema.sql.
 */
final class Db
{
    private static ?PDO $pdo = null;
    private static ?array $config = null;

    /** Clase de utilidad: no se instancia. */
    private function __construct()
    {
    }

    /**
     * La conexión. Todo el código de la app entra por aquí.
     */
    public static function conexion(): PDO
    {
        return self::$pdo ??= self::conectar();
    }

    /**
     * Reemplaza la configuración de config.php.
     *
     * Existe para las pruebas de integración, que apuntan a una base
     * `_test` aparte. Tiene que llamarse ANTES de la primera consulta; si ya
     * hay conexión abierta, falla en vez de dejarte creyendo que cambiaste
     * de base cuando no.
     */
    public static function configurar(array $config): void
    {
        if (self::$pdo !== null) {
            throw new LogicException('La conexión ya está abierta: configurar() no tiene efecto.');
        }

        self::$config = $config;
    }

    /**
     * Atajo para consultar con sentencias preparadas.
     *
     * Existe para que usar parámetros sea MÁS corto que concatenar strings:
     *
     *     $fila = Db::ejecutar('SELECT * FROM usuario WHERE run = ?', [$run])->fetch();
     *
     * Nunca metas variables dentro del $sql. Van siempre en $params.
     */
    public static function ejecutar(string $sql, array $params = []): PDOStatement
    {
        $sentencia = self::conexion()->prepare($sql);
        $sentencia->execute($params);
        return $sentencia;
    }

    /**
     * Corre $fn dentro de una transacción: COMMIT si termina bien, ROLLBACK
     * si lanza cualquier excepción.
     *
     * Esta es la única forma en que la app debería abrir transacciones. Con
     * una conexión compartida, un beginTransaction() anidado lanza "There is
     * already an active transaction" y deja la transacción abierta hasta el
     * final del request, con los lotes bloqueados por el FOR UPDATE del canje
     * y la caja esperando. Concentrarlo aquí hace que eso no pueda pasar.
     *
     * El PDO llega como parámetro a $fn a propósito: dentro de la transacción
     * el código recibe la conexión explícitamente, en vez de ir a buscarla.
     *
     *     $idCanje = Db::transaccion(function (PDO $pdo) use ($run, $puntos) {
     *         // SELECT ... FOR UPDATE, INSERT canje, INSERT consumo_puntos
     *         return $id;
     *     });
     *
     * @template T
     * @param  callable(PDO): T $fn
     * @return T Lo que devuelva $fn.
     */
    public static function transaccion(callable $fn)
    {
        $pdo = self::conexion();

        if ($pdo->inTransaction()) {
            throw new LogicException(
                'Ya hay una transacción abierta: no se pueden anidar. '
                . 'Mueve el Db::transaccion() al nivel más externo del caso de uso.'
            );
        }

        $pdo->beginTransaction();
        try {
            $resultado = $fn($pdo);
            $pdo->commit();
            return $resultado;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // -----------------------------------------------------------------

    private static function conectar(): PDO
    {
        $config = self::config();

        // El charset VA en el DSN. Sin él la conexión negocia latin1 contra
        // tablas utf8mb4 y los apellidos con tilde o ñ se guardan corruptos.
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['host'],
            $config['puerto'],
            $config['base']
        );

        $opciones = [
            // Sin esto un INSERT fallido devuelve false en silencio, y en el
            // canje eso significa hacer COMMIT de una transacción a medias.
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,

            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,

            // Prepares reales en el servidor. Con emulación los enteros viajan
            // como strings (se nota al bindear un LIMIT) y las columnas INT
            // vuelven como string, lo que rompe la aritmética de puntos.
            PDO::ATTR_EMULATE_PREPARES => false,

            // Alinea el reloj de MySQL con el de PHP, para que el NOW() de un
            // canje y el DATE_ADD del vencimiento sean consistentes.
            //
            // PHP 8.5 renombró la constante y marcó la vieja como deprecada,
            // pero la nueva no existe antes de 8.4. Se elige en caliente para
            // que el mismo código sirva en tu máquina y en el hosting, sea
            // cual sea su versión.
            self::constanteInitCommand() =>
                "SET time_zone = '" . self::desfaseHorario($config['zona_horaria']) . "'",
        ];

        try {
            return new PDO($dsn, $config['usuario'], $config['password'], $opciones);
        } catch (PDOException $e) {
            // El mensaje de PDO trae el DSN completo (host, base, usuario).
            // Va al log del servidor, nunca a la pantalla del cliente.
            error_log('Fallo de conexión a la BD: ' . $e->getMessage());

            // Sin encadenar $e como previous: si el manejador global de errores
            // imprime la cadena completa, el DSN se filtraría igual.
            throw new RuntimeException(
                $config['mostrar_errores']
                    ? 'No se pudo conectar a la base de datos: ' . $e->getMessage()
                    : 'El sistema no está disponible en este momento.'
            );
        }
    }

    /**
     * La constante de "comando de inicio" que corresponda a esta versión.
     *
     * PHP 8.4 introdujo Pdo\Mysql::ATTR_INIT_COMMAND y 8.5 deprecó
     * PDO::MYSQL_ATTR_INIT_COMMAND. Usar la vieja en 8.5 llena el log de
     * avisos; usar la nueva en 8.3 o anterior es un error fatal.
     */
    private static function constanteInitCommand(): int
    {
        return defined('Pdo\Mysql::ATTR_INIT_COMMAND')
            ? constant('Pdo\Mysql::ATTR_INIT_COMMAND')
            : constant('PDO::MYSQL_ATTR_INIT_COMMAND');
    }

    /**
     * Desfase de la zona como "-04:00" / "-03:00".
     *
     * MySQL acepta nombres de zona ('America/Santiago') solo si el servidor
     * tiene cargadas las tablas de zonas horarias (mysql_tzinfo_to_sql), lo
     * que en un hosting compartido casi nunca es el caso. El desfase numérico
     * funciona siempre; se calcula en cada conexión, así que el horario de
     * verano chileno queda cubierto.
     */
    private static function desfaseHorario(string $zona): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($zona)))->format('P');
    }

    private static function config(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        $ruta = dirname(__DIR__) . '/config.php';

        if (!is_file($ruta)) {
            throw new RuntimeException(
                'Falta config.php. Copia config.example.php como config.php y completa los datos.'
            );
        }

        return self::$config = require $ruta;
    }
}
