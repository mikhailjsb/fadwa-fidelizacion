<?php
declare(strict_types=1);

/**
 * Prueba de integración del flujo completo: compra, saldo, vencimiento,
 * canje FIFO y anulación.
 *
 *     php bin/probar-flujo.php
 *
 * Trabaja SIEMPRE contra una base aparte, `<tu_base>_test`, que borra y
 * recrea en cada corrida. Nunca toca los datos reales.
 *
 * Prepararla una vez:
 *     mysql -u root -p -e "CREATE DATABASE fadwa_fidelizacion_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
 *     sed '/^CREATE DATABASE/,+1d;/^USE /d' schema.sql | mysql -u root -p fadwa_fidelizacion_test
 *
 * El `sed` NO es opcional: schema.sql empieza con su propio CREATE DATABASE
 * y USE fadwa_fidelizacion, que pisan la base pasada por línea de comandos.
 * Sin quitarlos, las tablas se crearían en la base de desarrollo.
 *
 * El usuario de la app necesita DROP sobre esta base (no sobre la real):
 * el TRUNCATE de más abajo lo exige.
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la terminal.');
}

require_once __DIR__ . '/../bootstrap.php';

$config = require __DIR__ . '/../config.php';
$base   = $config['base'] . '_test';

Db::configurar(['base' => $base] + $config);

$pdo = Db::conexion();

// Salvaguarda: si por lo que sea esto no es la base de pruebas, no seguimos.
$actual = $pdo->query('SELECT DATABASE()')->fetchColumn();
if (!str_ends_with((string) $actual, '_test')) {
    exit("ABORTADO: conectado a '$actual', que no es una base de pruebas." . PHP_EOL);
}

echo "Base de pruebas: $actual" . PHP_EOL . PHP_EOL;

// ---------------------------------------------------------------------
// Utilidades de la prueba
// ---------------------------------------------------------------------
$fallos = 0;

function comprobar(string $descripcion, bool $condicion, string $detalle = ''): void
{
    global $fallos;

    if ($condicion) {
        echo "  OK    $descripcion" . PHP_EOL;
    } else {
        $fallos++;
        echo "  FALLA $descripcion" . ($detalle !== '' ? " -> $detalle" : '') . PHP_EOL;
    }
}

function comprobarError(string $descripcion, callable $fn): void
{
    try {
        $fn();
        comprobar($descripcion, false, 'no lanzó ErrorDeNegocio');
    } catch (ErrorDeNegocio $e) {
        comprobar($descripcion . ' -> "' . $e->getMessage() . '"', true);
    }
}

/** Inserta una compra con fecha controlada, para poder probar vencimientos. */
function compraAntigua(PDO $pdo, string $cliente, string $admin, int $monto, int $mesesAtras): int
{
    $pdo->prepare(
        'INSERT INTO compra (run_cliente, run_admin, fecha, monto, puntos, fecha_vencimiento)
         VALUES (?, ?, DATE_SUB(NOW(), INTERVAL ? MONTH), ?, ?,
                 DATE_ADD(DATE_SUB(NOW(), INTERVAL ? MONTH), INTERVAL 12 MONTH))'
    )->execute([$cliente, $admin, $mesesAtras, $monto, intdiv($monto, 100), $mesesAtras]);

    return (int) $pdo->lastInsertId();
}

// ---------------------------------------------------------------------
// Estado limpio
// ---------------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['consumo_puntos', 'canje', 'compra', 'usuario'] as $tabla) {
    $pdo->exec("TRUNCATE TABLE $tabla");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$ADMIN   = '11111111-1';
$CLIENTE = '12345678-5';
$OTRO    = '1234567-4';
$VISITA  = '22222222-2';   // se usa solo en la sección 6b

