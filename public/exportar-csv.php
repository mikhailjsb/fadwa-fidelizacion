<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

Auth::exigirAdmin();

$lista  = Cliente::listar('', 10000);
$nombre = 'clientes-fadwa-' . date('Y-m-d') . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $nombre . '"');

$salida = fopen('php://output', 'w');

// BOM para que Excel en Windows reconozca UTF-8 y no rompa las tildes.
fwrite($salida, "\xEF\xBB\xBF");

// El separador es ';' porque Excel en configuración regional chilena usa la
// coma como separador decimal. Con ',' las columnas salen pegadas.
// El $escape va explícito: desde PHP 8.4 omitirlo lanza un deprecated.
fputcsv($salida, ['RUN', 'Nombre', 'Apellido', 'Teléfono', 'Correo', 'Puntos', 'Equivalen a', 'Registrado'], ';', '"', '');

foreach ($lista as $c) {
    fputcsv($salida, [
        Run::formatear($c['run']),
        $c['nombre'],
        $c['apellido'],
        $c['telefono'],
        $c['email'] ?? '',
        (int) $c['puntos'],
        Puntos::aPesos((int) $c['puntos']),
        fechaCorta($c['fecha_registro']),
    ], ';', '"', '');
}

fclose($salida);
