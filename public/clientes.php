<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

$admin  = Auth::exigirAdmin();
$filtro = trim((string) ($_GET['q'] ?? ''));
$lista  = Cliente::listar($filtro);

Vista::abrir('Clientes', $admin);
?>

<div class="tarjeta">
  <h2>Clientes registrados</h2>

  <form method="get" class="fila">
    <div>
      <label for="q">Buscar por RUN, nombre o apellido</label>
      <input type="text" id="q" name="q" value="<?= e($filtro) ?>" placeholder="Escribe para filtrar">
    </div>
    <button type="submit">Filtrar</button>
    <?php if ($filtro !== ''): ?>
      <a class="enlace" href="clientes.php" style="margin-bottom:14px">Limpiar</a>
    <?php endif; ?>
  </form>

  <div class="tabla-scroll">
    <table>
      <thead>
        <tr>
          <th>RUN</th>
          <th>Nombre</th>
          <th>Contacto</th>
          <th class="num">Puntos</th>
          <th class="num">Equivalen a</th>
          <th>Registrado</th>
          <th>Última visita</th>
          <th>WhatsApp</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php if ($lista === []): ?>
          <tr><td colspan="9" class="vacio">
            <?= $filtro === '' ? 'Todavía no hay clientes registrados.' : 'Ningún cliente coincide con la búsqueda.' ?>
          </td></tr>
        <?php else: foreach ($lista as $c): $puntos = (int) $c['puntos']; ?>
          <tr>
            <td><?= e(Run::formatear($c['run'])) ?></td>
            <td><?= e($c['nombre'] . ' ' . $c['apellido']) ?></td>
            <td class="apagado"><?= e($c['telefono']) ?></td>
            <td class="num"><strong><?= $puntos ?></strong></td>
            <td class="num apagado"><?= pesos(Puntos::aPesos($puntos)) ?></td>
            <td class="apagado"><?= e(fechaCorta($c['fecha_registro'])) ?></td>
            <td class="apagado">
              <?= $c['ultima_visita'] === null ? 'Nunca' : e(fechaCorta($c['ultima_visita'])) ?>
            </td>
            <td class="apagado"><?= $c['acepta_whatsapp'] ? 'Sí' : '—' ?></td>
            <td><a class="enlace" href="admin.php?run=<?= urlencode($c['run']) ?>">Abrir</a></td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>

  <p style="margin-top:16px">
    <a class="enlace" href="exportar-csv.php">Descargar lista en CSV (para Excel)</a>
  </p>
</div>

<?php Vista::cerrar(); ?>
