<?php
/**
 * lib_payment.php — ระบบชำระเงินด้วย QR พร้อมเพย์ (มาตรฐาน EMVCo / Thai QR Payment)
 * include ต่อจาก config.php และ lib_vehicle.php เสมอ
 */

// ---------- 1) สร้าง payload พร้อมเพย์ ----------

function pp_tlv(string $id, string $value): string {
    return $id . str_pad((string)strlen($value), 2, '0', STR_PAD_LEFT) . $value;
}

/** CRC16/CCITT-FALSE (poly 0x1021, init 0xFFFF) ตามที่มาตรฐาน EMVCo กำหนดให้ปิดท้าย payload */
function pp_crc16(string $data): string {
    $crc = 0xFFFF;
    for ($i = 0, $n = strlen($data); $i < $n; $i++) {
        $crc ^= (ord($data[$i]) << 8);
        for ($j = 0; $j < 8; $j++) {
            $crc = ($crc & 0x8000) ? ((($crc << 1) ^ 0x1021) & 0xFFFF) : (($crc << 1) & 0xFFFF);
        }
    }
    return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

/** รับเบอร์มือถือ 10 หลักขึ้นต้น 0 หรือเลขบัตรประชาชน/นิติบุคคล 13 หลัก — คืนค่าเฉพาะตัวเลข หรือ null ถ้าไม่ถูกต้อง */
function pp_normalize_id(string $raw): ?string {
    $d = preg_replace('/\D/', '', $raw);
    if (strlen($d) === 10 && $d[0] === '0') return $d;
    if (strlen($d) === 13) return $d;
    return null;
}

/** payload แบบระบุยอดตายตัว (dynamic QR) — ลูกค้าแก้ยอดตอนสแกนไม่ได้ */
function pp_payload(string $id, float $amount): string {
    $id = pp_normalize_id($id);
    if ($id === null) throw new InvalidArgumentException('invalid promptpay id');

    $account  = (strlen($id) === 13) ? pp_tlv('02', $id) : pp_tlv('01', '0066' . substr($id, 1));
    $merchant = pp_tlv('00', 'A000000677010111') . $account;

    $p  = pp_tlv('00', '01');                                   // Payload Format Indicator
    $p .= pp_tlv('01', '12');                                   // 12 = QR ใช้ครั้งเดียว/ระบุยอด
    $p .= pp_tlv('29', $merchant);                              // PromptPay merchant info
    $p .= pp_tlv('53', '764');                                  // สกุลเงิน THB
    $p .= pp_tlv('54', number_format($amount, 2, '.', ''));     // ยอดเงิน
    $p .= pp_tlv('58', 'TH');
    $p .= '6304';
    return $p . pp_crc16($p);
}

// ---------- 2) ยอดเงิน ----------

/** แปลงข้อความที่ admin กรอก ("1,500" / "1500.5") เป็นทศนิยม 2 ตำแหน่ง — คืน null ถ้าไม่ถูกต้อง (ต้อง > 0 และไม่เกิน 99,999,999.99) */
function pay_parse_money(string $raw): ?string {
    $s = str_replace([',', ' ', '฿'], '', trim($raw));
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $s)) return null;
    if ((float)$s <= 0) return null;
    return number_format((float)$s, 2, '.', '');
}

function pay_money($v): string { return number_format((float)$v, 2); }

// ---------- 3) การตั้งค่าร้าน (ใช้ตาราง shop_settings เดิม) ----------

function pay_get_setting($conn, string $key, string $default = ''): string {
    try {
        $s = $conn->prepare("SELECT setting_value FROM shop_settings WHERE setting_key = ?");
        $s->bind_param("s", $key); $s->execute();
        $r = $s->get_result()->fetch_assoc(); $s->close();
        return $r ? (string)$r['setting_value'] : $default;
    } catch (Throwable $e) { return $default; }
}

function pay_set_setting($conn, string $key, string $value): void {
    $s = $conn->prepare(
        "INSERT INTO shop_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = ?"
    );
    $s->bind_param("sss", $key, $value, $value);
    $s->execute(); $s->close();
}

// ---------- 4) ดึงข้อมูล ----------

/** QR ทั้งหมดของบิลนี้ (ถ้ายังไม่ได้สร้างตาราง payment_qr จะคืนอาเรย์ว่าง ไม่ทำให้หน้าเว็บพัง) */
function pay_for_job($conn, int $job_id): array {
    try {
        $s = $conn->prepare("SELECT * FROM payment_qr WHERE job_id = ? ORDER BY created_at DESC, id DESC");
        $s->bind_param("i", $job_id); $s->execute();
        $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();
        return $rows;
    } catch (Throwable $e) { return []; }
}

function pay_paid_total(array $rows): float {
    $t = 0.0;
    foreach ($rows as $r) { if ($r['status'] === 'paid') $t += (float)$r['amount']; }
    return $t;
}

// ---------- 5) แสดงผล ----------

/** [ป้ายไทย, คลาส css] */
function pay_status(string $s): array {
    $m = ['pending' => ['รอชำระ', 'pay-st-pending'], 'paid' => ['ชำระแล้ว', 'pay-st-paid'], 'cancelled' => ['ยกเลิก', 'pay-st-cancel']];
    return $m[$s] ?? [$s, ''];
}

