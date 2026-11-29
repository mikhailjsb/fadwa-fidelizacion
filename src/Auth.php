<?php
declare(strict_types=1);

/**
 * Registro, inicio de sesión y control de acceso.
 */
final class Auth
{
    private const CLAVE_SESION = 'run_usuario';

    /** Cache del usuario para no repetir la consulta dentro del mismo request. */
    private static ?array $actual = null;

    private function __construct()
    {
    }

    // -----------------------------------------------------------------
    // Registro público de clientes
    // -----------------------------------------------------------------

    /**
     * Crea una cuenta de cliente. Devuelve el RUN normalizado.
     *
     * @throws ErrorDeNegocio si algún dato es inválido o la cuenta ya existe.
     */
    public static function registrar(array $datos): string
    {
        $run = Run::limpiar($datos['run'] ?? null);
        if ($run === null) {
            throw new ErrorDeNegocio('El RUN no es válido. Revisa el número y el dígito verificador.');
        }

        $nombre   = trim((string) ($datos['nombre'] ?? ''));
        $apellido = trim((string) ($datos['apellido'] ?? ''));
        $email    = trim((string) ($datos['email'] ?? ''));
        $telefono = trim((string) ($datos['telefono'] ?? ''));
        $clave    = (string) ($datos['password'] ?? '');
        $repetir  = (string) ($datos['password2'] ?? '');

        // No se valida ni se rechaza: no marcar la casilla es una respuesta
        // válida, no un error. Ausente significa que no, que es el default.
        $aceptaWhatsapp = (bool) ($datos['acepta_whatsapp'] ?? false);

        if ($nombre === '' || $apellido === '') {
            throw new ErrorDeNegocio('El nombre y el apellido son obligatorios.');
        }
        if (mb_strlen($nombre) > 60 || mb_strlen($apellido) > 60) {
            throw new ErrorDeNegocio('El nombre y el apellido no pueden superar los 60 caracteres.');
        }
        if ($telefono === '') {
            throw new ErrorDeNegocio('El teléfono es obligatorio.');
        }
        if (mb_strlen($telefono) > 15) {
            throw new ErrorDeNegocio('El teléfono no puede superar los 15 caracteres.');
        }
        // El correo es opcional: quien no lo deje inicia sesión con su RUN.
        if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 120)) {
            throw new ErrorDeNegocio('El correo electrónico no es válido.');
        }
        if (strlen($clave) < 8) {
            throw new ErrorDeNegocio('La contraseña debe tener al menos 8 caracteres.');
        }
        if ($clave !== $repetir) {
            throw new ErrorDeNegocio('Las dos contraseñas no coinciden.');
        }

        try {
            // La fecha del consentimiento se pone en SQL y no en PHP para que
            // salga del mismo reloj que el resto de las fechas de la base.
            // El CASE sin ELSE devuelve NULL, que es lo que se quiere para
            // quien no aceptó. La bandera va dos veces: una por cada '?'.
            Db::ejecutar(
                'INSERT INTO usuario (run, nombre, apellido, telefono, email, password_hash, rol,
                                      acepta_whatsapp, fecha_consentimiento)
                 VALUES (?, ?, ?, ?, ?, ?, \'cliente\', ?, CASE WHEN ? = 1 THEN NOW() END)',
                [
                    $run,
                    $nombre,
                    $apellido,
                    $telefono,
                    $email !== '' ? $email : null,
                    password_hash($clave, PASSWORD_DEFAULT),
                    $aceptaWhatsapp ? 1 : 0,
                    $aceptaWhatsapp ? 1 : 0,
                ]
            );
        } catch (PDOException $e) {
            // Se compara el código del motor (errorInfo[1]), no el SQLSTATE:
            // 23000 lo comparten el duplicado y la violación de CHECK, y
            // decirle "ya existe una cuenta" a quien mandó un dato inválido
            // sería mentirle. 1062 es específicamente clave duplicada.
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new ErrorDeNegocio('Ya existe una cuenta registrada con ese RUN o ese correo.');
            }
            throw $e;
        }

        return $run;
    }

    /**
     * Activa o revoca el permiso para mandar promociones por WhatsApp.
     *
     * La fecha se conserva mientras el permiso siga vigente (el COALESCE):
     * volver a guardar "sí" no reescribe la fecha en que se dio de verdad, que
     * es lo único que hace de constancia. Al revocar se borra, porque deja de
     * haber consentimiento que fechar.
     */
    public static function cambiarWhatsapp(string $run, bool $acepta): void
    {
        Db::ejecutar(
            'UPDATE usuario
                SET acepta_whatsapp      = ?,
                    fecha_consentimiento = CASE WHEN ? = 1 THEN COALESCE(fecha_consentimiento, NOW()) END
              WHERE run = ?',
            [$acepta ? 1 : 0, $acepta ? 1 : 0, $run]
        );

        // El usuario cacheado quedó desactualizado: la próxima llamada a
        // usuario() tiene que releerlo de la BD.
        self::$actual = null;
    }

    // -----------------------------------------------------------------
    // Sesión
    // -----------------------------------------------------------------

    /**
     * Inicia sesión. El identificador puede ser el correo o el RUN.
     *
     * @throws ErrorDeNegocio si las credenciales no sirven.
     */
    public static function iniciarSesion(string $identificador, string $clave): void
    {
        $identificador = trim($identificador);

        if (str_contains($identificador, '@')) {
            $fila = Db::ejecutar('SELECT * FROM usuario WHERE email = ?', [$identificador])->fetch();
        } else {
            $run  = Run::normalizar($identificador);
            $fila = $run === null
                ? false
                : Db::ejecutar('SELECT * FROM usuario WHERE run = ?', [$run])->fetch();
        }

        if ($fila === false) {
            // Se verifica igual contra un hash de descarte (bcrypt real, para
            // que el costo sea el mismo) y así el tiempo de respuesta no
            // revele si la cuenta existe.
            password_verify($clave, '$2y$12$LOa4QO4JbWV1PFX1fQx5h.m58oafm2uUHfIHcxYrovBgOJVlK8/Qq');
            throw new ErrorDeNegocio('Correo, RUN o contraseña incorrectos.');
        }

        if (!password_verify($clave, $fila['password_hash'])) {
            throw new ErrorDeNegocio('Correo, RUN o contraseña incorrectos.');
        }

        if (!$fila['activo']) {
            throw new ErrorDeNegocio('Esta cuenta está desactivada. Consulta en el local.');
        }

        // Rehash si el algoritmo por defecto de PHP cambió desde el registro.
        if (password_needs_rehash($fila['password_hash'], PASSWORD_DEFAULT)) {
            Db::ejecutar(
                'UPDATE usuario SET password_hash = ? WHERE run = ?',
                [password_hash($clave, PASSWORD_DEFAULT), $fila['run']]
            );
        }

        // Contra fijación de sesión: si alguien plantó un id de sesión antes
        // del login, ese id deja de servir en este momento.
        session_regenerate_id(true);

        $_SESSION[self::CLAVE_SESION] = $fila['run'];
        self::$actual = $fila;
    }

    public static function cerrarSesion(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }

        session_destroy();
        self::$actual = null;
    }

    /**
     * El usuario de la sesión, releído de la BD en cada request para que una
     * desactivación o un cambio de rol tenga efecto inmediato.
     */
    public static function usuario(): ?array
    {
        if (self::$actual !== null) {
            return self::$actual;
        }

        $run = $_SESSION[self::CLAVE_SESION] ?? null;
        if (!is_string($run)) {
            return null;
        }

        $fila = Db::ejecutar('SELECT * FROM usuario WHERE run = ? AND activo = TRUE', [$run])->fetch();

        if ($fila === false) {
            self::cerrarSesion();
            return null;
        }

        return self::$actual = $fila;
    }

    public static function esAdmin(): bool
    {
        $u = self::usuario();

        return $u !== null && $u['rol'] === 'admin';
    }

    // -----------------------------------------------------------------
    // Guardias: primera línea de cada página protegida
    // -----------------------------------------------------------------

    public static function exigirSesion(): array
    {
        $u = self::usuario();

        if ($u === null) {
            header('Location: login.php');
            exit;
        }

        return $u;
    }

    public static function exigirAdmin(): array
    {
        $u = self::exigirSesion();

        if ($u['rol'] !== 'admin') {
            http_response_code(403);
            exit('No tienes permiso para acceder a esta página.');
        }

        return $u;
    }
}
