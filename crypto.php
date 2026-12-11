<?php
/**
 * crypto.php — เข้ารหัสข้อมูลอ่อนไหวก่อนเก็บลงฐานข้อมูล (AES-256-GCM)
 *
 * ใช้กับ: เลขบัตรประชาชนของพนักงาน
 * กุญแจ: storage/secret.key (สร้างอัตโนมัติครั้งแรก, โฟลเดอร์นี้ถูกบล็อกจากเว็บด้วย .htaccess)
 * ⚠️ ต้องสำรองไฟล์ storage/secret.key ไว้คู่กับฐานข้อมูลเสมอ — ถ้ากุญแจหาย ข้อมูลที่เข้ารหัสไว้จะอ่านกลับไม่ได้
 */
const ENC_PREFIX = 'enc1:';

function crypto_key(): string {
    $dir  = __DIR__ . '/storage';
    $file = $dir . '/secret.key';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        throw new RuntimeException('สร้างโฟลเดอร์ storage ไม่ได้');
    }
    if (!is_file($file)) {
        $key = random_bytes(32);
        if (file_put_contents($file, base64_encode($key), LOCK_EX) === false) {
            throw new RuntimeException('เขียนไฟล์กุญแจไม่ได้ (ตรวจสิทธิ์โฟลเดอร์ storage)');
        }
        @chmod($file, 0600);
        return $key;
    }
    $raw = base64_decode(trim((string)file_get_contents($file)), true);
    if ($raw === false || strlen($raw) !== 32) {
        throw new RuntimeException('ไฟล์กุญแจเสียหาย');
    }
    return $raw;
}

/** เข้ารหัส — คืน null ถ้าไม่มีข้อมูล */
function enc_sensitive(?string $plain): ?string {
    if ($plain === null || $plain === '') return null;
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('ต้องเปิดใช้ PHP extension openssl');
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plain, 'aes-256-gcm', crypto_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('เข้ารหัสไม่สำเร็จ');
    return ENC_PREFIX . base64_encode($iv . $tag . $ct);
}

/** ถอดรหัส — ข้อมูลเก่าที่ยังไม่ได้เข้ารหัส (ไม่มี prefix) จะคืนค่าเดิมให้ แล้วถูกเข้ารหัสตอนแก้ไขครั้งถัดไป */
function dec_sensitive(?string $stored): ?string {
    if ($stored === null || $stored === '') return null;
    if (strncmp($stored, ENC_PREFIX, strlen(ENC_PREFIX)) !== 0) return $stored;
    $raw = base64_decode(substr($stored, strlen(ENC_PREFIX)), true);
    if ($raw === false || strlen($raw) < 29) return null;
    $iv = substr($raw, 0, 12); $tag = substr($raw, 12, 16); $ct = substr($raw, 28);
    $pt = openssl_decrypt($ct, 'aes-256-gcm', crypto_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $pt === false ? null : $pt;
}
