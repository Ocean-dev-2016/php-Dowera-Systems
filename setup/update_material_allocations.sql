-- Add order_item_id column to material_allocations table
ALTER TABLE material_allocations 
ADD COLUMN order_item_id INT NULL AFTER allocation_date;

-- Update existing records if needed (optional - adjust based on your data)
-- You may need to manually link existing allocations to order_items
