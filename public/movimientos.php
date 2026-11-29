<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

$admin = Auth::exigirAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::exigir();

    try {
        Canje::anular((int) ($_POST['id_canje'] ?? 0));
        avisar('ok', 'Canje anulado. Los puntos volvieron a la cuenta del cliente.');
    } catch (ErrorDeNegocio $e) {
        avisar('error', $e->getMessage());
    }

    irA('movimientos.php');
}

$canjes = Canje::ultimos(50);

Vista::abrir('Movimientos', $admin);
?>

<div class="tarjeta">
  <h2>Últimos canjes</h2>
  <p class="apagado" style="margin-bottom:14px;font-size:13px">
    Anular un canje devuelve los puntos a las compras de las que salieron.
    Si alguna de esas compras ya venció, esos puntos quedan vencidos.
  </p>

  <div class="tabla-scroll">
    <table>
      <thead>
        <tr>
          <th>Fecha</th>
          <th>Cliente</th>
          <th class="num">Puntos</th>
          <th class="num">Descuento</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php if ($canjes === []): ?>
          <tr><td colspan="5" class="vacio">Todavía no se ha registrado ningún canje.</td></tr>
        <?php else: foreach ($canjes as $k): ?>
          <tr>
            <td><?= e(fechaHora($k['fecha'])) ?></td>
            <td>
              <a class="enlace" href="admin.php?run=<?= urlencode($k['run_cliente']) ?>">
                <?= e($k['nombre'] . ' ' . $k['apellido']) ?>
              </a>
              <div class="apagado" style="font-size:12px"><?= e(Run::formatear($k['run_cliente'])) ?></div>
            </td>
            <td class="num negativo">−<?= (int) $k['puntos_total'] ?></td>
            <td class="num"><?= pesos($k['valor_pesos']) ?></td>
            <td>
              <form method="post" style="margin:0"
                    onsubmit="return confirm('¿Anular este canje y devolver los puntos al cliente?');">
                <?= Csrf::campo() ?>
                <input type="hidden" name="id_canje" value="<?= (int) $k['id_canje'] ?>">
                <button type="submit" class="peligro" style="padding:6px 12px;font-size:13px">Anular</button>
              </form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php Vista::cerrar(); ?>
