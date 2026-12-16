-- ============================================================================
-- Installment365 ERP - Non-Destructive Production Database Upgrade Script
-- Upgrades production dump (last migration: 2026_12_02_000002_add_performance_indexes)
-- to current schema (2026-12-15) WITHOUT deleting or losing any existing data.
--
-- Compatible with MariaDB 10.11+ and MySQL 8.0+ (safe for phpMyAdmin & CLI).
-- Safe to re-run: every DDL/seed change checks INFORMATION_SCHEMA or uses
-- INSERT IGNORE / WHERE NOT EXISTS.
-- ============================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

-- ----------------------------------------------------------------------------
-- 1. 2026_12_14_000001_add_fleet_ops_gate_pass_and_trip_collections
-- ----------------------------------------------------------------------------
SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trips' AND COLUMN_NAME = 'gate_pass'),
    'SELECT 1',
    'ALTER TABLE `trips` ADD COLUMN `gate_pass` JSON NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trips' AND COLUMN_NAME = 'unloading_meta'),
    'SELECT 1',
    'ALTER TABLE `trips` ADD COLUMN `unloading_meta` JSON NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'installment_payments' AND COLUMN_NAME = 'trip_id'),
    'SELECT 1',
    'ALTER TABLE `installment_payments` ADD COLUMN `trip_id` BIGINT UNSIGNED NULL AFTER `installment_account_id`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'installment_payments' AND CONSTRAINT_NAME = 'installment_payments_trip_id_foreign'),
    'SELECT 1',
    'ALTER TABLE `installment_payments` ADD CONSTRAINT `installment_payments_trip_id_foreign` FOREIGN KEY (`trip_id`) REFERENCES `trips` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'installment_payments' AND COLUMN_NAME = 'notes'),
    'SELECT 1',
    'ALTER TABLE `installment_payments` ADD COLUMN `notes` TEXT NULL AFTER `external_reference`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'route_stops' AND COLUMN_NAME = 'stop_id'),
    'SELECT 1',
    'ALTER TABLE `route_stops` ADD COLUMN `stop_id` VARCHAR(64) NULL AFTER `route_id`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cash_transfers' AND COLUMN_NAME = 'idempotency_key'),
    'SELECT 1',
    'ALTER TABLE `cash_transfers` ADD COLUMN `idempotency_key` VARCHAR(64) NULL AFTER `reference_number`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cash_transfers' AND INDEX_NAME = 'cash_transfers_idempotency_key_unique'),
    'SELECT 1',
    'ALTER TABLE `cash_transfers` ADD UNIQUE KEY `cash_transfers_idempotency_key_unique` (`idempotency_key`)'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- ----------------------------------------------------------------------------
-- 2. 2026_12_14_000001_add_pos_eligible_to_products_table
-- ----------------------------------------------------------------------------
SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'pos_eligible'),
    'SELECT 1',
    'ALTER TABLE `products` ADD COLUMN `pos_eligible` TINYINT(1) NOT NULL DEFAULT 1 AFTER `active`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- ----------------------------------------------------------------------------
