<?php
declare(strict_types=1);

/**
 * Protección CSRF para los formularios que escriben.
 *
 * Sin esto, una página cualquiera puede publicar un formulario oculto que
 * apunte a admin.php y, si la vendedora tiene la sesión abierta, registrar
 * compras o canjes en su nombre sin que se entere.
 */
final class Csrf
{
    private const CLAVE = '_csrf';

    private function __construct()
    {
    }

    public static function token(): string
    {
        if (empty($_SESSION[self::CLAVE])) {
            $_SESSION[self::CLAVE] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::CLAVE];
    }

    /**
     * El input oculto que va dentro de cada <form method="post">.
     */
    public static function campo(): string
    {
        return '<input type="hidden" name="' . self::CLAVE . '" value="'
            . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * Corta la ejecución si el token no coincide. Se llama al principio de
     * todo bloque que procese POST.
     */
    public static function exigir(): void
    {
        $enviado = $_POST[self::CLAVE] ?? '';

        // hash_equals compara en tiempo constante: no filtra el token
        // carácter a carácter midiendo cuánto demora la respuesta.
        if (!is_string($enviado) || !hash_equals(self::token(), $enviado)) {
            http_response_code(419);
            exit('Sesión expirada o formulario inválido. Vuelve atrás y recarga la página.');
        }
    }
}
