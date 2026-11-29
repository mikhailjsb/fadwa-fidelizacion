<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

$admin = Auth::exigirAdmin();

// ---------------------------------------------------------------------
// Toda escritura termina en irA(): patrón POST-Redirect-GET. Sin él, un F5
// después de registrar una compra la volvería a registrar.
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::exigir();

    $accion = (string) ($_POST['accion'] ?? '');
    $run    = Run::limpiar($_POST['run'] ?? null);

    if ($run === null) {
        avisar('error', 'El RUN no es válido. Revisa el número y el dígito verificador.');
        irA('admin.php');
    }

    try {
        if ($accion === 'compra') {
            $monto  = (int) preg_replace('/\D/', '', (string) ($_POST['monto'] ?? ''));
            $puntos = Compra::registrar($run, $monto, $admin['run']);

            avisar('ok', "Compra de " . pesos($monto) . " registrada. Se acreditaron $puntos puntos.");
        } elseif ($accion === 'canje') {
            $puntos    = (int) ($_POST['puntos'] ?? 0);
            $resultado = Canje::registrar($run, $puntos, $admin['run']);

            avisar('ok', 'Canje de ' . $resultado['puntos'] . ' puntos registrado. '
                . 'Aplica un descuento de ' . pesos($resultado['pesos']) . ' en la caja.');
        }
    } catch (ErrorDeNegocio $e) {
        avisar('error', $e->getMessage());
    }

    irA('admin.php?run=' . urlencode($run));
}

// ---------------------------------------------------------------------
// GET: mostrar la ficha si viene un RUN en la dirección.
// ---------------------------------------------------------------------
$runBuscado = isset($_GET['run']) ? Run::limpiar((string) $_GET['run']) : null;
$cliente    = $runBuscado !== null ? Cliente::buscar($runBuscado) : null;

if ($runBuscado !== null && $cliente === null) {
    avisar('alerta', 'No hay ningún cliente registrado con el RUN ' . Run::formatear($runBuscado)
        . '. Pídele que se registre en la página desde su teléfono.');
}

Vista::abrir('Venta / Puntos', $admin);
?>

<div class="tarjeta">
  <h2>Buscar cliente</h2>
  <form method="get" class="fila">
    <div>
      <label for="run">RUN del cliente</label>
      <input type="text" id="run" name="run" placeholder="12.345.678-9"
             value="<?= e($_GET['run'] ?? '') ?>" required autofocus>
    </div>
    <button type="submit">Buscar</button>
  </form>
</div>

<?php if ($cliente !== null):
    $saldo     = Puntos::saldo($cliente['run']);
    $porVencer = Puntos::porVencer($cliente['run']);
    $historial = Compra::historial($cliente['run'], 10);
?>

<div class="tarjeta">
  <div class="ficha-cabecera">
    <div>
      <div class="nombre"><?= e($cliente['nombre'] . ' ' . $cliente['apellido']) ?></div>
      <div class="run"><?= e(Run::formatear($cliente['run'])) ?></div>
    </div>
    <div class="saldo">
      <div class="puntos"><?= $saldo ?></div>
      <div class="equivale">puntos · equivalen a <?= pesos(Puntos::aPesos($saldo)) ?></div>
    </div>
  </div>

  <?php if ($porVencer !== []): ?>
    <?php $suman = array_sum(array_column($porVencer, 'saldo')); ?>
    <div class="aviso alerta">
      Atención: <?= $suman ?> puntos vencen antes del
      <?= e(fechaCorta($porVencer[count($porVencer) - 1]['fecha_vencimiento'])) ?>.
      Avísale al cliente para que los use.
    </div>
  <?php endif; ?>

  <div class="fila">
    <form method="post" class="fila" style="flex:1">
      <?= Csrf::campo() ?>
      <input type="hidden" name="accion" value="compra">
      <input type="hidden" name="run" value="<?= e($cliente['run']) ?>">
      <div>
        <label for="monto">Monto de la compra</label>
        <input type="text" id="monto" name="monto" inputmode="numeric" placeholder="3500" required>
      </div>
      <button type="submit">Sumar puntos</button>
    </form>
  </div>

  <div class="fila">
    <form method="post" class="fila" style="flex:1"
          onsubmit="return confirm('¿Confirmas el canje? Esta acción descuenta los puntos del cliente.');">
      <?= Csrf::campo() ?>
      <input type="hidden" name="accion" value="canje">
      <input type="hidden" name="run" value="<?= e($cliente['run']) ?>">
      <div>
        <label for="puntos">Puntos a canjear <span class="apagado">(mínimo <?= Puntos::CANJE_MINIMO ?>)</span></label>
        <input type="number" id="puntos" name="puntos" min="<?= Puntos::CANJE_MINIMO ?>"
               max="<?= $saldo ?>" step="1" placeholder="200" <?= $saldo < Puntos::CANJE_MINIMO ? 'disabled' : '' ?>>
      </div>
      <button type="submit" class="secundario" <?= $saldo < Puntos::CANJE_MINIMO ? 'disabled' : '' ?>>Canjear</button>
    </form>
  </div>
</div>

<div class="tarjeta">
  <h2>Últimas compras</h2>
  <div class="tabla-scroll">
    <table>
      <thead>
        <tr>
          <th>Fecha</th>
          <th class="num">Monto</th>
          <th class="num">Puntos</th>
          <th class="num">Le quedan</th>
          <th>Vence</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($historial === []): ?>
          <tr><td colspan="5" class="vacio">Este cliente todavía no tiene compras.</td></tr>
        <?php else: foreach ($historial as $c): ?>
          <tr>
            <td><?= e(fechaCorta($c['fecha'])) ?></td>
            <td class="num"><?= pesos($c['monto']) ?></td>
            <td class="num positivo">+<?= (int) $c['puntos'] ?></td>
            <td class="num"><?= $c['vencido'] ? '<span class="apagado">0</span>' : (int) $c['saldo'] ?></td>
            <td<?= $c['vencido'] ? ' class="apagado"' : '' ?>>
              <?= e(fechaCorta($c['fecha_vencimiento'])) ?><?= $c['vencido'] ? ' (vencido)' : '' ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php endif; ?>

<?php Vista::cerrar(); ?>
