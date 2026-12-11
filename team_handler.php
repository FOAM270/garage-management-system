<?php
require_once 'config.php';
require_once 'lib_vehicle.php';
require_login(['admin']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') verify_csrf();

$upload_dir = __DIR__ . '/assets/team/';

// คืนค่า ['ok'=>bool, 'filename'=>string|null, 'error'=>string]
function handle_photo_upload($upload_dir) {
    if (empty($_FILES['photo']) || $_FILES['photo']['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'filename' => null, 'error' => ''];
    }
    if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'filename' => null, 'error' => 'upload_error_' . $_FILES['photo']['error']];
    }

    $allowed = ['jpg', 'jpeg', 'png', 'webp'];
    $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        return ['ok' => false, 'filename' => null, 'error' => 'bad_extension'];
    }
    if ($_FILES['photo']['size'] > 3 * 1024 * 1024) {
        return ['ok' => false, 'filename' => null, 'error' => 'too_large'];
    }
    if (!is_dir($upload_dir)) {
        if (!@mkdir($upload_dir, 0755, true)) {
            return ['ok' => false, 'filename' => null, 'error' => 'no_folder'];
        }
    }
    if (!is_writable($upload_dir)) {
        return ['ok' => false, 'filename' => null, 'error' => 'not_writable'];
    }

    $new_name = 'member_' . uniqid() . '.' . $ext;
    if (!@move_uploaded_file($_FILES['photo']['tmp_name'], $upload_dir . $new_name)) {
        return ['ok' => false, 'filename' => null, 'error' => 'move_failed'];
    }
    return ['ok' => true, 'filename' => $new_name, 'error' => ''];
}

$action = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add_member') {
    $name     = trim($_POST['name'] ?? '');
    $role     = trim($_POST['role'] ?? '');
    $category = trim($_POST['category'] ?? '') ?: 'ทั่วไป';

    $upload = handle_photo_upload($upload_dir);
    if (!$upload['ok']) {
        header("Location: team_manage.php?status=" . $upload['error']);
        exit();
    }
    $photo = $upload['filename'] ?: '';

    $stmt = $conn->prepare("INSERT INTO team_members (name, role, photo, category) VALUES (?, ?, ?, ?)");
    if (!$stmt) {
        header("Location: team_manage.php?status=save_failed&detail=" . urlencode($conn->error));
        exit();
    }
    $stmt->bind_param("ssss", $name, $role, $photo, $category);
    $ok = $stmt->execute();
    $new_id = $stmt->insert_id;
    $error_detail = $stmt->error;
    $stmt->close();

    if ($ok) {
        log_activity($conn, 'create', 'team_members', $new_id, "เพิ่มสมาชิกทีมงาน '$name' ตำแหน่ง '$role' กลุ่ม '$category'");
    }

    header("Location: team_manage.php?status=" . ($ok ? 'added' : 'save_failed') . ($ok ? '' : '&detail=' . urlencode($error_detail)));
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'edit_member') {
    $id       = (int)$_POST['id'];
    $name     = trim($_POST['name'] ?? '');
    $role     = trim($_POST['role'] ?? '');
    $category = trim($_POST['category'] ?? '') ?: 'ทั่วไป';

    $upload = handle_photo_upload($upload_dir);
    if (!$upload['ok']) {
        header("Location: team_manage.php?status=" . $upload['error']);
        exit();
    }

    if ($upload['filename']) {
        // มีการอัปโหลดรูปใหม่ -> ลบรูปเก่าทิ้งแล้วอัปเดต photo ด้วย
        $stmt = $conn->prepare("SELECT photo FROM team_members WHERE id = ?");
        if (!$stmt) { header("Location: team_manage.php?status=save_failed&detail=" . urlencode($conn->error)); exit(); }
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $old = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($old && $old['photo'] && file_exists($upload_dir . $old['photo'])) {
            @unlink($upload_dir . $old['photo']);
        }

        $stmt = $conn->prepare("UPDATE team_members SET name=?, role=?, category=?, photo=? WHERE id=?");
        if (!$stmt) { header("Location: team_manage.php?status=save_failed&detail=" . urlencode($conn->error)); exit(); }
        $stmt->bind_param("ssssi", $name, $role, $category, $upload['filename'], $id);
    } else {
        $stmt = $conn->prepare("UPDATE team_members SET name=?, role=?, category=? WHERE id=?");
        if (!$stmt) { header("Location: team_manage.php?status=save_failed&detail=" . urlencode($conn->error)); exit(); }
        $stmt->bind_param("sssi", $name, $role, $category, $id);
    }
    $ok = $stmt->execute();
    $error_detail = $stmt->error;
    $stmt->close();

    if ($ok) {
        log_activity($conn, 'update', 'team_members', $id, "แก้ไขสมาชิกทีมงานเป็น '$name' ตำแหน่ง '$role' กลุ่ม '$category'" . ($upload['filename'] ? ' (เปลี่ยนรูปใหม่)' : ''));
    }

    header("Location: team_manage.php?status=" . ($ok ? 'updated' : 'save_failed') . ($ok ? '' : '&detail=' . urlencode($error_detail)));
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_member') {
    $id = (int)$_POST['id'];

    $stmt = $conn->prepare("SELECT name, photo FROM team_members WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row && $row['photo'] && file_exists($upload_dir . $row['photo'])) {
        @unlink($upload_dir . $row['photo']);
    }

    $stmt = $conn->prepare("DELETE FROM team_members WHERE id = ?");
    $stmt->bind_param("i", $id);
    $ok = $stmt->execute();
    $stmt->close();

    if ($ok && $row) {
        log_activity($conn, 'delete', 'team_members', $id, "ลบสมาชิกทีมงาน '{$row['name']}'");
    }

    header("Location: team_manage.php?status=" . ($ok ? 'deleted' : 'save_failed'));
    exit();
}

header("Location: team_manage.php");
exit();
