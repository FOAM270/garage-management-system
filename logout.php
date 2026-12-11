<?php
require_once 'config.php';

// บันทึก log ก่อนล้าง session (ไม่งั้นจะไม่รู้ว่าใครออกจากระบบ)
if (isset($_SESSION['user_id'])) {
    log_activity($conn, 'update', 'users', (int)$_SESSION['user_id'], 'ออกจากระบบ');
}

session_unset();
session_destroy();
header("Location: index.php");
exit();
