<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

if (Auth::usuario() !== null) {
    irA('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::exigir();

    try {
        Auth::registrar($_POST);
        avisar('ok', '¡Cuenta creada! Ya puedes iniciar sesión.');
        irA('login.php');
    } catch (ErrorDeNegocio $e) {
        avisar('error', $e->getMessage());
    }
}

Vista::abrir('Crear cuenta');
?>

<div class="tarjeta angosta">
  <h2>Crear mi cuenta</h2>

  <form method="post">
    <?= Csrf::campo() ?>

    <label for="run">RUN</label>
    <input type="text" id="run" name="run" placeholder="12.345.678-9"
           value="<?= e($_POST['run'] ?? '') ?>" required autofocus>

    <label for="nombre">Nombre</label>
    <input type="text" id="nombre" name="nombre" maxlength="60"
           value="<?= e($_POST['nombre'] ?? '') ?>" required>

    <label for="apellido">Apellido</label>
    <input type="text" id="apellido" name="apellido" maxlength="60"
           value="<?= e($_POST['apellido'] ?? '') ?>" required>

    <label for="telefono">Teléfono</label>
    <input type="tel" id="telefono" name="telefono" maxlength="15"
           value="<?= e($_POST['telefono'] ?? '') ?>" required>

    <label for="email">Correo electrónico <span class="apagado">(opcional)</span></label>
    <input type="email" id="email" name="email" maxlength="120"
           value="<?= e($_POST['email'] ?? '') ?>">

    <label for="password">Contraseña <span class="apagado">(mínimo 8 caracteres)</span></label>
    <input type="password" id="password" name="password" minlength="8" required>

    <label for="password2">Repetir contraseña</label>
    <input type="password" id="password2" name="password2" minlength="8" required>

    <div class="consentimiento">
      <input type="checkbox" id="acepta_whatsapp" name="acepta_whatsapp" value="1"
             <?= isset($_POST['acepta_whatsapp']) ? 'checked' : '' ?>>
      <div>
        <label for="acepta_whatsapp">Quiero recibir novedades y promociones por WhatsApp</label>
        <p class="detalle">
          Son mensajes ocasionales al número que registraste, nunca spam.
          Puedes pedir que paren cuando quieras.
        </p>
      </div>
    </div>

    <button type="submit">Crear cuenta</button>
  </form>

  <p class="pie-form">
    ¿Ya tienes cuenta? <a class="enlace" href="login.php">Inicia sesión</a>
  </p>
</div>

<?php Vista::cerrar(); ?>
