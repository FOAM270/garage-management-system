<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_vehicle.php';
require_login(); // ทั้ง staff และ admin เข้าดูได้ (ไม่จำกัดเฉพาะแอดมิน) — หน้านี้ไม่แสดงตัวเลขการเงิน

$status = $_GET['status'] ?? '';
$status_messages = [
    'history_deleted' => ['ok', 'ลบประวัติงานนี้เรียบร้อยแล้ว'],
    'not_found'       => ['err', 'ไม่พบประวัติที่ต้องการลบ'],
];

// ===== ตัวกรอง =====
$search_plate = trim($_GET['plate'] ?? '');
$from = trim($_GET['from'] ?? '');
$to   = trim($_GET['to'] ?? '');

// ===================================================================
// ส่วนที่ 1: ประวัติงานซ่อมที่ปิดแล้ว (ไม่แสดงยอดเงิน)
// ===================================================================
$where_jobs = [];
$job_params = [];
$job_types = '';

if ($search_plate !== '') {
    $where_jobs[] = "h.plate LIKE ?";
    $job_params[] = "%$search_plate%";
    $job_types .= 's';
}
if ($from !== '') {
    $where_jobs[] = "DATE(h.closed_at) >= ?";
    $job_params[] = $from;
    $job_types .= 's';
}
if ($to !== '') {
    $where_jobs[] = "DATE(h.closed_at) <= ?";
    $job_params[] = $to;
    $job_types .= 's';
}
$where_jobs_sql = $where_jobs ? ('WHERE ' . implode(' AND ', $where_jobs)) : '';

$sql_jobs = "SELECT h.id, h.closed_at, h.plate, h.mileage, h.customer_id,
                    c.name AS customer_name, c.brand, c.model, c.color,
                    u.name AS closed_by
             FROM repair_history h
             LEFT JOIN customer c ON h.customer_id = c.customer_id
             LEFT JOIN users u ON h.user_id = u.user_id
             $where_jobs_sql
             ORDER BY h.closed_at DESC
             LIMIT 200";
$stmt = $conn->prepare($sql_jobs);
if ($job_types) { $stmt->bind_param($job_types, ...$job_params); }
$stmt->execute();
$closed_jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ดึงรายการอะไหล่/บริการของแต่ละงาน (map by customer_id) มาแสดงเป็นสรุปในตาราง
$job_items_map = [];
if (count($closed_jobs) > 0) {
    $customer_ids = array_unique(array_map(fn($j) => (int)$j['customer_id'], $closed_jobs));
    $placeholders = implode(',', array_fill(0, count($customer_ids), '?'));
    $types = str_repeat('i', count($customer_ids));
    $stmt = $conn->prepare("SELECT customer_id, item_name, qty FROM repair_items WHERE customer_id IN ($placeholders)");
    $stmt->bind_param($types, ...$customer_ids);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $job_items_map[$row['customer_id']][] = $row['item_name'] . ' x' . $row['qty'];
    }
    $stmt->close();
}

// ===================================================================
// ส่วนที่ 2: ประวัติการใช้อะไหล่จากสต็อก (ไม่แสดงราคา/ต้นทุน)
// ===================================================================
$where_parts = ["ri.part_id IS NOT NULL"];
$part_params = [];
$part_types = '';

if ($search_plate !== '') {
    $where_parts[] = "c.plate LIKE ?";
    $part_params[] = "%$search_plate%";
    $part_types .= 's';
}
if ($from !== '') {
    $where_parts[] = "DATE(COALESCE(ri.used_at, c.time_in)) >= ?";
    $part_params[] = $from;
    $part_types .= 's';
}
if ($to !== '') {
    $where_parts[] = "DATE(COALESCE(ri.used_at, c.time_in)) <= ?";
    $part_params[] = $to;
    $part_types .= 's';
}
$where_parts_sql = 'WHERE ' . implode(' AND ', $where_parts);

$sql_parts = "SELECT ri.id, ri.item_name, ri.qty, ri.used_at,
                     c.plate, c.status AS job_status, c.time_in,
                     ps.part_code
              FROM repair_items ri
              LEFT JOIN customer c ON ri.customer_id = c.customer_id
              LEFT JOIN parts_stock ps ON ri.part_id = ps.id
              $where_parts_sql
              ORDER BY COALESCE(ri.used_at, c.time_in) DESC
              LIMIT 300";
$stmt = $conn->prepare($sql_parts);
if ($part_types) { $stmt->bind_param($part_types, ...$part_params); }
$stmt->execute();
$parts_usage = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
?>
<?php layout_head('ประวัติการซ่อม'); ?>
<?php layout_nav(); ?>

