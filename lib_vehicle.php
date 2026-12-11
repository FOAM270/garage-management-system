<?php
/**
 * lib_vehicle.php — ฟังก์ชันกลางของระบบติดตามรถ
 * include ไฟล์นี้ต่อจาก config.php เสมอ
 */

// ============================================================
// 1) NORMALIZATION ทะเบียนรถ (ข้อ 4)
// ============================================================

/** รายชื่อจังหวัดที่ใช้ตัดออกจากทะเบียนก่อน normalize */
function thai_provinces(): array {
    return ['กรุงเทพมหานคร','กรุงเทพฯ','กรุงเทพ','กทม','นนทบุรี','ปทุมธานี','สมุทรปราการ','สมุทรสาคร','สมุทรสงคราม',
    'นครปฐม','อยุธยา','พระนครศรีอยุธยา','อ่างทอง','ลพบุรี','สิงห์บุรี','ชัยนาท','สระบุรี','ชลบุรี','ระยอง','จันทบุรี',
    'ตราด','ฉะเชิงเทรา','ปราจีนบุรี','นครนายก','สระแก้ว','นครราชสีมา','โคราช','บุรีรัมย์','สุรินทร์','ศรีสะเกษ',
    'อุบลราชธานี','ยโสธร','ชัยภูมิ','อำนาจเจริญ','หนองบัวลำภู','ขอนแก่น','อุดรธานี','เลย','หนองคาย','มหาสารคาม',
    'ร้อยเอ็ด','กาฬสินธุ์','สกลนคร','นครพนม','มุกดาหาร','บึงกาฬ','เชียงใหม่','ลำพูน','ลำปาง','อุตรดิตถ์','แพร่',
    'น่าน','พะเยา','เชียงราย','แม่ฮ่องสอน','นครสวรรค์','อุทัยธานี','กำแพงเพชร','ตาก','สุโขทัย','พิษณุโลก',
    'พิจิตร','เพชรบูรณ์','ราชบุรี','กาญจนบุรี','สุพรรณบุรี','เพชรบุรี','ประจวบคีรีขันธ์','นครศรีธรรมราช','กระบี่',
    'พังงา','ภูเก็ต','สุราษฎร์ธานี','ระนอง','ชุมพร','สงขลา','สตูล','ตรัง','พัทลุง','ปัตตานี','ยะลา','นราธิวาส'];
}

/**
 * แยกจังหวัดออกจากข้อความทะเบียน
 * คืนค่า ['plate' => ส่วนทะเบียน, 'province' => จังหวัด|null]
 */
function split_plate_province(string $input): array {
    $input = trim(preg_replace('/\s+/u', ' ', $input));
    foreach (thai_provinces() as $prov) {
        if (mb_strpos($input, $prov) !== false) {
            $plate = trim(str_replace($prov, '', $input));
            return ['plate' => $plate, 'province' => $prov];
        }
    }
    return ['plate' => $input, 'province' => null];
}

/**
 * ✅ กุญแจกันทะเบียนซ้ำ
 * ตัดช่องว่าง ขีด จุด และจังหวัดออก แปลงอังกฤษเป็นตัวพิมพ์ใหญ่
 * "กข-1234" / "กข 1234" / " กข1234 " / "กข 1234 กรุงเทพมหานคร" → "กข1234"
 */
function normalize_plate(string $input): string {
    $parts = split_plate_province($input);
    $p = $parts['plate'];
    $p = preg_replace('/[\s\-\.\_\/]+/u', '', $p);        // ตัดช่องว่าง/ขีด/จุด
    $p = preg_replace('/[^\p{Thai}\p{L}0-9]/u', '', $p);  // เหลือเฉพาะตัวอักษรกับตัวเลข
    return mb_strtoupper($p, 'UTF-8');
}

// ============================================================
// 2) สถานะรถ (ข้อ 1 / 17)
// ============================================================

/** key => [ชื่อไทย, %ความคืบหน้าเริ่มต้น, คลาสสี] */
function vehicle_statuses(): array {
    return [
        'received'   => ['รับรถแล้ว',        5,   'st-received'],
        'inspecting' => ['ตรวจสอบสภาพรถ',   15,  'st-inspecting'],
        'waiting'    => ['รออะไหล่',         25,  'st-waiting'],
        'repairing'  => ['กำลังซ่อม',         50,  'st-repairing'],
        'painting'   => ['กำลังทำสี',         65,  'st-painting'],
        'testing'    => ['ตรวจสอบระบบ',      80,  'st-testing'],
        'cleaning'   => ['ทำความสะอาด',      88,  'st-cleaning'],
        'qc'         => ['รอตรวจรับ',        95,  'st-qc'],
        'done'       => ['เสร็จสิ้น',         100, 'st-done'],
        'delivered'  => ['ส่งมอบแล้ว',        100, 'st-delivered'],
    ];
}

