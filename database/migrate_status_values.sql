-- MedCore upgrade for MySQL databases created before December 2026.
-- Adds the account and status values the app already uses. Safe to run more than once.
-- Run:  mysql -u root medcore < database/migrate_status_values.sql

ALTER TABLE `users`
  MODIFY COLUMN `role` ENUM('PATIENT','DOCTOR','HOSPITAL_ADMIN','SYSTEM_ADMIN','LABORATORY') NOT NULL;

ALTER TABLE `laboratories`
  MODIFY COLUMN `verification_status` ENUM('PENDING','VERIFIED','REJECTED','SUSPENDED') NOT NULL DEFAULT 'PENDING';

ALTER TABLE `hospital_laboratories`
  MODIFY COLUMN `status` ENUM('PENDING','APPROVED','REJECTED','SUSPENDED','REMOVED') NOT NULL DEFAULT 'PENDING';
