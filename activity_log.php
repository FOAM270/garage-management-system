<?php
require_once 'config.php';
require_once 'layout.php';
require_login(['admin']); // ✅ เฉพาะ admin เท่านั้นที่เข้าหน้านี้ได้ — staff โดน redirect ไป dashboard?status=no_permission

// ---------- ตัวกรอง ----------
$filter_user   = $_GET['user_id'] ?? '';
$filter_action = $_GET['action'] ?? '';
$filter_from   = $_GET['from'] ?? '';
$filter_to     = $_GET['to'] ?? '';
$keyword       = trim($_GET['q'] ?? '');

$where = [];
$params = [];
$types = '';

if ($filter_user !== '') {
    $where[] = "user_id = ?";
    $params[] = (int)$filter_user;
    $types .= 'i';
}
if ($filter_action !== '' && in_array($filter_action, ['create', 'update', 'delete', 'view'], true)) {
    $where[] = "action = ?";
    $params[] = $filter_action;
    $types .= 's';
}
if ($filter_from !== '') {
    $where[] = "created_at >= ?";
    $params[] = $filter_from . ' 00:00:00';
    $types .= 's';
}
if ($filter_to !== '') {
    $where[] = "created_at <= ?";
    $params[] = $filter_to . ' 23:59:59';
    $types .= 's';
}
if ($keyword !== '') {
    $where[] = "(description LIKE ? OR user_name LIKE ? OR target_table LIKE ?)";
    $like = "%$keyword%";
    $params[] = $like; $params[] = $like; $params[] = $like;
    $types .= 'sss';
}

$where_sql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// ---------- pagination ----------
$per_page = 30;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $per_page;

$count_stmt = $conn->prepare("SELECT COUNT(*) c FROM activity_log $where_sql");
if ($types !== '') $count_stmt->bind_param($types, ...$params);
$count_stmt->execute();
$total_rows = $count_stmt->get_result()->fetch_assoc()['c'];
$count_stmt->close();
$total_pages = max(1, (int)ceil($total_rows / $per_page));

$sql = "SELECT * FROM activity_log $where_sql ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?";
$stmt = $conn->prepare($sql);
$all_types = $types . 'ii';
$all_params = array_merge($params, [$per_page, $offset]);
$stmt->bind_param($all_types, ...$all_params);
$stmt->execute();
$logs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// สำหรับ dropdown เลือกผู้ใช้
$users_list = $conn->query("SELECT user_id, name, username FROM users ORDER BY name")->fetch_all(MYSQLI_ASSOC);

function qs($overrides = []) {
    $current = $_GET;
    foreach ($overrides as $k => $v) { $current[$k] = $v; }
    return htmlspecialchars('?' . http_build_query($current));
}

