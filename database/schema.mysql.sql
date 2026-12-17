CREATE TABLE IF NOT EXISTS branches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    address TEXT NULL,
    timezone VARCHAR(80) NOT NULL DEFAULT 'Asia/Manila',
    phone VARCHAR(64) NULL,
    active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(32) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS services (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    description TEXT NULL,
    duration_minutes INT NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    sample_image VARCHAR(512) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS barbers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(190) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_barbers_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_barbers_branch FOREIGN KEY (branch_id) REFERENCES branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS barber_services (
    barber_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (barber_id, service_id),
    CONSTRAINT fk_barber_services_barber FOREIGN KEY (barber_id) REFERENCES barbers(id),
    CONSTRAINT fk_barber_services_service FOREIGN KEY (service_id) REFERENCES services(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS business_hours (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id BIGINT UNSIGNED NOT NULL,
    weekday TINYINT UNSIGNED NOT NULL,
    opens_at TIME NULL,
    closes_at TIME NULL,
    closed TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_business_hours_day (branch_id, weekday),
    CONSTRAINT fk_hours_branch FOREIGN KEY (branch_id) REFERENCES branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS appointments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_reference VARCHAR(24) NOT NULL UNIQUE,
    manage_token_hash CHAR(64) NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    barber_id BIGINT UNSIGNED NULL,
    customer_name VARCHAR(190) NOT NULL,
    phone VARCHAR(64) NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    appointment_date DATE NOT NULL,
    starts_at TIME NOT NULL,
    ends_at TIME NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'confirmed',
    created_at DATETIME NOT NULL,
    KEY idx_appointments_slot (barber_id, appointment_date, starts_at, status),
    KEY idx_appointments_manage_token (manage_token_hash),
    CONSTRAINT fk_appointments_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
    CONSTRAINT fk_appointments_barber FOREIGN KEY (barber_id) REFERENCES barbers(id),
    CONSTRAINT fk_appointments_service FOREIGN KEY (service_id) REFERENCES services(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS queue_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_reference VARCHAR(24) NOT NULL UNIQUE,
    manage_token_hash CHAR(64) NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    queue_date DATE NOT NULL,
    queue_number INT UNSIGNED NOT NULL,
    barber_id BIGINT UNSIGNED NULL,
    customer_name VARCHAR(190) NOT NULL,
    phone VARCHAR(64) NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'waiting',
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_queue_number (branch_id, queue_date, queue_number),
    KEY idx_queue_manage_token (manage_token_hash),
    CONSTRAINT fk_queue_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
    CONSTRAINT fk_queue_barber FOREIGN KEY (barber_id) REFERENCES barbers(id),
    CONSTRAINT fk_queue_service FOREIGN KEY (service_id) REFERENCES services(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS access_points (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id BIGINT UNSIGNED NOT NULL,
    type VARCHAR(16) NOT NULL DEFAULT 'QR',
    label VARCHAR(190) NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    active TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_access_branch FOREIGN KEY (branch_id) REFERENCES branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    action VARCHAR(190) NOT NULL,
    entity_type VARCHAR(100) NULL,
    entity_id BIGINT UNSIGNED NULL,
    metadata JSON NULL,
    created_at DATETIME NOT NULL,
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS settings (
    `key` VARCHAR(100) PRIMARY KEY,
    `value` TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS push_subscriptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    appointment_id BIGINT UNSIGNED NULL,
    queue_id BIGINT UNSIGNED NULL,
    endpoint_ciphertext TEXT NOT NULL,
    p256dh_ciphertext TEXT NOT NULL,
    auth_ciphertext TEXT NOT NULL,
    scope_hash CHAR(64) NOT NULL,
    subscription_hash CHAR(64) NOT NULL,
    device_label VARCHAR(120) NULL,
    browser_info VARCHAR(255) NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    last_used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_push_scope_endpoint (scope_hash, subscription_hash),
    KEY idx_push_subscriptions_appointment (appointment_id, status),
    KEY idx_push_subscriptions_queue (queue_id, status),
    KEY idx_push_subscriptions_status (status),
    CONSTRAINT fk_push_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    CONSTRAINT fk_push_queue FOREIGN KEY (queue_id) REFERENCES queue_entries(id) ON DELETE CASCADE,
    CONSTRAINT chk_push_owner CHECK ((appointment_id IS NOT NULL AND queue_id IS NULL) OR (appointment_id IS NULL AND queue_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS push_notification_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    appointment_id BIGINT UNSIGNED NULL,
    queue_id BIGINT UNSIGNED NULL,
    subscription_id BIGINT UNSIGNED NULL,
    notification_type VARCHAR(64) NOT NULL,
    title VARCHAR(190) NOT NULL,
    message VARCHAR(500) NOT NULL,
    delivery_status VARCHAR(16) NOT NULL DEFAULT 'pending',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    scheduled_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    error_message VARCHAR(500) NULL,
    idempotency_key VARCHAR(255) NOT NULL UNIQUE,
    locked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_push_logs_due (delivery_status, scheduled_at),
    KEY idx_push_logs_appointment (appointment_id, scheduled_at),
    KEY idx_push_logs_queue (queue_id, scheduled_at),
    CONSTRAINT fk_push_log_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
    CONSTRAINT fk_push_log_queue FOREIGN KEY (queue_id) REFERENCES queue_entries(id) ON DELETE SET NULL,
    CONSTRAINT fk_push_log_subscription FOREIGN KEY (subscription_id) REFERENCES push_subscriptions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS notification_preferences (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    appointment_id BIGINT UNSIGNED NULL UNIQUE,
    queue_id BIGINT UNSIGNED NULL UNIQUE,
    web_push_enabled TINYINT(1) NOT NULL DEFAULT 0,
    sms_enabled TINYINT(1) NOT NULL DEFAULT 0,
    consent_timestamp DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_notification_pref_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    CONSTRAINT fk_notification_pref_queue FOREIGN KEY (queue_id) REFERENCES queue_entries(id) ON DELETE CASCADE,
    CONSTRAINT chk_notification_pref_owner CHECK ((appointment_id IS NOT NULL AND queue_id IS NULL) OR (appointment_id IS NULL AND queue_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS notification_rate_limits (
    action VARCHAR(64) NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    window_start BIGINT NOT NULL,
    request_count INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (action, ip_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
