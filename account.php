<?php
require_once 'config.php';
require_once 'layout.php';
require_login();

$uid   = (int)$_SESSION['user_id'];
$force = !empty($_SESSION['must_change']);
$err   = '';
$flash = take_flash();

// รหัสผ่านที่เดาง่าย (รวมรหัสตั้งต้นของระบบ) ห้ามใช้
$WEAK = ['12345678', '123456789', '1234567890', 'password', 'password1', 'admin1234', 'admin123', 'qwertyui', 'abc12345', '11111111', '00000000'];

/** ล็อกการเดารหัสผ่านเดิม: ผิดเกิน 5 ครั้งใน 15 นาที */
function pw_blocked($conn, int $uid): bool {
    try {
        $s = $conn->prepare("SELECT COUNT(*) n FROM login_attempts WHERE identifier = ? AND success = 0 AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        $id = 'pw:' . $uid; $s->bind_param("s", $id); $s->execute();
        $n = (int)$s->get_result()->fetch_assoc()['n']; $s->close();
        return $n >= 5;
    } catch (Throwable $e) { return false; }
}
function pw_record($conn, int $uid, bool $ok): void {
    try {
        $s = $conn->prepare("INSERT INTO login_attempts (identifier, ip_address, success) VALUES (?,?,?)");
        $id = 'pw:' . $uid; $ip = $_SERVER['REMOTE_ADDR'] ?? ''; $v = $ok ? 1 : 0;
        $s->bind_param("ssi", $id, $ip, $v); $s->execute(); $s->close();
    } catch (Throwable $e) { /* ไม่ให้การบันทึกพังทำให้หน้าล่ม */ }
}

$s = $conn->prepare("SELECT username, name, password FROM users WHERE user_id = ?");
$s->bind_param("i", $uid); $s->execute();
$me = $s->get_result()->fetch_assoc(); $s->close();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $old     = (string)($_POST['old_password'] ?? '');
    $new     = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    if (pw_blocked($conn, $uid)) {
        $err = 'กรอกรหัสผ่านเดิมผิดหลายครั้งเกินไป กรุณารอ 15 นาทีแล้วลองใหม่';
    } elseif (!(password_verify($old, $me['password']) || hash_equals((string)$me['password'], $old))) {
        pw_record($conn, $uid, false);
        $err = 'รหัสผ่านเดิมไม่ถูกต้อง';
    } elseif (mb_strlen($new) < 8) {
        $err = 'รหัสผ่านใหม่ต้องยาวอย่างน้อย 8 ตัวอักษร';
    } elseif (!preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) {
        $err = 'รหัสผ่านใหม่ต้องมีทั้งตัวอักษรภาษาอังกฤษและตัวเลข';
    } elseif ($new !== $confirm) {
        $err = 'รหัสผ่านใหม่และช่องยืนยันไม่ตรงกัน';
    } elseif ($new === $old) {
        $err = 'รหัสผ่านใหม่ต้องไม่ซ้ำกับรหัสเดิม';
    } elseif (in_array(strtolower($new), $WEAK, true) || strtolower($new) === strtolower($me['username'])) {
        $err = 'รหัสผ่านนี้เดาง่ายเกินไป กรุณาตั้งใหม่';
    } else {
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $u = $conn->prepare("UPDATE users SET password = ?, must_change_password = 0 WHERE user_id = ?");
        $u->bind_param("si", $hash, $uid); $u->execute(); $u->close();
        pw_record($conn, $uid, true);
        $_SESSION['must_change'] = false;
        session_regenerate_id(true);                 // เปลี่ยนรหัสแล้วออก session id ใหม่ทันที
        log_activity($conn, 'update', 'users', $uid, 'เปลี่ยนรหัสผ่านของตัวเอง');
        flash('ok', 'เปลี่ยนรหัสผ่านเรียบร้อยแล้ว');
        header('Location: account.php'); exit();
    }
}
?>
<?php layout_head('บัญชีของฉัน'); ?>
<?php layout_nav(); ?>

<div class="container my-4" style="max-width:560px;">
    <h4 class="fw-bold mb-1" style="color:var(--white)">บัญชีของฉัน</h4>
    <p class="text-muted small mb-3"><?= e($me['name']) ?> · ชื่อผู้ใช้ <span class="font-monospace"><?= e($me['username']) ?></span> · <?= is_admin() ? 'ผู้ดูแลระบบ' : 'พนักงาน' ?></p>

    <?php if ($force): ?>
        <div class="alert alert-warning py-2 small">เพื่อความปลอดภัย <b>ต้องตั้งรหัสผ่านใหม่ก่อน</b> จึงจะใช้งานส่วนอื่นของระบบได้</div>
    <?php endif; ?>
    <?php if ($flash): ?>
        <div class="alert alert-<?= $flash['type']==='ok' ? 'success' : 'danger' ?> py-2"><?= e($flash['msg']) ?>
            <?php if ($flash['type']==='ok'): ?> · <a href="dashboard.php">ไปหน้างานวันนี้</a><?php endif; ?></div>
    <?php endif; ?>
    <?php if ($err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>

    <div class="card p-3">
        <h6 class="fw-bold mb-3" style="color:var(--white)">เปลี่ยนรหัสผ่าน</h6>
        <form method="POST" id="pwForm" autocomplete="off">
            <?= csrf_field() ?>
            <div class="mb-2"><label class="form-label mb-1 small">รหัสผ่านเดิม</label>
                <input type="password" name="old_password" class="form-control" required autocomplete="current-password"></div>
            <div class="mb-2"><label class="form-label mb-1 small">รหัสผ่านใหม่</label>
                <input type="password" name="new_password" class="form-control" required minlength="8" autocomplete="new-password"></div>
            <div class="mb-3"><label class="form-label mb-1 small">ยืนยันรหัสผ่านใหม่</label>
                <input type="password" name="confirm_password" class="form-control" required minlength="8" autocomplete="new-password"></div>
            <ul class="small text-muted ps-3 mb-3">
                <li>ยาวอย่างน้อย 8 ตัวอักษร มีทั้งตัวอักษรอังกฤษและตัวเลข</li>
                <li>ห้ามซ้ำรหัสเดิม ห้ามใช้ชื่อผู้ใช้ และห้ามใช้รหัสเดาง่าย เช่น 12345678</li>
            </ul>
            <button class="btn btn-danger fw-bold" id="pwBtn">เปลี่ยนรหัสผ่าน</button>
        </form>
    </div>
</div>
<script>
document.getElementById('pwForm').addEventListener('submit', function () {
    var b = document.getElementById('pwBtn'); setTimeout(function () { b.disabled = true; b.textContent = 'กำลังบันทึก...'; }, 0);
});
</script>
<?php layout_foot(); ?>