-- 3. 2026_12_14_000002_add_customers_docs_and_after_sales_fixes
-- ----------------------------------------------------------------------------
SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_documents' AND COLUMN_NAME = 'subtype'),
    'SELECT 1',
    'ALTER TABLE `customer_documents` ADD COLUMN `subtype` VARCHAR(64) NULL AFTER `type`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_documents' AND COLUMN_NAME = 'label'),
    'SELECT 1',
    'ALTER TABLE `customer_documents` ADD COLUMN `label` VARCHAR(255) NULL AFTER `subtype`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'warranty_claims' AND COLUMN_NAME = 'service_job_number'),
    'SELECT 1',
    'ALTER TABLE `warranty_claims` ADD COLUMN `service_job_number` VARCHAR(64) NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'warranty_claims' AND COLUMN_NAME = 'converted_to_service'),
    'SELECT 1',
    'ALTER TABLE `warranty_claims` ADD COLUMN `converted_to_service` TINYINT(1) NOT NULL DEFAULT 0'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'warranty_claims' AND COLUMN_NAME = 'rejection_reason'),
    'SELECT 1',
    'ALTER TABLE `warranty_claims` ADD COLUMN `rejection_reason` TEXT NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND COLUMN_NAME = 'warranty_id'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD COLUMN `warranty_id` BIGINT UNSIGNED NULL AFTER `warranty_number`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND CONSTRAINT_NAME = 'service_records_warranty_id_foreign'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD CONSTRAINT `service_records_warranty_id_foreign` FOREIGN KEY (`warranty_id`) REFERENCES `warranties` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND COLUMN_NAME = 'inventory_location_id'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD COLUMN `inventory_location_id` BIGINT UNSIGNED NULL AFTER `branch_id`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND CONSTRAINT_NAME = 'service_records_inventory_location_id_foreign'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD CONSTRAINT `service_records_inventory_location_id_foreign` FOREIGN KEY (`inventory_location_id`) REFERENCES `inventory_locations` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND COLUMN_NAME = 'installment_account_id'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD COLUMN `installment_account_id` BIGINT UNSIGNED NULL AFTER `customer_id`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND CONSTRAINT_NAME = 'service_records_installment_account_id_foreign'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD CONSTRAINT `service_records_installment_account_id_foreign` FOREIGN KEY (`installment_account_id`) REFERENCES `installment_accounts` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND COLUMN_NAME = 'sale_id'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD COLUMN `sale_id` BIGINT UNSIGNED NULL AFTER `installment_account_id`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND CONSTRAINT_NAME = 'service_records_sale_id_foreign'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD CONSTRAINT `service_records_sale_id_foreign` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND COLUMN_NAME = 'parts_deducted'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD COLUMN `parts_deducted` TINYINT(1) NOT NULL DEFAULT 0'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND COLUMN_NAME = 'warranty_extended_applied'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD COLUMN `warranty_extended_applied` TINYINT(1) NOT NULL DEFAULT 0'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_records' AND COLUMN_NAME = 'billing_posted'),
    'SELECT 1',
    'ALTER TABLE `service_records` ADD COLUMN `billing_posted` TINYINT(1) NOT NULL DEFAULT 0'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- ----------------------------------------------------------------------------
-- 4. 2026_12_14_000002_add_warehouse_type_to_warehouses_table
--    (Fixes SQL 500 on /api/v1/inventory/locations!)
-- ----------------------------------------------------------------------------
SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'warehouses' AND COLUMN_NAME = 'warehouse_type'),
    'SELECT 1',
    'ALTER TABLE `warehouses` ADD COLUMN `warehouse_type` VARCHAR(40) NULL AFTER `name`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- ----------------------------------------------------------------------------
-- 5. 2026_12_14_000003_add_group5_finance_staff_rbac_sms_fixes
-- ----------------------------------------------------------------------------
SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff' AND COLUMN_NAME = 'vehicle_id'),
    'SELECT 1',
    'ALTER TABLE `staff` ADD COLUMN `vehicle_id` BIGINT UNSIGNED NULL AFTER `branch_id`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'staff' AND CONSTRAINT_NAME = 'staff_vehicle_id_foreign'),
    'SELECT 1',
    'ALTER TABLE `staff` ADD CONSTRAINT `staff_vehicle_id_foreign` FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff' AND COLUMN_NAME = 'assigned_vehicle'),
    'SELECT 1',
    'ALTER TABLE `staff` ADD COLUMN `assigned_vehicle` VARCHAR(64) NULL AFTER `vehicle_id`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

ALTER TABLE `expenses` MODIFY COLUMN `status` ENUM('pending', 'approved', 'rejected', 'reversed') NOT NULL DEFAULT 'pending';

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND COLUMN_NAME = 'reversed_at'),
    'SELECT 1',
    'ALTER TABLE `expenses` ADD COLUMN `reversed_at` TIMESTAMP NULL AFTER `approved_by`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND COLUMN_NAME = 'reversed_by'),
    'SELECT 1',
    'ALTER TABLE `expenses` ADD COLUMN `reversed_by` BIGINT UNSIGNED NULL AFTER `reversed_at`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND CONSTRAINT_NAME = 'expenses_reversed_by_foreign'),
    'SELECT 1',
    'ALTER TABLE `expenses` ADD CONSTRAINT `expenses_reversed_by_foreign` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND COLUMN_NAME = 'reversal_reason'),
    'SELECT 1',
    'ALTER TABLE `expenses` ADD COLUMN `reversal_reason` TEXT NULL AFTER `reversed_by`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

