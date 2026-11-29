# Despliegue — Sistema de Fidelización Fadwa

Guía técnica para poner el sistema en un servidor. Para el uso diario en el
mesón, ver [INSTRUCCIONES.md](INSTRUCCIONES.md).

## Requisitos

| | Mínimo | Por qué |
|---|---|---|
| PHP | **8.1** | El código usa el tipo de retorno `never` |
| MySQL | **8.0** | Restricciones `CHECK`. **Verificado también en MariaDB 10.4.28** (la de XAMPP) |
| Motor | **InnoDB** | MyISAM ignora las claves foráneas en silencio |
| Apache | con `mod_headers` | Cabeceras de seguridad de `public/.htaccess` |
| HTTPS | obligatorio | La cookie de sesión viaja marcada como `secure` |

## Estructura

```
config.php          credenciales — NO se versiona, NO se sirve por web
schema.sql          esquema de la base
bootstrap.php       arranque: autoloader, errores, sesión, ayudantes
src/                lógica: Db, Run, Auth, Csrf, Puntos, Compra, Canje, Cliente, Vista
bin/                scripts de terminal (crear admin, pruebas)
public/             ← el document root apunta AQUÍ
```

## Desarrollo local

El motor local es **MySQL 8 de Homebrew**, en el puerto 3306. Se controla como
servicio de usuario, sin `sudo`:

```bash
brew services start mysql    # arrancar (y dejarlo arrancando al encender el Mac)
brew services stop mysql     # detener
brew services list           # ver estado
```

El cliente de línea de comandos es `/opt/homebrew/bin/mysql`. La versión
instalada hoy es **26.7.0** (la numeración nueva de MySQL; sucede a la 8.x).

En local `root` **no tiene contraseña**, por eso los comandos de abajo van sin
`-p`. En el servidor, obviamente, sí la tiene.

Para levantar el sitio en local:

```bash
php -S 127.0.0.1:8080 -t public
```

En `config.php` local, `'https' => false` (sin TLS no habría cookie de
sesión) y `'mostrar_errores' => true`.

**Paridad con producción:** local corre MySQL 8, así que si el hosting también
usa MySQL 8 el motor es el mismo y no hay sorpresas. Este proyecto estuvo antes
sobre MariaDB 10.4 (la de XAMPP) y el esquema funciona en ambos, pero ya no se
desarrolla ahí.

### Cómo ver la base

**Terminal**, para consultas rápidas:

```bash
mysql -u root fadwa_fidelizacion
mysql -u root -e "SHOW DATABASES;"
mysql -u root fadwa_fidelizacion -e "SHOW CREATE TABLE usuario\G"
mysql -u root fadwa_fidelizacion -e "SELECT run, nombre, telefono, email, rol FROM usuario;"
```

Para entrar con el usuario de la aplicación, el mismo que usa el PHP (útil para
comprobar que sus permisos alcanzan):

```bash
mysql -u fadwa_app -p fadwa_fidelizacion
```

**Cliente gráfico**, si prefieres ver las tablas con el mouse: sirve cualquiera
que hable MySQL —TablePlus, DBeaver o Sequel Ace— apuntando a `127.0.0.1:3306`
con el usuario `fadwa_app` y la clave de `config.php`. Este proyecto ya no
depende de phpMyAdmin.

**Si el puerto 3306 da _Access denied_ con una clave que sabes correcta**, casi
siempre es que hay otro motor ocupando el puerto (por ejemplo el MariaDB de una
instalación de XAMPP): la conexión llega a un servidor donde `fadwa_app` no
existe. Para ver quién lo tiene tomado:

```bash
lsof -nP -iTCP:3306 -sTCP:LISTEN
```

## Instalación paso a paso

**1. Subir los archivos** (todo el proyecto, no solo `public/`).

**2. Crear la base de datos:**

```bash
mysql -u root -p < schema.sql
```

El archivo trae su propio `CREATE DATABASE` y `USE fadwa_fidelizacion`, así que
no hace falta indicar la base. Justamente por eso, para crear la **base de
pruebas** hay que quitarle esas dos líneas: el `USE` pisa la base que se pase
por línea de comandos y las tablas terminarían en la de desarrollo.

