CREATE TABLE IF NOT EXISTS branches (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, address TEXT, timezone TEXT NOT NULL DEFAULT 'Asia/Manila', phone TEXT, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, role TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS services (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT, duration_minutes INTEGER NOT NULL, price NUMERIC NOT NULL, active INTEGER NOT NULL DEFAULT 1, sample_image TEXT);
CREATE TABLE IF NOT EXISTS barbers (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, branch_id INTEGER NOT NULL, name TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(branch_id) REFERENCES branches(id));
CREATE TABLE IF NOT EXISTS barber_services (barber_id INTEGER NOT NULL, service_id INTEGER NOT NULL, PRIMARY KEY(barber_id, service_id), FOREIGN KEY(barber_id) REFERENCES barbers(id), FOREIGN KEY(service_id) REFERENCES services(id));
CREATE TABLE IF NOT EXISTS business_hours (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER NOT NULL, weekday INTEGER NOT NULL, opens_at TEXT, closes_at TEXT, closed INTEGER NOT NULL DEFAULT 0, UNIQUE(branch_id, weekday));
CREATE TABLE IF NOT EXISTS appointments (id INTEGER PRIMARY KEY AUTOINCREMENT, public_reference TEXT NOT NULL UNIQUE, manage_token_hash TEXT, branch_id INTEGER NOT NULL, barber_id INTEGER, customer_name TEXT NOT NULL, phone TEXT NOT NULL, service_id INTEGER NOT NULL, appointment_date TEXT NOT NULL, starts_at TEXT NOT NULL, ends_at TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'confirmed', created_at TEXT NOT NULL, FOREIGN KEY(branch_id) REFERENCES branches(id), FOREIGN KEY(barber_id) REFERENCES barbers(id), FOREIGN KEY(service_id) REFERENCES services(id));
CREATE INDEX IF NOT EXISTS idx_appointments_slot ON appointments(barber_id, appointment_date, starts_at, status);
CREATE TABLE IF NOT EXISTS queue_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, public_reference TEXT NOT NULL UNIQUE, manage_token_hash TEXT, branch_id INTEGER NOT NULL, queue_date TEXT NOT NULL, queue_number INTEGER NOT NULL, barber_id INTEGER, customer_name TEXT NOT NULL, phone TEXT NOT NULL, service_id INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'waiting', created_at TEXT NOT NULL, UNIQUE(branch_id, queue_date, queue_number));
CREATE TABLE IF NOT EXISTS access_points (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER NOT NULL, type TEXT NOT NULL DEFAULT 'QR', label TEXT NOT NULL, token_hash TEXT NOT NULL UNIQUE, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT NOT NULL, entity_type TEXT, entity_id INTEGER, metadata TEXT, created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS push_subscriptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    appointment_id INTEGER NULL,
    queue_id INTEGER NULL,
    endpoint_ciphertext TEXT NOT NULL,
    p256dh_ciphertext TEXT NOT NULL,
    auth_ciphertext TEXT NOT NULL,
    scope_hash TEXT NOT NULL,
    subscription_hash TEXT NOT NULL,
    device_label TEXT,
    browser_info TEXT,
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','expired','revoked')),
    last_used_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY(queue_id) REFERENCES queue_entries(id) ON DELETE CASCADE,
    CHECK ((appointment_id IS NOT NULL AND queue_id IS NULL) OR (appointment_id IS NULL AND queue_id IS NOT NULL)),
    UNIQUE(scope_hash, subscription_hash)
);
CREATE INDEX IF NOT EXISTS idx_push_subscriptions_appointment ON push_subscriptions(appointment_id, status);
CREATE INDEX IF NOT EXISTS idx_push_subscriptions_queue ON push_subscriptions(queue_id, status);
CREATE INDEX IF NOT EXISTS idx_push_subscriptions_status ON push_subscriptions(status);
CREATE TABLE IF NOT EXISTS push_notification_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    appointment_id INTEGER NULL,
    queue_id INTEGER NULL,
    subscription_id INTEGER NULL,
    notification_type TEXT NOT NULL,
    title TEXT NOT NULL,
    message TEXT NOT NULL,
    delivery_status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    scheduled_at TEXT NOT NULL,
    sent_at TEXT,
    error_message TEXT,
    idempotency_key TEXT NOT NULL UNIQUE,
    locked_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
    FOREIGN KEY(queue_id) REFERENCES queue_entries(id) ON DELETE SET NULL,
    FOREIGN KEY(subscription_id) REFERENCES push_subscriptions(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_push_logs_due ON push_notification_logs(delivery_status, scheduled_at);
CREATE INDEX IF NOT EXISTS idx_push_logs_appointment ON push_notification_logs(appointment_id, scheduled_at);
CREATE INDEX IF NOT EXISTS idx_push_logs_queue ON push_notification_logs(queue_id, scheduled_at);
CREATE TABLE IF NOT EXISTS notification_preferences (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    appointment_id INTEGER NULL UNIQUE,
    queue_id INTEGER NULL UNIQUE,
    web_push_enabled INTEGER NOT NULL DEFAULT 0,
    sms_enabled INTEGER NOT NULL DEFAULT 0,
    consent_timestamp TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY(queue_id) REFERENCES queue_entries(id) ON DELETE CASCADE,
    CHECK ((appointment_id IS NOT NULL AND queue_id IS NULL) OR (appointment_id IS NULL AND queue_id IS NOT NULL))
);
CREATE TABLE IF NOT EXISTS notification_rate_limits (
    action TEXT NOT NULL,
    ip_hash TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    request_count INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY(action, ip_hash)
);
