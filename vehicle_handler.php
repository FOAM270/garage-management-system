<?php
/**
 * vehicle_handler.php — Backend ของระบบติดตามรถ
 * ทุก action ผ่าน: CSRF → Permission → Server Validation → DB → Timeline → Audit Log
 */
require_once 'config.php';
require_once 'lib_vehicle.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("Location: vehicles.php"); exit(); }
verify_csrf();

$action = $_POST['action'] ?? '';

/** บันทึก timeline + audit พร้อมกัน คืนค่า event_id */
function push_event($conn, int $vehicle_id, ?int $job_id, string $type, string $title,
                    string $desc = '', ?string $status = null, ?int $progress = null): int {
    $uid   = (int)$_SESSION['user_id'];
    $sname = $_SESSION['name'] ?? '';
    $stmt = $conn->prepare(
        "INSERT INTO vehicle_events (vehicle_id, job_id, event_type, title, description, status, progress_percent, performed_by, staff_name)
         VALUES (?,?,?,?,?,?,?,?,?)"
    );
    // created_at ใช้ DEFAULT CURRENT_TIMESTAMP ของ MySQL เสมอ — ไม่รับเวลาจาก client
    $stmt->bind_param("iissssiis", $vehicle_id, $job_id, $type, $title, $desc, $status, $progress, $uid, $sname);
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();
    return $id;
}

// ============================================================
// ➕ เพิ่มรถใหม่ — ป้องกันทะเบียนซ้ำ (ข้อ 4 / 5)
// ============================================================
if ($action === 'create_vehicle') {
    require_can('vehicle.create');

    $plate_input = trim($_POST['plate'] ?? '');
    $norm        = normalize_plate($plate_input);
    $split       = split_plate_province($plate_input);

    // --- Server-side validation ---
    $errors = [];
    if ($plate_input === '')            $errors[] = 'กรุณากรอกทะเบียนรถ';
    if ($norm !== '' && mb_strlen($norm) < 3) $errors[] = 'รูปแบบทะเบียนรถไม่ถูกต้อง';
    if (trim($_POST['cust_name'] ?? '') === '')  $errors[] = 'กรุณากรอกชื่อลูกค้า';
    if (trim($_POST['cust_phone'] ?? '') === '') $errors[] = 'กรุณากรอกเบอร์โทรศัพท์ลูกค้า';

    if ($errors) { flash('err', implode(' · ', $errors)); header("Location: vehicles.php?new=1"); exit(); }

    // --- ตรวจซ้ำก่อน เพื่อให้ error สวย (DB ยังเป็นด่านสุดท้ายอยู่ดี) ---
    $s = $conn->prepare("SELECT id, plate_raw FROM vehicles WHERE plate_normalized = ?");
    $s->bind_param("s", $norm); $s->execute();
    $dup = $s->get_result()->fetch_assoc(); $s->close();
    if ($dup) {
        flash('err', "ทะเบียนรถนี้มีอยู่ในระบบแล้ว ({$dup['plate_raw']}) — ระบบเปิดข้อมูลรถคันเดิมให้แล้ว");
        header("Location: vehicle_detail.php?id=" . (int)$dup['id']);
        exit();
    }

    $cust_name  = trim($_POST['cust_name']);
    $cust_phone = trim($_POST['cust_phone']);
    $cust_addr  = trim($_POST['cust_address'] ?? '');

    $conn->begin_transaction();
    try {
        // ลูกค้า: มีเบอร์นี้แล้วใช้คนเดิม ไม่สร้างซ้ำ
        $s = $conn->prepare("SELECT id FROM customers WHERE phone = ?");
        $s->bind_param("s", $cust_phone); $s->execute();
        $c = $s->get_result()->fetch_assoc(); $s->close();
        if ($c) {
            $customer_id = (int)$c['id'];
        } else {
            $s = $conn->prepare("INSERT INTO customers (name, phone, address) VALUES (?,?,?)");
            $s->bind_param("sss", $cust_name, $cust_phone, $cust_addr);
            $s->execute(); $customer_id = $s->insert_id; $s->close();
        }

        $brand  = trim($_POST['brand'] ?? '');
        $model  = trim($_POST['model_name'] ?? '');
        $year   = ($_POST['model_year'] ?? '') !== '' ? (int)$_POST['model_year'] : null;
        $color  = trim($_POST['color'] ?? '');
        $vin    = trim($_POST['vin'] ?? '');
        $due    = ($_POST['due_at'] ?? '') !== '' ? $_POST['due_at'] . ' 18:00:00' : null;
        $status = 'received';
        $prog   = status_default_progress($status);

        $s = $conn->prepare(
            "INSERT INTO vehicles (plate_raw, plate_normalized, plate_province, customer_id, brand, model_name,
             model_year, color, vin, current_status, progress_percent, received_at, due_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),?)"
        );
        $s->bind_param("sssississsis", $split['plate'], $norm, $split['province'], $customer_id,
            $brand, $model, $year, $color, $vin, $status, $prog, $due);
        $s->execute(); $vehicle_id = $s->insert_id; $s->close();

        push_event($conn, $vehicle_id, null, 'created', 'รับรถเข้าระบบ',
            "ทะเบียน {$split['plate']} · เจ้าของ $cust_name", $status, $prog);

        $conn->commit();
    } catch (mysqli_sql_exception $ex) {
        $conn->rollback();
        // ✅ ด่านสุดท้าย: UNIQUE constraint ของ DB (เผื่อมีคนกดพร้อมกัน 2 เครื่อง)
        if ($ex->getCode() === 1062) {
            flash('err', 'ทะเบียนรถนี้มีอยู่ในระบบแล้ว ไม่สามารถสร้างซ้ำได้');
            header("Location: vehicles.php"); exit();
        }
        flash('err', 'บันทึกไม่สำเร็จ กรุณาลองใหม่อีกครั้ง');
        header("Location: vehicles.php"); exit();
    }

    log_activity($conn, 'create', 'vehicles', $vehicle_id, "เพิ่มรถใหม่ ทะเบียน '{$split['plate']}' เจ้าของ '$cust_name'");
    flash('ok', 'เพิ่มรถเข้าระบบเรียบร้อยแล้ว');
    header("Location: vehicle_detail.php?id=$vehicle_id");
    exit();
}