function status_label(?string $key): string {
    $s = vehicle_statuses();
    return $s[$key][0] ?? ($key ?: '-');
}
function status_default_progress(?string $key): int {
    $s = vehicle_statuses();
    return $s[$key][1] ?? 0;
}
function status_class(?string $key): string {
    $s = vehicle_statuses();
    return $s[$key][2] ?? 'st-received';
}
function is_valid_status(?string $key): bool {
    return $key !== null && array_key_exists($key, vehicle_statuses());
}

/** ประโยคเต็มภาษาไทยธรรมดา อธิบายว่ารถอยู่ขั้นไหน — ใช้แทน badge+% ซึ่งลูกค้าทั่วไปอ่านไม่ออกว่าหมายถึงอะไร */
function status_sentence(?string $key): string {
    $s = [
        'received'   => 'เราได้รับรถของคุณเข้าอู่เรียบร้อยแล้ว กำลังจะเริ่มตรวจสอบ',
        'inspecting' => 'ทีมช่างกำลังตรวจสอบสภาพรถของคุณอยู่',
        'waiting'    => 'ตรวจพบจุดที่ต้องซ่อม ตอนนี้กำลังรออะไหล่',
        'repairing'  => 'ทีมช่างกำลังลงมือซ่อมรถของคุณ',
        'painting'   => 'กำลังทำสีรถของคุณอยู่',
        'testing'    => 'ซ่อมเสร็จแล้ว กำลังตรวจสอบระบบต่างๆ ให้แน่ใจว่าใช้งานได้ดี',
        'cleaning'   => 'กำลังทำความสะอาดรถก่อนส่งคืนให้คุณ',
        'qc'         => 'รถพร้อมแล้ว กำลังตรวจสอบคุณภาพขั้นสุดท้าย',
        'done'       => 'รถของคุณซ่อมเสร็จเรียบร้อยแล้ว พร้อมให้มารับได้เลย',
        'delivered'  => 'ส่งมอบรถเรียบร้อยแล้ว ขอบคุณที่ไว้วางใจให้เราดูแลรถของคุณ',
    ];
    return $s[$key] ?? 'กำลังดำเนินการ';
}

// ============================================================
// 3) วันเวลาแบบไทย (ข้อ 2)
// ============================================================

function thai_month_short(int $m): string {
    return ['','ม.ค.','ก.พ.','มี.ค.','เม.ย.','พ.ค.','มิ.ย.','ก.ค.','ส.ค.','ก.ย.','ต.ค.','พ.ย.','ธ.ค.'][$m] ?? '';
}
function thai_month_full(int $m): string {
    return ['','มกราคม','กุมภาพันธ์','มีนาคม','เมษายน','พฤษภาคม','มิถุนายน','กรกฎาคม','สิงหาคม','กันยายน','ตุลาคม','พฤศจิกายน','ธันวาคม'][$m] ?? '';
}
/** 16 กันยายน 2569 เวลา 14:35 น. */
function thai_datetime(?string $dt, bool $full = true): string {
    if (!$dt) return '-';
    $ts = strtotime($dt);
    $d = (int)date('j', $ts); $m = (int)date('n', $ts); $y = (int)date('Y', $ts) + 543;
    $month = $full ? thai_month_full($m) : thai_month_short($m);
    return "$d $month $y เวลา " . date('H:i', $ts) . " น.";
}
function thai_date(?string $dt): string {
    if (!$dt) return '-';
    $ts = strtotime($dt);
    return (int)date('j', $ts) . ' ' . thai_month_short((int)date('n', $ts)) . ' ' . ((int)date('Y', $ts) + 543);
}

// ============================================================
// 4) PERMISSION MATRIX (ข้อ 6 / 10)
// ============================================================

function can(string $ability): bool {
    $role = $_SESSION['role_name'] ?? null;
    if ($role === null) return false;

    $matrix = [
        'admin' => ['vehicle.create','vehicle.edit','vehicle.delete','vehicle.view',
                    'event.create','event.delete','photo.upload','photo.delete',
                    'staff.manage','staff.view_idcard','customer.manage','audit.view','parts.manage'],
        // staff ทำงานหน้างานได้ แต่แตะข้อมูลบุคคล/สิทธิ์ไม่ได้
        'staff' => ['vehicle.view','vehicle.create','event.create','photo.upload'],
    ];
    return in_array($ability, $matrix[$role] ?? [], true);
}