<div class="container my-4">

    <h4 class="fw-bold mb-3" style="color:var(--white)">🛠️ ประวัติการซ่อม / การใช้อะไหล่</h4>
    <p class="text-muted small mb-4">หน้านี้แสดงเฉพาะข้อมูลงานซ่อมและอะไหล่ที่ใช้ ไม่แสดงตัวเลขรายรับ/ต้นทุน/กำไร (staff และ admin เห็นเหมือนกัน)</p>

    <?php if ($status && isset($status_messages[$status])): [$type, $msg] = $status_messages[$status]; ?>
        <div class="alert <?= $type === 'ok' ? 'alert-success' : 'alert-danger' ?> py-2 fade-up"><?= htmlspecialchars($msg) ?></div>
    <?php endif; ?>

    <div class="card p-3 mb-4 fade-up">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-auto">
                <label class="form-label mb-1">ค้นหาทะเบียนรถ</label>
                <input type="text" name="plate" value="<?= htmlspecialchars($search_plate) ?>" class="form-control form-control-sm" placeholder="เช่น กช 2135">
            </div>
            <div class="col-auto">
                <label class="form-label mb-1">จากวันที่</label>
                <input type="date" name="from" value="<?= htmlspecialchars($from) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-auto">
                <label class="form-label mb-1">ถึงวันที่</label>
                <input type="date" name="to" value="<?= htmlspecialchars($to) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-danger btn-sm fw-bold">🔍 ค้นหา</button>
            </div>
            <?php if ($search_plate || $from || $to): ?>
            <div class="col-auto">
                <a href="repair_history.php" class="btn btn-outline-secondary btn-sm">ล้างตัวกรอง</a>
            </div>
            <?php endif; ?>
        </form>
    </div>

    <div class="card p-3 mb-4 fade-up">
        <h5 class="fw-bold mb-3" style="color:var(--white)">📋 ประวัติงานซ่อมที่ปิดแล้ว</h5>
        <div class="table-responsive">
            <table class="table table-hover align-middle small">
                <thead>
                    <tr>
                        <th>วันที่ปิดงาน</th>
                        <th>ทะเบียน</th>
                        <th>ลูกค้า</th>
                        <th>รถ</th>
                        <th class="text-end">เลขไมล์</th>
                        <th>รายการที่ซ่อม</th>
                        <th>ปิดงานโดย</th>
                        <?php if (is_admin()): ?><th class="text-center">จัดการ</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($closed_jobs) === 0): ?>
                        <tr><td colspan="8" class="text-center text-muted py-3">ไม่พบข้อมูลตามเงื่อนไขที่เลือก</td></tr>
                    <?php endif; ?>
                    <?php foreach ($closed_jobs as $j): ?>
                    <tr>
                        <td class="text-nowrap"><?= date('d/m/Y H:i', strtotime($j['closed_at'])) ?></td>
                        <td class="font-monospace"><?= htmlspecialchars($j['plate']) ?></td>
                        <td><?= htmlspecialchars($j['customer_name'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($j['brand'] ?? '') ?> <?= htmlspecialchars((string)($j['model'] ?? '')) ?> · <?= htmlspecialchars($j['color'] ?? '') ?></td>
                        <td class="text-end font-monospace"><?= number_format($j['mileage']) ?> กม.</td>
                        <td class="small"><?= htmlspecialchars(implode(', ', $job_items_map[$j['customer_id']] ?? [])) ?: '<span class="text-muted">-</span>' ?></td>
                        <td><?= htmlspecialchars($j['closed_by'] ?? '-') ?></td>
                        <?php if (is_admin()): ?>
                        <td class="text-center text-nowrap">
                            <a href="invoice.php?history_id=<?= (int)$j['id'] ?>" target="_blank" class="btn btn-warning btn-sm py-0 px-2">🧾</a>
                            <form method="POST" action="close_handler.php" class="d-inline"
                                onsubmit="return confirm('ลบประวัติงานนี้ถาวรใช่ไหม?\nจะลบทั้งบิล รายการอะไหล่ และข้อมูลการเข้ารับบริการครั้งนี้ทั้งหมด กู้คืนไม่ได้');">
<?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete_history">
                                <input type="hidden" name="history_id" value="<?= (int)$j['id'] ?>">
                                <input type="hidden" name="return_qs" value="<?= htmlspecialchars(http_build_query($_GET)) ?>">
                                <button class="btn btn-outline-secondary btn-sm py-0 px-2">🗑️</button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card p-3 fade-up">
        <h5 class="fw-bold mb-3" style="color:var(--white)">📦 ประวัติการใช้อะไหล่</h5>
        <div class="table-responsive">
            <table class="table table-hover align-middle small">
                <thead>
                    <tr>
                        <th>วันที่ใช้</th>
                        <th>รหัสอะไหล่</th>
                        <th>ชื่ออะไหล่/รายการ</th>
                        <th class="text-end">จำนวนที่ใช้</th>
                        <th>ทะเบียนรถ</th>
                        <th>สถานะงาน</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($parts_usage) === 0): ?>
                        <tr><td colspan="6" class="text-center text-muted py-3">ไม่พบข้อมูลตามเงื่อนไขที่เลือก</td></tr>
                    <?php endif; ?>
                    <?php foreach ($parts_usage as $p): ?>
                    <tr>
                        <td class="text-nowrap"><?= date('d/m/Y H:i', strtotime($p['used_at'] ?? $p['time_in'])) ?></td>
                        <td class="font-monospace"><?= htmlspecialchars($p['part_code'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($p['item_name']) ?></td>
                        <td class="text-end font-monospace"><?= (int)$p['qty'] ?></td>
                        <td class="font-monospace"><?= htmlspecialchars($p['plate'] ?? '-') ?></td>
                        <td>
                            <?php if ($p['job_status'] === 'กำลังซ่อม'): ?>
                                <span class="pill pill-progress">กำลังซ่อม</span>
                            <?php else: ?>
                                <span class="pill pill-done">ปิดงานแล้ว</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="text-muted small mt-2 mb-0">แสดงเฉพาะรายการที่ตัดจากสต็อกอะไหล่ (ไม่รวมรายการค่าแรง/บริการที่ไม่ผูกกับอะไหล่)</p>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php layout_foot(); ?>
