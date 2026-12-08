-- Run once in phpMyAdmin before deploying President and Vice President roles.
ALTER TABLE users
    MODIFY role ENUM('Super Admin', 'President', 'Vice President', 'Admin', 'Staff') NOT NULL DEFAULT 'Staff';
