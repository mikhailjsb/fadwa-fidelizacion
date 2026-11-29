<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

$usuario = Auth::exigirSesion();

if ($usuario['rol'] === 'admin') {
    irA('admin.php');
}

// ---------------------------------------------------------------------
// El cliente cambia su permiso de WhatsApp. Termina en irA() como toda
// escritura del sistema, para que un F5 no reenvíe el formulario.
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::exigir();

    $acepta = isset($_POST['acepta_whatsapp']);
    Auth::cambiarWhatsapp($usuario['run'], $acepta);

    avisar('ok', $acepta
        ? 'Listo, te avisaremos de las promociones por WhatsApp.'
        : 'Listo, no te escribiremos más con promociones.');

    irA('mis-puntos.php');
}

$saldo     = Puntos::saldo($usuario['run']);
$porVencer = Puntos::porVencer($usuario['run']);
$cartola   = Puntos::cartola($usuario['run'], 50);

Vista::abrir('Mis puntos', $usuario);
?>

<div class="tarjeta">
  <div class="ficha-cabecera">
    <div>
      <div class="nombre"><?= e($usuario['nombre'] . ' ' . $usuario['apellido']) ?></div>
      <div class="run"><?= e(Run::formatear($usuario['run'])) ?></div>
    </div>
    <div class="saldo">
      <div class="puntos"><?= $saldo ?></div>
      <div class="equivale">puntos · equivalen a <?= pesos(Puntos::aPesos($saldo)) ?></div>
    </div>
  </div>

  <?php if ($porVencer !== []): ?>
    <?php $suman = array_sum(array_column($porVencer, 'saldo')); ?>
    <div class="aviso alerta">
      <?= $suman ?> de tus puntos vencen antes del
      <?= e(fechaCorta($porVencer[count($porVencer) - 1]['fecha_vencimiento'])) ?>. ¡Úsalos antes!
    </div>
  <?php endif; ?>

  <?php if ($saldo < Puntos::CANJE_MINIMO): ?>
    <p class="apagado">
      Te faltan <?= Puntos::CANJE_MINIMO - $saldo ?> puntos para poder canjear
      (el mínimo es <?= Puntos::CANJE_MINIMO ?> puntos = <?= pesos(Puntos::aPesos(Puntos::CANJE_MINIMO)) ?>).
    </p>
  <?php else: ?>
    <p>
      Puedes canjear hasta <?= pesos(Puntos::aPesos($saldo)) ?> de descuento.
      Muestra tu RUN en el mesón para usarlos.
    </p>
  <?php endif; ?>
</div>

<div class="tarjeta">
  <h2>Mi historial</h2>
  <div class="tabla-scroll">
    <table>
      <thead>
        <tr>
          <th>Fecha</th>
          <th>Movimiento</th>
          <th class="num">Monto</th>
          <th class="num">Puntos</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($cartola === []): ?>
          <tr><td colspan="4" class="vacio">Todavía no tienes movimientos.</td></tr>
        <?php else: foreach ($cartola as $m):
            $esCompra = $m['tipo'] === 'compra';
            $puntos   = (int) $m['puntos'];
        ?>
          <tr>
            <td><?= e(fechaCorta($m['fecha'])) ?></td>
            <td><?= $esCompra ? 'Compra' : 'Canje de puntos' ?></td>
            <td class="num"><?= $esCompra ? pesos($m['valor']) : '−' . pesos($m['valor']) ?></td>
            <td class="num <?= $puntos >= 0 ? 'positivo' : 'negativo' ?>">
              <?= $puntos >= 0 ? '+' . $puntos : $puntos ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <p class="apagado" style="margin-top:12px;font-size:13px">
    El historial muestra todos tus movimientos. El saldo de arriba ya descuenta los puntos vencidos.
  </p>
</div>

<div class="tarjeta">
  <h2>Promociones por WhatsApp</h2>

  <form method="post">
    <?= Csrf::campo() ?>

    <div class="consentimiento">
      <input type="checkbox" id="acepta_whatsapp" name="acepta_whatsapp" value="1"
             <?= $usuario['acepta_whatsapp'] ? 'checked' : '' ?>>
      <div>
        <label for="acepta_whatsapp">Quiero recibir novedades y promociones por WhatsApp</label>
        <p class="detalle">
          Son mensajes ocasionales al número que registraste, nunca spam.
          Puedes desmarcar esta casilla cuando quieras.
        </p>
      </div>
    </div>

    <button type="submit">Guardar</button>
  </form>
</div>

<?php Vista::cerrar(); ?>
