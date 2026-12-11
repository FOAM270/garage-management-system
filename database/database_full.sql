-- ============================================================================
--  database_full.sql — สร้างฐานข้อมูลทั้งหมดของระบบ "อู่ช่างเบิ้ม" ตั้งแต่ศูนย์
--  ใช้กับ Laragon (MySQL) ที่เพิ่งติดตั้งใหม่ — รันครั้งเดียวจบ
--
--  วิธีรัน: Laragon > Database (HeidiSQL) หรือ phpMyAdmin > แท็บ SQL > วางทั้งไฟล์ > Go
--  ⚠️ ไฟล์นี้ "ลบและสร้างใหม่" ฐานข้อมูล group2 ถ้ามีข้อมูลเก่าอยู่จะหายหมด
--  บัญชีเริ่มต้น: username = admin / password = admin1234  (ระบบบังคับให้ตั้งรหัสผ่านใหม่ทันทีที่ login ครั้งแรก)
-- ============================================================================

DROP DATABASE IF EXISTS group2;
CREATE DATABASE group2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE group2;
SET NAMES utf8mb4;

-- ---------- 1) สิทธิ์ + พนักงาน ----------
CREATE TABLE Role (
    role_id   INT AUTO_INCREMENT PRIMARY KEY,
    role_name VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE users (
    user_id    INT AUTO_INCREMENT PRIMARY KEY,
    username   VARCHAR(50)  NOT NULL UNIQUE,
    password   VARCHAR(255) NOT NULL,              -- เก็บเป็น hash (password_hash)
    name       VARCHAR(255) NOT NULL,
    first_name VARCHAR(100) NULL,
    last_name  VARCHAR(100) NULL,
    phone      VARCHAR(20)  NULL,
    address    TEXT NULL,
    id_card    VARCHAR(255) NULL,                 -- เลขบัตร ปชช. เก็บแบบเข้ารหัส AES-256-GCM (ดู crypto.php)
    photo      VARCHAR(255) NULL,
    is_active  TINYINT(1) NOT NULL DEFAULT 1,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,   -- 1 = ต้องตั้งรหัสผ่านใหม่ตอน login ครั้งถัดไป
    role_id    INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES Role(role_id)
) ENGINE=InnoDB;

-- ---------- 2) ลูกค้า / รถ (ระบบติดตามรถ) ----------
CREATE TABLE customers (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(255) NOT NULL,
    phone      VARCHAR(20)  NOT NULL,
    address    TEXT NULL,
    tax_id     VARCHAR(20) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_customer_phone (phone),
    INDEX idx_customers_name (name)
) ENGINE=InnoDB;

CREATE TABLE vehicles (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    plate_raw        VARCHAR(50) NOT NULL,
    plate_normalized VARCHAR(50) NOT NULL,         -- กุญแจกันทะเบียนซ้ำ
    plate_province   VARCHAR(50) NULL,
    customer_id      INT NULL,
    brand            VARCHAR(100) NULL,
    model_name       VARCHAR(100) NULL,
    model_year       INT NULL,
    color            VARCHAR(50) NULL,
    vin              VARCHAR(50) NULL,
    current_status   VARCHAR(50) NOT NULL DEFAULT 'received',
    progress_percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    received_at      DATETIME NULL,
    due_at           DATETIME NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vehicle_plate (plate_normalized),
    CONSTRAINT fk_vehicle_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
    INDEX idx_vehicles_status (current_status),
    INDEX idx_vehicles_brand (brand)
) ENGINE=InnoDB;

-- ---------- 3) ใบงาน (1 แถว = การเข้ารับบริการ 1 ครั้ง) ----------
CREATE TABLE customer (
    customer_id     INT AUTO_INCREMENT PRIMARY KEY,
    vehicle_id      INT NULL,
    customer_ref_id INT NULL,
    name    VARCHAR(255) NOT NULL,
    phone   VARCHAR(20)  NOT NULL,
    plate   VARCHAR(50)  NOT NULL,
    vin     VARCHAR(50)  NULL,
    address TEXT NULL,
    tax     BIGINT NULL DEFAULT 0,
    status  VARCHAR(30)  NOT NULL DEFAULT 'กำลังซ่อม',
    time_in DATETIME NOT NULL,
    brand   VARCHAR(100) NULL,
    model   INT NULL,
    color   VARCHAR(50)  NULL,
    CONSTRAINT fk_job_vehicle  FOREIGN KEY (vehicle_id)      REFERENCES vehicles(id)  ON DELETE SET NULL,
    CONSTRAINT fk_job_customer FOREIGN KEY (customer_ref_id) REFERENCES customers(id) ON DELETE SET NULL,
    INDEX idx_job_plate_phone (plate, phone),
    INDEX idx_job_status (status),
    INDEX idx_job_vehicle (vehicle_id)
) ENGINE=InnoDB;

