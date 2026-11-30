-- Días y horarios cerrados (festivos). Equivale a la migración 2026-11-30-000001_ClosedPeriods.
-- Ejecutar en phpMyAdmin ANTES de subir el código. Se puede ejecutar varias veces.
-- Sin la tabla la aplicación funciona igual: solo no hay días cerrados.

CREATE TABLE IF NOT EXISTS `closed_periods` (
  `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `closed_date` DATE NOT NULL,
  `start_time`  TIME NULL,
  `end_time`    TIME NULL,
  `reason`      VARCHAR(150) NULL,
  `created_by`  INT(11) NULL,
  `created_at`  DATETIME NULL,
  `reopened_by` INT(11) NULL,
  `reopened_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `closed_date` (`closed_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
