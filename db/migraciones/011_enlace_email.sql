-- =====================================================================
-- 011 · Correo de cada enlace de acceso — esquema v1.5 (30/11/2026)
--
--   usuario_token.email  correo al que se mandó el enlace. El enlace solo vale si el usuario sigue teniendo ese correo:
--                        si un administrador cambia el correo mientras se está emitiendo un enlace, el que le llega al
--                        destinatario anterior ya no sirve (revisión de Omar del PR #3).
--
-- Los enlaces pendientes de antes de esta migración (sin correo) dejan de valer: se pide uno nuevo.
-- Idempotente (MySQL 8.4 y MariaDB 10.11).
-- =====================================================================

SET @t := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuario_token' AND COLUMN_NAME = 'email');
SET @s := IF(@t = 0, 'ALTER TABLE usuario_token ADD COLUMN email VARCHAR(255) NULL AFTER tipo', 'DO 0');
PREPARE p FROM @s;
EXECUTE p;
DEALLOCATE PREPARE p;