/** บล็อกทันทีถ้าไม่มีสิทธิ์ (ใช้ในไฟล์ handler ทุกตัว) */
function require_can(string $ability): void {
    if (!can($ability)) {
        header("Location: dashboard.php?status=no_permission");
        exit();
    }
}

// ============================================================
// 5) CSRF (ข้อ 10)
// ============================================================

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}
function verify_csrf(): void {
    $sent = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $sent)) {
        http_response_code(419);
        die('เซสชันหมดอายุหรือคำขอไม่ถูกต้อง กรุณารีเฟรชหน้าแล้วลองใหม่');
    }
}

// ============================================================
// 6) เลขบัตรประชาชน (ข้อ 8)
// ============================================================

/** ตรวจ checksum ตามมาตรฐานบัตรประชาชนไทย 13 หลัก */
function validate_thai_id(string $id): bool {
    $id = preg_replace('/\D/', '', $id);
    if (strlen($id) !== 13) return false;
    $sum = 0;
    for ($i = 0; $i < 12; $i++) { $sum += (int)$id[$i] * (13 - $i); }
    return ((11 - ($sum % 11)) % 10) === (int)$id[12];
}

/** แสดงเป็น *********1234 — เรียกใช้ทุกครั้งที่จะพ่นออกหน้าจอ */
function mask_id_card(?string $id): string {
    if (!$id) return '-';
    $id = preg_replace('/\D/', '', $id);
    if (strlen($id) < 4) return str_repeat('*', strlen($id));
    return str_repeat('*', strlen($id) - 4) . substr($id, -4);
}

// ============================================================
// 7) อัปโหลดรูป (ข้อ 9 / 10 / 23)
// ============================================================

define('VEHICLE_PHOTO_DIR', __DIR__ . '/assets/vehicles/');
define('STAFF_PHOTO_DIR',   __DIR__ . '/assets/staff/');

/**
 * ตรวจไฟล์ฝั่ง server จริง (ไม่เชื่อ extension หรือ MIME ที่ client ส่งมา)
 * คืนค่า ['ok'=>bool, 'filename'=>?string, 'error'=>string]
 */
function save_uploaded_image(array $file, string $dir, string $prefix): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'filename' => null, 'error' => 'ไม่ได้เลือกไฟล์'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'filename' => null, 'error' => 'อัปโหลดไม่สำเร็จ (error ' . $file['error'] . ')'];
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'filename' => null, 'error' => 'ไฟล์ไม่ถูกต้อง'];
    }
    if ($file['size'] > 8 * 1024 * 1024) {
        return ['ok' => false, 'filename' => null, 'error' => 'ไฟล์ใหญ่เกิน 8MB'];
    }

    // ✅ ตรวจจากเนื้อไฟล์จริง ไม่ใช่ชื่อไฟล์
    $info = @getimagesize($file['tmp_name']);
    if ($info === false) {
        return ['ok' => false, 'filename' => null, 'error' => 'ไฟล์นี้ไม่ใช่รูปภาพ'];
    }
    $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!isset($allowed[$info[2]])) {
        return ['ok' => false, 'filename' => null, 'error' => 'รองรับเฉพาะ JPG / PNG / WEBP'];
    }
    $ext = $allowed[$info[2]];

    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return ['ok' => false, 'filename' => null, 'error' => 'สร้างโฟลเดอร์เก็บรูปไม่ได้'];
    }
    if (!is_writable($dir)) {
        return ['ok' => false, 'filename' => null, 'error' => 'โฟลเดอร์เก็บรูปไม่มีสิทธิ์เขียน'];
    }

    $name = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!@move_uploaded_file($file['tmp_name'], $dir . $name)) {
        return ['ok' => false, 'filename' => null, 'error' => 'ย้ายไฟล์ไม่สำเร็จ'];
    }
    return ['ok' => true, 'filename' => $name, 'error' => ''];
}

/** แปลง $_FILES แบบหลายไฟล์ให้วนง่าย */
function normalize_files_array(array $f): array {
    if (!isset($f['name'])) return [];
    if (!is_array($f['name'])) return [$f];
    $out = [];
    foreach (array_keys($f['name']) as $i) {
        $out[] = ['name'=>$f['name'][$i],'type'=>$f['type'][$i],'tmp_name'=>$f['tmp_name'][$i],
                  'error'=>$f['error'][$i],'size'=>$f['size'][$i]];
    }
    return $out;
}

// ============================================================
// 8) ตัวช่วยอื่น
// ============================================================

function flash(string $type, string $msg): void { $_SESSION['flash'] = ['type'=>$type, 'msg'=>$msg]; }
function take_flash(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash']; unset($_SESSION['flash']); return $f;
}
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
