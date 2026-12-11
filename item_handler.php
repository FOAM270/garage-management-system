<?php
require_once 'config.php';
require_once 'lib_vehicle.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') verify_csrf();

$action = $_POST['action'] ?? '';

// ➕ เพิ่มรายการ "อะไหล่" จากสต็อก (parts_stock) เข้าไปในงานซ่อม
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add_part_item') {
    $customer_id = (int)$_POST['customer_id'];
    $part_id     = (int)$_POST['part_id'];
    $qty         = max(1, (int)$_POST['qty']);

    $stmt = $conn->prepare("SELECT part_code, part_name, cost_price, sell_price, quantity_in_stock FROM parts_stock WHERE id = ?");
    $stmt->bind_param("i", $part_id);
    $stmt->execute();
    $part = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$part) {
        header("Location: dashboard.php?status=part_not_found");
        exit();
    }
    if ($qty > $part['quantity_in_stock']) {
        header("Location: dashboard.php?status=not_enough_stock");
        exit();
    }

    $is_service = 0;
    $stmt = $conn->prepare(
        "INSERT INTO repair_items (customer_id, item_name, qty, price, cost, is_service, part_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param(
        "isiddii",
        $customer_id, $part['part_name'], $qty, $part['sell_price'], $part['cost_price'], $is_service, $part_id
    );
    $stmt->execute();
    $new_item_id = $stmt->insert_id;
    $stmt->close();

    // ตัดสต็อกออกตามจำนวนที่ใช้
    $stmt = $conn->prepare("UPDATE parts_stock SET quantity_in_stock = quantity_in_stock - ? WHERE id = ?");
    $stmt->bind_param("ii", $qty, $part_id);
    $stmt->execute();
    $stmt->close();

    log_inventory('usage', $part_id, $part['part_code'], $part['part_name'], -$qty, (int)$part['quantity_in_stock'], (int)$part['quantity_in_stock'] - $qty, "ตัดออกใช้ในงานซ่อม customer_id=$customer_id", 'repair_items', $new_item_id);
    log_activity($conn, 'create', 'repair_items', $new_item_id, "เพิ่มอะไหล่ '{$part['part_name']}' จำนวน $qty เข้างานซ่อม customer_id=$customer_id (ตัดสต็อกออก)");

    header("Location: dashboard.php?status=item_added");
    exit();
}

// ➕ เพิ่มรายการ "ค่าแรง/บริการ" ที่ไม่ผูกกับอะไหล่ในสต็อก
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add_service_item') {
    $customer_id = (int)$_POST['customer_id'];
    $item_name   = trim($_POST['item_name'] ?? '');
    $qty         = max(1, (int)$_POST['qty']);
    $price       = (float)$_POST['price'];
    $cost        = (float)($_POST['cost'] ?? 0); // ฟอร์มหน้า dashboard ไม่มีช่องต้นทุน จึงเป็น 0 โดยปริยาย
    $is_service  = 1;
    $part_id     = null;

    $stmt = $conn->prepare(
        "INSERT INTO repair_items (customer_id, item_name, qty, price, cost, is_service, part_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param(
        "isiddii",
        $customer_id, $item_name, $qty, $price, $cost, $is_service, $part_id
    );
    $stmt->execute();
    $new_item_id = $stmt->insert_id;
    $stmt->close();

    log_activity($conn, 'create', 'repair_items', $new_item_id, "เพิ่มบริการ/ค่าแรง '$item_name' จำนวน $qty ราคา $price เข้างานซ่อม customer_id=$customer_id");

    header("Location: dashboard.php?status=item_added");
    exit();
}

// ❌ ลบรายการที่ลงผิด (คืนสต็อกถ้าเป็นอะไหล่)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_item') {
    $id = (int)$_POST['id'];

    $stmt = $conn->prepare("SELECT item_name, part_id, qty FROM repair_items WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row && $row['part_id']) {
        $pi = $conn->prepare("SELECT part_code, part_name, quantity_in_stock FROM parts_stock WHERE id = ?");
        $pi->bind_param("i", $row['part_id']); $pi->execute();
        $part_info = $pi->get_result()->fetch_assoc(); $pi->close();
        if ($part_info) {
            log_inventory('return', (int)$row['part_id'], $part_info['part_code'], $part_info['part_name'], (int)$row['qty'],
                (int)$part_info['quantity_in_stock'], (int)$part_info['quantity_in_stock'] + (int)$row['qty'], 'คืนสต็อกจากการลบรายการซ่อม', 'repair_items', $id);
        }
        $stmt = $conn->prepare("UPDATE parts_stock SET quantity_in_stock = quantity_in_stock + ? WHERE id = ?");
        $stmt->bind_param("ii", $row['qty'], $row['part_id']);
        $stmt->execute();
        $stmt->close();
    }

    $stmt = $conn->prepare("DELETE FROM repair_items WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $stmt->close();

    if ($row) {
        log_activity($conn, 'delete', 'repair_items', $id, "ลบรายการ '{$row['item_name']}' จำนวน {$row['qty']}" . ($row['part_id'] ? ' (คืนสต็อกกลับแล้ว)' : ''));
    }

    header("Location: dashboard.php?status=item_deleted");
    exit();
}

header("Location: dashboard.php");
exit();
