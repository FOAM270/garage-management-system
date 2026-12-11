-- ============================================================================
--  upgrade_v3.sql — อัปเกรดฐานข้อมูล "ที่มีอยู่แล้ว" ให้ใช้กับโครงใหม่ (เมนู 5 แท็บ + ความปลอดภัย + A4)
--  ติดตั้งใหม่ทั้งหมดใช้ database_full.sql แทน ไม่ต้องรันไฟล์นี้
--
--  ✅ รันซ้ำได้ปลอดภัย (ตรวจก่อนทุกขั้น) ไม่ลบข้อมูลเดิม
--  ⚠️ สำรองก่อนรันเสมอ: tools\backup_db.bat
-- ============================================================================
USE group2;
SET NAMES utf8mb4;

-- 1) ตารางรับชำระเงิน (ถ้ายังไม่มี)
CREATE TABLE IF NOT EXISTS payment_qr (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    job_id          INT NULL,
    vehicle_id      INT NULL,
    plate           VARCHAR(50)  NOT NULL,
    amount          DECIMAL(12,2) NOT NULL,
    promptpay_id    VARCHAR(20)  NOT NULL,
    payload         VARCHAR(255) NOT NULL,
    note            VARCHAR(255) NULL,
    method          VARCHAR(20)  NOT NULL DEFAULT 'qr',
    status          VARCHAR(20)  NOT NULL DEFAULT 'pending',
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
    INDEX idx_pay_job (job_id), INDEX idx_pay_vehicle (vehicle_id), INDEX idx_pay_status (status, created_at)
) ENGINE=InnoDB;

-- 2) คอลัมน์ method (วิธีรับเงิน) ถ้าตารางเดิมยังไม่มี
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE payment_qr ADD COLUMN method VARCHAR(20) NOT NULL DEFAULT ''qr'' AFTER note', 'SELECT 1')
          FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_qr' AND COLUMN_NAME = 'method');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 3) users.must_change_password (บังคับเปลี่ยนรหัสผ่าน)
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1')
          FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'must_change_password');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 4) users.id_card ขยายให้พอเก็บข้อมูลที่เข้ารหัส (เลขเดิมที่ยังเป็นข้อความธรรมดา จะถูกเข้ารหัสเองตอนแก้ไขพนักงานคนนั้นครั้งถัดไป)
ALTER TABLE users MODIFY id_card VARCHAR(255) NULL;

-- 5) ค่าตั้งต้นของข้อมูลร้าน/หัวบิล (ไม่ทับค่าที่ตั้งไว้แล้ว)
INSERT IGNORE INTO shop_settings (setting_key, setting_value) VALUES
    ('shop_address', ''), ('shop_tax_id', ''), ('bill_note', ''), ('promptpay_id', ''), ('promptpay_name', '');

-- ===================== ทางเลือก (ลบ -- หน้าบรรทัดเพื่อใช้) =====================

-- 6) บังคับ admin ตั้งต้นให้เปลี่ยนรหัสผ่านตอน login ครั้งถัดไป
-- UPDATE users SET must_change_password = 1 WHERE username = 'admin';

-- 7) บิลเก่าที่ปิดงานก่อนมีระบบรับเงิน: ถ้าทุกบิลเก่ารับเงินสดครบแล้ว รันบล็อกนี้ 1 ครั้ง
--    เพื่อไม่ให้ทุกใบขึ้น "ค้างชำระ" (สร้างรายการ "ยอดยกมา" เป็นเงินสดให้)
-- INSERT INTO payment_qr (job_id, vehicle_id, plate, amount, promptpay_id, payload, note, status, method, created_by_name, paid_at, paid_by_name)
-- SELECT h.customer_id, c.vehicle_id, h.plate, h.total_income, '', '', 'ยอดยกมา (บิลเก่า)', 'paid', 'cash', 'ระบบ (ยกมา)', h.closed_at, 'ระบบ (ยกมา)'
-- FROM repair_history h LEFT JOIN customer c ON c.customer_id = h.customer_id
-- WHERE h.total_income > 0
--   AND NOT EXISTS (SELECT 1 FROM payment_qr p WHERE p.job_id = h.customer_id AND p.status = 'paid');
