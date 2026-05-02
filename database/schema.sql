CREATE DATABASE IF NOT EXISTS notify_system
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE notify_system;

CREATE TABLE IF NOT EXISTS students (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admission_no VARCHAR(30) NOT NULL UNIQUE,
    student_name VARCHAR(120) NOT NULL,
    father_name VARCHAR(120) NOT NULL DEFAULT '',
    student_class VARCHAR(60) NOT NULL,
    parent_phone_number VARCHAR(30) NOT NULL,
    attendance_days TINYINT UNSIGNED NOT NULL DEFAULT 0,
    attendance_percentage DECIMAL(5,2) DEFAULT 0.00,
    progress_level ENUM('poor', 'good', 'best', 'excellent') NOT NULL DEFAULT 'good',
    math_score DECIMAL(5,2) DEFAULT 0.00,
    science_score DECIMAL(5,2) DEFAULT 0.00,
    english_score DECIMAL(5,2) DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sms_templates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    template_key VARCHAR(80) NOT NULL UNIQUE,
    template_name VARCHAR(120) NOT NULL,
    notification_type VARCHAR(60) NOT NULL,
    message_body TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sms_dispatch_jobs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    notification_type VARCHAR(60) NOT NULL,
    class_name VARCHAR(60) NOT NULL,
    template_body TEXT NOT NULL,
    total_students INT UNSIGNED NOT NULL DEFAULT 0,
    processed_count INT UNSIGNED NOT NULL DEFAULT 0,
    sent_count INT UNSIGNED NOT NULL DEFAULT 0,
    failed_count INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('queued', 'processing', 'completed', 'completed_with_errors', 'failed', 'cancelled') NOT NULL DEFAULT 'queued',
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sms_dispatch_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    student_name VARCHAR(120) NOT NULL,
    phone_number VARCHAR(30) NOT NULL,
    message_body TEXT NOT NULL,
    status ENUM('pending', 'sending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    http_code SMALLINT UNSIGNED NULL,
    gateway_response TEXT NULL,
    last_error TEXT NULL,
    attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
    processed_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_dispatch_items_job FOREIGN KEY (job_id) REFERENCES sms_dispatch_jobs(id) ON DELETE CASCADE,
    CONSTRAINT fk_dispatch_items_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    INDEX idx_dispatch_items_job_status (job_id, status),
    INDEX idx_dispatch_items_student (student_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sms_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_id INT UNSIGNED NULL,
    dispatch_item_id INT UNSIGNED NULL,
    student_id INT UNSIGNED NOT NULL,
    student_name VARCHAR(120) NOT NULL,
    phone_number VARCHAR(30) NOT NULL,
    message_body TEXT NOT NULL,
    status ENUM('Sent', 'Failed') NOT NULL,
    http_code SMALLINT UNSIGNED NULL,
    gateway_response TEXT NULL,
    error_message TEXT NULL,
    `timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_sms_logs_job FOREIGN KEY (job_id) REFERENCES sms_dispatch_jobs(id) ON DELETE SET NULL,
    CONSTRAINT fk_sms_logs_item FOREIGN KEY (dispatch_item_id) REFERENCES sms_dispatch_items(id) ON DELETE SET NULL,
    CONSTRAINT fk_sms_logs_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    INDEX idx_sms_logs_student (student_id),
    INDEX idx_sms_logs_timestamp (`timestamp`)
) ENGINE=InnoDB;

INSERT INTO sms_templates (template_key, template_name, notification_type, message_body, is_active)
VALUES
    (
        'attendance_alert',
        'Attendance Alert',
        'attendance',
        'محترم والدين، {student_name} ڪلاس {student_class} ۾ {attendance_total_days} ڪم وارن ڏينهن مان {attendance_days} ڏينهن حاضر رهيو/رهي. ڪارڪردگي: {progress_sindhi}.',
        1
    ),
    (
        'result_update',
        'Result Update',
        'results',
        'Dear Parent, {student_name} scored Math {math_score}, Science {science_score}, and English {english_score}.',
        1
    )
ON DUPLICATE KEY UPDATE
    template_name = VALUES(template_name),
    notification_type = VALUES(notification_type),
    message_body = VALUES(message_body),
    is_active = VALUES(is_active);

INSERT INTO students (
    admission_no,
    student_name,
    father_name,
    student_class,
    parent_phone_number,
    attendance_days,
    attendance_percentage,
    progress_level,
    math_score,
    science_score,
    english_score
)
VALUES
    ('NIN-001', 'Ali Raza', 'Raza Ahmed', 'Ninth Class', '+923001112223', 18, 94.74, 'best', 85.00, 81.00, 88.00),
    ('NIN-002', 'Sara Khan', 'Khalid Khan', 'Ninth Class', '+923004445556', 17, 89.47, 'excellent', 91.00, 86.00, 90.00),
    ('TEN-001', 'Bilal Ahmed', 'Ahmed Ali', 'Tenth Class', '+923007778889', 19, 100.00, 'good', 78.00, 83.00, 80.00),
    ('TEN-002', 'Ayesha Noor', 'Noor Hassan', 'Tenth Class', '+923009990001', 17, 89.47, 'excellent', 94.00, 92.00, 89.00)
ON DUPLICATE KEY UPDATE
    student_name = VALUES(student_name),
    father_name = VALUES(father_name),
    student_class = VALUES(student_class),
    parent_phone_number = VALUES(parent_phone_number),
    attendance_days = VALUES(attendance_days),
    attendance_percentage = VALUES(attendance_percentage),
    progress_level = VALUES(progress_level),
    math_score = VALUES(math_score),
    science_score = VALUES(science_score),
    english_score = VALUES(english_score);
