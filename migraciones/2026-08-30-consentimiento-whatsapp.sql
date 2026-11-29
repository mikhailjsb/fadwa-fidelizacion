-- Consentimiento explícito para promociones por WhatsApp.
--
-- Para bases que ya existen. Las nuevas no lo necesitan: schema.sql ya trae
-- las columnas. Se corre como root (fadwa_app no tiene ALTER, a propósito).
--
--   mysql -u root fadwa_fidelizacion      < migraciones/2026-08-30-consentimiento-whatsapp.sql
--   mysql -u root fadwa_fidelizacion_test < migraciones/2026-08-30-consentimiento-whatsapp.sql
--
-- Sin relleno de datos: no hay nada de lo que se pueda inferir el
-- consentimiento de los clientes que ya estaban, y darlo por supuesto sería
-- exactamente el error que este cambio viene a evitar. Todos quedan en FALSE.

ALTER TABLE usuario
  ADD COLUMN acepta_whatsapp      BOOLEAN  NOT NULL DEFAULT FALSE AFTER activo,
  ADD COLUMN fecha_consentimiento DATETIME NULL                   AFTER acepta_whatsapp;
