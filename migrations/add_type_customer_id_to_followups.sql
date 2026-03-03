-- Migration: Add type and customer_id columns to followups table
-- Date: 2026-03-03

USE dowera_crm;

-- Add type column (default to 'inquiry' for existing records)
ALTER TABLE followups
ADD COLUMN type ENUM('inquiry', 'customer') NOT NULL DEFAULT 'inquiry' AFTER id;

-- Add customer_id column
ALTER TABLE followups
ADD COLUMN customer_id INT(11) NULL DEFAULT NULL AFTER inquiry_id;

-- Add foreign key for customer_id
ALTER TABLE followups
ADD CONSTRAINT fk_followups_customer
FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE;

-- Update existing records to have type='inquiry' explicitly
UPDATE followups SET type = 'inquiry' WHERE inquiry_id IS NOT NULL;

-- Add index for better query performance
CREATE INDEX idx_followups_type ON followups(type);
CREATE INDEX idx_followups_customer_id ON followups(customer_id);

ALTER TABLE `attendance` ADD `attendance_out_date` DATE NULL DEFAULT NULL AFTER `attendance_in_date`;
