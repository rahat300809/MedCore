-- Time measurements for the live serial and lab progress (MySQL).
-- The app adds these columns by itself on first use; run this only if its database user may not ALTER tables.
ALTER TABLE `appointments`
  ADD COLUMN `checked_in_at` DATETIME DEFAULT NULL,
  ADD COLUMN `called_at` DATETIME DEFAULT NULL,
  ADD COLUMN `completed_at` DATETIME DEFAULT NULL;
ALTER TABLE `prescription_lab_orders`
  ADD COLUMN `lab_checked_in_at` DATETIME DEFAULT NULL,
  ADD COLUMN `completed_at` DATETIME DEFAULT NULL;
