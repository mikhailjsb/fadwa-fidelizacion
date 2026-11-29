<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

Auth::cerrarSesion();

session_start();
avisar('ok', 'Cerraste sesión.');

irA('login.php');
