<?php
include 'config.php';
include 'lib_vehicle.php';
require_login(['admin']); // จัดการบัญชีพนักงานได้เฉพาะแอดมิน
if ($_SERVER['REQUEST_METHOD'] === 'POST') verify_csrf();

$action = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add_user') {
    $username = trim($_POST['username'] ?? '');
    $password = password_hash(trim($_POST['password'] ?? ''), PASSWORD_DEFAULT);
    $name     = trim($_POST['name'] ?? '');
    $role_id  = (int)$_POST['role_id'];

    $stmt = $conn->prepare("INSERT INTO users (username, password, name, role_id) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("sssi", $username, $password, $name, $role_id);
    $stmt->execute();
    $new_id = $stmt->insert_id;
    $stmt->close();

    log_activity($conn, 'create', 'users', $new_id, "สร้างบัญชีผู้ใช้ใหม่ '$username' ชื่อ '$name' (role_id=$role_id)");

    header("Location: users_manage.php?status=added");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'edit_user') {
    $user_id  = (int)$_POST['user_id'];
    $name     = trim($_POST['name'] ?? '');
    $role_id  = (int)$_POST['role_id'];
    $new_pass = trim($_POST['password'] ?? '');

    $password_changed = ($new_pass !== '');
    if ($password_changed) {
        $hashed = password_hash($new_pass, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("UPDATE users SET name=?, role_id=?, password=? WHERE user_id=?");
        $stmt->bind_param("sisi", $name, $role_id, $hashed, $user_id);
    } else {
        $stmt = $conn->prepare("UPDATE users SET name=?, role_id=? WHERE user_id=?");
        $stmt->bind_param("sii", $name, $role_id, $user_id);
    }
    $stmt->execute();
    $stmt->close();

    $detail = "แก้ไขบัญชีผู้ใช้ user_id=$user_id เป็นชื่อ '$name' (role_id=$role_id)";
    if ($password_changed) $detail .= " และรีเซ็ตรหัสผ่านใหม่";
    log_activity($conn, 'update', 'users', $user_id, $detail);

    header("Location: users_manage.php?status=updated");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_user') {
    $user_id = (int)$_POST['user_id'];

    if ($user_id === (int)$_SESSION['user_id']) {
        header("Location: users_manage.php?status=cannot_delete_self");
        exit();
    }

    $stmt = $conn->prepare("SELECT username, name FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $del_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $stmt = $conn->prepare("DELETE FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $stmt->close();

    if ($del_row) {
        log_activity($conn, 'delete', 'users', $user_id, "ลบบัญชีผู้ใช้ '{$del_row['username']}' ชื่อ '{$del_row['name']}'");
    }

    header("Location: users_manage.php?status=deleted");
    exit();
}

header("Location: users_manage.php");
exit();
