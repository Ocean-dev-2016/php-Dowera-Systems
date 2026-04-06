-- Run this SQL on your live database to add the necessary columns for inquiries
ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `client_name` VARCHAR(255) NULL AFTER `lost_reason`;
ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `client_mobile_no` VARCHAR(20) NULL AFTER `client_name`;
ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `client_contact_person` VARCHAR(255) NULL AFTER `client_mobile_no`;
ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `client_contact_person_mobile_no` VARCHAR(20) NULL AFTER `client_contact_person`;

-- Ensure lead_type can be NULL for direct inquiries if needed
ALTER TABLE `inquiries` MODIFY `lead_type` VARCHAR(20) NULL DEFAULT NULL;

-- If you are missing other basic columns from previous updates, you can run these:
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `basic_customer_name` VARCHAR(150) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `basic_contact_person` VARCHAR(120) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `basic_mobile` VARCHAR(20) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `basic_address` TEXT NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `basic_city_id` INT(11) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `basic_state_id` INT(11) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `basic_country_id` INT(11) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `basic_pincode` VARCHAR(10) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `site_type_id` INT(11) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `budget` DECIMAL(12,2) NULL;
-- ALTER TABLE `inquiries` ADD COLUMN IF NOT EXISTS `notes` TEXT NULL;