$pdo->prepare(
    "INSERT INTO usuario (run, nombre, apellido, telefono, email, password_hash, rol) VALUES
     (?, 'María', 'Ñuñez', '+56911111111', 'admin@fadwa.cl', ?, 'admin'),
     (?, 'José',  'Pérez', '+56922222222', 'jose@correo.cl', ?, 'cliente'),
     (?, 'Ana',   'Soto',  '+56933333333', NULL,             ?, 'cliente'),
     (?, 'Luis',  'Rojas', '+56944444444', NULL,             ?, 'cliente')"
)->execute([
    $ADMIN, password_hash('clave-admin-1234', PASSWORD_DEFAULT),
    $CLIENTE, password_hash('clave-cliente-1234', PASSWORD_DEFAULT),
    $OTRO, password_hash('clave-otro-1234', PASSWORD_DEFAULT),
    $VISITA, password_hash('clave-visita-1234', PASSWORD_DEFAULT),
]);

// =====================================================================
echo '1. Acumulación de puntos' . PHP_EOL;
// =====================================================================

$puntos = Compra::registrar($CLIENTE, 3500, $ADMIN);
comprobar('$3.500 acredita 35 puntos', $puntos === 35, "dio $puntos");

$puntos = Compra::registrar($CLIENTE, 99, $ADMIN);
comprobar('$99 acredita 0 puntos (redondeo hacia abajo)', $puntos === 0, "dio $puntos");

$puntos = Compra::registrar($CLIENTE, 12_345, $ADMIN);
comprobar('$12.345 acredita 123 puntos', $puntos === 123, "dio $puntos");

comprobar('el saldo suma 158', Puntos::saldo($CLIENTE) === 158, 'dio ' . Puntos::saldo($CLIENTE));

comprobarError('monto 0 se rechaza', fn() => Compra::registrar($CLIENTE, 0, $ADMIN));
comprobarError('cliente inexistente se rechaza', fn() => Compra::registrar('99999999-9', 1000, $ADMIN));
comprobarError('un cliente NO puede registrar compras', fn() => Compra::registrar($CLIENTE, 1000, $OTRO));

// =====================================================================
echo PHP_EOL . '2. Vencimiento a 12 meses' . PHP_EOL;
// =====================================================================

$pdo->exec('DELETE FROM compra');

$lote1 = compraAntigua($pdo, $CLIENTE, $ADMIN, 10_000, 11); // 100 pts, vence en 1 mes
$lote2 = compraAntigua($pdo, $CLIENTE, $ADMIN, 15_000, 6);  // 150 pts, vence en 6 meses
$lote3 = compraAntigua($pdo, $CLIENTE, $ADMIN, 20_000, 0);  // 200 pts, vence en 12 meses
$lote0 = compraAntigua($pdo, $CLIENTE, $ADMIN, 50_000, 13); // 500 pts, YA VENCIDO

comprobar(
    'el lote vencido no cuenta en el saldo (450, no 950)',
    Puntos::saldo($CLIENTE) === 450,
    'dio ' . Puntos::saldo($CLIENTE)
);

$vigentes = Puntos::lotesVigentes($pdo, $CLIENTE);
comprobar('quedan 3 lotes vigentes', count($vigentes) === 3, 'dio ' . count($vigentes));

comprobar(
    'los lotes salen ordenados por vencimiento (FIFO)',
    (int) $vigentes[0]['id_compra'] === $lote1
    && (int) $vigentes[1]['id_compra'] === $lote2
    && (int) $vigentes[2]['id_compra'] === $lote3
);

$porVencer = Puntos::porVencer($CLIENTE, 45);
comprobar(
    'la alerta de "por vencer" detecta solo el lote 1',
    count($porVencer) === 1 && (int) $porVencer[0]['id_compra'] === $lote1,
    'detectó ' . count($porVencer)
);

// =====================================================================
echo PHP_EOL . '3. Canje con reparto FIFO' . PHP_EOL;
// =====================================================================

comprobarError('bajo el mínimo se rechaza', fn() => Canje::registrar($CLIENTE, 199, $ADMIN));
comprobarError('más puntos de los que tiene se rechaza', fn() => Canje::registrar($CLIENTE, 451, $ADMIN));
comprobarError('un cliente NO puede registrar canjes', fn() => Canje::registrar($CLIENTE, 200, $OTRO));