UPDATE `expense_categories`
SET `gl_code` = '6650', `updated_at` = NOW()
WHERE `code` = 'EXP-MKT' AND `gl_code` = '6600';

INSERT IGNORE INTO `sms_templates` (`code`, `body`, `active`, `created_at`, `updated_at`) VALUES
('installment_upcoming_reminder', 'Reminder {{name}}: Installment #{{schedule_no}} on {{agreement_no}} ({{amount_due}}) is due on {{due_date}}.', 1, NOW(), NOW()),
('installment_due_today', 'Due Today {{name}}: Installment #{{schedule_no}} on {{agreement_no}} ({{amount_due}}) is due on {{due_date}}.', 1, NOW(), NOW());

-- ----------------------------------------------------------------------------
-- 6. 2026_12_14_000003_add_purchase_lifecycle_and_returns
-- ----------------------------------------------------------------------------
SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'approval_status'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD COLUMN `approval_status` VARCHAR(30) NULL AFTER `status`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'approved_at'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD COLUMN `approved_at` TIMESTAMP NULL AFTER `approved_by`'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'cancelled_by'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD COLUMN `cancelled_by` BIGINT UNSIGNED NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND CONSTRAINT_NAME = 'purchases_cancelled_by_foreign'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD CONSTRAINT `purchases_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'cancelled_at'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD COLUMN `cancelled_at` TIMESTAMP NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'cancel_reason'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD COLUMN `cancel_reason` TEXT NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'short_closed_by'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD COLUMN `short_closed_by` BIGINT UNSIGNED NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND CONSTRAINT_NAME = 'purchases_short_closed_by_foreign'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD CONSTRAINT `purchases_short_closed_by_foreign` FOREIGN KEY (`short_closed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'short_closed_at'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD COLUMN `short_closed_at` TIMESTAMP NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'short_close_reason'),
    'SELECT 1',
    'ALTER TABLE `purchases` ADD COLUMN `short_close_reason` TEXT NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS `purchase_returns` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `purchase_id` BIGINT UNSIGNED NOT NULL,
  `branch_id` BIGINT UNSIGNED NOT NULL,
  `warehouse_id` BIGINT UNSIGNED NOT NULL,
  `supplier_id` BIGINT UNSIGNED NOT NULL,
  `debit_note_number` VARCHAR(100) NOT NULL,
  `created_by` BIGINT UNSIGNED NOT NULL,
  `approved_by` BIGINT UNSIGNED NULL,
  `total_return_value` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `reason` TEXT NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'approved',
  `returned_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `purchase_returns_debit_note_number_unique` (`debit_note_number`),
  CONSTRAINT `purchase_returns_purchase_id_foreign` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE CASCADE,
  CONSTRAINT `purchase_returns_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `purchase_returns_warehouse_id_foreign` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `purchase_returns_supplier_id_foreign` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `purchase_returns_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `purchase_returns_approved_by_foreign` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_return_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `purchase_return_id` BIGINT UNSIGNED NOT NULL,
  `purchase_item_id` BIGINT UNSIGNED NOT NULL,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `quantity_returned` DECIMAL(18,3) NOT NULL,
  `unit_cost` DECIMAL(18,2) NOT NULL,
  `line_total` DECIMAL(18,2) NOT NULL,
  `tracking` JSON NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `purchase_return_items_purchase_return_id_foreign` FOREIGN KEY (`purchase_return_id`) REFERENCES `purchase_returns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `purchase_return_items_purchase_item_id_foreign` FOREIGN KEY (`purchase_item_id`) REFERENCES `purchase_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `purchase_return_items_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. 2026_12_15_000001_add_cash_transfer_submitter_id &
