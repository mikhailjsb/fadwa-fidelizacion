<?php
declare(strict_types=1);

/**
 * RUN chileno: normalización, dígito verificador y formato de pantalla.
 *
 * Formato de almacenamiento: "12345678-9" (sin puntos, K mayúscula, con
 * guión). Es lo único que acepta el CHECK ck_usuario_run de schema.sql.
 * El formato con puntos existe solo para mostrar, nunca toca la BD.
 *
 * Acepta cuerpos de 6 a 8 dígitos: los RUN de 6 dígitos existen (personas
 * muy mayores) y rechazarlos deja fuera a clientes reales.
 */
final class Run
{
    private function __construct()
    {
    }

    /**
     * Limpia lo que escribió el usuario y devuelve el formato de la BD,
     * o null si no tiene forma de RUN. NO valida el dígito verificador.
     */
    public static function normalizar(?string $texto): ?string
    {
        $limpio = preg_replace('/[^0-9K]/', '', strtoupper((string) $texto));

        if ($limpio === null || strlen($limpio) < 2) {
            return null;
        }

        $cuerpo = substr($limpio, 0, -1);
        $dv     = substr($limpio, -1);

        if (preg_match('/^\d{6,8}$/', $cuerpo) !== 1) {
            return null;
        }

        return $cuerpo . '-' . $dv;
    }

    /**
     * Dígito verificador por módulo 11.
     *
     * Exige que el cuerpo sean solo dígitos en vez de asumirlo: en PHP
     * (int)'K' es 0 sin avisar, y devolvería un DV plausible pero incorrecto.
     */
    public static function calcularDv(string $cuerpo): string
    {
        if (preg_match('/^\d{6,8}$/', $cuerpo) !== 1) {
            throw new InvalidArgumentException('El cuerpo del RUN debe tener 6 a 8 dígitos.');
        }

        $suma     = 0;
        $multiplo = 2;

        for ($i = strlen($cuerpo) - 1; $i >= 0; $i--) {
            $suma    += ((int) $cuerpo[$i]) * $multiplo;
            $multiplo = $multiplo === 7 ? 2 : $multiplo + 1;
        }

        $resto = 11 - ($suma % 11);

        if ($resto === 11) {
            return '0';
        }
        if ($resto === 10) {
            return 'K';
        }

        return (string) $resto;
    }

    /**
     * Valida un RUN ya normalizado, dígito verificador incluido.
     */
    public static function esValido(?string $run): bool
    {
        if ($run === null || preg_match('/^(\d{6,8})-([0-9K])$/', $run, $m) !== 1) {
            return false;
        }

        return self::calcularDv($m[1]) === $m[2];
    }

    /**
     * Normaliza y valida de una pasada. Devuelve el RUN listo para la BD,
     * o null si es inválido.
     */
    public static function limpiar(?string $texto): ?string
    {
        $run = self::normalizar($texto);

        return self::esValido($run) ? $run : null;
    }

    /**
     * "12345678-9" -> "12.345.678-9". Solo para mostrar en pantalla.
     */
    public static function formatear(string $run): string
    {
        if (preg_match('/^(\d{6,8})-([0-9K])$/', $run, $m) !== 1) {
            return $run;
        }

        return preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $m[1]) . '-' . $m[2];
    }
}
