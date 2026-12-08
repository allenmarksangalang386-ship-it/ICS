-- Select the target database in phpMyAdmin before importing this file.
-- ==========================================
-- TABLE: Users (Para sa Authentication & User Management)
-- ==========================================
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    super_admin_password_hash VARCHAR(255) NULL,
    super_admin_failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    super_admin_locked_until DATETIME NULL,
    full_name VARCHAR(100) NOT NULL,
    role ENUM('Super Admin', 'President', 'Vice President', 'Committees', 'Staff') NOT NULL DEFAULT 'Staff',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ==========================================
-- TABLE: Members (Information Management & QR Code Base)
-- ==========================================
CREATE TABLE IF NOT EXISTS members (
    id INT AUTO_INCREMENT PRIMARY KEY,
    member_code VARCHAR(50) NOT NULL UNIQUE,
    first_name VARCHAR(50) NOT NULL,
    last_name VARCHAR(50) NOT NULL,
    department VARCHAR(100) NOT NULL,
    year_level TINYINT UNSIGNED NULL,
    section CHAR(1) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ==========================================
-- TABLE: Events and member event registration
-- ==========================================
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

-- ==========================================
-- TABLE: Attendance (Transaction Records)
-- ==========================================
CREATE TABLE IF NOT EXISTS attendance (
    id INT AUTO_INCREMENT PRIMARY KEY,
    member_id INT NOT NULL,
    attendance_date DATE NOT NULL,
    status ENUM('Present', 'Late', 'Absent') DEFAULT 'Present',
    time_in TIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    UNIQUE KEY unique_daily_attendance (member_id, attendance_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ==========================================
-- TABLE: Activity Logs (Audit Trail Implementation)
-- ==========================================
CREATE TABLE IF NOT EXISTS activity_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    action VARCHAR(255) NOT NULL,
    details TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ==========================================
-- DEFAULT DATA / SEEDER
-- ==========================================
-- Default Admin User Account
-- Username: admin
-- Password: admin123
INSERT INTO users (username, password, full_name, role) 
VALUES ('admin', '$2y$10$20AEI.Auu3osnL5oC0SAoO21Sj5nxZSc5i8h.1Wpe0EIwbnogr.OO', 'System Administrator', 'Super Admin')
ON DUPLICATE KEY UPDATE id=id;

-- Sample Members (Manga-generate agad ng QR sa system)
INSERT INTO members (member_code, first_name, last_name, department) VALUES
('STU-2026-001', 'Juan', 'Dela Cruz', 'BS Information Technology'),
('STU-2026-002', 'Maria', 'Clara', 'BS Computer Science')
ON DUPLICATE KEY UPDATE id=id;