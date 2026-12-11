<?php
require_once 'config.php';
require_once 'layout.php';
require_login(['admin']);

// ===== ตรวจสอบว่าตาราง inventory_logs มีอยู่จริงหรือยัง =====
$table_check = $conn->query("SHOW TABLES LIKE 'inventory_logs'");
$table_exists = $table_check && $table_check->num_rows > 0;

$movement_labels = [
    'add_new'    => ['🆕 เพิ่มใหม่',     'text-success'],
    'restock'    => ['🔼 เติมสต็อก',     'text-success'],
    'return'     => ['↩️ คืนสต็อก',      'text-success'],
    'usage'      => ['🔽 ตัดออกใช้งาน',  'text-danger'],
    'adjustment' => ['✏️ ปรับยอดลด',     'text-warning'],
    'delete'     => ['🗑️ ลบออกจากระบบ', 'text-danger'],
];
function movement_label(string $type, array $labels): array {
    return $labels[$type] ?? [$type, ''];
}

$rows = [];
$total_rows = 0;
$per_page = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$filter_part = $_GET['part_code'] ?? '';
$filter_type = $_GET['type'] ?? '';
$filter_from = trim($_GET['from'] ?? '');
$filter_to   = trim($_GET['to'] ?? '');

$parts_for_filter = [];
$summary = ['total_in' => 0, 'total_out' => 0];

if ($table_exists) {
    // รายชื่ออะไหล่ทั้งหมดที่เคยมีการเคลื่อนไหว (รวมของที่ถูกลบไปแล้วด้วย) สำหรับ dropdown
    $parts_for_filter = $conn->query(
        "SELECT DISTINCT part_code, part_name FROM inventory_logs ORDER BY part_name"
    )->fetch_all(MYSQLI_ASSOC);

    $where = [];
    $params = [];
    $types = '';

    if ($filter_part !== '') {
        $where[] = "part_code = ?";
        $params[] = $filter_part;
        $types .= 's';
    }
    if ($filter_type !== '' && isset($movement_labels[$filter_type])) {
        $where[] = "movement_type = ?";
        $params[] = $filter_type;
        $types .= 's';
    }
    if ($filter_from !== '') {
        $where[] = "DATE(created_at) >= ?";
        $params[] = $filter_from;
        $types .= 's';
    }
    if ($filter_to !== '') {
        $where[] = "DATE(created_at) <= ?";
        $params[] = $filter_to;
        $types .= 's';
    }
    $where_sql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $count_stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM inventory_logs $where_sql");
    if ($types) { $count_stmt->bind_param($types, ...$params); }
    $count_stmt->execute();
    $total_rows = (int)$count_stmt->get_result()->fetch_assoc()['cnt'];
    $count_stmt->close();

    $total_pages = max(1, (int)ceil($total_rows / $per_page));
    $page = min($page, $total_pages);
    $offset = ($page - 1) * $per_page;

    $sql = "SELECT * FROM inventory_logs $where_sql ORDER BY created_at DESC LIMIT ? OFFSET ?";
    $stmt = $conn->prepare($sql);
    $all_params = $params;
    $all_params[] = $per_page;
    $all_params[] = $offset;
    $all_types = $types . 'ii';
    $stmt->bind_param($all_types, ...$all_params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // สรุปยอดรวมของช่วงที่กรอง (เพิ่มเข้าทั้งหมด / ตัดออกทั้งหมด)
    $summary_stmt = $conn->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN qty_change > 0 THEN qty_change ELSE 0 END), 0) AS total_in,
            COALESCE(SUM(CASE WHEN qty_change < 0 THEN -qty_change ELSE 0 END), 0) AS total_out
         FROM inventory_logs $where_sql"
    );
    if ($types) { $summary_stmt->bind_param($types, ...$params); }
    $summary_stmt->execute();
    $summary = $summary_stmt->get_result()->fetch_assoc();
    $summary_stmt->close();
} else {
    $total_pages = 1;
}

function build_query(array $overrides = []): string {
    $params = array_merge([
        'part_code' => $_GET['part_code'] ?? '',
        'type'      => $_GET['type'] ?? '',
        'from'      => $_GET['from'] ?? '',
        'to'        => $_GET['to'] ?? '',
        'page'      => $_GET['page'] ?? 1,
    ], $overrides);
    $params = array_filter($params, fn($v) => $v !== '');
    return http_build_query($params);
}
?>
<?php layout_head('ประวัติสต็อก'); ?>
<?php layout_nav(); ?>

