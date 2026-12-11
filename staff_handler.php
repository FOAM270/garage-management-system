<?php
require_once 'config.php';
require_once 'lib_vehicle.php';
require_once 'crypto.php';
require_login(['admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("Location: staff_manage.php"); exit(); }
verify_csrf();
require_can('staff.manage');

$action = $_POST['action'] ?? '';

/**
 * ✅ Server-side validation (ข้อ 7) — ห้ามพึ่ง frontend อย่างเดียว
 * คืน array ของ error ที่พบ (ว่าง = ผ่าน)
 */
function validate_staff(array $in, bool $is_new, ?array $existing_photo = null): array {
    $err = [];
    if (trim($in['first_name'] ?? '') === '') $err[] = 'กรุณากรอกชื่อ';
    if (trim($in['last_name'] ?? '')  === '') $err[] = 'กรุณากรอกนามสกุล';

    $phone = preg_replace('/\D/', '', $in['phone'] ?? '');
    if ($phone === '')                 $err[] = 'กรุณากรอกเบอร์โทรศัพท์';
    elseif (strlen($phone) < 9 || strlen($phone) > 10) $err[] = 'เบอร์โทรศัพท์ต้องมี 9-10 หลัก';

    if (trim($in['address'] ?? '') === '') $err[] = 'กรุณากรอกที่อยู่';

    $id_card = preg_replace('/\D/', '', $in['id_card'] ?? '');
    if ($id_card === '') { if ($is_new) $err[] = 'กรุณากรอกเลขบัตรประชาชน'; }
    elseif (strlen($id_card) !== 13)     $err[] = 'เลขบัตรประชาชนต้องมี 13 หลัก';
    elseif (!validate_thai_id($id_card)) $err[] = 'เลขบัตรประชาชนไม่ถูกต้อง (ตรวจสอบหลักสุดท้ายไม่ผ่าน)';

    if ($is_new) {
        if (trim($in['username'] ?? '') === '') $err[] = 'กรุณากรอกชื่อผู้ใช้';
        if (strlen($in['password'] ?? '') < 8)  $err[] = 'รหัสผ่านต้องยาวอย่างน้อย 8 ตัวอักษร';
        // รูปหน้าตรงบังคับเฉพาะตอนสร้างใหม่
        if (($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $err[] = 'กรุณาอัปโหลดรูปหน้าตรง';
        }
    } else {
        if (($in['password'] ?? '') !== '' && strlen($in['password']) < 8) {
            $err[] = 'รหัสผ่านใหม่ต้องยาวอย่างน้อย 8 ตัวอักษร';
        }
    }
    if (!in_array($in['role_name'] ?? '', ['admin','staff'], true)) $err[] = 'กรุณาเลือกสิทธิ์การใช้งาน';
    return $err;
}

function role_id_of($conn, string $role_name): ?int {
    $s = $conn->prepare("SELECT role_id FROM Role WHERE role_name = ? LIMIT 1");
    $s->bind_param("s", $role_name); $s->execute();
    $r = $s->get_result()->fetch_assoc(); $s->close();
    return $r ? (int)$r['role_id'] : null;
}

// ============================================================
// 👁 ดูเลขบัตรประชาชนเต็ม — admin เท่านั้น ทีละคน และถูกบันทึกลง Audit log ทุกครั้ง
// ============================================================
if ($action === 'reveal_idcard') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $uid = (int)($_POST['user_id'] ?? 0);
    $s = $conn->prepare("SELECT name, id_card FROM users WHERE user_id = ?");
    $s->bind_param("i", $uid); $s->execute();
    $r = $s->get_result()->fetch_assoc(); $s->close();
    if (!$r || !$r['id_card']) { echo json_encode(['ok' => false, 'msg' => 'ไม่มีข้อมูลเลขบัตร']); exit(); }
    try { $plain = dec_sensitive($r['id_card']); } catch (Throwable $e) { $plain = null; }
    if ($plain === null) { echo json_encode(['ok' => false, 'msg' => 'ถอดรหัสไม่ได้ (ไฟล์กุญแจ storage/secret.key ไม่ตรงกับข้อมูล)']); exit(); }
    log_activity($conn, 'view', 'users', $uid, "ดูเลขบัตรประชาชนเต็มของ '{$r['name']}'");
    echo json_encode(['ok' => true, 'id' => $plain]);
    exit();
}

// ============================================================
// ➕ เพิ่มพนักงาน
// ============================================================
if ($action === 'add_staff') {
    $err = validate_staff($_POST, true);
    if ($err) { flash('err', implode(' · ', $err)); header("Location: staff_manage.php"); exit(); }

    $username = trim($_POST['username']);
    $s = $conn->prepare("SELECT user_id FROM users WHERE username = ?");
    $s->bind_param("s", $username); $s->execute();
    $dup = $s->get_result()->fetch_assoc(); $s->close();
    if ($dup) { flash('err', 'ชื่อผู้ใช้นี้ถูกใช้แล้ว กรุณาเปลี่ยนเป็นชื่ออื่น'); header("Location: staff_manage.php"); exit(); }

    $up = save_uploaded_image($_FILES['photo'], STAFF_PHOTO_DIR, 'staff');
    if (!$up['ok']) { flash('err', 'รูปหน้าตรง: ' . $up['error']); header("Location: staff_manage.php"); exit(); }

    $role_id = role_id_of($conn, $_POST['role_name']);
    if (!$role_id) { flash('err', 'ไม่พบสิทธิ์ที่เลือกในตาราง Role'); header("Location: staff_manage.php"); exit(); }

    $first = trim($_POST['first_name']); $last = trim($_POST['last_name']);
    $full  = $first . ' ' . $last;
    $phone = preg_replace('/\D/', '', $_POST['phone']);
    $idc   = preg_replace('/\D/', '', $_POST['id_card']);
    $addr  = trim($_POST['address']);
    $hash  = password_hash($_POST['password'], PASSWORD_DEFAULT);  // ✅ ไม่เก็บ plain text
    $active = 1;
    $idc_enc = enc_sensitive($idc);   // เก็บแบบเข้ารหัส ไม่เก็บเลขจริง

    $s = $conn->prepare(
        "INSERT INTO users (username, password, name, first_name, last_name, phone, address, id_card, photo, is_active, role_id, must_change_password)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,1)"
    );
    $s->bind_param("sssssssssii", $username, $hash, $full, $first, $last, $phone, $addr, $idc_enc, $up['filename'], $active, $role_id);
    $s->execute(); $new_id = $s->insert_id; $s->close();

    // ✅ audit log ไม่บันทึกเลขบัตรเต็ม
    log_activity($conn, 'create', 'users', $new_id, "เพิ่มพนักงาน '$full' (username: $username, สิทธิ์: {$_POST['role_name']}, บัตร: " . mask_id_card($idc) . ")");
    flash('ok', "เพิ่มพนักงาน $full เรียบร้อยแล้ว");
    header("Location: staff_manage.php"); exit();
}

// ============================================================
// ✏️ แก้ไขพนักงาน
// ============================================================
if ($action === 'edit_staff') {
    $user_id = (int)$_POST['user_id'];
    $err = validate_staff($_POST, false);
    if ($err) { flash('err', implode(' · ', $err)); header("Location: staff_manage.php"); exit(); }

    $s = $conn->prepare("SELECT photo, name FROM users WHERE user_id = ?");
    $s->bind_param("i", $user_id); $s->execute();
    $old = $s->get_result()->fetch_assoc(); $s->close();
    if (!$old) { flash('err', 'ไม่พบพนักงานคนนี้'); header("Location: staff_manage.php"); exit(); }

    $photo = $old['photo'];
    if (($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $up = save_uploaded_image($_FILES['photo'], STAFF_PHOTO_DIR, 'staff');
        if (!$up['ok']) { flash('err', 'รูปหน้าตรง: ' . $up['error']); header("Location: staff_manage.php"); exit(); }
        if ($old['photo'] && is_file(STAFF_PHOTO_DIR . $old['photo'])) @unlink(STAFF_PHOTO_DIR . $old['photo']);
        $photo = $up['filename'];
    }

    $role_id = role_id_of($conn, $_POST['role_name']);
    $first = trim($_POST['first_name']); $last = trim($_POST['last_name']);
    $full  = $first . ' ' . $last;
    $phone = preg_replace('/\D/', '', $_POST['phone']);
    $idc   = preg_replace('/\D/', '', $_POST['id_card']);
    $addr  = trim($_POST['address']);
    $active = isset($_POST['is_active']) ? 1 : 0;

    // ---- กันระบบล็อกตัวเอง: ห้ามลดสิทธิ์/ปิดบัญชีตัวเอง และต้องเหลือ admin ที่ใช้งานได้อย่างน้อย 1 คน ----
    $new_role = (string)$_POST['role_name'];
    $s = $conn->prepare("SELECT r.role_name AS cur_role, u.id_card FROM users u JOIN Role r ON u.role_id = r.role_id WHERE u.user_id = ?");
    $s->bind_param("i", $user_id); $s->execute();
    $cur = $s->get_result()->fetch_assoc(); $s->close();
    if ($user_id === (int)$_SESSION['user_id'] && ($new_role !== 'admin' || !$active)) {
        flash('err', 'ไม่สามารถลดสิทธิ์หรือปิดบัญชีของตัวเองได้');
        header("Location: staff_manage.php"); exit();
    }
    if (($cur['cur_role'] ?? '') === 'admin' && ($new_role !== 'admin' || !$active)) {
        $s = $conn->prepare("SELECT COUNT(*) n FROM users u JOIN Role r ON u.role_id = r.role_id WHERE r.role_name = 'admin' AND u.is_active = 1 AND u.user_id <> ?");
        $s->bind_param("i", $user_id); $s->execute();
        $others = (int)$s->get_result()->fetch_assoc()['n']; $s->close();
        if ($others < 1) {
            flash('err', 'ต้องเหลือผู้ดูแลระบบ (admin) ที่ใช้งานได้อย่างน้อย 1 คน');
            header("Location: staff_manage.php"); exit();
        }
    }

    // ---- เลขบัตร: กรอกใหม่ = เข้ารหัสแล้วเก็บ / เว้นว่าง = คงของเดิม (และเข้ารหัสให้ถ้าของเดิมยังเป็นข้อความธรรมดา) ----
    if ($idc !== '') {
        $id_store = enc_sensitive($idc);
    } else {
        $plain_old = dec_sensitive($cur['id_card'] ?? null);
        $id_store  = ($plain_old !== null && $plain_old !== '') ? enc_sensitive($plain_old) : null;
    }

    if (($_POST['password'] ?? '') !== '') {
        $hash = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $s = $conn->prepare(
            "UPDATE users SET name=?, first_name=?, last_name=?, phone=?, address=?, id_card=?, photo=?, is_active=?, role_id=?, password=?, must_change_password=1 WHERE user_id=?"
        );
        $s->bind_param("sssssssiisi", $full, $first, $last, $phone, $addr, $id_store, $photo, $active, $role_id, $hash, $user_id);
    } else {
        $s = $conn->prepare(
            "UPDATE users SET name=?, first_name=?, last_name=?, phone=?, address=?, id_card=?, photo=?, is_active=?, role_id=? WHERE user_id=?"
        );
        $s->bind_param("sssssssiii", $full, $first, $last, $phone, $addr, $id_store, $photo, $active, $role_id, $user_id);
    }
    $s->execute(); $s->close();

    log_activity($conn, 'update', 'users', $user_id, "แก้ไขข้อมูลพนักงาน '$full' (สิทธิ์: {$_POST['role_name']}, สถานะ: " . ($active ? 'ใช้งาน' : 'ปิดใช้งาน') . ")");
    flash('ok', 'บันทึกข้อมูลพนักงานเรียบร้อยแล้ว');
    header("Location: staff_manage.php"); exit();
}

// ============================================================
// 🗑️ ลบพนักงาน
// ============================================================
if ($action === 'delete_staff') {
    $user_id = (int)$_POST['user_id'];
    if ($user_id === (int)$_SESSION['user_id']) {
        flash('err', 'ไม่สามารถลบบัญชีที่กำลังใช้งานอยู่ได้');
        header("Location: staff_manage.php"); exit();
    }

    $s = $conn->prepare("SELECT u.name, u.photo, r.role_name FROM users u JOIN Role r ON u.role_id = r.role_id WHERE u.user_id = ?");
    $s->bind_param("i", $user_id); $s->execute();
    $u = $s->get_result()->fetch_assoc(); $s->close();
    if (!$u) { flash('err', 'ไม่พบพนักงานคนนี้'); header("Location: staff_manage.php"); exit(); }

    if ($u['role_name'] === 'admin') {
        $s = $conn->prepare("SELECT COUNT(*) n FROM users x JOIN Role r ON x.role_id = r.role_id WHERE r.role_name = 'admin' AND x.is_active = 1 AND x.user_id <> ?");
        $s->bind_param("i", $user_id); $s->execute();
        $others = (int)$s->get_result()->fetch_assoc()['n']; $s->close();
        if ($others < 1) { flash('err', 'ต้องเหลือผู้ดูแลระบบ (admin) ที่ใช้งานได้อย่างน้อย 1 คน'); header("Location: staff_manage.php"); exit(); }
    }

    // มีประวัติการทำงานของคนนี้อยู่ในระบบไหม (บิล ไทม์ไลน์ รูป log การเงิน สต็อก)
    $has_history = false;
    foreach ([
        "SELECT 1 FROM repair_history WHERE user_id = ? LIMIT 1",
        "SELECT 1 FROM vehicle_events WHERE performed_by = ? LIMIT 1",
        "SELECT 1 FROM vehicle_photos WHERE uploaded_by = ? LIMIT 1",
        "SELECT 1 FROM activity_log WHERE user_id = ? LIMIT 1",
        "SELECT 1 FROM payment_qr WHERE created_by = ? OR paid_by = ? LIMIT 1",
        "SELECT 1 FROM inventory_logs WHERE user_id = ? LIMIT 1",
    ] as $sql) {
        try {
            $q = $conn->prepare($sql);
            if (substr_count($sql, '?') === 2) { $q->bind_param("ii", $user_id, $user_id); } else { $q->bind_param("i", $user_id); }
            $q->execute();
            if ($q->get_result()->num_rows > 0) { $has_history = true; }
            $q->close();
        } catch (Throwable $e) { /* ตารางนั้นยังไม่มี — ข้าม */ }
        if ($has_history) break;
    }

    if ($has_history) {
        $s = $conn->prepare("UPDATE users SET is_active = 0 WHERE user_id = ?");
        $s->bind_param("i", $user_id); $s->execute(); $s->close();
        log_activity($conn, 'update', 'users', $user_id, "ปิดใช้งานพนักงาน '{$u['name']}' (มีประวัติการทำงานในระบบ จึงไม่ลบเพื่อรักษา audit trail)");
        flash('warn', 'พนักงานคนนี้มีประวัติการทำงานในระบบ จึงเปลี่ยนเป็น "ปิดใช้งาน" แทนการลบ — ประวัติและ Audit log ยังครบ และเขาเข้าระบบไม่ได้ทันที');
        header("Location: staff_manage.php"); exit();
    }

    if ($u['photo'] && is_file(STAFF_PHOTO_DIR . $u['photo'])) @unlink(STAFF_PHOTO_DIR . $u['photo']);
    $s = $conn->prepare("DELETE FROM users WHERE user_id = ?");
    $s->bind_param("i", $user_id); $s->execute(); $s->close();

    log_activity($conn, 'delete', 'users', $user_id, "ลบบัญชีพนักงาน '{$u['name']}'");
    flash('ok', 'ลบพนักงานเรียบร้อยแล้ว');
    header("Location: staff_manage.php"); exit();
}

header("Location: staff_manage.php");
exit();
