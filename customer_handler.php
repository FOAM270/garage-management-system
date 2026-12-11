<?php
require_once 'config.php';
require_once 'lib_vehicle.php';
require_login(); // พนักงานคนไหน login อยู่ก็รับรถเข้าอู่ได้
if ($_SERVER['REQUEST_METHOD'] === 'POST') verify_csrf();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_customer') {
    $name    = trim($_POST['name'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $plate   = trim($_POST['plate'] ?? '');
    $vin     = trim($_POST['vin'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $tax     = ($_POST['tax'] ?? '') !== '' ? (int)$_POST['tax'] : 0;
    $brand   = trim($_POST['brand'] ?? '');
    $model   = ($_POST['model'] ?? '') !== '' ? (int)$_POST['model'] : 0;
    $color   = trim($_POST['color'] ?? '');
    $status  = 'กำลังซ่อม';

    $stmt = $conn->prepare(
        "INSERT INTO customer (name, phone, plate, vin, address, tax, status, time_in, brand, model, color)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)"
    );
    $stmt->bind_param(
        "sssssissis",
        $name, $phone, $plate, $vin, $address, $tax, $status, $brand, $model, $color
    );
    $stmt->execute();
    $new_id = $stmt->insert_id;
    $stmt->close();

    log_activity($conn, 'create', 'customer', $new_id, "รับรถเข้าอู่ใหม่: ทะเบียน '$plate' ลูกค้า '$name' ($brand $model $color)");

    // ============================================================
    // ✅ เชื่อมเข้าระบบติดตามรถ (vehicles/vehicle_events) อัตโนมัติ
    // ทำที่นี่เพราะนี่คือฟอร์ม "รับรถเข้าอู่" ที่ใช้งานประจำ
    // ไม่ต้องให้พนักงานไปกรอกซ้ำในหน้า vehicles.php อีกรอบ
    // ============================================================
    if (function_exists('normalize_plate')) {
        $norm  = normalize_plate($plate);
        $split = split_plate_province($plate);

        if ($norm !== '') {
            $conn->begin_transaction();
            try {
                // ลูกค้า: เบอร์นี้เคยมีหรือยัง
                $s = $conn->prepare("SELECT id FROM customers WHERE phone = ?");
                $s->bind_param("s", $phone); $s->execute();
                $c = $s->get_result()->fetch_assoc(); $s->close();
                if ($c) {
                    $customer_ref_id = (int)$c['id'];
                } else {
                    $s = $conn->prepare("INSERT INTO customers (name, phone, address) VALUES (?,?,?)");
                    $s->bind_param("sss", $name, $phone, $address);
                    $s->execute(); $customer_ref_id = $s->insert_id; $s->close();
                }

                // รถ: ทะเบียนนี้เคยมีในระบบติดตามหรือยัง (กันซ้ำแบบเดียวกับ vehicle_handler.php)
                $s = $conn->prepare("SELECT id, current_status FROM vehicles WHERE plate_normalized = ?");
                $s->bind_param("s", $norm); $s->execute();
                $veh = $s->get_result()->fetch_assoc(); $s->close();

                $recv_status = 'received';
                $recv_prog   = status_default_progress($recv_status);

                if ($veh) {
                    // รถคันเดิมกลับมาอีกครั้ง — รีเซ็ตสถานะกลับเป็น "รับรถแล้ว" ของรอบใหม่
                    $vehicle_id = (int)$veh['id'];
                    $s = $conn->prepare("UPDATE vehicles SET current_status=?, progress_percent=?, customer_id=?, brand=?, color=?, vin=? WHERE id=?");
                    $s->bind_param("siisssi", $recv_status, $recv_prog, $customer_ref_id, $brand, $color, $vin, $vehicle_id);
                    $s->execute(); $s->close();
                    $event_title = 'รับรถเข้าอู่อีกครั้ง (งานใหม่)';
                } else {
                    $model_year = $model ?: null;
                    $s = $conn->prepare(
                        "INSERT INTO vehicles (plate_raw, plate_normalized, plate_province, customer_id, brand,
                         model_year, color, vin, current_status, progress_percent, received_at)
                         VALUES (?,?,?,?,?,?,?,?,?,?,NOW())"
                    );
                    $s->bind_param("sssisisssi", $split['plate'], $norm, $split['province'], $customer_ref_id,
                        $brand, $model_year, $color, $vin, $recv_status, $recv_prog);
                    $s->execute(); $vehicle_id = $s->insert_id; $s->close();
                    $event_title = 'รับรถเข้าระบบ';
                }

                // ผูกใบงานนี้เข้ากับรถ/ลูกค้าฝั่งระบบใหม่ (คอลัมน์นี้มาจาก migration_v2.sql)
                $s = $conn->prepare("UPDATE customer SET vehicle_id = ?, customer_ref_id = ? WHERE customer_id = ?");
                $s->bind_param("iii", $vehicle_id, $customer_ref_id, $new_id);
                $s->execute(); $s->close();

                // ✅ event นี้คือสิ่งที่ทำให้ "เวลารับรถ" ไปโผล่บน Timeline/หน้าติดตามรถ
                $uid = (int)$_SESSION['user_id']; $sname = $_SESSION['name'] ?? '';
                $desc = "ทะเบียน {$split['plate']} · เจ้าของ $name · โทร $phone";
                $s = $conn->prepare(
                    "INSERT INTO vehicle_events (vehicle_id, job_id, event_type, title, description, status, progress_percent, performed_by, staff_name)
                     VALUES (?,?,?,?,?,?,?,?,?)"
                );
                $etype = 'created';
                $s->bind_param("iissssiis", $vehicle_id, $new_id, $etype, $event_title, $desc, $recv_status, $recv_prog, $uid, $sname);
                $s->execute(); $s->close();

                $conn->commit();
            } catch (Throwable $ex) {
                $conn->rollback();
                // ไม่ทำให้การรับรถ (ใบงานเดิม) ล้มเหลวไปด้วย แค่ไม่ขึ้นระบบติดตามรถเท่านั้น
                // เช่น กรณียังไม่ได้รัน migration_v2.sql ให้ครบ ตาราง vehicles/vehicle_events ยังไม่มี
                log_activity($conn, 'update', 'vehicles', null, 'เชื่อมระบบติดตามรถไม่สำเร็จสำหรับใบงาน #' . $new_id . ': ' . $ex->getMessage());
            }
        }
    }

    header("Location: dashboard.php?status=customer_added");
    exit();
}

header("Location: dashboard.php");
exit();