$resultado = Canje::registrar($CLIENTE, 220, $ADMIN);

comprobar('el canje devuelve $1.100 de descuento', $resultado['pesos'] === 1100, 'dio ' . $resultado['pesos']);
comprobar('el saldo baja a 230', Puntos::saldo($CLIENTE) === 230, 'dio ' . Puntos::saldo($CLIENTE));

$consumos = $pdo->prepare(
    'SELECT id_compra, puntos FROM consumo_puntos WHERE id_canje = ? ORDER BY id_compra'
);
$consumos->execute([$resultado['id_canje']]);
$reparto = $consumos->fetchAll();

comprobar('el canje tocó exactamente 2 lotes', count($reparto) === 2, 'tocó ' . count($reparto));
comprobar(
    'vació el lote más próximo a vencer (100 pts)',
    (int) $reparto[0]['id_compra'] === $lote1 && (int) $reparto[0]['puntos'] === 100
);
comprobar(
    'tomó los 120 restantes del segundo lote',
    (int) $reparto[1]['id_compra'] === $lote2 && (int) $reparto[1]['puntos'] === 120
);

$restantes = Puntos::lotesVigentes($pdo, $CLIENTE);
comprobar('el lote agotado desaparece de los vigentes', count($restantes) === 2, 'dio ' . count($restantes));
comprobar('el tercer lote quedó intacto (200)', (int) $restantes[1]['saldo'] === 200);

comprobar(
    'el lote vencido sigue sin usarse',
    (int) $pdo->query("SELECT COUNT(*) FROM consumo_puntos WHERE id_compra = $lote0")->fetchColumn() === 0
);

// =====================================================================
echo PHP_EOL . '4. Anulación del canje' . PHP_EOL;
// =====================================================================

Canje::anular($resultado['id_canje']);

comprobar('el saldo vuelve a 450', Puntos::saldo($CLIENTE) === 450, 'dio ' . Puntos::saldo($CLIENTE));
comprobar(
    'los consumos se borraron en cascada',
    (int) $pdo->query("SELECT COUNT(*) FROM consumo_puntos WHERE id_canje = {$resultado['id_canje']}")->fetchColumn() === 0
);
comprobar(
    'el canje ya no existe',
    (int) $pdo->query("SELECT COUNT(*) FROM canje WHERE id_canje = {$resultado['id_canje']}")->fetchColumn() === 0
);
comprobarError('anular dos veces se rechaza', fn() => Canje::anular($resultado['id_canje']));

// =====================================================================
echo PHP_EOL . '5. La transacción deshace todo si algo falla' . PHP_EOL;
// =====================================================================

$canjesAntes  = (int) $pdo->query('SELECT COUNT(*) FROM canje')->fetchColumn();
$consumoAntes = (int) $pdo->query('SELECT COUNT(*) FROM consumo_puntos')->fetchColumn();
$saldoAntes   = Puntos::saldo($CLIENTE);

// Se escribe a mano (no vía Canje::registrar) para poder reventar DESPUÉS de
// haber insertado la cabecera y una fila de consumo: es justo el estado a
// medias que la transacción tiene que borrar.
try {
    Db::transaccion(static function (PDO $pdo) use ($CLIENTE, $ADMIN): void {
        $pdo->prepare(
            'INSERT INTO canje (run_cliente, run_admin, puntos_total, valor_pesos) VALUES (?, ?, 200, 1000)'
        )->execute([$CLIENTE, $ADMIN]);

        $idCanje = (int) $pdo->lastInsertId();
        $lote    = (int) $pdo->query("SELECT id_compra FROM compra ORDER BY fecha_vencimiento LIMIT 1")->fetchColumn();

        $pdo->prepare('INSERT INTO consumo_puntos (id_compra, id_canje, puntos) VALUES (?, ?, 200)')
            ->execute([$lote, $idCanje]);

        throw new RuntimeException('fallo simulado a mitad del canje');
    });

    comprobar('el fallo se propaga', false, 'no lanzó nada');
} catch (RuntimeException $e) {
    comprobar('el fallo se propaga hacia afuera', $e->getMessage() === 'fallo simulado a mitad del canje');
}