$action_labels = [
    'create' => ['🟢 เพิ่มข้อมูล', 'log-pill-create'],
    'update' => ['🟡 แก้ไขข้อมูล', 'log-pill-update'],
    'delete' => ['🔴 ลบข้อมูล', 'log-pill-delete'],
    'view'   => ['👁 ดูข้อมูลสำคัญ', 'log-pill-update'],
];
?>
<?php layout_head('บันทึกการใช้งาน'); ?>
<style>
        .log-pill{ display:inline-block; padding:.2rem .6rem; border-radius:6px; font-size:.72rem; font-weight:700; }
        .log-pill-create{ background:rgba(60,180,100,.15); color:#5fd58a; border:1px solid rgba(60,180,100,.4); }
        .log-pill-update{ background:rgba(232,182,74,.15); color:#e8b64a; border:1px solid rgba(232,182,74,.4); }
        .log-pill-delete{ background:rgba(216,30,58,.15); color:var(--red-glow); border:1px solid var(--red-700); }
        .log-desc{ max-width:420px; white-space:normal; }
    </style>
<?php layout_nav(); ?>

<div class="container my-4">
    <h4 class="fw-bold mb-3" style="color:var(--white)">📝 Activity Log — ประวัติการทำงานของ Admin/Staff</h4>

    <div class="card p-3 mb-3">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-6 col-md-3">
                <label class="form-label mb-1 small">ผู้ใช้</label>
                <select name="user_id" class="form-select form-select-sm">
                    <option value="">-- ทั้งหมด --</option>
                    <?php foreach ($users_list as $u): ?>
                    <option value="<?= (int)$u['user_id'] ?>" <?= (string)$filter_user === (string)$u['user_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($u['name']) ?> (<?= htmlspecialchars($u['username']) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label mb-1 small">การกระทำ</label>
                <select name="action" class="form-select form-select-sm">
                    <option value="">-- ทั้งหมด --</option>
                    <option value="create" <?= $filter_action === 'create' ? 'selected' : '' ?>>เพิ่มข้อมูล</option>
                    <option value="update" <?= $filter_action === 'update' ? 'selected' : '' ?>>แก้ไขข้อมูล</option>
                    <option value="delete" <?= $filter_action === 'delete' ? 'selected' : '' ?>>ลบข้อมูล</option>
                    <option value="view" <?= $filter_action === 'view' ? 'selected' : '' ?>>ดูข้อมูลสำคัญ</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label mb-1 small">จากวันที่</label>
                <input type="date" name="from" value="<?= htmlspecialchars($filter_from) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label mb-1 small">ถึงวันที่</label>
                <input type="date" name="to" value="<?= htmlspecialchars($filter_to) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-8 col-md-2">
                <label class="form-label mb-1 small">ค้นหา</label>
                <input type="text" name="q" value="<?= htmlspecialchars($keyword) ?>" class="form-control form-control-sm" placeholder="คำค้น...">
            </div>
            <div class="col-4 col-md-1">
                <button class="btn btn-danger btn-sm w-100 fw-bold">🔍</button>
            </div>
        </form>
    </div>

    <div class="card p-3">
        <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
            <h6 class="mb-0" style="color:var(--white)">ทั้งหมด <?= (int)$total_rows ?> รายการ</h6>
            <span class="text-muted small">หน้า <?= $page ?> / <?= $total_pages ?></span>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead>
                    <tr>
                        <th>เวลา</th>
                        <th>ผู้ใช้</th>
                        <th>การกระทำ</th>
                        <th>ตาราง/รหัส</th>
                        <th>รายละเอียด</th>
                        <th>IP</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($logs) === 0): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">ไม่พบข้อมูลตามเงื่อนไขที่เลือก</td></tr>
                    <?php endif; ?>
                    <?php foreach ($logs as $log):
                        [$label, $cls] = $action_labels[$log['action']] ?? [$log['action'], 'log-pill-update'];
                    ?>
                    <tr>
                        <td class="font-monospace text-nowrap"><?= date('d/m/Y H:i:s', strtotime($log['created_at'])) ?></td>
                        <td>
                            <div class="fw-bold"><?= htmlspecialchars($log['user_name']) ?></div>
                            <span class="<?= $log['role_name'] === 'admin' ? 'pill-role-admin' : 'pill-role-staff' ?>"><?= htmlspecialchars($log['role_name']) ?></span>
                        </td>
                        <td><span class="log-pill <?= $cls ?>"><?= $label ?></span></td>
                        <td class="font-monospace text-nowrap"><?= htmlspecialchars($log['target_table']) ?><?= $log['target_id'] ? '#' . (int)$log['target_id'] : '' ?></td>
                        <td class="log-desc"><?= htmlspecialchars($log['description']) ?></td>
                        <td class="font-monospace text-muted"><?= htmlspecialchars($log['ip_address'] ?? '-') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($total_pages > 1): ?>
        <nav class="mt-3">
            <ul class="pagination pagination-sm justify-content-center flex-wrap">
                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link" href="<?= qs(['page' => max(1, $page - 1)]) ?>">‹ ก่อนหน้า</a>
                </li>
                <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                    <a class="page-link" href="<?= qs(['page' => $i]) ?>"><?= $i ?></a>
                </li>
                <?php endfor; ?>
                <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
                    <a class="page-link" href="<?= qs(['page' => min($total_pages, $page + 1)]) ?>">ถัดไป ›</a>
                </li>
            </ul>
        </nav>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php layout_foot(); ?>
