<?php
/**
 * invoice_handler.php — แก้ข้อมูลลูกค้า/รถบนใบเสร็จ (staff และ admin)
 * แก้ได้: ชื่อ ที่อยู่ ยี่ห้อ ปี สี เลขตัวถัง (+ เลขไมล์ของบิลที่ปิดงานแล้ว)
 * ❌ ไม่แก้ทะเบียน/เบอร์โทร เพราะสองค่านี้คือ "กุญแจ" ที่ลูกค้าใช้เข้าดูบิลของตัวเอง — ทะเบียนแก้ที่หน้ารายละเอียดรถ
 * ❌ ข้อมูลร้าน (ชื่อ/ที่อยู่/เบอร์/เลขผู้เสียภาษี) ย้ายไปแก้ที่ ตั้งค่า → ข้อมูลร้านและหัวบิล
 */
require_once 'config.php';
require_once 'lib_vehicle.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("Location: dashboard.php"); exit(); }
verify_csrf();

if (($_POST['action'] ?? '') === 'update_invoice_header') {
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $history_id  = (int)($_POST['history_id'] ?? 0);
    $back = $history_id > 0 ? "invoice.php?history_id=$history_id" : "invoice.php?customer_id=$customer_id";

    $name    = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 255);
    $address = mb_substr(trim((string)($_POST['address'] ?? '')), 0, 500);
    $vin     = mb_substr(trim((string)($_POST['vin'] ?? '')), 0, 50);
    $brand   = mb_substr(trim((string)($_POST['brand'] ?? '')), 0, 100);
    $color   = mb_substr(trim((string)($_POST['color'] ?? '')), 0, 50);
    $model_d = preg_replace('/\D/', '', (string)($_POST['model'] ?? ''));
    $model   = ($model_d !== '' && strlen($model_d) <= 4) ? (int)$model_d : null;

    if ($customer_id <= 0 || $name === '') {
        flash('err', 'กรุณากรอกชื่อลูกค้า');
        header("Location: $back"); exit();
    }

    $stmt = $conn->prepare("UPDATE customer SET name=?, vin=?, address=?, brand=?, model=?, color=? WHERE customer_id=?");
    $stmt->bind_param("ssssisi", $name, $vin, $address, $brand, $model, $color, $customer_id);
    $stmt->execute(); $stmt->close();
    log_activity($conn, 'update', 'customer', $customer_id, "แก้ไขข้อมูลลูกค้า/รถบนใบเสร็จของใบงาน #$customer_id");

    if ($history_id > 0 && ($_POST['mileage'] ?? '') !== '') {
        $mileage = max(0, (int)$_POST['mileage']);
        $stmt = $conn->prepare("UPDATE repair_history SET mileage=? WHERE id=? AND customer_id=?");   // ต้องเป็นบิลของใบงานนี้จริง
        $stmt->bind_param("iii", $mileage, $history_id, $customer_id);
        $stmt->execute(); $stmt->close();
        log_activity($conn, 'update', 'repair_history', $history_id, "แก้ไขเลขไมล์บนใบเสร็จ #$history_id เป็น $mileage กม.");
    }

    flash('ok', 'บันทึกข้อมูลบนใบเสร็จเรียบร้อยแล้ว');
    header("Location: $back"); exit();
}

header("Location: dashboard.php");
exit();