comprobar(
    'no quedaron canjes a medio escribir',
    (int) $pdo->query('SELECT COUNT(*) FROM canje')->fetchColumn() === $canjesAntes
);
comprobar(
    'no quedaron consumos huérfanos',
    (int) $pdo->query('SELECT COUNT(*) FROM consumo_puntos')->fetchColumn() === $consumoAntes
);
comprobar('el saldo quedó intacto', Puntos::saldo($CLIENTE) === $saldoAntes);

// Anidar transacciones tiene que avisar, no corromper.
try {
    Db::transaccion(static fn(PDO $p) => Db::transaccion(static fn(PDO $q) => null));
    comprobar('anidar transacciones se detecta', false, 'lo permitió');
} catch (LogicException $e) {
    comprobar('anidar transacciones se detecta y avisa', true);
}

// =====================================================================
echo PHP_EOL . '5b. Dos cajas a la vez: el FOR UPDATE serializa' . PHP_EOL;
// =====================================================================

// Segunda conexión independiente, como si fuera otro computador del local.
$otraCaja = new PDO(
    "mysql:host={$config['host']};port={$config['puerto']};dbname=$base;charset=utf8mb4",
    $config['usuario'],
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

// Que no se quede esperando un minuto: si el bloqueo funciona, falla en 1s.
$otraCaja->exec('SET innodb_lock_wait_timeout = 1');

$pdo->beginTransaction();
Puntos::lotesVigentes($pdo, $CLIENTE, true);   // caja 1 toma el bloqueo

$otraCaja->beginTransaction();
try {
    $s = $otraCaja->prepare(
        'SELECT id_compra FROM compra WHERE run_cliente = ? AND fecha_vencimiento > NOW() FOR UPDATE'
    );
    $s->execute([$CLIENTE]);
    comprobar('la segunda caja NO puede leer los lotes bloqueados', false, 'pasó sin esperar');
    $otraCaja->rollBack();
} catch (PDOException $e) {
    comprobar(
        'la segunda caja queda bloqueada mientras la primera no cierra',
        str_contains($e->getMessage(), 'Lock wait timeout'),
        $e->getMessage()
    );
    $otraCaja->rollBack();
}

$pdo->commit();   // caja 1 termina

$otraCaja->beginTransaction();
$s = $otraCaja->prepare(
    'SELECT id_compra FROM compra WHERE run_cliente = ? AND fecha_vencimiento > NOW() FOR UPDATE'
);
$s->execute([$CLIENTE]);
comprobar('al cerrar la primera, la segunda pasa sin problema', count($s->fetchAll()) > 0);
$otraCaja->rollBack();

// =====================================================================
echo PHP_EOL . '6. Aislamiento entre clientes' . PHP_EOL;
// =====================================================================

Compra::registrar($OTRO, 5000, $ADMIN);

comprobar('el otro cliente tiene sus propios 50 puntos', Puntos::saldo($OTRO) === 50, 'dio ' . Puntos::saldo($OTRO));
comprobar('el primero conserva 450', Puntos::saldo($CLIENTE) === 450, 'dio ' . Puntos::saldo($CLIENTE));

$lista = Cliente::listar();
$porRun = array_column($lista, 'puntos', 'run');
comprobar(
    'el listado calcula el mismo saldo que Puntos::saldo()',
    (int) $porRun[$CLIENTE] === 450 && (int) $porRun[$OTRO] === 50,
    'listado dio ' . json_encode($porRun)
);

// =====================================================================
echo PHP_EOL . '6b. Última visita' . PHP_EOL;
// =====================================================================

// La última visita no se guarda en `usuario`: Cliente::listar() la deriva del
// movimiento más reciente entre compra y canje. Estas pruebas cubren las dos
// mitades de esa definición y el efecto de anular.

/** @return array<string, ?string> RUN => última visita (o null). */
$visitas = static fn(): array => array_column(Cliente::listar(), 'ultima_visita', 'run');

$hoy = date('Y-m-d');

comprobar(
    'sin compras ni canjes, la última visita es NULL',
    $visitas()[$VISITA] === null,
    'dio ' . var_export($visitas()[$VISITA], true)
);

comprobar(
    'una compra de hoy queda como última visita',
    substr((string) $visitas()[$OTRO], 0, 10) === $hoy,
    'dio ' . var_export($visitas()[$OTRO], true)
);

// Compra vieja (200 puntos, vencen recién a los 12 meses) para que la fecha del
// canje y la de la compra NO caigan el mismo día: si cayeran, la prueba del
// canje no distinguiría nada.
compraAntigua($pdo, $VISITA, $ADMIN, 20_000, 6);

$sentencia = $pdo->prepare('SELECT MAX(fecha) FROM compra WHERE run_cliente = ?');
$sentencia->execute([$VISITA]);
$fechaCompra = (string) $sentencia->fetchColumn();

// Se compara contra lo que quedó en la BD y no contra una fecha calculada en
// PHP: DATE_SUB de MySQL y strtotime() difieren en fin de mes, que es el mismo
// motivo por el que Compra::registrar() calcula el vencimiento en SQL.
comprobar(
    'la última visita es la fecha de la compra, no la de hoy',
    $visitas()[$VISITA] === $fechaCompra,
    'dio ' . var_export($visitas()[$VISITA], true) . ', se esperaba ' . $fechaCompra
);

$canjeVisita = Canje::registrar($VISITA, 200, $ADMIN);

comprobar(
    'el canje mueve la última visita a hoy, aunque la compra sea antigua',
    substr((string) $visitas()[$VISITA], 0, 10) === $hoy,
    'dio ' . var_export($visitas()[$VISITA], true)
);

// Decisión consciente, no un descuido: al derivar el dato, anular el canje lo
// borra de la historia y la visita vuelve al movimiento anterior.
Canje::anular($canjeVisita['id_canje']);

comprobar(
    'anular el canje devuelve la última visita a la compra antigua',
    $visitas()[$VISITA] === $fechaCompra,
    'dio ' . var_export($visitas()[$VISITA], true) . ', se esperaba ' . $fechaCompra
);

// =====================================================================
echo PHP_EOL . '7. Autenticación' . PHP_EOL;
// =====================================================================

comprobarError('contraseña incorrecta se rechaza', fn() => Auth::iniciarSesion($CLIENTE, 'mala'));
comprobarError('usuario inexistente se rechaza', fn() => Auth::iniciarSesion('99999999-9', 'x'));

try {
    Auth::registrar([
        'run' => $CLIENTE, 'nombre' => 'Repetido', 'apellido' => 'Repetido',
        'telefono' => '+56944444444', 'email' => 'nuevo@correo.cl',
        'password' => 'clave-larga-1', 'password2' => 'clave-larga-1',
    ]);
    comprobar('RUN duplicado se rechaza', false, 'permitió el duplicado');
} catch (ErrorDeNegocio $e) {
    comprobar('RUN duplicado se rechaza -> "' . $e->getMessage() . '"', true);
}

$run = Auth::registrar([
    'run' => '12345670-K', 'nombre' => 'Nuevo', 'apellido' => 'Cliente',
    'telefono' => '+56944444444', 'email' => 'nuevo@correo.cl',
    'password' => 'clave-larga-1', 'password2' => 'clave-larga-1',
]);
comprobar('registro de cliente nuevo con DV = K', $run === '12345670-K', "dio $run");

comprobarError('registro sin teléfono se rechaza', fn() => Auth::registrar([
    'run' => '15121155-0', 'nombre' => 'Sin', 'apellido' => 'Teléfono',
    'telefono' => '', 'email' => 'sin-fono@correo.cl',
    'password' => 'clave-larga-1', 'password2' => 'clave-larga-1',
]));

$run = Auth::registrar([
    'run' => '15121156-9', 'nombre' => 'Sin', 'apellido' => 'Correo',
    'telefono' => '+56955555555', 'password' => 'clave-larga-1', 'password2' => 'clave-larga-1',
]);
comprobar('registro sin correo se acepta', $run === '15121156-9', "dio $run");

// =====================================================================
echo PHP_EOL . '7b. Consentimiento de WhatsApp' . PHP_EOL;
// =====================================================================

// A diferencia de la última visita, esto SÍ se guarda: un consentimiento no es
// derivable de ninguna otra tabla, existe solo porque la persona lo declaró.

/** @return array{acepta:int, fecha:?string} */
$consentimiento = static function (string $run) use ($pdo): array {
    $s = $pdo->prepare('SELECT acepta_whatsapp, fecha_consentimiento FROM usuario WHERE run = ?');
    $s->execute([$run]);
    $fila = $s->fetch();

    return ['acepta' => (int) $fila['acepta_whatsapp'], 'fecha' => $fila['fecha_consentimiento']];
};

$SIN_PERMISO = '16111222-4';
$CON_PERMISO = '17222333-8';

Auth::registrar([
    'run' => $SIN_PERMISO, 'nombre' => 'No', 'apellido' => 'Quiere',
    'telefono' => '+56966666666',
    'password' => 'clave-larga-1', 'password2' => 'clave-larga-1',
]);
$estado = $consentimiento($SIN_PERMISO);
comprobar(
    'sin marcar la casilla no queda permiso ni fecha',
    $estado['acepta'] === 0 && $estado['fecha'] === null,
    json_encode($estado)
);

Auth::registrar([
    'run' => $CON_PERMISO, 'nombre' => 'Sí', 'apellido' => 'Quiere',
    'telefono' => '+56977777777', 'acepta_whatsapp' => '1',
    'password' => 'clave-larga-1', 'password2' => 'clave-larga-1',
]);
$estado = $consentimiento($CON_PERMISO);
comprobar(
    'marcando la casilla queda el permiso con su fecha',
    $estado['acepta'] === 1 && $estado['fecha'] !== null,
    json_encode($estado)
);

// El cliente cambia de opinión desde "Mis puntos".
Auth::cambiarWhatsapp($SIN_PERMISO, true);
$activado = $consentimiento($SIN_PERMISO);
comprobar(
    'activarlo después del registro lo deja con fecha',
    $activado['acepta'] === 1 && $activado['fecha'] !== null,
    json_encode($activado)
);

// Volver a guardar "sí" no puede reescribir la fecha original: es la única
// constancia de cuándo se dio el permiso de verdad.
Auth::cambiarWhatsapp($SIN_PERMISO, true);
comprobar(
    're-guardar "sí" conserva la fecha original',
    $consentimiento($SIN_PERMISO)['fecha'] === $activado['fecha'],
    'era ' . var_export($activado['fecha'], true)
        . ', quedó ' . var_export($consentimiento($SIN_PERMISO)['fecha'], true)
);

Auth::cambiarWhatsapp($SIN_PERMISO, false);
$estado = $consentimiento($SIN_PERMISO);
comprobar(
    'revocarlo borra el permiso y su fecha',
    $estado['acepta'] === 0 && $estado['fecha'] === null,
    json_encode($estado)
);

$permisos = array_column(Cliente::listar(), 'acepta_whatsapp', 'run');
comprobar(
    'el listado de clientes trae el permiso de cada uno',
    (int) $permisos[$CON_PERMISO] === 1 && (int) $permisos[$SIN_PERMISO] === 0,
    json_encode([$permisos[$CON_PERMISO], $permisos[$SIN_PERMISO]])
);

// =====================================================================
echo PHP_EOL . str_repeat('=', 60) . PHP_EOL;
echo $fallos === 0
    ? "✓ Flujo completo verificado, sin fallos."
    : "✗ $fallos comprobación(es) fallaron.";
echo PHP_EOL;

exit($fallos === 0 ? 0 : 1);
