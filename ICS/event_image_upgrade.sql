-- Select the existing application database in phpMyAdmin, then import this file.
-- Safe to run more than once.

SET @event_image_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'events'
      AND COLUMN_NAME = 'image_path'
);
SET @event_image_migration = IF(
    @event_image_exists = 0,
    'ALTER TABLE events ADD COLUMN image_path VARCHAR(255) NULL AFTER description',
    'SELECT 1'
);
PREPARE event_image_statement FROM @event_image_migration;
EXECUTE event_image_statement;
DEALLOCATE PREPARE event_image_statement;
