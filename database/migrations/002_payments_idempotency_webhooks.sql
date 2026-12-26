-- ============================================================
-- upMVC Payments Pack — Migration 002
--
-- Adds idempotency keys & refund tracking on payment_intents,
-- plus payment_webhook_events for inbound webhook replay protection.
-- ============================================================

SET @db := DATABASE();

-- 1. idempotency_key on payment_intents
SET @has_idem := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payment_intents' AND COLUMN_NAME = 'idempotency_key'
);
SET @sql_idem := IF(@has_idem = 0,
  'ALTER TABLE `payment_intents` ADD COLUMN `idempotency_key` varchar(128) DEFAULT NULL AFTER `provider_ref`',
  'SELECT 1');
PREPARE stmt_idem FROM @sql_idem;
EXECUTE stmt_idem;
DEALLOCATE PREPARE stmt_idem;

-- 2. refunded_cents on payment_intents
SET @has_ref := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payment_intents' AND COLUMN_NAME = 'refunded_cents'
);
SET @sql_ref := IF(@has_ref = 0,
  'ALTER TABLE `payment_intents` ADD COLUMN `refunded_cents` int NOT NULL DEFAULT 0 AFTER `amount_cents`',
  'SELECT 1');
PREPARE stmt_ref FROM @sql_ref;
EXECUTE stmt_ref;
DEALLOCATE PREPARE stmt_ref;

-- 3. Unique index (tenant_id, idempotency_key)
SET @has_uq := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payment_intents' AND INDEX_NAME = 'uq_pay_tenant_idem'
);
SET @sql_uq := IF(@has_uq = 0,
  'ALTER TABLE `payment_intents` ADD UNIQUE KEY `uq_pay_tenant_idem` (`tenant_id`, `idempotency_key`)',
  'SELECT 1');
PREPARE stmt_uq FROM @sql_uq;
EXECUTE stmt_uq;
DEALLOCATE PREPARE stmt_uq;

-- 4. Inbound webhook idempotency / replay log
CREATE TABLE IF NOT EXISTS `payment_webhook_events` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `driver` varchar(32) NOT NULL,
  `event_id` varchar(191) NOT NULL,
  `provider_ref` varchar(191) DEFAULT NULL,
  `event_type` varchar(128) NOT NULL,
  `status` varchar(32) DEFAULT NULL,
  `received_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pwe_driver_event` (`driver`, `event_id`),
  KEY `idx_pwe_provider_ref` (`driver`, `provider_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