<div class="container my-4">

    <h4 class="fw-bold mb-2" style="color:var(--white)">📦 ประวัติสต็อกอะไหล่ (Inventory History)</h4>
    <p class="text-muted small mb-3">แยกต่างหากจาก "ประวัติ/รายรับ" ของงานซ่อม — หน้านี้ติดตามเฉพาะการเข้า-ออกของอะไหล่ในสต็อก พร้อมจำนวนก่อน/หลังทุกครั้ง</p>

    <?php if (!$table_exists): ?>
        <div class="alert alert-danger fade-up">
            ❌ ยังไม่พบตาราง <code>inventory_logs</code> ในฐานข้อมูล — ต้องรันคำสั่ง SQL ในไฟล์ <code>inventory_log_schema.sql</code>
            ผ่าน phpMyAdmin ก่อน ระบบถึงจะเริ่มบันทึกประวัติสต็อกได้ (การเคลื่อนไหวที่เกิดขึ้นก่อนสร้างตารางจะไม่ถูกบันทึกย้อนหลัง)
        </div>
    <?php else: ?>

    <div class="row g-3 mb-3 text-center stagger">
        <div class="col-md-6">
            <div class="stat-card stat-cost">
                <h6>เพิ่มเข้าสต็อก<?= ($filter_part || $filter_type || $filter_from || $filter_to) ? ' (ตามตัวกรอง)' : '' ?></h6>
                <h3 style="color:#5fd58a">+<?= number_format($summary['total_in']) ?> ชิ้น</h3>
            </div>
        </div>
        <div class="col-md-6">
            <div class="stat-card stat-cost">
                <h6>ตัดออกจากสต็อก<?= ($filter_part || $filter_type || $filter_from || $filter_to) ? ' (ตามตัวกรอง)' : '' ?></h6>
                <h3 style="color:var(--red-glow)">-<?= number_format($summary['total_out']) ?> ชิ้น</h3>
            </div>
        </div>
    </div>

    <div class="card p-3 mb-4 fade-up">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-auto">
                <label class="form-label mb-1">อะไหล่</label>
                <select name="part_code" class="form-select form-select-sm">
                    <option value="">-- ทั้งหมด --</option>
                    <?php foreach ($parts_for_filter as $p): ?>
                        <option value="<?= htmlspecialchars($p['part_code']) ?>" <?= $filter_part === $p['part_code'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($p['part_name']) ?> (<?= htmlspecialchars($p['part_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto">
                <label class="form-label mb-1">ประเภทการเคลื่อนไหว</label>
                <select name="type" class="form-select form-select-sm">
                    <option value="">-- ทั้งหมด --</option>
                    <?php foreach ($movement_labels as $key => [$label, $cls]): ?>
                        <option value="<?= $key ?>" <?= $filter_type === $key ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto">
                <label class="form-label mb-1">จากวันที่</label>
                <input type="date" name="from" value="<?= htmlspecialchars($filter_from) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-auto">
                <label class="form-label mb-1">ถึงวันที่</label>
                <input type="date" name="to" value="<?= htmlspecialchars($filter_to) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-danger btn-sm fw-bold">🔍 ค้นหา</button>
            </div>
            <?php if ($filter_part || $filter_type || $filter_from || $filter_to): ?>
            <div class="col-auto">
                <a href="inventory_log.php" class="btn btn-outline-secondary btn-sm">ล้างตัวกรอง</a>
            </div>
            <?php endif; ?>
        </form>
    </div>

    <div class="card p-3 fade-up">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h5 class="fw-bold mb-0" style="color:var(--white)">รายการทั้งหมด (<?= number_format($total_rows) ?> รายการ)</h5>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle small">
                <thead>
                    <tr>
                        <th>วันที่-เวลา</th>
                        <th>อะไหล่</th>
                        <th>การเคลื่อนไหว</th>
                        <th class="text-end">จำนวนเปลี่ยน</th>
                        <th class="text-end">คงเหลือ (ก่อน→หลัง)</th>
                        <th>ผู้ทำรายการ</th>
                        <th>หมายเหตุ/อ้างอิง</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($rows) === 0): ?>
                        <tr><td colspan="7" class="text-center text-muted py-3">ไม่พบข้อมูลตามเงื่อนไขที่เลือก</td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $r): [$label, $cls] = movement_label($r['movement_type'], $movement_labels); $sign = $r['qty_change'] > 0 ? '+' : ''; ?>
                    <tr>
                        <td class="font-monospace text-nowrap"><?= date('d/m/Y H:i:s', strtotime($r['created_at'])) ?></td>
                        <td>
                            <div class="fw-bold"><?= htmlspecialchars($r['part_name']) ?></div>
                            <span class="text-muted font-monospace" style="font-size:.72rem"><?= htmlspecialchars($r['part_code']) ?></span>
                        </td>
                        <td class="<?= $cls ?> fw-bold text-nowrap"><?= htmlspecialchars($label) ?></td>
                        <td class="text-end font-monospace fw-bold <?= $cls ?>"><?= $sign . (int)$r['qty_change'] ?></td>
                        <td class="text-end font-monospace"><?= (int)$r['qty_before'] ?> <span class="text-muted">→</span> <?= (int)$r['qty_after'] ?></td>
                        <td>
                            <?= htmlspecialchars($r['user_name'] ?? '-') ?>
                            <?php if ($r['role_name'] === 'admin'): ?>
                                <span class="pill-role-admin ms-1">admin</span>
                            <?php elseif ($r['role_name']): ?>
                                <span class="pill-role-staff ms-1"><?= htmlspecialchars($r['role_name']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-break">
                            <?= htmlspecialchars($r['note'] ?? '') ?>
                            <?php if ($r['reference_table'] && $r['reference_id']): ?>
                                <div class="text-muted font-monospace" style="font-size:.7rem"><?= htmlspecialchars($r['reference_table']) ?>#<?= (int)$r['reference_id'] ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($total_pages > 1): ?>
        <nav class="mt-3">
            <ul class="pagination pagination-sm justify-content-center mb-0">
                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link" href="?<?= build_query(['page' => max(1, $page - 1)]) ?>">‹ ก่อนหน้า</a>
                </li>
                <li class="page-item disabled"><span class="page-link">หน้า <?= $page ?> / <?= $total_pages ?></span></li>
                <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
                    <a class="page-link" href="?<?= build_query(['page' => min($total_pages, $page + 1)]) ?>">ถัดไป ›</a>
                </li>
            </ul>
        </nav>
        <?php endif; ?>
    </div>

    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php layout_foot(); ?>
