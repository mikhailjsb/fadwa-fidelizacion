<?php
declare(strict_types=1);

/**
 * Arranque de la aplicación. Toda página de public/ empieza con:
 *
 *     require_once __DIR__ . '/../bootstrap.php';
 *
 * Carga el autoloader, configura el manejo de errores según el entorno y
 * abre la sesión con cookies endurecidas.
 */

$config = require __DIR__ . '/config.php';

// ---------------------------------------------------------------------
// Autoloader: Clase -> src/Clase.php. Evita tener que recordar require.
// ---------------------------------------------------------------------
spl_autoload_register(static function (string $clase): void {
    $ruta = __DIR__ . '/src/' . $clase . '.php';

    if (is_file($ruta)) {
        require_once $ruta;
    }
});

// ---------------------------------------------------------------------
// Errores. En producción NUNCA a pantalla: un error no capturado puede
// imprimir rutas, consultas y credenciales a cualquiera que lo provoque.
// ---------------------------------------------------------------------
$dev = (bool) ($config['mostrar_errores'] ?? false);

error_reporting(E_ALL);
ini_set('display_errors', $dev ? '1' : '0');
ini_set('log_errors', '1');

if (!$dev) {
    set_exception_handler(static function (Throwable $e): void {
        error_log('Error no capturado: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
        http_response_code(500);
        exit('Ocurrió un error. Intenta de nuevo en unos minutos.');
    });
}

date_default_timezone_set($config['zona_horaria'] ?? 'America/Santiago');

// ---------------------------------------------------------------------
// Sesión. Las banderas de la cookie son la diferencia entre una sesión
// robable y una que no lo es.
// ---------------------------------------------------------------------
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        // JavaScript no puede leer la cookie: un XSS no se lleva la sesión.
        'httponly' => true,
        // Solo viaja por HTTPS. Es una opción propia y no derivada de
        // 'mostrar_errores': si estuviera atada a ella, apagar los errores
        // para probar la configuración de producción en local rompería el
        // login sin ninguna pista de por qué.
        'secure'   => (bool) ($config['https'] ?? true),
        // Bloquea el envío de la cookie en peticiones desde otros sitios.
        'samesite' => 'Lax',
    ]);

    session_name('fadwa_sesion');
    session_start();
}

// ---------------------------------------------------------------------
// Ayudantes de plantilla. Se definen aquí (y no en una clase) porque se
// usan en cada línea de HTML y `e($x)` se lee mucho mejor que Vista::e($x).
// ---------------------------------------------------------------------

/**
 * Escapa texto para meterlo en HTML. TODO dato que venga de la BD o del
 * usuario pasa por aquí: es lo que impide que un nombre como
 * <script>...</script> se ejecute en el navegador de la vendedora.
 */
function e(?string $texto): string
{
    return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 12345 -> "$12.345" */
function pesos(int|float|string $n): string
{
    return '$' . number_format((float) $n, 0, ',', '.');
}

/** "2026-08-12 14:30:00" -> "12-08-2026" */
function fechaCorta(?string $sql): string
{
    if ($sql === null || $sql === '') {
        return '';
    }

    return (new DateTimeImmutable($sql))->format('d-m-Y');
}

/** "2026-08-12 14:30:00" -> "12-08-2026 14:30" */
function fechaHora(?string $sql): string
{
    if ($sql === null || $sql === '') {
        return '';
    }

    return (new DateTimeImmutable($sql))->format('d-m-Y H:i');
}

/**
 * Guarda un mensaje para mostrarlo DESPUÉS de una redirección.
 *
 * Toda escritura termina en redirect (patrón POST-Redirect-GET) para que
 * apretar F5 no vuelva a registrar la misma compra o el mismo canje.
 */
function avisar(string $tipo, string $mensaje): void
{
    $_SESSION['_avisos'][] = ['tipo' => $tipo, 'mensaje' => $mensaje];
}

/** Devuelve los avisos pendientes y los borra. */
function avisos(): array
{
    $lista = $_SESSION['_avisos'] ?? [];
    unset($_SESSION['_avisos']);

    return $lista;
}

/** Redirige y corta la ejecución. */
function irA(string $url): never
{
    header('Location: ' . $url);
    exit;
}