// ============================================================
// ✏️ แก้ไขข้อมูลรถ — คง vehicle_id เดิมไว้เสมอ (ข้อ 4)
// ============================================================
if ($action === 'update_vehicle') {
    require_can('vehicle.edit');
    $vehicle_id = (int)$_POST['vehicle_id'];

    $plate_input = trim($_POST['plate'] ?? '');
    $norm  = normalize_plate($plate_input);
    $split = split_plate_province($plate_input);
    if ($norm === '') { flash('err', 'กรุณากรอกทะเบียนรถ'); header("Location: vehicle_detail.php?id=$vehicle_id"); exit(); }

    // ทะเบียนใหม่ต้องไม่ไปชนคันอื่น (ยกเว้นตัวเอง)
    $s = $conn->prepare("SELECT id FROM vehicles WHERE plate_normalized = ? AND id <> ?");
    $s->bind_param("si", $norm, $vehicle_id); $s->execute();
    $dup = $s->get_result()->fetch_assoc(); $s->close();
    if ($dup) {
        flash('err', 'ทะเบียนรถนี้ถูกใช้กับรถคันอื่นในระบบแล้ว');
        header("Location: vehicle_detail.php?id=$vehicle_id"); exit();
    }

    $brand = trim($_POST['brand'] ?? '');  $model = trim($_POST['model_name'] ?? '');
    $year  = ($_POST['model_year'] ?? '') !== '' ? (int)$_POST['model_year'] : null;
    $color = trim($_POST['color'] ?? '');  $vin   = trim($_POST['vin'] ?? '');
    $due   = ($_POST['due_at'] ?? '') !== '' ? $_POST['due_at'] . ' 18:00:00' : null;

    $s = $conn->prepare(
        "UPDATE vehicles SET plate_raw=?, plate_normalized=?, plate_province=?, brand=?, model_name=?,
         model_year=?, color=?, vin=?, due_at=? WHERE id=?"
    );
    $s->bind_param("sssssisssi", $split['plate'], $norm, $split['province'], $brand, $model,
        $year, $color, $vin, $due, $vehicle_id);
    $s->execute(); $s->close();

    push_event($conn, $vehicle_id, null, 'note', 'แก้ไขข้อมูลรถ', 'อัปเดตรายละเอียดรถในระบบ');
    log_activity($conn, 'update', 'vehicles', $vehicle_id, "แก้ไขข้อมูลรถทะเบียน '{$split['plate']}'");
    flash('ok', 'บันทึกข้อมูลรถเรียบร้อยแล้ว');
    header("Location: vehicle_detail.php?id=$vehicle_id"); exit();
}

