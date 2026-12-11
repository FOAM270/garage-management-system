<?php
/**
 * payment_handler.php — จัดการ QR ชำระเงิน (admin เท่านั้น)
 * create_qr / mark_paid / cancel_qr / save_settings
 * ทุก action ผ่าน: login admin → CSRF → ตรวจข้อมูลฝั่งเซิร์ฟเวอร์ → DB → audit log
 */
require_once 'config.php';
require_once 'lib_vehicle.php';
require_once 'lib_payment.php';
require_login(['admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("Location: payments.php"); exit(); }
verify_csrf();

$action = $_POST['action'] ?? '';

/** กลับไปหน้าที่กดมา (บิล / หน้าบิลและการรับเงิน / หน้า QR) — รับเฉพาะ id ตัวเลขและตัวกรองที่อนุญาต ไม่รับ URL จากผู้ใช้ */
function pay_back(): void {
    $job  = (int)($_POST['back_job'] ?? 0);
    $hist = (int)($_POST['back_history'] ?? 0);
    $back = $_POST['back'] ?? '';
    if ($back === 'invoice') {
        if ($hist > 0) { header("Location: invoice.php?history_id=$hist"); exit(); }
        if ($job > 0)  { header("Location: invoice.php?customer_id=$job"); exit(); }
    }
    if ($back === 'bills') {
        parse_str((string)($_POST['back_qs'] ?? ''), $q);
        $q = array_intersect_key(is_array($q) ? $q : [], array_flip(['period', 'day_val', 'month_val', 'year_val', 'plate', 'pay', 'page']));
        $q = array_filter(array_map('strval', array_filter($q, 'is_scalar')), fn($v) => $v !== '');
        header("Location: history.php" . ($q ? '?' . http_build_query($q) : ''));
        exit();
    }
    header("Location: payments.php");
    exit();
}

/** ใบงานนี้ผูกกับรถคันไหน (ใบงานเก่าที่ยังไม่ผูก ให้หาจากทะเบียนที่ normalize แล้ว) */
function pay_resolve_vehicle($conn, array $job): ?int {
    if ($job['vehicle_id'] !== null) return (int)$job['vehicle_id'];
    $norm = normalize_plate((string)$job['plate']);
    $s = $conn->prepare("SELECT id FROM vehicles WHERE plate_normalized = ?");
    $s->bind_param("s", $norm); $s->execute();
    $v = $s->get_result()->fetch_assoc(); $s->close();
    return $v ? (int)$v['id'] : null;
}

/** บิลที่ปิดงานแล้วมียอดแน่นอน — ห้ามเก็บ/สร้าง QR เกินยอดคงเหลือ (ใบงานที่ยังไม่ปิดรับมัดจำได้อิสระ) */
function pay_guard_amount($conn, int $job_id, string $amount): ?string {
    [$closed, $total] = pay_job_bill($conn, $job_id);
    if (!$closed) return null;
    $balance = max(0.0, $total - pay_paid_total(pay_for_job($conn, $job_id)));
    if ((float)$amount > $balance + 0.005) {
        return 'ยอดเกินยอดคงเหลือของบิลนี้ (คงเหลือ ฿' . pay_money($balance) . ')';
    }
    return null;
}

// ============================================================
// ➕ สร้าง QR ชำระเงิน — admin กำหนดยอดเอง
// ============================================================
if ($action === 'create_qr') {
    $job_id = (int)($_POST['job_id'] ?? 0);
    $amount = pay_parse_money((string)($_POST['amount'] ?? ''));
    $note   = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);

    if ($amount === null) {
        flash('err', 'กรุณากรอกยอดเงินให้ถูกต้อง (มากกว่า 0 และไม่เกิน 99,999,999.99 บาท)');
        pay_back();
    }

    $pp_id = pay_get_setting($conn, 'promptpay_id');
    if (pp_normalize_id($pp_id) === null) {
        flash('err', 'ยังไม่ได้ตั้งค่าเลขพร้อมเพย์ของร้าน — ไปตั้งค่าที่หน้า "การชำระเงิน" ก่อน');
        pay_back();
    }

    $s = $conn->prepare("SELECT customer_id, plate, vehicle_id FROM customer WHERE customer_id = ?");
    $s->bind_param("i", $job_id); $s->execute();
    $job = $s->get_result()->fetch_assoc(); $s->close();
    if (!$job) { flash('err', 'ไม่พบใบงานนี้ในระบบ'); pay_back(); }

    if ($msg = pay_guard_amount($conn, (int)$job['customer_id'], $amount)) { flash('err', $msg); pay_back(); }

    // หา vehicle ให้ลูกค้าเห็น QR ในหน้าของตัวเอง (ใบงานเก่าที่ยังไม่ผูกรถ ให้หาจากทะเบียนที่ normalize แล้ว)
    $vehicle_id = $job['vehicle_id'] !== null ? (int)$job['vehicle_id'] : null;
    if ($vehicle_id === null) {
        $norm = normalize_plate((string)$job['plate']);
        $s = $conn->prepare("SELECT id FROM vehicles WHERE plate_normalized = ?");
        $s->bind_param("s", $norm); $s->execute();
        $v = $s->get_result()->fetch_assoc(); $s->close();
        if ($v) $vehicle_id = (int)$v['id'];
    }

    // payload สร้างที่เซิร์ฟเวอร์จากยอดที่ผ่านการตรวจแล้วเท่านั้น
    $payload   = pp_payload($pp_id, (float)$amount);
    $note_db   = ($note !== '') ? $note : null;
    $uid       = (int)$_SESSION['user_id'];
    $uname     = $_SESSION['name'] ?? '';
    $plate     = (string)$job['plate'];
    $job_id_db = (int)$job['customer_id'];

    $s = $conn->prepare(
        "INSERT INTO payment_qr (job_id, vehicle_id, plate, amount, promptpay_id, payload, note, created_by, created_by_name)
         VALUES (?,?,?,?,?,?,?,?,?)"
    );
    $s->bind_param("iisssssis", $job_id_db, $vehicle_id, $plate, $amount, $pp_id, $payload, $note_db, $uid, $uname);
    $s->execute();
    $new_id = $s->insert_id;
    $s->close();

    log_activity($conn, 'create', 'payment_qr', $new_id,
        "สร้าง QR ชำระเงิน ฿" . pay_money($amount) . " ทะเบียน '$plate' (ใบงาน #$job_id_db)" . ($note !== '' ? " หมายเหตุ: $note" : ''));
    flash('ok', 'สร้าง QR ชำระเงิน ฿' . pay_money($amount) . ' เรียบร้อยแล้ว — ลูกค้าจะเห็นในหน้าของตัวเอง');
    pay_back();
}

// ============================================================
// 💵 บันทึกการรับเงินสด/โอนธนาคาร (ไม่ผ่าน QR) — บันทึกเป็น "ชำระแล้ว" ทันที
// ============================================================
if ($action === 'record_payment') {
    $job_id = (int)($_POST['job_id'] ?? 0);
    $amount = pay_parse_money((string)($_POST['amount'] ?? ''));
    $method = in_array($_POST['method'] ?? '', ['cash', 'transfer'], true) ? $_POST['method'] : 'cash';
    $note   = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);
    if ($amount === null) {
        flash('err', 'กรุณากรอกยอดเงินให้ถูกต้อง (มากกว่า 0 และไม่เกิน 99,999,999.99 บาท)');
        pay_back();
    }
    $s = $conn->prepare("SELECT customer_id, plate, vehicle_id FROM customer WHERE customer_id = ?");
    $s->bind_param("i", $job_id); $s->execute();
    $job = $s->get_result()->fetch_assoc(); $s->close();
    if (!$job) { flash('err', 'ไม่พบใบงานนี้ในระบบ'); pay_back(); }
    if ($msg = pay_guard_amount($conn, (int)$job['customer_id'], $amount)) { flash('err', $msg); pay_back(); }

    $vehicle_id = pay_resolve_vehicle($conn, $job);
    $note_db = ($note !== '') ? $note : null;
    $uid = (int)$_SESSION['user_id']; $uname = $_SESSION['name'] ?? '';
    $plate = (string)$job['plate']; $job_id_db = (int)$job['customer_id'];

    $s = $conn->prepare(
        "INSERT INTO payment_qr (job_id, vehicle_id, plate, amount, promptpay_id, payload, note, status, method,
                                 created_by, created_by_name, paid_at, paid_by, paid_by_name)
         VALUES (?,?,?,?,'','',?,'paid',?,?,?,NOW(),?,?)"
    );
    $s->bind_param("iissssisis", $job_id_db, $vehicle_id, $plate, $amount, $note_db, $method, $uid, $uname, $uid, $uname);
    $s->execute(); $new_id = $s->insert_id; $s->close();

    log_activity($conn, 'create', 'payment_qr', $new_id,
        "บันทึกรับเงิน(" . pay_method_label($method) . ") ฿" . pay_money($amount) . " ทะเบียน '$plate' (ใบงาน #$job_id_db)");
    flash('ok', 'บันทึกการรับเงิน' . pay_method_label($method) . ' ฿' . pay_money($amount) . ' เรียบร้อยแล้ว');
    pay_back();
}

