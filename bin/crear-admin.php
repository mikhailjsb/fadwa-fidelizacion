<?php
declare(strict_types=1);

/**
 * Crea (o convierte) una cuenta con rol de vendedor/administrador.
 *
 * Se ejecuta SOLO desde la terminal:
 *
 *     php bin/crear-admin.php
 *
 * A propósito no existe una página web para esto: si la hubiera, sería el
 * primer sitio que intentaría forzar cualquiera que encuentre el sistema.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta desde la terminal.');
}

require_once __DIR__ . '/../bootstrap.php';

function preguntar(string $texto, bool $oculto = false): string
{
    echo $texto;

    if ($oculto) {
        // Apaga el eco de la terminal para que la contraseña no quede escrita
        // en pantalla ni en el historial visible.
        shell_exec('stty -echo 2>/dev/null');
        $valor = trim((string) fgets(STDIN));
        shell_exec('stty echo 2>/dev/null');
        echo PHP_EOL;
    } else {
        $valor = trim((string) fgets(STDIN));
    }

    return $valor;
}

echo "=== Crear cuenta de vendedor (admin) — Fadwa ===" . PHP_EOL . PHP_EOL;

$runCrudo = preguntar('RUN (ej: 12.345.678-9): ');
$run      = Run::limpiar($runCrudo);

if ($run === null) {
    exit('RUN inválido. Revisa el número y el dígito verificador.' . PHP_EOL);
}

$existente = Db::ejecutar('SELECT run, nombre, apellido, rol FROM usuario WHERE run = ?', [$run])->fetch();

if ($existente !== false) {
    echo PHP_EOL . "Ya existe una cuenta con ese RUN: {$existente['nombre']} {$existente['apellido']} (rol: {$existente['rol']})." . PHP_EOL;

    if (strtolower(preguntar('¿Convertirla en administrador? [s/N]: ')) !== 's') {
        exit('Cancelado.' . PHP_EOL);
    }

    Db::ejecutar("UPDATE usuario SET rol = 'admin', activo = TRUE WHERE run = ?", [$run]);
    exit(PHP_EOL . "Listo: {$run} ahora es administrador." . PHP_EOL);
}

$nombre   = preguntar('Nombre: ');
$apellido = preguntar('Apellido: ');
$telefono = preguntar('Teléfono: ');
$email    = preguntar('Correo (opcional, Enter para omitir): ');
$clave    = preguntar('Contraseña (mínimo 8 caracteres): ', true);
$repetir  = preguntar('Repetir contraseña: ', true);

if ($nombre === '' || $apellido === '') {
    exit('El nombre y el apellido son obligatorios.' . PHP_EOL);
}
if ($telefono === '' || strlen($telefono) > 15) {
    exit('El teléfono es obligatorio y no puede superar los 15 caracteres.' . PHP_EOL);
}
if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    exit('El correo no es válido.' . PHP_EOL);
}
if (strlen($clave) < 8) {
    exit('La contraseña debe tener al menos 8 caracteres.' . PHP_EOL);
}
if ($clave !== $repetir) {
    exit('Las contraseñas no coinciden.' . PHP_EOL);
}

Db::ejecutar(
    "INSERT INTO usuario (run, nombre, apellido, telefono, email, password_hash, rol)
     VALUES (?, ?, ?, ?, ?, ?, 'admin')",
    [$run, $nombre, $apellido, $telefono, $email !== '' ? $email : null,
     password_hash($clave, PASSWORD_DEFAULT)]
);

$contacto = $email !== '' ? $email : $telefono;
echo PHP_EOL . "Cuenta de administrador creada: " . Run::formatear($run) . " ({$contacto})" . PHP_EOL;
echo "Ya puede iniciar sesión en el sistema." . PHP_EOL;
