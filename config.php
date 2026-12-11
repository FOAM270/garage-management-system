<?php
// ============================================================================
//  config.php — การเชื่อมต่อฐานข้อมูล + ความปลอดภัยพื้นฐานของทุกหน้า
// ============================================================================

// 🔧 ตั้ง true ตอนพัฒนาบน Laragon (เห็น error จริง) / ตั้ง false ก่อนเปิดให้ลูกค้าใช้งานจริง
// (false = ไม่โชว์ error/path ของเครื่องให้ผู้ใช้เห็น แต่ยังบันทึกลง log ของ Apache/PHP ตามปกติ)
$APP_DEBUG = true;
ini_set('display_errors', $APP_DEBUG ? '1' : '0');
ini_set('display_startup_errors', $APP_DEBUG ? '1' : '0');
error_reporting(E_ALL);
ini_set('log_errors', '1');

// ---- Security headers (กันฝังเว็บใน iframe / เดาชนิดไฟล์ / ส่ง referrer เกินจำเป็น) ----
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
    header_remove('X-Powered-By');
}

// ---- Session ----
$IS_HTTPS = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
         || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
ini_set('session.use_strict_mode', '1');     // ไม่ยอมรับ session id ที่เบราว์เซอร์คิดเอง
ini_set('session.use_only_cookies', '1');
session_name('GARAGE_SID');                  // ชื่อเฉพาะ — กัน session ชนกับโปรเจกต์อื่นบน localhost เดียวกัน
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,                      // JavaScript อ่าน cookie นี้ไม่ได้ (กัน XSS ขโมย session)
    'samesite' => 'Lax',                     // กัน request ข้ามเว็บแอบใช้ session นี้
    'secure'   => $IS_HTTPS,                 // เปิดเองอัตโนมัติเมื่อใช้ HTTPS
]);
session_start();

// เปลี่ยนค่าตามเครื่อง/โฮสติ้งจริงของคุณ (ค่านี้คือค่าเริ่มต้นของ Laragon/XAMPP)
// แนะนำ: สร้าง MySQL user เฉพาะโปรเจกต์นี้ ไม่ใช้ root (ดู README_SETUP.txt หัวข้อความปลอดภัย)
$host   = "127.0.0.1";
$user   = "root";
$pass   = "";
$dbname = "group2";

$conn = new mysqli($host, $user, $pass, $dbname);
if ($conn->connect_error) {
    // ไม่โชว์ $conn->connect_error ดิบให้ผู้ใช้เห็น (มีรายละเอียดเซิร์ฟเวอร์อยู่ในนั้น) — log ไว้แทน
    error_log('DB connection failed: ' . $conn->connect_error);
    die("ระบบขัดข้องชั่วคราว กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ");
}
$conn->set_charset("utf8mb4");

// ---- ตรวจ session ของคนที่ login อยู่ทุกครั้งที่เปิดหน้า ----
if (isset($_SESSION['user_id'])) {
    $__now = time();
    $__ua  = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    if (!isset($_SESSION['ua_hash']))  { $_SESSION['ua_hash'] = $__ua; }
    if (!isset($_SESSION['login_at'])) { $_SESSION['login_at'] = $__now; }

    $__bad =
        ($__now - ($_SESSION['last_activity'] ?? $__now) > 1800)   // ไม่ใช้งานเกิน 30 นาที
     || ($__now - $_SESSION['login_at'] > 28800)                   // อายุ session สูงสุด 8 ชั่วโมง ต่อให้ใช้งานอยู่
     || !hash_equals($_SESSION['ua_hash'], $__ua);                 // เบราว์เซอร์คนละตัว (ถูกขโมย session)

    // บัญชีที่ถูกปิดใช้งาน/ลบ/เปลี่ยนสิทธิ์ ต้องมีผลทันที ไม่รอให้ session หมดอายุ
    if (!$__bad) {
        try {
            $__q = $conn->prepare("SELECT u.is_active, r.role_name FROM users u JOIN Role r ON u.role_id = r.role_id WHERE u.user_id = ?");
            $__q->bind_param("i", $_SESSION['user_id']);
            $__q->execute();
            $__row = $__q->get_result()->fetch_assoc();
            $__q->close();
            if (!$__row || (int)$__row['is_active'] !== 1) { $__bad = true; }
            else { $_SESSION['role_name'] = $__row['role_name']; }
        } catch (Throwable $e) { /* ฐานข้อมูลเก่ายังไม่มีคอลัมน์ is_active — ข้ามการตรวจนี้ */ }
    }

    if ($__bad) {
        session_unset();
        session_destroy();
        header("Location: index.php?status=session_expired");
        exit();
    }
}
$_SESSION['last_activity'] = time();

