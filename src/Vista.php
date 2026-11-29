<?php
declare(strict_types=1);

/**
 * Cabecera, navegación y pie comunes a todas las páginas.
 */
final class Vista
{
    private function __construct()
    {
    }

    public static function abrir(string $titulo, ?array $usuario = null): void
    {
        $esAdmin = $usuario !== null && $usuario['rol'] === 'admin';
        ?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($titulo) ?> · Fadwa</title>
<link rel="stylesheet" href="estilo.css">
<link rel="icon" type="image/png" href="favicon.png">
<link rel="apple-touch-icon" href="logo-icono.png">
</head>
<body>
<header>
  <h1 class="solo-lectores">Cafetería Fadwa</h1>
  <img class="logo" src="logo-icono.png" alt="" width="56" height="56">
  <?php if ($usuario !== null): ?>
    <div class="sesion">
      <span><?= e($usuario['nombre'] . ' ' . $usuario['apellido']) ?></span>
      <a href="salir.php">Cerrar sesión</a>
    </div>
  <?php endif; ?>
</header>

<?php if ($usuario !== null): ?>
<nav>
  <?php if ($esAdmin): ?>
    <a href="admin.php"<?= self::activo('admin.php') ?>>Venta / Puntos</a>
    <a href="clientes.php"<?= self::activo('clientes.php') ?>>Clientes</a>
    <a href="movimientos.php"<?= self::activo('movimientos.php') ?>>Movimientos</a>
  <?php else: ?>
    <a href="mis-puntos.php"<?= self::activo('mis-puntos.php') ?>>Mis puntos</a>
  <?php endif; ?>
</nav>
<?php endif; ?>

<main>
<?php
        foreach (avisos() as $aviso) {
            printf(
                '<div class="aviso %s">%s</div>',
                e($aviso['tipo']),
                e($aviso['mensaje'])
            );
        }
    }

    public static function cerrar(): void
    {
        ?>
</main>
<footer>
  Cafetería Fadwa · 1 punto por cada <?= pesos(Puntos::PESOS_POR_PUNTO) ?> ·
  canje mínimo <?= Puntos::CANJE_MINIMO ?> puntos ·
  los puntos vencen a los <?= Puntos::MESES_VIGENCIA ?> meses
</footer>
</body>
</html>
<?php
    }

    /** Marca la pestaña actual en el menú. */
    private static function activo(string $archivo): string
    {
        $actual = basename($_SERVER['SCRIPT_NAME'] ?? '');

        return $actual === $archivo ? ' class="activo"' : '';
    }
}