// ============================================================
// ✅ ยืนยันว่าได้รับเงินแล้ว / ❌ ยกเลิก (เปลี่ยนได้เฉพาะจากสถานะ "รอชำระ")
// ============================================================
if ($action === 'mark_paid' || $action === 'cancel_qr') {
    $id = (int)($_POST['id'] ?? 0);

    $s = $conn->prepare("SELECT id, amount, plate, status FROM payment_qr WHERE id = ?");
    $s->bind_param("i", $id); $s->execute();
    $p = $s->get_result()->fetch_assoc(); $s->close();
    if (!$p) { flash('err', 'ไม่พบรายการชำระเงินนี้'); pay_back(); }

    if ($action === 'mark_paid') {
        $uid = (int)$_SESSION['user_id']; $uname = $_SESSION['name'] ?? '';
        $s = $conn->prepare("UPDATE payment_qr SET status='paid', paid_at=NOW(), paid_by=?, paid_by_name=? WHERE id=? AND status='pending'");
        $s->bind_param("isi", $uid, $uname, $id);
        $s->execute(); $changed = $s->affected_rows; $s->close();
        if ($changed < 1) { flash('warn', 'รายการนี้ถูกเปลี่ยนสถานะไปแล้ว (ไม่ได้บันทึกซ้ำ)'); pay_back(); }
        log_activity($conn, 'update', 'payment_qr', $id, "ยืนยันรับชำระเงิน ฿" . pay_money($p['amount']) . " ทะเบียน '{$p['plate']}'");
        flash('ok', 'บันทึกว่าได้รับเงิน ฿' . pay_money($p['amount']) . ' แล้ว');
    } else {
        $s = $conn->prepare("UPDATE payment_qr SET status='cancelled', cancelled_at=NOW() WHERE id=? AND status='pending'");
        $s->bind_param("i", $id);
        $s->execute(); $changed = $s->affected_rows; $s->close();
        if ($changed < 1) { flash('warn', 'รายการนี้ถูกเปลี่ยนสถานะไปแล้ว (ไม่ได้ยกเลิกซ้ำ)'); pay_back(); }
        log_activity($conn, 'update', 'payment_qr', $id, "ยกเลิก QR ชำระเงิน ฿" . pay_money($p['amount']) . " ทะเบียน '{$p['plate']}'");
        flash('ok', 'ยกเลิก QR เรียบร้อยแล้ว');
    }
    pay_back();
}