// ---- บัญชีที่ถูกบังคับให้เปลี่ยนรหัสผ่าน (เช่น admin ตั้งต้น) ไปได้แค่หน้าเปลี่ยนรหัส/ออกจากระบบ ----
if (!empty($_SESSION['must_change'])) {
    $__p = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (!in_array($__p, ['account.php', 'logout.php'], true)) {
        header("Location: account.php?force=1");
        exit();
    }
}

require_once __DIR__ . '/nav_config.php';

/**
 * บังคับให้ต้องล็อกอิน (staff/admin) ก่อนเข้าหน้านี้
 * ถ้าระบุ $roles ไว้ จะจำกัดเฉพาะ role_name ที่อนุญาตเท่านั้น
 */
function require_login(array $roles = []) {
    if (!isset($_SESSION['user_id'])) {
        header("Location: index.php");
        exit();
    }
    if (!empty($roles) && !in_array($_SESSION['role_name'], $roles, true)) {
        header("Location: dashboard.php?status=no_permission");
        exit();
    }
}

function is_admin(): bool {
    return isset($_SESSION['role_name']) && $_SESSION['role_name'] === 'admin';
}

function current_user_name(): string {
    return $_SESSION['name'] ?? '';
}

/**
 * ===== ระบบบันทึกการใช้งาน (Activity Log) =====
 * เรียกใช้ทุกครั้งหลัง insert/update/delete ที่สำคัญ
 * ต้องสร้างตาราง activity_log ก่อน (ดูไฟล์ activity_log_schema.sql)
 *
 * @param string   $action        'create' | 'update' | 'delete'
 * @param string   $target_table  ชื่อตารางที่ถูกกระทบ เช่น 'customer', 'parts_stock'
 * @param int|null $target_id     primary key ของแถวที่ถูกกระทบ (ถ้ามี)
 * @param string   $description   คำอธิบายที่อ่านเข้าใจได้
 */
function log_activity($conn, string $action, string $target_table, ?int $target_id, string $description): void {
    if (!isset($_SESSION['user_id'])) return; // ไม่ใช่ staff/admin ที่ login อยู่ ไม่ต้องบันทึก

    $user_id   = (int)$_SESSION['user_id'];
    $user_name = $_SESSION['name'] ?? '';
    $role_name = $_SESSION['role_name'] ?? '';
    $ip        = $_SERVER['REMOTE_ADDR'] ?? null;

    $stmt = $conn->prepare(
        "INSERT INTO activity_log (user_id, user_name, role_name, action, target_table, target_id, description, ip_address, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    if (!$stmt) return; // ถ้ายังไม่ได้สร้างตาราง อย่าทำให้หน้าเว็บพัง แค่ข้ามการบันทึกไป
    $stmt->bind_param(
        "issssiss",
        $user_id, $user_name, $role_name, $action, $target_table, $target_id, $description, $ip
    );
    $stmt->execute();
    $stmt->close();
}

/**
 * ===== ประวัติสต็อกอะไหล่ (inventory_logs) =====
 * movement_type: add_new | restock | usage | return | adjustment | delete
 */
function log_inventory(string $movement_type, ?int $part_id, string $part_code, string $part_name,
    int $qty_change, int $qty_before, int $qty_after, string $note = '', ?string $ref_table = null, ?int $ref_id = null): void {
    global $conn;
    $user_id   = $_SESSION['user_id'] ?? null;
    $user_name = $_SESSION['name'] ?? null;
    $role_name = $_SESSION['role_name'] ?? null;
    $stmt = $conn->prepare(
        "INSERT INTO inventory_logs (part_id, part_code, part_name, movement_type, qty_change, qty_before, qty_after,
          reference_table, reference_id, user_id, user_name, role_name, note, created_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())"
    );
    if (!$stmt) return;
    $stmt->bind_param("isssiiisiisss", $part_id, $part_code, $part_name, $movement_type, $qty_change,
        $qty_before, $qty_after, $ref_table, $ref_id, $user_id, $user_name, $role_name, $note);
    $stmt->execute();
    $stmt->close();
}

// ✅ บังคับสิทธิ์ของทุกหน้าตามตารางใน nav_config.php (ด่านกลาง — นอกเหนือจาก require_login ในแต่ละหน้า)
nav_enforce_access();
?>
