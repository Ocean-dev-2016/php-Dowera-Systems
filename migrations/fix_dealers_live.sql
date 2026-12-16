-- =============================================
-- Database Migration: Fix Dealers Table for Live Server
-- Run this SQL on your Live database
-- =============================================

-- Add missing columns to dealers table
ALTER TABLE dealers ADD COLUMN IF NOT EXISTS country VARCHAR(100) NULL;
ALTER TABLE dealers ADD COLUMN IF NOT EXISTS country_id INT(11) NULL;
ALTER TABLE dealers ADD COLUMN IF NOT EXISTS state_id INT(11) NULL;
ALTER TABLE dealers ADD COLUMN IF NOT EXISTS city_id INT(11) NULL;

-- =============================================
-- Also check other tables that might be missing columns
-- =============================================


-- Check and add to architects table
-- (Run manually if needed - uncomment below)
-- ALTER TABLE architects ADD COLUMN IF NOT EXISTS country VARCHAR(100) NULL;
-- ALTER TABLE architects ADD COLUMN IF NOT EXISTS country_id INT(11) NULL;
-- ALTER TABLE architects ADD COLUMN IF NOT EXISTS state_id INT(11) NULL;
-- ALTER TABLE architects ADD COLUMN IF NOT EXISTS city_id INT(11) NULL;

-- Check and add to customers table
-- ALTER TABLE customers ADD COLUMN IF NOT EXISTS country VARCHAR(100) NULL;
-- ALTER TABLE customers ADD COLUMN IF NOT EXISTS country_id INT(11) NULL;
-- ALTER TABLE customers ADD COLUMN IF NOT EXISTS state_id INT(11) NULL;
-- ALTER TABLE customers ADD COLUMN IF NOT EXISTS city_id INT(11) NULL;

-- =============================================
-- Check and add to inquiries table
-- =============================================
-- These should already exist but just in case:

ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS lost_reason TEXT NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_customer_name VARCHAR(150) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_contact_person VARCHAR(120) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_mobile VARCHAR(20) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_alt_mobile VARCHAR(20) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_email VARCHAR(120) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_address TEXT NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_country_id INT(11) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_state_id INT(11) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_city_id INT(11) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS basic_pincode VARCHAR(10) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS site_type_id INT(11) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS budget DECIMAL(12,2) NULL;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS notes TEXT NULL;

-- =============================================
-- Create master tables if they don't exist
-- =============================================

CREATE TABLE IF NOT EXISTS `countries` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `country_name` varchar(100) NOT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `country_name` (`country_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `states` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `country_id` int(11) NOT NULL,
    `state_name` varchar(120) NOT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `country_state` (`country_id`,`state_name`),
    FOREIGN KEY (`country_id`) REFERENCES `countries`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cities` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `state_id` int(11) NOT NULL,
    `city_name` varchar(120) NOT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `state_city` (`state_id`,`city_name`),
    FOREIGN KEY (`state_id`) REFERENCES `states`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `site_types` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `site_type_name` varchar(100) NOT NULL,
    `description` text DEFAULT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `inquiry_statuses` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `type` enum('Inquiry','Followup') NOT NULL DEFAULT 'Inquiry',
    `status_name` varchar(100) NOT NULL,
    `display_order` int(11) DEFAULT 1,
    `color1` varchar(20) DEFAULT '#3b82f6',
    `color2` varchar(20) DEFAULT '#1d4ed8',
    `text_color` varchar(20) DEFAULT '#ffffff',
    `is_default` tinyint(1) DEFAULT 0,
    `is_active` tinyint(1) DEFAULT 1,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
