-- Migration 018: Add role column to admins table and seed super_admin
ALTER TABLE `admins` 
ADD COLUMN `role` ENUM('super_admin', 'sub_admin') NOT NULL DEFAULT 'sub_admin' AFTER `email`;

-- Ensure master administrator is super_admin
UPDATE `admins` SET `role` = 'super_admin' WHERE `id` = 1 OR `email` = 'taruun93@gmail.com';