-- ---------- 4) สต็อกอะไหล่ + รายการซ่อม + ประวัติปิดงาน ----------
CREATE TABLE parts_stock (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    part_code         VARCHAR(50)  NOT NULL UNIQUE,
    part_name         VARCHAR(255) NOT NULL,
    cost_price        INT NOT NULL DEFAULT 0,
    sell_price        INT NOT NULL DEFAULT 0,
    quantity_in_stock INT NOT NULL DEFAULT 0,
    min_alert         INT NOT NULL DEFAULT 0,
    INDEX idx_parts_name (part_name)
) ENGINE=InnoDB;

CREATE TABLE repair_items (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    item_name   VARCHAR(255) NOT NULL,
    qty         INT NOT NULL DEFAULT 1,
    price       DECIMAL(10,2) NOT NULL DEFAULT 0,
    cost        DECIMAL(10,2) NOT NULL DEFAULT 0,
    is_service  TINYINT(1) NOT NULL DEFAULT 0,
    part_id     INT NULL,
    used_at     DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_items_job  FOREIGN KEY (customer_id) REFERENCES customer(customer_id) ON DELETE CASCADE,
    CONSTRAINT fk_items_part FOREIGN KEY (part_id) REFERENCES parts_stock(id),  -- ห้ามลบอะไหล่ที่ถูกใช้อยู่ (ระบบอาศัยตัวนี้)
    INDEX idx_items_job (customer_id)
) ENGINE=InnoDB;

CREATE TABLE repair_history (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    closed_at    DATETIME NOT NULL,
    plate        VARCHAR(50) NOT NULL,
    total_income DECIMAL(12,2) NOT NULL DEFAULT 0,
    total_cost   DECIMAL(12,2) NOT NULL DEFAULT 0,
    total_profit DECIMAL(12,2) NOT NULL DEFAULT 0,
    user_id      INT NULL,
    customer_id  INT NULL,
    mileage      INT NULL,
    CONSTRAINT fk_hist_user FOREIGN KEY (user_id)     REFERENCES users(user_id)       ON DELETE SET NULL,
    CONSTRAINT fk_hist_job  FOREIGN KEY (customer_id) REFERENCES customer(customer_id),
    INDEX idx_hist_closed (closed_at)
) ENGINE=InnoDB;

