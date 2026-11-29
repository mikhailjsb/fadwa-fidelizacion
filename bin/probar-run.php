<?php
declare(strict_types=1);

/**
 * Pruebas de la clase Run. No toca la base de datos.
 *
 *     php bin/probar-run.php
 *
 * Los tres casos del módulo 11 están cubiertos: DV normal, DV = K (resto 10)
 * y DV = 0 (resto 11). Los dos últimos son los que se rompen cuando alguien
 * "simplifica" el algoritmo.
 */

require_once __DIR__ . '/../src/Run.php';

$casos = [
    // entrada,        normalizar,     esValido, qué prueba
    ['12.345.678-5',   '12345678-5',   true,  'DV numérico, con puntos'],
    ['12345678-5',     '12345678-5',   true,  'DV numérico, sin puntos'],
    ['12345670k',      '12345670-K',   true,  'DV = K y minúscula'],
    ['12.345.670-K',   '12345670-K',   true,  'DV = K con formato'],
    ['12345675-0',     '12345675-0',   true,  'DV = 0 (resto 11)'],
    ['1234567-4',      '1234567-4',    true,  'cuerpo de 7 dígitos'],
    ['123456-4',       '123456-4',     false, 'cuerpo de 6 dígitos (DV incorrecto)'],
    ['12345678-9',     '12345678-9',   false, 'DV incorrecto'],
    ['12345678',       '1234567-8',    false, 'sin DV: el último dígito se toma como DV'],
    ['  12345678-5 ',  '12345678-5',   true,  'espacios alrededor'],
    ['K',              null,           false, 'demasiado corto'],
    ['',               null,           false, 'vacío'],
    ['123456789012-5', null,           false, 'demasiado largo'],
    ['hola',           null,           false, 'texto sin números'],
];

$fallos = 0;

printf("%-16s %-16s %-16s %-9s %s\n", 'ENTRADA', 'NORMALIZAR', 'ESPERADO', 'VÁLIDO', 'CASO');
echo str_repeat('-', 100), PHP_EOL;

foreach ($casos as [$entrada, $esperado, $validoEsperado, $descripcion]) {
    $obtenido = Run::normalizar($entrada);
    $valido   = Run::esValido($obtenido);

    $ok = $obtenido === $esperado && $valido === $validoEsperado;
    $fallos += $ok ? 0 : 1;

    printf(
        "%-16s %-16s %-16s %-9s %s %s\n",
        "'" . $entrada . "'",
        $obtenido ?? 'null',
        $esperado ?? 'null',
        ($valido ? 'sí' : 'no') . '/' . ($validoEsperado ? 'sí' : 'no'),
        $ok ? '  OK ' : 'FALLA',
        $descripcion
    );
}

// El dígito verificador calculado a mano, por si alguien toca el módulo 11.
$dv = [
    '12345678' => '5',
    '12345670' => 'K',
    '12345675' => '0',
    '1234567'  => '4',
    '11111111' => '1',
];

echo PHP_EOL, 'Dígito verificador:', PHP_EOL;

foreach ($dv as $cuerpo => $esperado) {
    $obtenido = Run::calcularDv((string) $cuerpo);
    $ok       = $obtenido === $esperado;
    $fallos  += $ok ? 0 : 1;

    printf("  %-10s -> %s (esperado %s) %s\n", $cuerpo, $obtenido, $esperado, $ok ? 'OK' : 'FALLA');
}

// calcularDv debe negarse a trabajar con basura en vez de devolver un DV
// plausible pero falso: en PHP (int)'K' es 0 sin avisar.
try {
    Run::calcularDv('1234K67');
    echo PHP_EOL, 'FALLA: calcularDv aceptó un cuerpo con letras.', PHP_EOL;
    $fallos++;
} catch (InvalidArgumentException) {
    echo PHP_EOL, 'OK: calcularDv rechaza cuerpos que no son solo dígitos.', PHP_EOL;
}

echo PHP_EOL, 'Formato de pantalla: ', Run::formatear('12345678-5'),
     ' / ', Run::formatear('1234567-4'), PHP_EOL;

echo PHP_EOL, $fallos === 0
    ? '✓ Todas las pruebas pasaron.'
    : "✗ $fallos prueba(s) fallaron.", PHP_EOL;

exit($fallos === 0 ? 0 : 1);
