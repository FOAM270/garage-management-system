<?php
require_once 'config.php';
require_once 'lib_vehicle.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') verify_csrf();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'close_job') {
    $customer_id = (int)$_POST['customer_id'];
    $mileage     = (int)($_POST['mileage'] ?? 0);
    $user_id     = (int)$_SESSION['user_id'];

    // ดึงทะเบียนรถของงานนี้
    $stmt = $conn->prepare("SELECT plate FROM customer WHERE customer_id = ?");
    $stmt->bind_param("i", $customer_id);
    $stmt->execute();
    $cust = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$cust) { header("Location: dashboard.php?status=not_found"); exit(); }

    // รวมยอดจากรายการซ่อมที่เปิดอยู่ทั้งหมดของงานนี้
    $stmt = $conn->prepare(
        "SELECT COALESCE(SUM(qty*price),0) AS total_income, COALESCE(SUM(qty*cost),0) AS total_cost
         FROM repair_items WHERE customer_id = ?"
    );
    $stmt->bind_param("i", $customer_id);
    $stmt->execute();
    $totals = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $total_income = (float)$totals['total_income'];
    $total_cost   = (float)$totals['total_cost'];
    $total_profit = $total_income - $total_cost;

    // บันทึกลงประวัติการซ่อม (repair_history)
    $stmt = $conn->prepare(
        "INSERT INTO repair_history (closed_at, plate, total_income, total_cost, total_profit, user_id, customer_id, mileage)
         VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param(
        "sdddiii",
        $cust['plate'], $total_income, $total_cost, $total_profit, $user_id, $customer_id, $mileage
    );
    $stmt->execute();
    $history_id = $stmt->insert_id;
    $stmt->close();

    log_activity($conn, 'update', 'repair_history', $history_id, "ปิดงานทะเบียน '{$cust['plate']}' ยอดรวม ฿" . number_format($total_income, 2) . " (customer_id=$customer_id)");

    // 🔸 ไม่ลบ repair_items ทิ้งแล้ว — เก็บไว้เป็นรายการย่อยของบิลนี้ ให้พิมพ์ใบเสร็จย้อนหลังได้

    // ปิดสถานะงาน
    $status = 'ซ่อมเสร็จแล้ว';
    $stmt = $conn->prepare("UPDATE customer SET status = ? WHERE customer_id = ?");
    $stmt->bind_param("si", $status, $customer_id);
    $stmt->execute();
    $stmt->close();

    header("Location: dashboard.php?status=job_closed");
    exit();
}

// 🗑️ ลบประวัติงานที่ปิดแล้ว (ลบทั้งบิล + รายการอะไหล่ผูกกับงานนั้น + ข้อมูลการเข้ารับบริการครั้งนั้น)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_history') {
    require_login(['admin']); // ลบประวัติให้แอดมินเท่านั้น เพราะกระทบข้อมูลรายรับ/กำไรสะสม

    $history_id = (int)$_POST['history_id'];

    $stmt = $conn->prepare("SELECT customer_id FROM repair_history WHERE id = ?");
    $stmt->bind_param("i", $history_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) { header("Location: history.php?status=not_found"); exit(); }
    $customer_id = (int)$row['customer_id'];

    // เก็บทะเบียนรถไว้ก่อนลบ ใช้ทำ log ให้อ่านง่าย
    $plate_stmt = $conn->prepare("SELECT plate FROM customer WHERE customer_id = ?");
    $plate_stmt->bind_param("i", $customer_id);
    $plate_stmt->execute();
    $plate_row = $plate_stmt->get_result()->fetch_assoc();
    $plate_stmt->close();

    // ลบรายการอะไหล่/บริการของงานนี้
    $stmt = $conn->prepare("DELETE FROM repair_items WHERE customer_id = ?");
    $stmt->bind_param("i", $customer_id);
    $stmt->execute();
    $stmt->close();

    // ลบบิล/ประวัติ
    $stmt = $conn->prepare("DELETE FROM repair_history WHERE id = ?");
    $stmt->bind_param("i", $history_id);
    $stmt->execute();
    $stmt->close();

    // ลบข้อมูลการเข้ารับบริการครั้งนี้ (แถว customer ของงานนี้โดยเฉพาะ)
    $stmt = $conn->prepare("DELETE FROM customer WHERE customer_id = ?");
    $stmt->bind_param("i", $customer_id);
    $stmt->execute();
    $stmt->close();

    log_activity($conn, 'delete', 'repair_history', $history_id, "ลบประวัติงานปิดแล้ว ทะเบียน '" . ($plate_row['plate'] ?? '?') . "' (customer_id=$customer_id) ถาวร — ลบทั้งบิลและรายการอะไหล่");

    $return_qs = $_POST['return_qs'] ?? '';
    $redirect_url = "history.php?status=history_deleted" . ($return_qs !== '' ? '&' . $return_qs : '');
    header("Location: $redirect_url");
    exit();
}

header("Location: dashboard.php");
exit();