// ============================================================
// ⚙️ ตั้งค่าบัญชีพร้อมเพย์ของร้าน
// ============================================================
if ($action === 'save_settings') {
    $pp_new = pp_normalize_id((string)($_POST['promptpay_id'] ?? ''));
    $name   = mb_substr(trim((string)($_POST['promptpay_name'] ?? '')), 0, 100);

    if ($pp_new === null) {
        flash('err', 'เลขพร้อมเพย์ไม่ถูกต้อง — ใช้เบอร์มือถือ 10 หลัก (ขึ้นต้น 0) หรือเลขบัตรประชาชน/นิติบุคคล 13 หลัก');
        header("Location: payments.php"); exit();
    }
    pay_set_setting($conn, 'promptpay_id', $pp_new);
    pay_set_setting($conn, 'promptpay_name', $name);

    // audit log ไม่เก็บเลขเต็ม
    log_activity($conn, 'update', 'shop_settings', null, 'ตั้งค่าบัญชีพร้อมเพย์ของร้าน (' . pay_mask_id($pp_new) . ')');
    flash('ok', 'บันทึกบัญชีพร้อมเพย์เรียบร้อยแล้ว — QR ที่สร้างใหม่จะใช้บัญชีนี้');
    header("Location: payments.php"); exit();
}

header("Location: payments.php");
exit();