--    2026_12_15_000002_add_transfer_cash_shift
-- ----------------------------------------------------------------------------
SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cash_transfers' AND COLUMN_NAME = 'submitted_by_id'),
    'SELECT 1',
    'ALTER TABLE `cash_transfers` ADD COLUMN `submitted_by_id` BIGINT UNSIGNED NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'cash_transfers' AND CONSTRAINT_NAME = 'cash_transfers_submitted_by_id_foreign'),
    'SELECT 1',
    'ALTER TABLE `cash_transfers` ADD CONSTRAINT `cash_transfers_submitted_by_id_foreign` FOREIGN KEY (`submitted_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cash_transfers' AND COLUMN_NAME = 'cash_shift_id'),
    'SELECT 1',
    'ALTER TABLE `cash_transfers` ADD COLUMN `cash_shift_id` BIGINT UNSIGNED NULL'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
  SELECT IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'cash_transfers' AND CONSTRAINT_NAME = 'cash_transfers_cash_shift_id_foreign'),
    'SELECT 1',
    'ALTER TABLE `cash_transfers` ADD CONSTRAINT `cash_transfers_cash_shift_id_foreign` FOREIGN KEY (`cash_shift_id`) REFERENCES `cash_shifts` (`id`) ON DELETE RESTRICT'
  )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- ----------------------------------------------------------------------------
-- 8. 2026_12_15_000001_create_pending_installment_sales_table
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `pending_installment_sales` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reference` VARCHAR(64) NOT NULL,
  `branch_id` BIGINT UNSIGNED NOT NULL,
  `inventory_location_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `created_by` BIGINT UNSIGNED NOT NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `quotation_id` BIGINT UNSIGNED NULL,
  `installment_scheme_version_id` BIGINT UNSIGNED NOT NULL,
  `first_due_date` DATE NOT NULL,
  `deposit_amount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `order_discount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `tax_rate` DECIMAL(7,4) NOT NULL DEFAULT 0.0000,
  `subtotal` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `total_amount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `financed_amount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `interest_amount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `installment_amount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `payload` JSON NOT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pending_installment_sales_reference_unique` (`reference`),
  KEY `pending_installment_sales_branch_id_created_at_index` (`branch_id`, `created_at`),
  CONSTRAINT `pending_installment_sales_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `pending_installment_sales_inventory_location_id_foreign` FOREIGN KEY (`inventory_location_id`) REFERENCES `inventory_locations` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `pending_installment_sales_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `pending_installment_sales_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `pending_installment_sales_updated_by_foreign` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. Standardize Showroom / Warehouse types & names WITHOUT moving/deleting stock
--    (Production DB has all 898 stock_balances in inventory_location_id = 2,
--    under Head Office warehouse_id = 2. Keeping it as 'showroom' exposes all
--    898 items immediately in POS and Purchases without altering stock_movements.)
-- ----------------------------------------------------------------------------
-- First, mark any untyped warehouse that currently holds stock as 'showroom'
UPDATE `warehouses` w
JOIN `inventory_locations` il ON il.`warehouse_id` = w.`id`
JOIN `stock_balances` sb ON sb.`inventory_location_id` = il.`id`
SET w.`warehouse_type` = 'showroom'
WHERE w.`warehouse_type` IS NULL OR w.`warehouse_type` = '';

-- Next, ensure each branch's primary facility (lowest warehouse id) is 'showroom'
-- if that branch has no showroom yet (uses temporary table to avoid MySQL 1093)
DROP TEMPORARY TABLE IF EXISTS `_tmp_branch_showroom`;
CREATE TEMPORARY TABLE `_tmp_branch_showroom` AS
SELECT `branch_id`
FROM `warehouses`
WHERE `warehouse_type` IN ('showroom', 'branch_store')
GROUP BY `branch_id`;

DROP TEMPORARY TABLE IF EXISTS `_tmp_first_wh`;
CREATE TEMPORARY TABLE `_tmp_first_wh` AS
SELECT w.`branch_id`, MIN(w.`id`) AS `first_id`
FROM `warehouses` w
LEFT JOIN `_tmp_branch_showroom` s ON s.`branch_id` = w.`branch_id`
WHERE s.`branch_id` IS NULL
GROUP BY w.`branch_id`;

UPDATE `warehouses` w
JOIN `_tmp_first_wh` t ON t.`first_id` = w.`id`
SET w.`warehouse_type` = 'showroom'
WHERE w.`warehouse_type` IS NULL OR w.`warehouse_type` = '';

DROP TEMPORARY TABLE IF EXISTS `_tmp_first_wh`;
DROP TEMPORARY TABLE IF EXISTS `_tmp_branch_showroom`;

-- Any remaining untyped secondary warehouses become reserve 'warehouse'
UPDATE `warehouses`
SET `warehouse_type` = 'warehouse'
WHERE `warehouse_type` IS NULL OR `warehouse_type` = '';