// ============================================================
// 📸 เพิ่มความคืบหน้า + รูป (ข้อ 2 / 3 / 23)
// ============================================================
if ($action === 'add_progress') {
    require_can('event.create');
    $vehicle_id = (int)$_POST['vehicle_id'];
    $status     = $_POST['status'] ?? '';
    $title      = trim($_POST['title'] ?? '');
    $desc       = trim($_POST['description'] ?? '');

    if (!is_valid_status($status)) { flash('err', 'สถานะไม่ถูกต้อง'); header("Location: vehicle_detail.php?id=$vehicle_id"); exit(); }
    if ($title === '') $title = status_label($status);

    $progress = ($_POST['progress'] ?? '') !== ''
        ? max(0, min(100, (int)$_POST['progress']))
        : status_default_progress($status);

    // สถานะเดิม ใช้เขียน audit ว่าเปลี่ยนจากอะไรเป็นอะไร
    $s = $conn->prepare("SELECT plate_raw, current_status FROM vehicles WHERE id = ?");
    $s->bind_param("i", $vehicle_id); $s->execute();
    $veh = $s->get_result()->fetch_assoc(); $s->close();
    if (!$veh) { flash('err', 'ไม่พบรถคันนี้'); header("Location: vehicles.php"); exit(); }

    $conn->begin_transaction();
    try {
        $s = $conn->prepare("UPDATE vehicles SET current_status=?, progress_percent=? WHERE id=?");
        $s->bind_param("sii", $status, $progress, $vehicle_id);
        $s->execute(); $s->close();

        $event_id = push_event($conn, $vehicle_id, null, 'status_change', $title, $desc, $status, $progress);

        // ---- รูปแนบ (หลายไฟล์) ----
        $saved = 0; $failed = [];
        foreach (normalize_files_array($_FILES['photos'] ?? []) as $f) {
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            $res = save_uploaded_image($f, VEHICLE_PHOTO_DIR, 'veh' . $vehicle_id);
            if (!$res['ok']) { $failed[] = $res['error']; continue; }
            $uid = (int)$_SESSION['user_id']; $sname = $_SESSION['name'] ?? '';
            $cap = trim($_POST['photo_caption'] ?? '');
            $ps = $conn->prepare(
                "INSERT INTO vehicle_photos (vehicle_id, event_id, file_name, caption, uploaded_by, staff_name)
                 VALUES (?,?,?,?,?,?)"
            );
            $ps->bind_param("iissis", $vehicle_id, $event_id, $res['filename'], $cap, $uid, $sname);
            $ps->execute(); $ps->close();
            $saved++;
        }
        $conn->commit();

        $msg = 'บันทึกความคืบหน้าเรียบร้อยแล้ว';
        if ($saved)  $msg .= " (แนบรูป $saved รูป)";
        if ($failed) $msg .= ' · บางรูปไม่สำเร็จ: ' . implode(', ', array_unique($failed));
        flash($failed ? 'warn' : 'ok', $msg);
    } catch (Throwable $ex) {
        $conn->rollback();
        flash('err', 'บันทึกไม่สำเร็จ กรุณาลองใหม่');
        header("Location: vehicle_detail.php?id=$vehicle_id"); exit();
    }

    log_activity($conn, 'update', 'vehicles', $vehicle_id,
        "เปลี่ยนสถานะรถ '{$veh['plate_raw']}' จาก '" . status_label($veh['current_status']) .
        "' เป็น '" . status_label($status) . "' ($progress%)" . ($saved ? " + อัปโหลดรูป $saved รูป" : ''));

    header("Location: vehicle_detail.php?id=$vehicle_id"); exit();
}

// ============================================================
// 🗑️ ลบรูป (admin เท่านั้น)
// ============================================================
if ($action === 'delete_photo') {
    require_can('photo.delete');
    $photo_id = (int)$_POST['photo_id'];

    $s = $conn->prepare("SELECT vehicle_id, file_name FROM vehicle_photos WHERE id = ?");
    $s->bind_param("i", $photo_id); $s->execute();
    $p = $s->get_result()->fetch_assoc(); $s->close();
    if (!$p) { flash('err', 'ไม่พบรูปนี้'); header("Location: vehicles.php"); exit(); }

    $path = VEHICLE_PHOTO_DIR . $p['file_name'];
    if (is_file($path)) @unlink($path);

    $s = $conn->prepare("DELETE FROM vehicle_photos WHERE id = ?");
    $s->bind_param("i", $photo_id); $s->execute(); $s->close();

    log_activity($conn, 'delete', 'vehicle_photos', $photo_id, "ลบรูปภาพรถ (vehicle_id={$p['vehicle_id']})");
    flash('ok', 'ลบรูปเรียบร้อยแล้ว');
    header("Location: vehicle_detail.php?id=" . (int)$p['vehicle_id']); exit();
}

header("Location: vehicles.php");
exit();