-- ---------- 5) Timeline + รูปภาพรถ ----------
CREATE TABLE vehicle_events (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    vehicle_id       INT NOT NULL,
    job_id           INT NULL,
    event_type       VARCHAR(30) NOT NULL,         -- created | status_change | note | photo
    title            VARCHAR(255) NOT NULL,
    description      TEXT NULL,
    status           VARCHAR(50) NULL,
    progress_percent TINYINT UNSIGNED NULL,
    performed_by     INT NULL,
    staff_name       VARCHAR(255) NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,   -- เวลาจากเซิร์ฟเวอร์เสมอ
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_event_vehicle FOREIGN KEY (vehicle_id)   REFERENCES vehicles(id)  ON DELETE CASCADE,
    CONSTRAINT fk_event_user    FOREIGN KEY (performed_by) REFERENCES users(user_id) ON DELETE SET NULL,
    INDEX idx_events_vehicle_time (vehicle_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE vehicle_photos (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    vehicle_id  INT NOT NULL,
    event_id    INT NULL,
    file_name   VARCHAR(255) NOT NULL,
    caption     VARCHAR(255) NULL,
    uploaded_by INT NULL,
    staff_name  VARCHAR(255) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_photo_vehicle FOREIGN KEY (vehicle_id)  REFERENCES vehicles(id)        ON DELETE CASCADE,
    CONSTRAINT fk_photo_event   FOREIGN KEY (event_id)    REFERENCES vehicle_events(id)  ON DELETE SET NULL,
    CONSTRAINT fk_photo_user    FOREIGN KEY (uploaded_by) REFERENCES users(user_id)      ON DELETE SET NULL,
    INDEX idx_photos_vehicle_time (vehicle_id, created_at)
) ENGINE=InnoDB;

-- ---------- 6) Log ต่างๆ ----------
CREATE TABLE activity_log (          -- Audit log: ใคร ทำอะไร กับข้อมูลไหน เมื่อไหร่
    id           INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NULL,
    user_name    VARCHAR(255) NULL,
    role_name    VARCHAR(50) NULL,
    action       VARCHAR(20)  NOT NULL,           -- create | update | delete
    target_table VARCHAR(50)  NOT NULL,
    target_id    INT NULL,
    description  VARCHAR(500) NOT NULL,
    ip_address   VARCHAR(45) NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_log_user (user_id),
    INDEX idx_log_created (created_at),
    INDEX idx_log_action (action)
) ENGINE=InnoDB;

CREATE TABLE inventory_logs (        -- ประวัติการเคลื่อนไหวสต็อกอะไหล่ (มีจำนวนก่อน/หลัง)
    id              INT AUTO_INCREMENT PRIMARY KEY,
    part_id         INT NULL,
    part_code       VARCHAR(50)  NOT NULL,
    part_name       VARCHAR(255) NOT NULL,
    movement_type   VARCHAR(20)  NOT NULL,        -- add_new | restock | usage | return | adjustment | delete
    qty_change      INT NOT NULL,
    qty_before      INT NOT NULL,
    qty_after       INT NOT NULL,
    reference_table VARCHAR(50) NULL,
    reference_id    INT NULL,
    user_id         INT NULL,
    user_name       VARCHAR(255) NULL,
    role_name       VARCHAR(50) NULL,
    note            VARCHAR(500) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_inv_created (created_at),
    INDEX idx_inv_part (part_id),
    INDEX idx_inv_type (movement_type)
) ENGINE=InnoDB;

CREATE TABLE login_attempts (        -- กัน brute force: ผิด 5 ครั้งใน 15 นาที = ล็อก
    id         INT AUTO_INCREMENT PRIMARY KEY,
    identifier VARCHAR(255) NOT NULL,
    ip_address VARCHAR(45) NULL,
    success    TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attempt_lookup (identifier, created_at)
) ENGINE=InnoDB;

-- ---------- 6.5) ชำระเงินด้วย QR พร้อมเพย์ (admin สร้างพร้อมกำหนดยอด) ----------
CREATE TABLE payment_qr (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    job_id          INT NULL,                       -- ใบงาน/บิล (customer.customer_id)
    vehicle_id      INT NULL,                       -- รถ (ใช้ให้ลูกค้าเห็นเฉพาะ QR ของรถตัวเอง)
    plate           VARCHAR(50)  NOT NULL,          -- snapshot ทะเบียน กัน orphan เมื่อใบงานถูกลบ
    amount          DECIMAL(12,2) NOT NULL,         -- ยอดที่ admin กำหนด (เซิร์ฟเวอร์เป็นคนฝังลง QR)
    promptpay_id    VARCHAR(20)  NOT NULL,          -- snapshot บัญชีที่ใช้ตอนสร้าง
    payload         VARCHAR(255) NOT NULL,          -- ข้อความ EMVCo ที่ใช้วาด QR
    note            VARCHAR(255) NULL,              -- เช่น มัดจำ / งวดที่ 2 / ยอดคงเหลือ
    method          VARCHAR(20)  NOT NULL DEFAULT 'qr',   -- qr | cash | transfer
    status          VARCHAR(20)  NOT NULL DEFAULT 'pending',   -- pending | paid | cancelled
    created_by      INT NULL,
    created_by_name VARCHAR(255) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    paid_at         DATETIME NULL,
    paid_by         INT NULL,
    paid_by_name    VARCHAR(255) NULL,
    cancelled_at    DATETIME NULL,
    CONSTRAINT fk_pay_job     FOREIGN KEY (job_id)     REFERENCES customer(customer_id) ON DELETE SET NULL,
    CONSTRAINT fk_pay_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id)          ON DELETE SET NULL,
    CONSTRAINT fk_pay_creator FOREIGN KEY (created_by) REFERENCES users(user_id)        ON DELETE SET NULL,
    INDEX idx_pay_job (job_id),
    INDEX idx_pay_vehicle (vehicle_id),
    INDEX idx_pay_status (status, created_at)
) ENGINE=InnoDB;

-- ---------- 7) หน้าทีมงานผู้จัดทำ + หัวบิล ----------
CREATE TABLE team_members (
    id       INT AUTO_INCREMENT PRIMARY KEY,
    name     VARCHAR(255) NOT NULL,
    role     VARCHAR(255) NOT NULL,
    photo    VARCHAR(255) NULL,
    category VARCHAR(100) NOT NULL DEFAULT 'ทั่วไป'
) ENGINE=InnoDB;

CREATE TABLE shop_settings (
    setting_key   VARCHAR(50) PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

-- ---------- 8) ข้อมูลเริ่มต้น ----------
INSERT INTO Role (role_id, role_name) VALUES (1, 'admin'), (2, 'staff');

INSERT INTO users (username, password, name, first_name, last_name, role_id, is_active, must_change_password)
VALUES ('admin', '$2b$12$ZRHF4lnnL7cPifXB4JCckuopbuEDm2i7RP5fsfguLvYS0N2LhvShu', 'ผู้ดูแลระบบ', 'ผู้ดูแล', 'ระบบ', 1, 1, 1);   -- ระบบบังคับเปลี่ยนรหัสทันทีที่ login ครั้งแรก

INSERT INTO shop_settings (setting_key, setting_value) VALUES
    ('shop_name', 'อู่ช่างเบิ้ม'),
    ('shop_tagline', 'บริการซ่อมรถยนต์ ดัดแปลง เช็คระยะ ช่วงล่าง เครื่องยนต์'),
    ('shop_phone', '08X-XXXXXXX'),
    ('shop_address', ''),
    ('shop_tax_id', ''),
    ('bill_note', ''),
    ('promptpay_id', ''),          -- admin ตั้งเองที่หน้า "การชำระเงิน" ก่อนสร้าง QR
    ('promptpay_name', '');

-- จบ: ตรวจผลด้วย  SHOW TABLES;  (ต้องเห็น 16 ตาราง)