-- Clean facility names ("... Main Warehouse" on a showroom -> "... Showroom", etc.)
UPDATE `warehouses`
SET `name` = TRIM(CONCAT(TRIM(TRAILING ' Main Warehouse' FROM TRIM(TRAILING ' Showroom Store' FROM TRIM(TRAILING ' Branch Store' FROM `name`))), ' Showroom'))
WHERE `warehouse_type` = 'showroom'
  AND (`name` LIKE '% Main Warehouse' OR `name` LIKE '% Showroom Store' OR `name` LIKE '% Branch Store');

UPDATE `inventory_locations` il
JOIN `warehouses` w ON w.`id` = il.`warehouse_id`
SET il.`name` = w.`name`
WHERE il.`name` <> w.`name`;

-- Ensure every Head Office branch also has a Reserve Warehouse + InventoryLocation for transfers
DROP TEMPORARY TABLE IF EXISTS `_tmp_ho_without_warehouse`;
CREATE TEMPORARY TABLE `_tmp_ho_without_warehouse` AS
SELECT b.`id` AS `branch_id`, b.`code`, b.`name`, b.`address`, b.`phone`, b.`email`
FROM `branches` b
WHERE b.`branch_type` = 'head_office'
  AND NOT EXISTS (
    SELECT 1 FROM `warehouses` w
    WHERE w.`branch_id` = b.`id` AND w.`warehouse_type` IN ('warehouse', 'central_hub')
  );

INSERT INTO `warehouses` (`branch_id`, `code`, `name`, `warehouse_type`, `address`, `phone`, `email`, `active`, `created_at`, `updated_at`)
SELECT
  `branch_id`,
  CONCAT('WH-', UPPER(REPLACE(COALESCE(NULLIF(`code`, ''), CONCAT('HO-', `branch_id`)), ' ', '-')), '-RES'),
  CONCAT(TRIM(REPLACE(`name`, '(Head Office)', '')), ' Warehouse'),
  'warehouse',
  `address`,
  `phone`,
  `email`,
  1,
  NOW(),
  NOW()
FROM `_tmp_ho_without_warehouse`;

DROP TEMPORARY TABLE IF EXISTS `_tmp_ho_without_warehouse`;

INSERT INTO `inventory_locations` (`branch_id`, `warehouse_id`, `vehicle_id`, `name`, `type`, `created_at`, `updated_at`)
SELECT
  w.`branch_id`,
  w.`id`,
  NULL,
  w.`name`,
  'warehouse',
  NOW(),
  NOW()
FROM `warehouses` w
WHERE NOT EXISTS (
  SELECT 1 FROM `inventory_locations` il WHERE il.`warehouse_id` = w.`id`
);

-- ----------------------------------------------------------------------------
-- 10. Sync missing role permissions across POS, Warehouse, Accounting, Fleet
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT p.`id`, r.`id`
FROM `permissions` p
JOIN `roles` r ON r.`name` IN ('Cashier', 'Sales Representative') AND r.`guard_name` = 'web'
WHERE p.`name` = 'inventory.view' AND p.`guard_name` = 'web';

INSERT IGNORE INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT p.`id`, r.`id`
FROM `permissions` p
JOIN `roles` r ON r.`name` = 'Warehouse Manager' AND r.`guard_name` = 'web'
WHERE p.`name` IN ('suppliers.view', 'branches.view') AND p.`guard_name` = 'web';

INSERT IGNORE INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT p.`id`, r.`id`
FROM `permissions` p
JOIN `roles` r ON r.`name` = 'Accountant' AND r.`guard_name` = 'web'
WHERE p.`name` IN ('purchases.view', 'staff.view', 'branches.view') AND p.`guard_name` = 'web';

INSERT IGNORE INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT p.`id`, r.`id`
FROM `permissions` p
JOIN `roles` r ON r.`name` = 'Driver' AND r.`guard_name` = 'web'
WHERE p.`name` IN ('products.view', 'catalog.view') AND p.`guard_name` = 'web';

INSERT IGNORE INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT p.`id`, r.`id`
FROM `permissions` p
JOIN `roles` r ON r.`name` IN ('Collection Officer', 'Branch Manager', 'Sales Manager') AND r.`guard_name` = 'web'
WHERE p.`name` IN ('routes.view', 'vehicles.view') AND p.`guard_name` = 'web';

