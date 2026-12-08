-- Run once in phpMyAdmin before deploying the Admin-to-Committees role rename.
-- Existing Admin accounts become Committees and retain their management permissions.
ALTER TABLE users
    MODIFY role ENUM('Super Admin', 'President', 'Vice President', 'Admin', 'Committees', 'Staff') NOT NULL DEFAULT 'Staff';

UPDATE users
SET role = 'Committees'
WHERE role = 'Admin';

ALTER TABLE users
    MODIFY role ENUM('Super Admin', 'President', 'Vice President', 'Committees', 'Staff') NOT NULL DEFAULT 'Staff';
