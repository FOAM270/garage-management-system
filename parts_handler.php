<?php
require_once 'config.php';
require_once 'lib_vehicle.php';
require_login(['admin']); // สต็อกอะไหล่ให้แอดมินจัดการเท่านั้น
if ($_SERVER['REQUEST_METHOD'] === 'POST') verify_csrf();

$action = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add_part') {
    $part_code  = trim($_POST['part_code'] ?? '');
    $part_name  = trim($_POST['part_name'] ?? '');
    $cost_price = (int)$_POST['cost_price'];
    $sell_price = (int)$_POST['sell_price'];
    $qty        = (int)$_POST['quantity_in_stock'];
    $min_alert  = (int)$_POST['min_alert'];

    $stmt = $conn->prepare(
        "INSERT INTO parts_stock (part_code, part_name, cost_price, sell_price, quantity_in_stock, min_alert)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param("ssiiii", $part_code, $part_name, $cost_price, $sell_price, $qty, $min_alert);
    $stmt->execute();
    $new_id = $stmt->insert_id;
    $stmt->close();

    log_inventory('add_new', $new_id, $part_code, $part_name, $qty, 0, $qty, 'เพิ่มอะไหล่ใหม่เข้าระบบ');
    log_activity($conn, 'create', 'parts_stock', $new_id, "เพิ่มอะไหล่ใหม่ '$part_name' (รหัส $part_code) ทุน $cost_price ขาย $sell_price คงเหลือ $qty");

    header("Location: parts_stock.php?status=added");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'edit_part') {
    $id         = (int)$_POST['id'];
    $part_code  = trim($_POST['part_code'] ?? '');
    $part_name  = trim($_POST['part_name'] ?? '');
    $cost_price = (int)$_POST['cost_price'];
    $sell_price = (int)$_POST['sell_price'];
    $qty        = (int)$_POST['quantity_in_stock'];
    $min_alert  = (int)$_POST['min_alert'];

    $o = $conn->prepare("SELECT quantity_in_stock FROM parts_stock WHERE id = ?");
    $o->bind_param("i", $id); $o->execute();
    $old_row = $o->get_result()->fetch_assoc(); $o->close();
    $qty_before = $old_row ? (int)$old_row['quantity_in_stock'] : 0;

    $stmt = $conn->prepare(
        "UPDATE parts_stock SET part_code=?, part_name=?, cost_price=?, sell_price=?, quantity_in_stock=?, min_alert=? WHERE id=?"
    );
    $stmt->bind_param("ssiiiii", $part_code, $part_name, $cost_price, $sell_price, $qty, $min_alert, $id);
    $stmt->execute();
    $stmt->close();

    if ($qty !== $qty_before) {
        log_inventory($qty > $qty_before ? 'restock' : 'adjustment', $id, $part_code, $part_name, $qty - $qty_before, $qty_before, $qty, 'แก้ไขจำนวนผ่านหน้าจัดการอะไหล่');
    }
    log_activity($conn, 'update', 'parts_stock', $id, "แก้ไขอะไหล่ '$part_name' (รหัส $part_code) เป็นทุน $cost_price / ขาย $sell_price / คงเหลือ $qty");

    header("Location: parts_stock.php?status=updated");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_part') {
    $id = (int)$_POST['id'];

    $stmt = $conn->prepare("SELECT part_code, part_name, quantity_in_stock FROM parts_stock WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $part_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $stmt = $conn->prepare("DELETE FROM parts_stock WHERE id = ?");
    $stmt->bind_param("i", $id);
    $ok = @$stmt->execute();
    // ลบไม่ได้เพราะมีการใช้อะไหล่นี้ในรายการซ่อมอยู่ (foreign key) ก็จะได้ $ok === false
    $status = $ok ? 'deleted' : 'in_use';
    $stmt->close();

    if ($ok && $part_row) {
        log_inventory('delete', null, $part_row['part_code'], $part_row['part_name'], -(int)$part_row['quantity_in_stock'], (int)$part_row['quantity_in_stock'], 0, 'ลบอะไหล่ออกจากระบบ');
        log_activity($conn, 'delete', 'parts_stock', $id, "ลบอะไหล่ '{$part_row['part_name']}' ออกจากสต็อก");
    }

    header("Location: parts_stock.php?status=$status");
    exit();
}

header("Location: parts_stock.php");
exit();
