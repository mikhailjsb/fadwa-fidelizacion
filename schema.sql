-- =====================================================================
-- Sistema de Fidelización Fadwa — esquema de base de datos
-- MySQL 8 / MariaDB (motor InnoDB obligatorio: MyISAM ignora las FK)
--
-- Reglas de negocio: 1 punto por cada $100 CLP (redondeo hacia abajo),
-- canje mínimo 200 puntos (1 punto = $5), los puntos de cada compra
-- vencen a los 12 meses de esa compra y se consumen en orden FIFO.
--
-- Orden de borrado, si alguna vez necesitas rehacer el esquema:
--   DROP VIEW  v_cartola;
--   DROP TABLE consumo_puntos, canje, compra, usuario;
-- =====================================================================

CREATE DATABASE IF NOT EXISTS fadwa_fidelizacion
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE fadwa_fidelizacion;

-- ---------------------------------------------------------------------
-- usuario — clientes y admin en una sola tabla, separados por `rol`.
-- El cliente se registra solo por la web; la cuenta admin que usa la
-- vendedora en el mesón se crea a mano. Baja lógica con `activo`,
-- nunca DELETE.
-- ---------------------------------------------------------------------
CREATE TABLE usuario (
  run             VARCHAR(10)  NOT NULL,   -- normalizado "12345678-9", K mayúscula
  nombre          VARCHAR(60)  NOT NULL,
  apellido        VARCHAR(60)  NOT NULL,
  telefono        VARCHAR(15)  NOT NULL,   -- vía de contacto obligatoria
  email           VARCHAR(120),            -- opcional: se inicia sesión con RUN o correo
  password_hash   VARCHAR(255) NOT NULL,   -- password_hash() de PHP, nunca texto plano
  rol             ENUM('cliente','admin') NOT NULL DEFAULT 'cliente',
  fecha_registro  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  activo          BOOLEAN      NOT NULL DEFAULT TRUE,
  -- Consentimiento explícito para promociones por WhatsApp. El DEFAULT FALSE
  -- es la parte importante: quien no dijo que sí, no dijo que sí.
  acepta_whatsapp       BOOLEAN  NOT NULL DEFAULT FALSE,
  fecha_consentimiento  DATETIME,   -- cuándo lo dio; NULL si nunca, o si lo revocó
  PRIMARY KEY (run),
  UNIQUE KEY uq_usuario_email (email),   -- admite varios NULL: solo choca si hay correo
  CONSTRAINT ck_usuario_run CHECK (run REGEXP '^[0-9]{6,8}-[0-9K]$')
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- compra — cada fila es un lote de puntos con su propio vencimiento.
-- `puntos` y `fecha_vencimiento` se almacenan (no se derivan al vuelo)
-- para que un cambio futuro de la tasa no altere el historial.
-- ---------------------------------------------------------------------
CREATE TABLE compra (
  id_compra          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_cliente        VARCHAR(10)  NOT NULL,
  run_admin          VARCHAR(10)  NOT NULL,   -- quién la registró (auditoría)
  fecha              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  monto              INT UNSIGNED NOT NULL,   -- CLP, sin decimales
  puntos             INT UNSIGNED NOT NULL,
  fecha_vencimiento  DATETIME     NOT NULL,   -- fecha + 12 meses
  PRIMARY KEY (id_compra),
  CONSTRAINT fk_compra_cliente   FOREIGN KEY (run_cliente)   REFERENCES usuario(run)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_compra_admin     FOREIGN KEY (run_admin)     REFERENCES usuario(run)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT ck_compra_monto  CHECK (monto > 0),
  CONSTRAINT ck_compra_vence  CHECK (fecha_vencimiento > fecha),
  KEY idx_compra_fifo (run_cliente, fecha_vencimiento),  -- sostiene el FIFO
  KEY idx_compra_admin (run_admin)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- canje — el gasto de puntos. `puntos_total` es la suma de sus filas en
-- consumo_puntos; redundancia deliberada, se mantiene en la transacción.
-- ---------------------------------------------------------------------
CREATE TABLE canje (
  id_canje       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_cliente    VARCHAR(10)  NOT NULL,
  run_admin      VARCHAR(10)  NOT NULL,
  fecha          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  puntos_total   INT UNSIGNED NOT NULL,
  valor_pesos    INT UNSIGNED NOT NULL,   -- puntos_total * $5 al momento del canje
  PRIMARY KEY (id_canje),
  CONSTRAINT fk_canje_cliente   FOREIGN KEY (run_cliente)   REFERENCES usuario(run)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_canje_admin     FOREIGN KEY (run_admin)     REFERENCES usuario(run)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT ck_canje_minimo CHECK (puntos_total >= 200),
  KEY idx_canje_cliente (run_cliente, fecha),
  KEY idx_canje_admin (run_admin)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- consumo_puntos — entidad asociativa que resuelve la M:N entre compra
-- y canje: un canje consume varios lotes, un lote alimenta varios canjes.
-- La PK compuesta impide que un canje consuma dos veces el mismo lote.
--
-- El ON DELETE CASCADE hacia canje es intencional: anular un canje borra
-- sus consumos y los puntos vuelven solos a sus lotes de origen.
-- ---------------------------------------------------------------------
CREATE TABLE consumo_puntos (
  id_compra  INT UNSIGNED NOT NULL,
  id_canje   INT UNSIGNED NOT NULL,
  puntos     INT UNSIGNED NOT NULL,
  PRIMARY KEY (id_compra, id_canje),
  CONSTRAINT fk_consumo_compra FOREIGN KEY (id_compra) REFERENCES compra(id_compra)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_consumo_canje  FOREIGN KEY (id_canje)  REFERENCES canje(id_canje)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT ck_consumo_puntos CHECK (puntos > 0),
  KEY idx_consumo_canje (id_canje)   -- la PK empieza por id_compra
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- v_cartola — historial del cliente. Los puntos del canje van negativos.
-- OJO: no descuenta vencimientos, así que NO sirve para el saldo real.
-- El saldo vigente sale de compra + consumo_puntos filtrando por
-- fecha_vencimiento.
-- ---------------------------------------------------------------------
CREATE VIEW v_cartola AS
  SELECT run_cliente, fecha, 'compra' AS tipo, monto AS valor, puntos AS puntos
    FROM compra
  UNION ALL
  SELECT run_cliente, fecha, 'canje',  valor_pesos, -puntos_total
    FROM canje;

-- =====================================================================
-- Restricciones que este DDL NO puede expresar — van en PHP, dentro de
-- una transacción con SELECT ... FOR UPDATE sobre los lotes:
--   1. SUM(consumo_puntos.puntos) de un lote <= compra.puntos
--   2. no consumir lotes vencidos (canje.fecha <= compra.fecha_vencimiento)
--   3. canje.puntos_total = SUM de sus consumos
--   4. run_admin debe apuntar a un usuario con rol = 'admin'
-- =====================================================================
