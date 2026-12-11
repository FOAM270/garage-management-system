-- ============================================================================
--  payment_migration.sql — เพิ่มระบบชำระเงินด้วย QR พร้อมเพย์ (สำหรับฐานข้อมูลที่มีอยู่แล้ว)
--  ถ้าติดตั้งใหม่ด้วย database_full.sql ไม่ต้องรันไฟล์นี้ (รวมอยู่ในนั้นแล้ว)
--  รันซ้ำได้ปลอดภัย (IF NOT EXISTS / INSERT IGNORE) — ไม่ลบข้อมูลเดิม
-- ============================================================================
USE group2;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS payment_qr (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    job_id          INT NULL,                       -- ใบงาน/บิล (customer.customer_id)
    vehicle_id      INT NULL,                       -- รถ (ใช้ให้ลูกค้าเห็นเฉพาะ QR ของรถตัวเอง)
    plate           VARCHAR(50)  NOT NULL,          -- snapshot ทะเบียน กัน orphan เมื่อใบงานถูกลบ
    amount          DECIMAL(12,2) NOT NULL,         -- ยอดที่ admin กำหนด (เซิร์ฟเวอร์เป็นคนฝังลง QR)
    promptpay_id    VARCHAR(20)  NOT NULL,          -- snapshot บัญชีที่ใช้ตอนสร้าง
    payload         VARCHAR(255) NOT NULL,          -- ข้อความ EMVCo ที่ใช้วาด QR
    note            VARCHAR(255) NULL,              -- เช่น มัดจำ / งวดที่ 2 / ยอดคงเหลือ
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

-- เลขพร้อมเพย์ของร้านเว้นว่างไว้ — admin ต้องตั้งเองที่หน้า "การชำระเงิน" ก่อนสร้าง QR ได้
INSERT IGNORE INTO shop_settings (setting_key, setting_value) VALUES ('promptpay_id', ''), ('promptpay_name', '');