INSERT IGNORE INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT p.`id`, r.`id`
FROM `permissions` p
JOIN `roles` r ON r.`name` = 'Auditor' AND r.`guard_name` = 'web'
WHERE p.`name` = 'branches.view' AND p.`guard_name` = 'web';

-- Clear Spatie permission cache entry if stored in DB cache table
DELETE FROM `cache` WHERE `key` LIKE '%spatie.permission%';

-- ----------------------------------------------------------------------------
-- 11. Recreate all 6 SQL Views with SQL SECURITY INVOKER (removes
--     DEFINER='root'@'localhost' which fails on remote/shared MySQL hosts)
-- ----------------------------------------------------------------------------
CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_daily_sales` AS
SELECT
  `sales`.`branch_id` AS `branch_id`,
  CAST(`sales`.`created_at` AS DATE) AS `business_date`,
  COUNT(0) AS `sale_count`,
  SUM(`sales`.`total`) AS `sales_total`
FROM `sales`
WHERE `sales`.`status` = 'posted'
GROUP BY `sales`.`branch_id`, CAST(`sales`.`created_at` AS DATE);

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_installment_schedule_balances` AS
SELECT
  `s`.`id` AS `schedule_id`,
  `s`.`installment_account_id` AS `installment_account_id`,
  `a`.`branch_id` AS `branch_id`,
  `a`.`customer_id` AS `customer_id`,
  `s`.`number` AS `number`,
  COALESCE(`d`.`new_due_date`, `s`.`due_date`) AS `due_date`,
  `s`.`principal` - COALESCE(`j`.`principal_credit`, 0) AS `principal`,
  `s`.`interest` - COALESCE(`j`.`interest_credit`, 0) AS `interest`,
  COALESCE(`j`.`fee_debit`, 0) - COALESCE(`j`.`fee_credit`, 0) AS `fee`,
  COALESCE(`p`.`principal_paid`, 0) AS `principal_paid`,
  COALESCE(`p`.`interest_paid`, 0) AS `interest_paid`,
  COALESCE(`f`.`fee_paid`, 0) AS `fee_paid`,
  `s`.`principal` + `s`.`interest` - COALESCE(`j`.`principal_credit`, 0) - COALESCE(`j`.`interest_credit`, 0) + COALESCE(`j`.`fee_debit`, 0) - COALESCE(`j`.`fee_credit`, 0) - COALESCE(`p`.`principal_paid`, 0) - COALESCE(`p`.`interest_paid`, 0) - COALESCE(`f`.`fee_paid`, 0) AS `outstanding`
FROM `installment_schedules` `s`
JOIN `installment_accounts` `a` ON `a`.`id` = `s`.`installment_account_id`
LEFT JOIN (
  SELECT `x`.`installment_schedule_id` AS `installment_schedule_id`, SUM(`x`.`principal`) AS `principal_paid`, SUM(`x`.`interest`) AS `interest_paid`
  FROM `payment_allocations` `x`
  LEFT JOIN `payment_reversals` `r` ON `r`.`installment_payment_id` = `x`.`installment_payment_id`
  WHERE `r`.`id` IS NULL
  GROUP BY `x`.`installment_schedule_id`
) `p` ON `p`.`installment_schedule_id` = `s`.`id`
LEFT JOIN (
  SELECT `x`.`installment_schedule_id` AS `installment_schedule_id`, SUM(`x`.`amount`) AS `fee_paid`
  FROM `fee_allocations` `x`
  LEFT JOIN `payment_reversals` `r` ON `r`.`installment_payment_id` = `x`.`installment_payment_id`
  WHERE `r`.`id` IS NULL
  GROUP BY `x`.`installment_schedule_id`
) `f` ON `f`.`installment_schedule_id` = `s`.`id`
LEFT JOIN (
  SELECT
    `installment_schedule_id`,
    SUM(`principal_credit`) AS `principal_credit`,
    SUM(`interest_credit`) AS `interest_credit`,
    SUM(`fee_debit`) AS `fee_debit`,
    SUM(`fee_credit`) AS `fee_credit`,
    MAX(CASE WHEN `new_due_date` IS NOT NULL THEN `id` END) AS `latest_date_id`
  FROM `schedule_adjustments`
  GROUP BY `installment_schedule_id`
) `j` ON `j`.`installment_schedule_id` = `s`.`id`
LEFT JOIN `schedule_adjustments` `d` ON `d`.`id` = `j`.`latest_date_id`;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_receivable_balances` AS
SELECT
  `a`.`id` AS `installment_account_id`,
  `a`.`branch_id` AS `branch_id`,
  `a`.`customer_id` AS `customer_id`,
  COALESCE(SUM(`l`.`debit` - `l`.`credit`), 0) AS `outstanding`
FROM `installment_accounts` `a`
LEFT JOIN `receivable_ledger` `l` ON `l`.`installment_account_id` = `a`.`id`
GROUP BY `a`.`id`, `a`.`branch_id`, `a`.`customer_id`;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_staff_wallet_balances` AS
SELECT
  `s`.`id` AS `staff_id`,
  `s`.`branch_id` AS `branch_id`,
  COALESCE(SUM(`e`.`credit` - `e`.`debit`), 0) AS `balance`
