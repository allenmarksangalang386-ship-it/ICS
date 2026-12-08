-- Run once in phpMyAdmin before deploying the two-password login update.
ALTER TABLE users
    ADD COLUMN super_admin_password_hash VARCHAR(255) NULL AFTER password,
    ADD COLUMN super_admin_failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER super_admin_password_hash,
    ADD COLUMN super_admin_locked_until DATETIME NULL AFTER super_admin_failed_attempts;
