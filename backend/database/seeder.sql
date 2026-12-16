-- ============================================================
-- Installment365 ERP System — Complete Seed Database Script
-- Database: installment365
-- Generated: 2026-10-31T12:53:35.023Z
--
-- INSTRUCTIONS TO SEED DATABASE:
--   Option A (MySQL CLI / PowerShell):
--     d:\xampp\mysql\bin\mysql.exe -u root installment365 < seeder.sql
--
--   Option B (phpMyAdmin):
--     1. Select database 'installment365'
--     2. Click 'Import' tab
--     3. Choose 'seeder.sql' and click 'Import'
--
--   Option C (Laravel CLI):
--     php artisan db:seed --class=DemoDataSeeder
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET TIME_ZONE = '+00:00';

-- ------------------------------------------------------------
-- SECTION: 1. RBAC Permissions, Roles & Super Admin User
-- ------------------------------------------------------------

-- Table: `permissions`
TRUNCATE TABLE `permissions`;
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (1,'settings.view','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (2,'settings.create','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (3,'settings.update','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (4,'branches.view','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (5,'branches.create','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (6,'branches.update','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (7,'warehouses.view','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (8,'warehouses.create','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (9,'warehouses.update','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (10,'catalog.view','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (11,'catalog.create','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (12,'catalog.update','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (13,'products.view','web','2026-10-20 07:14:27','2026-10-20 07:14:27');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (14,'products.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (15,'products.update','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (16,'customers.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (17,'customers.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (18,'customers.update','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (19,'suppliers.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (20,'suppliers.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (21,'suppliers.update','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (22,'vehicles.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (23,'vehicles.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (24,'vehicles.update','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (25,'routes.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (26,'routes.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (27,'routes.update','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (28,'staff.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (29,'staff.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (30,'staff.update','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (31,'users.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (32,'users.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (33,'users.update','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (34,'roles.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (35,'roles.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (36,'roles.update','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (37,'inventory.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (38,'inventory.adjust','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (39,'inventory.transfer','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (40,'inventory.approve','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (41,'sales.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (42,'sales.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (43,'reports.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (44,'audit.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (45,'installments.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (46,'installments.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (47,'installments.configure','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (48,'collections.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (49,'collections.reverse','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (50,'trips.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (51,'trips.manage','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (52,'trips.approve','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (53,'trips.operate','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (54,'purchases.view','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (55,'purchases.create','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (56,'purchases.approve','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (57,'documents.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (58,'documents.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (59,'sms.configure','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (60,'sms.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (61,'returns.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (62,'returns.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (63,'returns.approve','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (64,'expenses.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (65,'expenses.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (66,'expenses.update','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (67,'expenses.approve','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (68,'assets.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (69,'assets.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (70,'assets.update','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (71,'warranties.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (72,'warranties.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (73,'warranties.update','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (74,'quotations.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (75,'quotations.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (76,'quotations.convert','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (77,'quotations.cancel','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (78,'pre_orders.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (79,'pre_orders.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (80,'pre_orders.convert','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (81,'pre_orders.cancel','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (82,'gps.capture','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (83,'gps.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (84,'wallets.view','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (85,'wallets.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (86,'wallets.approve','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (87,'supplier_payments.create','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (88,'supplier_payments.approve','web','2026-10-20 07:38:53','2026-10-20 07:38:53');
INSERT INTO `permissions` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (89,'reports.export','web','2026-10-20 07:38:53','2026-10-20 07:38:53');

-- Table: `roles`
TRUNCATE TABLE `roles`;
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (1,'Super Administrator','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (2,'Company Administrator','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (3,'Branch Manager','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (4,'Warehouse Manager','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (5,'Sales Manager','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (6,'Accountant','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (7,'Cashier','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (8,'Collection Officer','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (9,'Vehicle Supervisor','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (10,'Driver','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (11,'Sales Representative','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (12,'HR Officer','web','2026-10-20 07:14:28','2026-10-20 07:14:28');
INSERT INTO `roles` (`id`, `name`, `guard_name`, `created_at`, `updated_at`) VALUES (13,'Auditor','web','2026-10-20 07:14:28','2026-10-20 07:14:28');

-- Table: `role_has_permissions`
TRUNCATE TABLE `role_has_permissions`;
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (1,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (2,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (3,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (4,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (5,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (6,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (7,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (8,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (9,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (10,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (11,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (12,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (13,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (14,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (15,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (16,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (17,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (18,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (19,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (20,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (21,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (22,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (23,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (24,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (25,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (26,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (27,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (28,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (29,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (30,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (31,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (32,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (33,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (34,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (35,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (36,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (37,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (38,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (39,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (40,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (41,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (42,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (43,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (44,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (45,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (46,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (47,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (48,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (49,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (50,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (51,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (52,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (53,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (54,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (55,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (56,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (57,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (58,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (59,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (60,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (61,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (62,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (63,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (64,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (65,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (66,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (67,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (68,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (69,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (70,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (71,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (72,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (73,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (74,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (75,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (76,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (77,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (78,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (79,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (80,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (81,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (82,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (83,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (84,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (85,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (86,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (87,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (88,1);
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`) VALUES (89,1);

-- Table: `users`
TRUNCATE TABLE `users`;
INSERT INTO `users` (`id`, `name`, `email`, `email_verified_at`, `password`, `remember_token`, `created_at`, `updated_at`, `active`, `max_discount_percent`, `mobile_only`) VALUES (1,'Company Owner','owner@example.com',NULL,'$2y$12$Kj3fW8Bgp90KP1nOkXGzQ.d6exTbxsep9nk5SZj2Td18wy51RTnse',NULL,'2026-10-23 07:54:53','2026-10-31 11:44:34',1,0.0000,0);

-- Table: `model_has_roles`
TRUNCATE TABLE `model_has_roles`;
INSERT INTO `model_has_roles` (`role_id`, `model_type`, `model_id`) VALUES (1,'App\\Models\\User',1);

-- ------------------------------------------------------------
-- SECTION: 2. Corporate Hierarchy, Branches, Warehouses & Inventory Locations
-- ------------------------------------------------------------

-- Table: `companies`
TRUNCATE TABLE `companies`;
INSERT INTO `companies` (`id`, `name`, `registration_number`, `address`, `phone`, `currency`, `timezone`, `created_at`, `updated_at`, `deployment_slot`) VALUES (2,'Installment365 Distribution & Retail Solutions Ltd.','PV-00298412','No. 452 Galle Road, Colombo 03, Sri Lanka','+94 11 234 5678','LKR','Asia/Colombo','2026-10-31 11:42:25','2026-10-31 11:42:25',1);

-- Table: `branches`
TRUNCATE TABLE `branches`;
INSERT INTO `branches` (`id`, `company_id`, `code`, `name`, `address`, `phone`, `active`, `created_at`, `updated_at`) VALUES (4,2,'CMB-01','Colombo Main Hub','No. 452 Galle Road, Colombo 03','+94 11 234 5678',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `branches` (`id`, `company_id`, `code`, `name`, `address`, `phone`, `active`, `created_at`, `updated_at`) VALUES (5,2,'KDY-01','Kandy Central Branch','No. 88 Peradeniya Road, Kandy','+94 81 223 4567',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `branches` (`id`, `company_id`, `code`, `name`, `address`, `phone`, `active`, `created_at`, `updated_at`) VALUES (6,2,'GAL-01','Galle Southern Hub','No. 112 Main Street, Galle Fort','+94 91 224 8900',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');

-- Table: `branch_user`
TRUNCATE TABLE `branch_user`;
INSERT INTO `branch_user` (`branch_id`, `user_id`) VALUES (4,1);
INSERT INTO `branch_user` (`branch_id`, `user_id`) VALUES (5,1);
INSERT INTO `branch_user` (`branch_id`, `user_id`) VALUES (6,1);

-- Table: `warehouses`
TRUNCATE TABLE `warehouses`;
INSERT INTO `warehouses` (`id`, `branch_id`, `code`, `name`, `address`, `active`, `created_at`, `updated_at`) VALUES (3,4,'WH-CMB-01','Colombo Central Distribution Warehouse','No. 500 Baseline Road, Colombo 09',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `warehouses` (`id`, `branch_id`, `code`, `name`, `address`, `active`, `created_at`, `updated_at`) VALUES (4,5,'WH-KDY-01','Kandy Transit Hub Warehouse','No. 88 Peradeniya Road, Kandy',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');

-- Table: `inventory_locations`
TRUNCATE TABLE `inventory_locations`;
INSERT INTO `inventory_locations` (`id`, `branch_id`, `warehouse_id`, `vehicle_id`, `name`, `type`, `created_at`, `updated_at`) VALUES (1,4,3,NULL,'Colombo Central Distribution Warehouse','warehouse','2026-10-31 12:02:08','2026-10-31 12:02:08');
INSERT INTO `inventory_locations` (`id`, `branch_id`, `warehouse_id`, `vehicle_id`, `name`, `type`, `created_at`, `updated_at`) VALUES (2,5,4,NULL,'Kandy Transit Hub Warehouse','warehouse','2026-10-31 12:02:08','2026-10-31 12:02:08');
INSERT INTO `inventory_locations` (`id`, `branch_id`, `warehouse_id`, `vehicle_id`, `name`, `type`, `created_at`, `updated_at`) VALUES (3,4,NULL,1,'Vehicle WP-CAD-8924','vehicle','2026-10-31 12:02:08','2026-10-31 12:02:08');
INSERT INTO `inventory_locations` (`id`, `branch_id`, `warehouse_id`, `vehicle_id`, `name`, `type`, `created_at`, `updated_at`) VALUES (4,5,NULL,2,'Vehicle CP-NB-4412','vehicle','2026-10-31 12:02:08','2026-10-31 12:02:08');

-- ------------------------------------------------------------
-- SECTION: 3. Product Catalog, Serialization & Initial Stock Balances
-- ------------------------------------------------------------

-- Table: `categories`
TRUNCATE TABLE `categories`;
INSERT INTO `categories` (`id`, `name`, `created_at`, `updated_at`) VALUES (1,'Smart TVs','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `categories` (`id`, `name`, `created_at`, `updated_at`) VALUES (2,'Home Appliances','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `categories` (`id`, `name`, `created_at`, `updated_at`) VALUES (3,'Furniture','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `categories` (`id`, `name`, `created_at`, `updated_at`) VALUES (4,'Smartphones & Audio','2026-10-31 11:42:25','2026-10-31 11:42:25');

-- Table: `brands`
TRUNCATE TABLE `brands`;
INSERT INTO `brands` (`id`, `name`, `created_at`, `updated_at`) VALUES (1,'Samsung','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `brands` (`id`, `name`, `created_at`, `updated_at`) VALUES (2,'LG','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `brands` (`id`, `name`, `created_at`, `updated_at`) VALUES (3,'Singer','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `brands` (`id`, `name`, `created_at`, `updated_at`) VALUES (4,'Damro','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `brands` (`id`, `name`, `created_at`, `updated_at`) VALUES (5,'Sony','2026-10-31 11:42:25','2026-10-31 11:42:25');

-- Table: `products`
TRUNCATE TABLE `products`;
INSERT INTO `products` (`id`, `category_id`, `brand_id`, `sku`, `barcode`, `name`, `unit`, `cost_price`, `cash_price`, `reorder_level`, `serial_tracked`, `active`, `created_at`, `updated_at`, `batch_tracked`, `tax_rate_id`) VALUES (1,1,1,'SAM-TV-55C700','8806091234567','Samsung 55\" Crystal 4K UHD Smart TV','pcs',165000.00,198000.00,5.000,1,1,'2026-10-31 11:42:25','2026-10-31 11:42:25',0,NULL);
INSERT INTO `products` (`id`, `category_id`, `brand_id`, `sku`, `barcode`, `name`, `unit`, `cost_price`, `cash_price`, `reorder_level`, `serial_tracked`, `active`, `created_at`, `updated_at`, `batch_tracked`, `tax_rate_id`) VALUES (2,2,2,'LG-REF-260L-INV','8801041987654','LG Inverter Linear Refrigerator 260L','pcs',142000.00,169500.00,4.000,1,1,'2026-10-31 11:42:25','2026-10-31 11:42:25',0,NULL);

-- Table: `stock_balances`
TRUNCATE TABLE `stock_balances`;
INSERT INTO `stock_balances` (`id`, `inventory_location_id`, `product_id`, `quantity`, `reserved`, `quarantined`, `created_at`, `updated_at`, `average_cost`) VALUES (1,1,1,49.000,0.000,0.000,'2026-10-31 12:02:46','2026-10-31 12:05:37',165000.000000);
INSERT INTO `stock_balances` (`id`, `inventory_location_id`, `product_id`, `quantity`, `reserved`, `quarantined`, `created_at`, `updated_at`, `average_cost`) VALUES (2,1,2,35.000,0.000,0.000,'2026-10-31 12:02:46','2026-10-31 12:02:46',142000.000000);
INSERT INTO `stock_balances` (`id`, `inventory_location_id`, `product_id`, `quantity`, `reserved`, `quarantined`, `created_at`, `updated_at`, `average_cost`) VALUES (3,2,1,20.000,0.000,0.000,'2026-10-31 12:02:46','2026-10-31 12:02:46',165000.000000);
INSERT INTO `stock_balances` (`id`, `inventory_location_id`, `product_id`, `quantity`, `reserved`, `quarantined`, `created_at`, `updated_at`, `average_cost`) VALUES (4,2,2,15.000,0.000,0.000,'2026-10-31 12:02:46','2026-10-31 12:02:46',142000.000000);

-- Table: `product_serials`
TRUNCATE TABLE `product_serials`;
INSERT INTO `product_serials` (`id`, `product_id`, `number`, `inventory_location_id`, `sale_id`, `status`, `created_at`, `updated_at`) VALUES (1,1,'SN-SAM-994821',NULL,4,'sold','2026-10-31 12:05:06','2026-10-31 12:05:37');
INSERT INTO `product_serials` (`id`, `product_id`, `number`, `inventory_location_id`, `sale_id`, `status`, `created_at`, `updated_at`) VALUES (2,1,'SN-SAM-55-982104',1,NULL,'available','2026-10-31 12:05:06','2026-10-31 12:05:06');
INSERT INTO `product_serials` (`id`, `product_id`, `number`, `inventory_location_id`, `sale_id`, `status`, `created_at`, `updated_at`) VALUES (3,2,'SN-LG-881920',1,NULL,'available','2026-10-31 12:05:06','2026-10-31 12:05:06');
INSERT INTO `product_serials` (`id`, `product_id`, `number`, `inventory_location_id`, `sale_id`, `status`, `created_at`, `updated_at`) VALUES (4,2,'SN-LG-260L-002',1,NULL,'available','2026-10-31 12:05:06','2026-10-31 12:05:06');

-- Table: `stock_movements`
TRUNCATE TABLE `stock_movements`;
INSERT INTO `stock_movements` (`id`, `reference`, `operation_id`, `inventory_location_id`, `product_id`, `actor_id`, `sale_id`, `quantity`, `type`, `reason`, `created_at`, `unit_cost`) VALUES (4,'435889f9-a56d-4ac0-a35f-eafe76280057','40e129e7-65d7-48e1-b442-7e961b0984b5',1,1,1,4,-1.000,'sale','Sale 40e129e7-65d7-48e1-b442-7e961b0984b5','2026-10-31 12:05:37',165000.000000);

-- Table: `tracking_movements`
TRUNCATE TABLE `tracking_movements`;
INSERT INTO `tracking_movements` (`id`, `stock_movement_id`, `product_serial_id`, `product_batch_id`, `quantity`) VALUES (1,4,1,NULL,-1.000);

-- ------------------------------------------------------------
-- SECTION: 4. Fleet Management & Delivery Corridors
-- ------------------------------------------------------------

-- Table: `vehicles`
TRUNCATE TABLE `vehicles`;
INSERT INTO `vehicles` (`id`, `branch_id`, `registration_number`, `make`, `model`, `chassis_number`, `insurance_expiry`, `licence_expiry`, `mileage`, `active`, `created_at`, `updated_at`) VALUES (1,4,'WP-CAD-8924','Isuzu','NPR 71 Cargo Truck 14ft','ISZ-NPR71-992314','2026-11-15','2026-10-27',0,1,'2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `vehicles` (`id`, `branch_id`, `registration_number`, `make`, `model`, `chassis_number`, `insurance_expiry`, `licence_expiry`, `mileage`, `active`, `created_at`, `updated_at`) VALUES (2,5,'CP-NB-4412','Toyota','Dyna 250 Medium Truck','TOY-DYN250-104921','2026-10-25','2026-12-30',0,1,'2026-10-31 11:42:25','2026-10-31 11:42:25');

-- Table: `routes`
TRUNCATE TABLE `routes`;
INSERT INTO `routes` (`id`, `branch_id`, `code`, `name`, `active`, `created_at`, `updated_at`) VALUES (1,4,'RT-CMB-01','Colombo North — Gampaha Express',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `routes` (`id`, `branch_id`, `code`, `name`, `active`, `created_at`, `updated_at`) VALUES (2,5,'RT-KDY-01','Kandy — Matale — Dambulla Corridor',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');

-- ------------------------------------------------------------
-- SECTION: 5. Customers & Installment Credit Schemes
-- ------------------------------------------------------------

-- Table: `customers`
TRUNCATE TABLE `customers`;
INSERT INTO `customers` (`id`, `branch_id`, `code`, `name`, `phone`, `email`, `address`, `identity_number`, `blocked`, `active`, `created_at`, `updated_at`, `sms_consent`, `date_of_birth`, `birthday_sms_consent`, `employer`, `monthly_income`, `guarantor_name`, `guarantor_nic`, `guarantor_phone`, `guarantor_relation`) VALUES (1,4,'CUST-00101','Kavinda Perera','077 452 8910','kavinda.perera@gmail.com','No. 12/B, Flower Road, Colombo 07','198921503418',0,1,'2026-10-31 11:42:25','2026-10-31 11:42:25',1,NULL,0,NULL,NULL,NULL,NULL,NULL,NULL);
INSERT INTO `customers` (`id`, `branch_id`, `code`, `name`, `phone`, `email`, `address`, `identity_number`, `blocked`, `active`, `created_at`, `updated_at`, `sms_consent`, `date_of_birth`, `birthday_sms_consent`, `employer`, `monthly_income`, `guarantor_name`, `guarantor_nic`, `guarantor_phone`, `guarantor_relation`) VALUES (2,4,'CUST-00102','Fathima Rizna','071 890 2341',NULL,'No. 88, Temple Road, Kandy','199554302144',0,1,'2026-10-31 12:17:06','2026-10-31 12:17:06',1,NULL,0,NULL,NULL,NULL,NULL,NULL,NULL);
INSERT INTO `customers` (`id`, `branch_id`, `code`, `name`, `phone`, `email`, `address`, `identity_number`, `blocked`, `active`, `created_at`, `updated_at`, `sms_consent`, `date_of_birth`, `birthday_sms_consent`, `employer`, `monthly_income`, `guarantor_name`, `guarantor_nic`, `guarantor_phone`, `guarantor_relation`) VALUES (3,4,'CUST-00103','Anoma Senanayake','077 987 1122',NULL,'No. 33, Station Road, Maharagama','198284719284',0,1,'2026-10-31 12:17:06','2026-10-31 12:17:06',1,NULL,0,NULL,NULL,NULL,NULL,NULL,NULL);
INSERT INTO `customers` (`id`, `branch_id`, `code`, `name`, `phone`, `email`, `address`, `identity_number`, `blocked`, `active`, `created_at`, `updated_at`, `sms_consent`, `date_of_birth`, `birthday_sms_consent`, `employer`, `monthly_income`, `guarantor_name`, `guarantor_nic`, `guarantor_phone`, `guarantor_relation`) VALUES (4,4,'CUST-00104','Nalin Wickramasinghe','072 345 6789',NULL,'No. 54, Sea Street, Galle','197829103819',0,1,'2026-10-31 12:17:06','2026-10-31 12:17:06',1,NULL,0,NULL,NULL,NULL,NULL,NULL,NULL);

-- Table: `installment_schemes`
TRUNCATE TABLE `installment_schemes`;
INSERT INTO `installment_schemes` (`id`, `name`, `active`, `created_at`, `updated_at`) VALUES (1,'Standard Flat 12 Months',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `installment_schemes` (`id`, `name`, `active`, `created_at`, `updated_at`) VALUES (2,'Zero-Interest 6 Months Promo',1,'2026-10-31 11:42:25','2026-10-31 11:42:25');

-- Table: `installment_scheme_versions`
TRUNCATE TABLE `installment_scheme_versions`;
INSERT INTO `installment_scheme_versions` (`id`, `installment_scheme_id`, `version`, `interest_method`, `period_interest_rate`, `installments`, `frequency`, `minimum_deposit_percent`, `created_by`, `created_at`) VALUES (1,1,1,'flat',1.5000,12,'monthly',15.0000,1,'2026-10-31 11:42:25');
INSERT INTO `installment_scheme_versions` (`id`, `installment_scheme_id`, `version`, `interest_method`, `period_interest_rate`, `installments`, `frequency`, `minimum_deposit_percent`, `created_by`, `created_at`) VALUES (2,2,1,'zero',0.0000,6,'monthly',25.0000,1,'2026-10-31 11:42:25');

-- ------------------------------------------------------------
-- SECTION: 6. Expense Overheads, Document Sequences & Communication Templates
-- ------------------------------------------------------------

-- Table: `expense_categories`
TRUNCATE TABLE `expense_categories`;
INSERT INTO `expense_categories` (`id`, `name`, `created_at`, `updated_at`) VALUES (1,'Vehicle Fuel & Tolls','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `expense_categories` (`id`, `name`, `created_at`, `updated_at`) VALUES (2,'Vehicle Maintenance & Repairs','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `expense_categories` (`id`, `name`, `created_at`, `updated_at`) VALUES (3,'Warehouse Facility Overheads','2026-10-31 11:42:25','2026-10-31 11:42:25');
INSERT INTO `expense_categories` (`id`, `name`, `created_at`, `updated_at`) VALUES (4,'Staff Travel & Road Allowances','2026-10-31 11:42:25','2026-10-31 11:42:25');

-- Table: `document_sequences`
TRUNCATE TABLE `document_sequences`;
INSERT INTO `document_sequences` (`id`, `branch_id`, `kind`, `year`, `value`) VALUES (4,4,'INV',2026,1);

-- Table: `sms_templates`
TRUNCATE TABLE `sms_templates`;
INSERT INTO `sms_templates` (`id`, `code`, `body`, `active`, `created_at`, `updated_at`) VALUES (1,'birthday','Happy Birthday, {{name}}! Wishing you a wonderful year ahead.',1,'2026-10-24 07:33:32','2026-10-24 07:33:32');

-- Table: `sms_outbox`
TRUNCATE TABLE `sms_outbox`;
INSERT INTO `sms_outbox` (`id`, `event_key`, `branch_id`, `customer_id`, `template`, `payload`, `status`, `attempts`, `sent_at`, `created_at`, `updated_at`, `provider_id`, `error_code`, `claimed_at`) VALUES (1,'sale:40e129e7-65d7-48e1-b442-7e961b0984b5',4,1,'sale','{\"reference\":\"40e129e7-65d7-48e1-b442-7e961b0984b5\",\"total\":\"198000.00\",\"deposit\":\"198000.00\"}','disabled',0,NULL,'2026-10-31 12:05:37','2026-10-31 12:05:37',NULL,NULL,NULL);

-- ------------------------------------------------------------
-- SECTION: 7. Sales Transactions, Line Items & Payment Receipts
-- ------------------------------------------------------------

-- Table: `sales`
TRUNCATE TABLE `sales`;
INSERT INTO `sales` (`id`, `reference`, `branch_id`, `inventory_location_id`, `customer_id`, `created_by`, `total`, `status`, `created_at`, `updated_at`, `trip_id`, `document_number`, `subtotal`, `discount_total`, `tax_total`) VALUES (4,'40e129e7-65d7-48e1-b442-7e961b0984b5',4,1,1,1,198000.00,'posted','2026-10-31 12:05:37','2026-10-31 12:05:37',NULL,'INV-4-2026-00000001',198000.00,0.00,0.00);
INSERT INTO `sales` (`id`, `reference`, `branch_id`, `inventory_location_id`, `customer_id`, `created_by`, `total`, `status`, `created_at`, `updated_at`, `trip_id`, `document_number`, `subtotal`, `discount_total`, `tax_total`) VALUES (5,'521bfa12-5e3d-45ba-824b-e593b7a89fe8',4,1,1,1,198000.00,'posted','2026-02-14 04:30:00','2026-02-14 04:30:00',NULL,'INV-2026-9041',198000.00,0.00,0.00);
INSERT INTO `sales` (`id`, `reference`, `branch_id`, `inventory_location_id`, `customer_id`, `created_by`, `total`, `status`, `created_at`, `updated_at`, `trip_id`, `document_number`, `subtotal`, `discount_total`, `tax_total`) VALUES (6,'a1398df5-b3cd-4dbe-bf3f-544b1b0e1c85',4,1,2,1,169500.00,'posted','2026-03-01 04:30:00','2026-03-01 04:30:00',NULL,'INV-2026-9039',169500.00,0.00,0.00);
INSERT INTO `sales` (`id`, `reference`, `branch_id`, `inventory_location_id`, `customer_id`, `created_by`, `total`, `status`, `created_at`, `updated_at`, `trip_id`, `document_number`, `subtotal`, `discount_total`, `tax_total`) VALUES (7,'d93168bc-7095-4775-aae9-8679e62bd71d',4,1,3,1,198000.00,'posted','2025-11-15 04:30:00','2025-11-15 04:30:00',NULL,'INV-2025-8120',198000.00,0.00,0.00);
INSERT INTO `sales` (`id`, `reference`, `branch_id`, `inventory_location_id`, `customer_id`, `created_by`, `total`, `status`, `created_at`, `updated_at`, `trip_id`, `document_number`, `subtotal`, `discount_total`, `tax_total`) VALUES (8,'55ca8518-f663-4c65-9c4f-c8859812025d',4,1,4,1,169500.00,'posted','2024-04-19 04:30:00','2024-04-19 04:30:00',NULL,'INV-2024-4190',169500.00,0.00,0.00);

-- Table: `sale_items`
TRUNCATE TABLE `sale_items`;
INSERT INTO `sale_items` (`id`, `sale_id`, `product_id`, `quantity`, `unit_price`, `line_total`, `created_at`, `updated_at`, `unit_cost`, `discount`, `tax`, `tax_rate`, `pricing_snapshot`, `tracking`) VALUES (4,4,1,1.000,198000.00,198000.00,'2026-10-31 12:05:37','2026-10-31 12:05:37',165000.000000,0.00,0.00,0.0000,'{\"gross\":\"198000.00\",\"tax_inclusive\":false,\"tax_id\":null,\"discount_percent\":\"0.0000\",\"promotion_id\":null}','{\"serials\":[\"SN-SAM-994821\"]}');
INSERT INTO `sale_items` (`id`, `sale_id`, `product_id`, `quantity`, `unit_price`, `line_total`, `created_at`, `updated_at`, `unit_cost`, `discount`, `tax`, `tax_rate`, `pricing_snapshot`, `tracking`) VALUES (5,5,1,1.000,198000.00,198000.00,'2026-10-31 12:17:06','2026-10-31 12:17:06',0.000000,0.00,0.00,0.0000,'{\"cost_price\":\"165000.00\",\"cash_price\":\"198000.00\"}','{\"serials\":[\"SN-SAM-994821\"]}');
INSERT INTO `sale_items` (`id`, `sale_id`, `product_id`, `quantity`, `unit_price`, `line_total`, `created_at`, `updated_at`, `unit_cost`, `discount`, `tax`, `tax_rate`, `pricing_snapshot`, `tracking`) VALUES (6,6,2,1.000,169500.00,169500.00,'2026-10-31 12:17:06','2026-10-31 12:17:06',0.000000,0.00,0.00,0.0000,'{\"cost_price\":\"142000.00\",\"cash_price\":\"169500.00\"}','{\"serials\":[\"SN-LG-881920\"]}');
INSERT INTO `sale_items` (`id`, `sale_id`, `product_id`, `quantity`, `unit_price`, `line_total`, `created_at`, `updated_at`, `unit_cost`, `discount`, `tax`, `tax_rate`, `pricing_snapshot`, `tracking`) VALUES (7,7,1,1.000,198000.00,198000.00,'2026-10-31 12:17:06','2026-10-31 12:17:06',0.000000,0.00,0.00,0.0000,'{\"cost_price\":\"165000.00\",\"cash_price\":\"198000.00\"}','{\"serials\":[\"SN-SNG-773419\"]}');
INSERT INTO `sale_items` (`id`, `sale_id`, `product_id`, `quantity`, `unit_price`, `line_total`, `created_at`, `updated_at`, `unit_cost`, `discount`, `tax`, `tax_rate`, `pricing_snapshot`, `tracking`) VALUES (8,8,2,1.000,169500.00,169500.00,'2026-10-31 12:17:07','2026-10-31 12:17:07',0.000000,0.00,0.00,0.0000,'{\"cost_price\":\"142000.00\",\"cash_price\":\"169500.00\"}','{\"serials\":[\"SN-SNY-661902\"]}');

-- Table: `sale_payments`
TRUNCATE TABLE `sale_payments`;
INSERT INTO `sale_payments` (`id`, `sale_id`, `amount`, `method`, `external_reference`, `created_at`, `updated_at`) VALUES (1,4,198000.00,'cash',NULL,'2026-10-31 12:05:37','2026-10-31 12:05:37');
INSERT INTO `sale_payments` (`id`, `sale_id`, `amount`, `method`, `external_reference`, `created_at`, `updated_at`) VALUES (2,5,198000.00,'cash',NULL,'2026-10-31 12:17:06','2026-10-31 12:17:06');
INSERT INTO `sale_payments` (`id`, `sale_id`, `amount`, `method`, `external_reference`, `created_at`, `updated_at`) VALUES (3,6,169500.00,'cash',NULL,'2026-10-31 12:17:06','2026-10-31 12:17:06');
INSERT INTO `sale_payments` (`id`, `sale_id`, `amount`, `method`, `external_reference`, `created_at`, `updated_at`) VALUES (4,7,198000.00,'cash',NULL,'2026-10-31 12:17:06','2026-10-31 12:17:06');
INSERT INTO `sale_payments` (`id`, `sale_id`, `amount`, `method`, `external_reference`, `created_at`, `updated_at`) VALUES (5,8,169500.00,'cash',NULL,'2026-10-31 12:17:07','2026-10-31 12:17:07');

-- ------------------------------------------------------------
-- SECTION: 8. Equipment Warranties, Claims & Lifecycle Event Trails
-- ------------------------------------------------------------

-- Table: `warranties`
TRUNCATE TABLE `warranties`;
INSERT INTO `warranties` (`id`, `sale_item_id`, `serial_number`, `starts_on`, `ends_on`, `terms`, `created_at`, `updated_at`) VALUES (1,5,'SN-SAM-994821','2026-02-14','2028-02-14','Full manufacturer warranty starting from customer invoice date. Power surge protection required.','2026-02-14 04:45:00','2026-02-14 04:45:00');
INSERT INTO `warranties` (`id`, `sale_item_id`, `serial_number`, `starts_on`, `ends_on`, `terms`, `created_at`, `updated_at`) VALUES (2,6,'SN-LG-881920','2026-03-01','2031-03-01','5-Year extended parts warranty on Smart Inverter compressor; 2 years full unit starting on delivery.','2026-03-01 04:45:00','2026-03-01 04:45:00');
INSERT INTO `warranties` (`id`, `sale_item_id`, `serial_number`, `starts_on`, `ends_on`, `terms`, `created_at`, `updated_at`) VALUES (3,7,'SN-SNG-773419','2025-11-15','2026-11-15','1-Year comprehensive parts & labor warranty; 10 years on Direct Drive motor.','2025-11-15 04:45:00','2025-11-15 04:45:00');
INSERT INTO `warranties` (`id`, `sale_item_id`, `serial_number`, `starts_on`, `ends_on`, `terms`, `created_at`, `updated_at`) VALUES (4,8,'SN-SNY-661902','2024-04-19','2025-04-19','Original customer 12-month guarantee elapsed. Eligible for chargeable workshop service.','2024-04-19 04:45:00','2024-04-19 04:45:00');

-- Table: `warranty_claims`
TRUNCATE TABLE `warranty_claims`;
INSERT INTO `warranty_claims` (`id`, `reference`, `warranty_id`, `created_by`, `complaint`, `status`, `created_at`, `updated_at`) VALUES (1,'f21798be-3712-4230-833d-f010fa7bacef',2,1,'Intermittent cooling issue after power outage. Compressor ticking sound noticed.','inspecting','2026-10-29 12:17:06','2026-10-30 12:17:06');

-- Table: `warranty_events`
TRUNCATE TABLE `warranty_events`;
INSERT INTO `warranty_events` (`id`, `warranty_claim_id`, `actor_id`, `status`, `note`, `created_at`) VALUES (1,1,1,'inspecting','Technician assigned for on-site diagnostic inspection.','2026-10-30 12:17:06');

-- ------------------------------------------------------------
-- SECTION: 9. Workshop Service Jobs & Hardware Repair Records
-- ------------------------------------------------------------

-- Table: `service_records`
TRUNCATE TABLE `service_records`;
INSERT INTO `service_records` (`id`, `service_job_number`, `warranty_claim_number`, `warranty_number`, `customer_id`, `customer_name`, `customer_phone`, `customer_nic`, `customer_address`, `product_id`, `product_name`, `brand_name`, `sku`, `serial_number`, `branch_name`, `service_type`, `service_location`, `workshop_bay`, `technician`, `technician_phone`, `service_date`, `completed_date`, `customer_reported_issue`, `diagnostic_findings`, `action_taken`, `resolution`, `parts_replaced`, `labor_cost`, `parts_total_cost`, `discount_amount`, `net_total_cost`, `billing_type`, `payment_status`, `status`, `warranty_extended_months`, `created_at`, `updated_at`) VALUES (1,'SRV-2026-0089','CLM-2026-0042','WAR-2026-0082',1,'Fathima Rizna','071 890 2341','199554302144','No. 88, Temple Road, Kandy',2,'LG Inverter Linear Refrigerator 260L','LG','LG-REF-260L-INV','SN-LG-881920','Kandy Central Branch','part_replacement','in_house_workshop','Kandy Central In-House Workshop Bay 2','Niroshan Perera (Lead Technician)','077 341 8890','2026-10-14','2026-10-15','Excessive frost buildup in bottom freezer compartment with periodic ticking noise from rear sensor','Defrost bi-metal thermostat sensor failure (open circuit); defrost heating element fully functional.','Replaced defrost bi-metal thermostat sensor and recharged R600a refrigerant gas to 55g factory specification. Calibrated automatic defrost timer.','Replaced defrost bi-metal thermostat and recharged R600a refrigerant gas to 55g specification. Bench tested 24h at -18°C.','[{\"id\":\"P-1\",\"part_name\":\"LG OEM Defrost Thermostat Sensor\",\"part_code\":\"6615JB2005H\",\"quantity\":1,\"unit_cost\":4500,\"total_cost\":4500},{\"id\":\"P-2\",\"part_name\":\"R600a Refrigerant Gas Recharge 55g\",\"part_code\":\"GAS-R600A-55G\",\"quantity\":1,\"unit_cost\":2500,\"total_cost\":2500}]',3500.00,7000.00,0.00,10500.00,'free_under_warranty','settled','completed',6,'2026-10-31 11:51:27','2026-10-31 11:51:27');
INSERT INTO `service_records` (`id`, `service_job_number`, `warranty_claim_number`, `warranty_number`, `customer_id`, `customer_name`, `customer_phone`, `customer_nic`, `customer_address`, `product_id`, `product_name`, `brand_name`, `sku`, `serial_number`, `branch_name`, `service_type`, `service_location`, `workshop_bay`, `technician`, `technician_phone`, `service_date`, `completed_date`, `customer_reported_issue`, `diagnostic_findings`, `action_taken`, `resolution`, `parts_replaced`, `labor_cost`, `parts_total_cost`, `discount_amount`, `net_total_cost`, `billing_type`, `payment_status`, `status`, `warranty_extended_months`, `created_at`, `updated_at`) VALUES (2,'SRV-2026-0090','CLM-2026-0041','WAR-2026-0081',1,'Kavinda Perera','077 452 8910','198921503418','No. 12/B, Flower Road, Colombo 07',1,'Samsung 55\" Crystal 4K UHD Smart TV','Samsung','SAM-TV-55C700','SN-SAM-994821','Colombo Main Hub','repair','in_house_workshop','Main Electronics Bay 1','Sunil Shantha (Audio/Video Specialist)','071 884 9912','2026-10-18',NULL,'Horizontal jitter line across lower third of display panel on cold boot','Oxidized T-Con board ribbon cable contacts and cold solder joint on timing controller SMD capacitor C104.','Cleaned gold fingers on twin FFC ribbon cables with deoxidizer solution and reflowed micro-soldering on SMD cap C104.','Signal transmission stabilized. Color bar sweep and 4K 60fps video test running for thermal burn-in inspection.','[{\"id\":\"P-3\",\"part_name\":\"High-Speed T-Con FFC Ribbon Cable 68-pin Pair\",\"part_code\":\"BN96-45924A\",\"quantity\":1,\"unit_cost\":3800,\"total_cost\":3800}]',4500.00,3800.00,500.00,7800.00,'free_under_warranty','settled','in_progress',3,'2026-10-31 11:51:27','2026-10-31 11:51:27');

-- ============================================================
SET FOREIGN_KEY_CHECKS = 1;
-- End of Seed Script (All tables populated successfully)
-- ============================================================
