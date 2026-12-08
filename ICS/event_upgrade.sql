-- Select the existing application database in phpMyAdmin, then import this file.
-- Safe to run more than once; creates event tables and adds approval fields when needed.

CREATE TABLE IF NOT EXISTS events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    image_path VARCHAR(255) NULL,
    event_date DATE NOT NULL,
    event_time TIME NULL,
    location VARCHAR(150) NOT NULL,
    slot_limit INT UNSIGNED NOT NULL,
    registration_open TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_events_date_open (event_date, registration_open)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS event_registrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    event_id INT NOT NULL,
    member_id INT NOT NULL,
    registered_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    approval_status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    checked_in_at DATETIME NULL,
    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
    FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    UNIQUE KEY unique_event_member (event_id, member_id),
    INDEX idx_event_checkin (event_id, checked_in_at),
    INDEX idx_event_approval (event_id, approval_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @approval_status_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'event_registrations'
      AND COLUMN_NAME = 'approval_status'
);
SET @approval_status_migration = IF(
    @approval_status_exists = 0,
    'ALTER TABLE event_registrations ADD COLUMN approval_status ENUM(''Pending'', ''Approved'', ''Rejected'') NOT NULL DEFAULT ''Approved'' AFTER registered_at',
    'SELECT 1'
);
PREPARE approval_status_statement FROM @approval_status_migration;
EXECUTE approval_status_statement;
DEALLOCATE PREPARE approval_status_statement;

ALTER TABLE event_registrations
    MODIFY COLUMN approval_status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending';

SET @approval_index_exists = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'event_registrations'
      AND INDEX_NAME = 'idx_event_approval'
);
SET @approval_index_migration = IF(
    @approval_index_exists = 0,
    'CREATE INDEX idx_event_approval ON event_registrations (event_id, approval_status)',
    'SELECT 1'
);
PREPARE approval_index_statement FROM @approval_index_migration;
EXECUTE approval_index_statement;
DEALLOCATE PREPARE approval_index_statement;
