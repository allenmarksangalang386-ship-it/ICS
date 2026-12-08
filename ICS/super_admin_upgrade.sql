-- Run once in phpMyAdmin for an existing installation.
-- The existing account "len" becomes the single Super Admin.
UPDATE users SET role = 'Staff' WHERE role IS NULL;

ALTER TABLE users
    MODIFY role ENUM('Super Admin', 'Admin', 'Staff') NOT NULL DEFAULT 'Staff';

UPDATE users SET role = 'Admin' WHERE role = 'Super Admin';
UPDATE users SET role = 'Super Admin' WHERE username = 'len';

-- Verify this returns exactly one row before using account management.
SELECT id, username, role FROM users WHERE role = 'Super Admin';