```bash
mysql -u root -p -e "CREATE DATABASE fadwa_fidelizacion_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sed '/^CREATE DATABASE/,+1d;/^USE /d' schema.sql | mysql -u root -p fadwa_fidelizacion_test
```

**3. Crear el usuario de MySQL de la aplicación.** Nunca uses `root`: si
algún día hay una inyección, esto es lo que limita el daño.

```bash
mysql -u root -p -e "CREATE USER 'fadwa_app'@'localhost' IDENTIFIED BY 'PON_AQUI_UNA_CLAVE_LARGA'; GRANT SELECT, INSERT, UPDATE, DELETE ON fadwa_fidelizacion.* TO 'fadwa_app'@'localhost'; FLUSH PRIVILEGES;"
```

Fíjate en lo que **no** tiene: ni `DROP`, ni `ALTER`, ni `CREATE`. La
aplicación no necesita cambiar la estructura de la base en ningún momento.

En una máquina de desarrollo, además, el mismo usuario necesita permisos sobre
la base de pruebas, y ahí sí lleva `DROP`: el `TRUNCATE TABLE` de
`bin/probar-flujo.php` lo exige. En el servidor este `GRANT` no va.

```bash
mysql -u root -p -e "GRANT SELECT, INSERT, UPDATE, DELETE, DROP ON fadwa_fidelizacion_test.* TO 'fadwa_app'@'localhost'; FLUSH PRIVILEGES;"
```

**4. Crear `config.php`** copiando la plantilla y completando los datos:

```bash
cp config.example.php config.php
```

En producción **obligatoriamente** `'https' => true` y `'mostrar_errores' => false`.

**5. Apuntar el document root a `public/`.** Es la diferencia entre que
`config.php` sea inalcanzable o que se pueda descargar. En Apache:

```apache
DocumentRoot /ruta/al/proyecto/public
<Directory /ruta/al/proyecto/public>
    AllowOverride All
    Require all granted
</Directory>
```

Si el hosting no te deja cambiarlo, el `.htaccess` de la raíz bloquea lo
sensible como red de seguridad — pero es la segunda mejor opción.

**6. Crear la cuenta de la vendedora** (desde la terminal, no hay página web
para esto a propósito):

```bash
php bin/crear-admin.php
```

**7. Instalar el certificado HTTPS** y descomentar el bloque de redirección
en `public/.htaccess`.

## Comprobaciones antes de abrir al público

- [ ] `https://tudominio.cl/config.php` da **403 o 404**, nunca el contenido
- [ ] `https://tudominio.cl/schema.sql` da **403 o 404**
- [ ] `https://tudominio.cl/src/Db.php` da **403 o 404**
- [ ] `http://` redirige a `https://`
- [ ] `'mostrar_errores' => false` en el `config.php` del servidor
- [ ] Provocar un error (apagar MySQL un momento) muestra solo *"Ocurrió un
      error"*, sin rutas ni consultas
- [ ] `php bin/probar-run.php` termina sin fallos
- [ ] Registrar una compra de prueba, canjear, y anular el canje: los puntos
      tienen que volver al saldo

## Respaldos

Los datos ya no viven en el navegador, así que el respaldo es del servidor:

```bash
mysqldump --single-transaction -u root -p fadwa_fidelizacion | gzip > respaldo-$(date +%F).sql.gz
```

`--single-transaction` evita bloquear las tablas mientras se respalda, así
que se puede correr con el local abierto. Automatízalo en el `cron` diario y
**guarda una copia fuera del servidor**: un respaldo que vive en el mismo
disco que la base no es un respaldo.

## Sobre el sistema anterior

El `index.html` que guardaba los datos en `localStorage` se eliminó el
13-08-2026. Si algún computador todavía tiene clientes cargados en el
navegador con el sistema viejo, esos datos siguen ahí pero ya no hay con qué
abrirlos: habría que recuperar el archivo desde la Papelera antes de que se
vacíe, exportar el CSV desde su pestaña *Respaldo*, y cargarlo a mano.
