<?php
require_once 'config.php';
require_once 'lib_vehicle.php';

$error = "";
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

/** ✅ Rate limiting: ล็อก 15 นาที ถ้าพลาดเกิน 5 ครั้งใน 15 นาที (ข้อ 10) */
function login_blocked($conn, string $identifier): bool {
    $s = @$conn->prepare(
        "SELECT COUNT(*) n FROM login_attempts
         WHERE identifier = ? AND success = 0 AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    if (!$s) return false; // ยังไม่ได้รัน migration ก็อย่าล็อกคนใช้งาน
    $s->bind_param("s", $identifier); $s->execute();
    $n = (int)$s->get_result()->fetch_assoc()['n']; $s->close();
    return $n >= 5;
}
/** ล็อกตาม IP แยกต่างหาก: ผิดเกิน 30 ครั้งใน 15 นาที (กันคนเดียวไล่เดาหลายชื่อผู้ใช้) */
function ip_blocked($conn, string $ip): bool {
    $s = @$conn->prepare(
        "SELECT COUNT(*) n FROM login_attempts
         WHERE ip_address = ? AND success = 0 AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    if (!$s) return false;
    $s->bind_param("s", $ip); $s->execute();
    $n = (int)$s->get_result()->fetch_assoc()['n']; $s->close();
    return $n >= 30;
}
function record_attempt($conn, string $identifier, string $ip, bool $ok): void {
    $s = @$conn->prepare("INSERT INTO login_attempts (identifier, ip_address, success) VALUES (?,?,?)");
    if (!$s) return;
    $succ = $ok ? 1 : 0;
    $s->bind_param("ssi", $identifier, $ip, $succ); $s->execute(); $s->close();
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $role = $_POST['role'] ?? 'customer';

    if ($role == 'admin') {
        // --- 👨‍🔧 ล็อกอินพนักงาน/แอดมิน ผ่านตาราง users + Role ---
        $username = trim($_POST['username'] ?? '');
        $password = trim($_POST['password'] ?? '');

        if (login_blocked($conn, $username) || ip_blocked($conn, $ip)) {
            $error = "พยายามเข้าสู่ระบบผิดหลายครั้งเกินไป กรุณารอ 15 นาทีแล้วลองใหม่";
            goto render_page;
        }

        $stmt = $conn->prepare(
            "SELECT u.*, r.role_name
             FROM users u JOIN Role r ON u.role_id = r.role_id
             WHERE u.username = ? LIMIT 1"
        );
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($account = $result->fetch_assoc()) {
            // บัญชีที่ถูกปิดใช้งานห้ามเข้า (คอลัมน์นี้มีหลังรัน migration_v2)
            if (array_key_exists('is_active', $account) && (int)$account['is_active'] === 0) {
                record_attempt($conn, $username, $ip, false);
                $error = "บัญชีนี้ถูกปิดใช้งาน กรุณาติดต่อผู้ดูแลระบบ";
                $stmt->close();
                goto render_page;
            }
            // รองรับรหัสผ่านที่ hash ด้วย password_hash() เป็นหลัก
            // (fallback plaintext ไว้ชั่วคราวสำหรับข้อมูลเก่าที่ยังไม่ได้ migrate)
            $used_plaintext_fallback = false;
            $valid = password_verify($password, $account['password']);
            if (!$valid && $password === $account['password']) {
                $valid = true;
                $used_plaintext_fallback = true;
            }

            if ($valid) {
                // ✅ เจอรหัสผ่านที่ยังเป็น plain text อยู่ -> แปลงเป็น hash ทันทีแล้วเก็บทับ
                // ทำให้ fallback ด้านบนค่อยๆ หมดไปเองโดยไม่ต้องไล่แก้ทีละบัญชี
                if ($used_plaintext_fallback) {
                    $new_hash = password_hash($password, PASSWORD_DEFAULT);
                    $up = $conn->prepare("UPDATE users SET password = ? WHERE user_id = ?");
                    $up->bind_param("si", $new_hash, $account['user_id']);
                    $up->execute(); $up->close();
                    log_activity($conn, 'update', 'users', (int)$account['user_id'], 'แปลงรหัสผ่านจาก plain text เป็น hash อัตโนมัติตอน login');
                }

                record_attempt($conn, $username, $ip, true);
                session_regenerate_id(true);
                $_SESSION['user_id']   = $account['user_id'];
                $_SESSION['name']      = $account['name'];
                $_SESSION['role_id']   = $account['role_id'];
                $_SESSION['role_name'] = $account['role_name'];
                $_SESSION['login_at']  = time();
                $_SESSION['ua_hash']   = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
                $_SESSION['must_change'] = !empty($account['must_change_password']);   // เช่น admin ตั้งต้น / เพิ่งโดนรีเซ็ตรหัส
                log_activity($conn, 'update', 'users', (int)$account['user_id'], 'เข้าสู่ระบบสำเร็จ');
                header("Location: " . ($_SESSION['must_change'] ? "account.php?force=1" : "dashboard.php"));
                exit();
            }
        }
        if (!$account) {
            // ไม่มีชื่อผู้ใช้นี้ — ทำ verify หลอกให้เวลาตอบสนองเท่ากัน (กันเดาว่าชื่อผู้ใช้ไหนมีอยู่จริงจากความเร็ว)
            password_verify($password, '$2b$10$KYqq34UhzECX0xMA1Ky5LeRVIqbHf.4umAUVWtHe8ojc.j3oef2KW');
        }
        record_attempt($conn, $username, $ip, false);
        $error = "ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง";
        $stmt->close();

    } else {
        // --- 🚗 ลูกค้าเช็คสถานะรถ ด้วยทะเบียน + เบอร์โทร ---
        $plate = trim($_POST['plate'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $norm  = normalize_plate($plate);

        if (login_blocked($conn, 'cust:' . $phone) || ip_blocked($conn, $ip)) {
            $error = "พยายามค้นหาผิดหลายครั้งเกินไป กรุณารอ 15 นาทีแล้วลองใหม่";
            goto render_page;
        }

        // ✅ ค้นจาก vehicles ด้วยทะเบียนที่ normalize แล้ว — พิมพ์แบบไหนก็เจอ
        $stmt = $conn->prepare(
            "SELECT v.id FROM vehicles v JOIN customers c ON v.customer_id = c.id
             WHERE v.plate_normalized = ? AND c.phone = ? LIMIT 1"
        );
        $stmt->bind_param("ss", $norm, $phone);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            record_attempt($conn, 'cust:' . $phone, $ip, true);
            session_regenerate_id(true);
            $_SESSION['lookup_plate'] = $plate;
            $_SESSION['lookup_phone'] = $phone;
            header("Location: customer_dashboard.php");
            exit();
        } else {
            record_attempt($conn, 'cust:' . $phone, $ip, false);
            $error = "ไม่พบข้อมูลเลขป้ายทะเบียนรถหรือเบอร์โทรศัพท์นี้";
        }
        $stmt->close();
    }
}
render_page:
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ระบบจัดการอู่ซ่อมรถ - อู่ช่างเบิ้ม</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="theme.css" rel="stylesheet">
    <style>
        .login-container { max-width: 450px; margin: 70px auto 0; }
        .login-container .card{ border-radius: 16px; }
        .brand-icon{
            width:56px;height:56px;border-radius:14px;display:flex;align-items:center;justify-content:center;
            margin:0 auto 12px;font-size:1.6rem;
            background:linear-gradient(135deg,var(--red-600),var(--red-700));
            box-shadow:0 8px 24px rgba(216,30,58,.4);
        }
    </style>
</head>
<body>

<div class="stripe-bar"></div>

<div class="container login-container fade-up">
    <div class="text-center mb-4">
        <div class="brand-icon">🔧</div>
        <h2 class="fw-bold" style="color:var(--white)">อู่ช่างเบิ้ม <span style="color:var(--red-500)">Management</span></h2>
        <p class="text-muted">ระบบจัดการข้อมูลและเช็คสถานะการซ่อม</p>
    </div>

    <div class="card p-4">
        <ul class="nav nav-pills nav-justified mb-4" id="pills-tab" role="tablist">
            <li class="nav-item">
                <button class="nav-link active" id="pills-customer-tab" data-bs-toggle="pill" data-bs-target="#pills-customer" type="button">🚗 สำหรับลูกค้า</button>
            </li>
            <li class="nav-item">
                <button class="nav-link" id="pills-admin-tab" data-bs-toggle="pill" data-bs-target="#pills-admin" type="button">👨‍🔧 สำหรับพนักงาน</button>
            </li>
        </ul>

        <?php if (($_GET['status'] ?? '') === 'session_expired' && empty($error)): ?>
            <div class="alert alert-secondary text-center py-2" role="alert">เซสชันหมดอายุหรือถูกยกเลิก กรุณาเข้าสู่ระบบอีกครั้ง</div>
        <?php endif; ?>
        <?php if(!empty($error)): ?>
            <div class="alert alert-danger text-center py-2" role="alert">
                ❌ <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <div class="tab-content" id="pills-tabContent">
            <div class="tab-pane fade show active" id="pills-customer">
                <form method="POST" action="index.php">
                    <input type="hidden" name="role" value="customer">
                    <div class="mb-3">
                        <label class="form-label">เลขป้ายทะเบียนรถ</label>
                        <input type="text" name="plate" class="form-control" placeholder="เช่น กข 1234 กรุงเทพ" required autocomplete="off">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">เบอร์โทรศัพท์</label>
                        <input type="tel" name="phone" class="form-control" placeholder="เช่น 0812345678" required autocomplete="off">
                    </div>
                    <button type="submit" class="btn btn-danger w-100 py-2 fw-bold btn-pulse">🔍 ตรวจสอบสถานะการซ่อม</button>
                </form>
            </div>

            <div class="tab-pane fade" id="pills-admin">
                <form method="POST" action="index.php">
                    <input type="hidden" name="role" value="admin">
                    <div class="mb-3">
                        <label class="form-label">ชื่อผู้ใช้งาน</label>
                        <input type="text" name="username" class="form-control" required autocomplete="off">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">รหัสผ่าน</label>
                        <input type="password" name="password" class="form-control" required>
                    </div>
                    <button type="submit" class="btn btn-dark w-100 py-2 fw-bold btn-pulse">🚀 เข้าสู่ระบบ</button>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <?php include 'view_toggle.php'; ?>
</body>
</html>
