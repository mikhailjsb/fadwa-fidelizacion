<?php
/**
 * Plantilla de configuración.
 *
 * Copia este archivo como `config.php` en la misma carpeta y completa los
 * valores. `config.php` NUNCA se versiona ni se sirve por web: va en
 * .gitignore y fuera del document root (que debe apuntar a public/).
 */

return [
    'host'   => '127.0.0.1',
    'puerto' => 3306,
    'base'   => 'fadwa_fidelizacion',

    // Usuario con permisos SOLO sobre esta base. Nunca root:
    //   CREATE USER 'fadwa_app'@'localhost' IDENTIFIED BY '...';
    //   GRANT SELECT, INSERT, UPDATE, DELETE ON fadwa_fidelizacion.* TO 'fadwa_app'@'localhost';
    'usuario'  => 'fadwa_app',
    'password' => '',

    // Se aplica a la sesión de MySQL en cada conexión, para que el NOW() de
    // la BD y el reloj de PHP coincidan. Ver Db::conectar().
    'zona_horaria' => 'America/Santiago',

    // Marca la cookie de sesión como 'secure' (solo viaja por HTTPS).
    // En producción SIEMPRE true. Ponlo en false únicamente para probar en
    // local sobre http://localhost, o no habrá sesión y no podrás entrar.
    'https' => true,

    // true SOLO en desarrollo. En producción va en false: si queda en true,
    // un fallo de conexión imprime host, usuario y base en pantalla.
    'mostrar_errores' => false,
];