FROM `staff` `s`
LEFT JOIN `staff_wallet_entries` `e` ON `e`.`staff_id` = `s`.`id`
GROUP BY `s`.`id`, `s`.`branch_id`;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_stock_availability` AS
SELECT
  `l`.`branch_id` AS `branch_id`,
  `b`.`inventory_location_id` AS `inventory_location_id`,
  `b`.`product_id` AS `product_id`,
  `b`.`quantity` AS `quantity`,
  `b`.`reserved` AS `reserved`,
  `b`.`quarantined` AS `quarantined`,
  `b`.`quantity` - `b`.`reserved` - `b`.`quarantined` AS `available`,
  `b`.`average_cost` AS `average_cost`,
  `b`.`quantity` * `b`.`average_cost` AS `stock_value`
FROM `stock_balances` `b`
JOIN `inventory_locations` `l` ON `l`.`id` = `b`.`inventory_location_id`;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_stock_ledger_reconciliation` AS
SELECT
  `l`.`branch_id` AS `branch_id`,
  `b`.`inventory_location_id` AS `inventory_location_id`,
  `b`.`product_id` AS `product_id`,
  `b`.`quantity` AS `recorded_quantity`,
  COALESCE(SUM(`m`.`quantity`), 0) AS `ledger_quantity`,
  `b`.`quantity` - COALESCE(SUM(`m`.`quantity`), 0) AS `variance`
FROM `stock_balances` `b`
JOIN `inventory_locations` `l` ON `l`.`id` = `b`.`inventory_location_id`
LEFT JOIN `stock_movements` `m` ON `m`.`inventory_location_id` = `b`.`inventory_location_id` AND `m`.`product_id` = `b`.`product_id`
GROUP BY `l`.`branch_id`, `b`.`inventory_location_id`, `b`.`product_id`, `b`.`quantity`;

-- ----------------------------------------------------------------------------
-- 12. Record the 12 Dec 14-15 migrations in `migrations` table
-- ----------------------------------------------------------------------------
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000001_add_fleet_ops_gate_pass_and_trip_collections', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_14_000001_add_fleet_ops_gate_pass_and_trip_collections');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000001_add_pos_eligible_to_products_table', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_14_000001_add_pos_eligible_to_products_table');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000002_add_customers_docs_and_after_sales_fixes', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_14_000002_add_customers_docs_and_after_sales_fixes');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000002_add_warehouse_type_to_warehouses_table', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_14_000002_add_warehouse_type_to_warehouses_table');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000003_add_group5_finance_staff_rbac_sms_fixes', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_14_000003_add_group5_finance_staff_rbac_sms_fixes');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000003_add_purchase_lifecycle_and_returns', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_14_000003_add_purchase_lifecycle_and_returns');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_15_000001_add_cash_transfer_submitter_id', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_15_000001_add_cash_transfer_submitter_id');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_15_000001_create_pending_installment_sales_table', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_15_000001_create_pending_installment_sales_table');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_15_000002_add_transfer_cash_shift', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_15_000002_add_transfer_cash_shift');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_15_000002_standardize_showroom_and_warehouse_types', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_15_000002_standardize_showroom_and_warehouse_types');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_15_000003_clean_showroom_and_warehouse_names', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_15_000003_clean_showroom_and_warehouse_names');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_15_000004_consolidate_middeniya_head_office_and_move_stock_to_showroom', 9
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_15_000004_consolidate_middeniya_head_office_and_move_stock_to_showroom');
