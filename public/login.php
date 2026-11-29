<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

if (Auth::usuario() !== null) {
    irA('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::exigir();

    try {
        Auth::iniciarSesion(
            (string) ($_POST['identificador'] ?? ''),
            (string) ($_POST['password'] ?? '')
        );
        irA('index.php');
    } catch (ErrorDeNegocio $e) {
        avisar('error', $e->getMessage());
    }
}

Vista::abrir('Iniciar sesión');
?>

<div class="tarjeta angosta">
  <h2>Iniciar sesión</h2>

  <form method="post">
    <?= Csrf::campo() ?>

    <label for="identificador">Correo o RUN</label>
    <input type="text" id="identificador" name="identificador"
           value="<?= e($_POST['identificador'] ?? '') ?>" required autofocus>

    <label for="password">Contraseña</label>
    <input type="password" id="password" name="password" required>

    <button type="submit">Entrar</button>
  </form>

  <p class="pie-form">
    ¿Todavía no tienes cuenta? <a class="enlace" href="registro.php">Regístrate aquí</a>
  </p>
</div>

<?php Vista::cerrar(); ?>