/** แสดงเลขพร้อมเพย์แบบปิดบัง เหลือ 4 ตัวท้าย */
function pay_mask_id(string $id): string {
    $d = preg_replace('/\D/', '', $id);
    if (strlen($d) <= 4) return $d;
    return str_repeat('x', strlen($d) - 4) . substr($d, -4);
}

/** กล่อง QR — วาดฝั่งเบราว์เซอร์ด้วย pay_qr.js จาก payload ที่เซิร์ฟเวอร์สร้างไว้ในฐานข้อมูล */
function pay_qr_box(array $p): string {
    return '<div class="pay-qr" data-payload="' . e($p['payload']) . '"'
         . ' data-amount="' . e(number_format((float)$p['amount'], 2)) . '"'
         . ' data-pp="' . e($p['promptpay_id']) . '"></div>';
}

/** แท็ก script ที่ต้องวางท้ายหน้า (ก่อน </body>) ของทุกหน้าที่แสดง QR */
function pay_qr_assets(): string {
    // โหลดจาก CDN ก่อน ถ้าไม่ได้ (ออฟไลน์) ลองไฟล์ในเครื่อง assets/js/qrcode.js (วางเองได้ ถ้าต้องการใช้ออฟไลน์)
    return '<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js"></script>' . "\n"
         . '<script>window.qrcode || document.write(\'<script src="assets/js/qrcode.js"><\\/script>\');</script>' . "\n"
         . '<script src="pay_qr.js"></script>' . "\n";
}


// ---------- 6) วิธีชำระเงิน / ยอดบิล / ตัวอักษรไทย ----------

function pay_method_label(string $m): string {
    return ['qr' => 'QR พร้อมเพย์', 'cash' => 'เงินสด', 'transfer' => 'โอนธนาคาร'][$m] ?? $m;
}

/** [ปิดงานแล้วหรือยัง, ยอดบิล] ของใบงานนี้ — ปิดแล้วใช้ยอดที่ล็อกไว้ใน repair_history, ยังไม่ปิดใช้ยอดรวมรายการล่าสุด */
function pay_job_bill($conn, int $job_id): array {
    try {
        $s = $conn->prepare("SELECT total_income FROM repair_history WHERE customer_id = ? ORDER BY closed_at DESC LIMIT 1");
        $s->bind_param("i", $job_id); $s->execute();
        $r = $s->get_result()->fetch_assoc(); $s->close();
        if ($r) return [true, (float)$r['total_income']];
        $s = $conn->prepare("SELECT COALESCE(SUM(qty * price), 0) t FROM repair_items WHERE customer_id = ?");
        $s->bind_param("i", $job_id); $s->execute();
        $r = $s->get_result()->fetch_assoc(); $s->close();
        return [false, (float)$r['t']];
    } catch (Throwable $e) { return [false, 0.0]; }
}

/** จำนวนเต็มเป็นคำอ่านไทย (21 = ยี่สิบเอ็ด, 11 = สิบเอ็ด, 1,000,000 = หนึ่งล้าน) */
function thai_int_text(int $n): string {
    if ($n === 0) return 'ศูนย์';
    $digits = ['', 'หนึ่ง', 'สอง', 'สาม', 'สี่', 'ห้า', 'หก', 'เจ็ด', 'แปด', 'เก้า'];
    $pos    = ['', 'สิบ', 'ร้อย', 'พัน', 'หมื่น', 'แสน'];
    $s = (string)$n; $groups = [];
    while ($s !== '') { $groups[] = substr($s, -6); $s = (strlen($s) > 6) ? substr($s, 0, -6) : ''; }
    $groups = array_reverse($groups);
    $out = '';
    foreach ($groups as $gi => $g) {
        $len = strlen($g);
        for ($i = 0; $i < $len; $i++) {
            $d = (int)$g[$i]; $p = $len - $i - 1;
            if ($d === 0) continue;
            if ($p === 1 && $d === 1)      { $out .= 'สิบ'; }
            elseif ($p === 1 && $d === 2)  { $out .= 'ยี่สิบ'; }
            elseif ($p === 0 && $d === 1 && ($len > 1 || $gi > 0)) { $out .= 'เอ็ด'; }
            else                           { $out .= $digits[$d] . $pos[$p]; }
        }
        if ($gi < count($groups) - 1) $out .= 'ล้าน';
    }
    return $out;
}

/** ยอดเงินเป็นตัวอักษรไทย: 3500 -> สามพันห้าร้อยบาทถ้วน, 1234.50 -> หนึ่งพันสองร้อยสามสิบสี่บาทห้าสิบสตางค์ */
function thai_baht_text($amount): string {
    [$baht, $sat] = explode('.', number_format((float)$amount, 2, '.', ''));
    $b = (int)$baht; $st = (int)$sat;
    if ($b === 0 && $st === 0) return 'ศูนย์บาทถ้วน';
    $txt = ($b > 0) ? thai_int_text($b) . 'บาท' : '';
    return $txt . (($st > 0) ? thai_int_text($st) . 'สตางค์' : 'ถ้วน');
}
