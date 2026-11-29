<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

$usuario = Auth::usuario();

if ($usuario === null) {
    irA('login.php');
}

irA($usuario['rol'] === 'admin' ? 'admin.php' : 'mis-puntos.php');
