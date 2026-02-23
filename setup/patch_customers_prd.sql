-- PRD 5.1 Customers: add customer_name, gst_no, status
-- Run once in phpMyAdmin or: mysql -u root matru_krupa_erp < setup/patch_customers_prd.sql
-- If you get "Duplicate column" error, the patch was already applied.

ALTER TABLE `customers` ADD COLUMN `customer_name` VARCHAR(100) NULL AFTER `id`;
ALTER TABLE `customers` ADD COLUMN `gst_no` VARCHAR(20) NULL AFTER `address`;
ALTER TABLE `customers` ADD COLUMN `status` ENUM('Active','Inactive') DEFAULT 'Active' AFTER `gst_no`;
