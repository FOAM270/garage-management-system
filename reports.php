<?php
require_once 'config.php';
require_once 'layout.php';
require_login(['admin']);

// ===== เลือกมุมมอง: รายวัน / รายเดือน / รายปี =====
$allowed_views = ['day' => '%Y-%m-%d', 'month' => '%Y-%m', 'year' => '%Y'];
$view = $_GET['view'] ?? 'day';
if (!array_key_exists($view, $allowed_views)) { $view = 'day'; }
$sql_fmt = $allowed_views[$view];

// ===== ช่วงวันที่ (ถ้าไม่ระบุ จะตั้งค่าเริ่มต้นให้ตามมุมมอง) =====
$from = trim($_GET['from'] ?? '');
$to   = trim($_GET['to'] ?? '');

if ($from === '' && $to === '') {
    if ($view === 'day') {
        $from = date('Y-m-d', strtotime('-30 days'));
        $to   = date('Y-m-d');
    } elseif ($view === 'month') {
        $from = date('Y-m-d', strtotime('-12 months'));
        $to   = date('Y-m-d');
    } else { // year: ไม่จำกัดช่วงโดยดีฟอลต์ ดูภาพรวมทั้งหมด
        $from = '';
        $to   = '';
    }
}

$where_in  = '';
$where_out = '';
$params    = [];
$types     = '';
if ($from !== '' && $to !== '') {
    $where_in  = " WHERE DATE(time_in) BETWEEN ? AND ? ";
    $where_out = " WHERE DATE(closed_at) BETWEEN ? AND ? ";
    $params = [$from, $to];
    $types  = 'ss';
}

// ===== จำนวนรถเข้า (จากตาราง customer, ยึดวันที่ time_in) =====
$sql_in = "SELECT DATE_FORMAT(time_in, '$sql_fmt') AS period, COUNT(*) AS cnt
           FROM customer $where_in
           GROUP BY period ORDER BY period DESC";
$stmt = $conn->prepare($sql_in);
if ($types) { $stmt->bind_param($types, ...$params); }
$stmt->execute();
$in_result = $stmt->get_result();
$in_data = [];
while ($r = $in_result->fetch_assoc()) { $in_data[$r['period']] = (int)$r['cnt']; }
$stmt->close();

// ===== จำนวนรถออก/ปิดงาน + ยอดรายรับ-ต้นทุน-กำไร (จากตาราง repair_history, ยึดวันที่ปิดงาน) =====
$sql_out = "SELECT DATE_FORMAT(closed_at, '$sql_fmt') AS period,
                   COUNT(*) AS cnt,
                   COALESCE(SUM(total_income),0) AS income,
                   COALESCE(SUM(total_cost),0) AS cost,
                   COALESCE(SUM(total_profit),0) AS profit
            FROM repair_history $where_out
            GROUP BY period ORDER BY period DESC";
$stmt = $conn->prepare($sql_out);
if ($types) { $stmt->bind_param($types, ...$params); }
$stmt->execute();
$out_result = $stmt->get_result();
$out_data = [];
while ($r = $out_result->fetch_assoc()) {
    $out_data[$r['period']] = [
        'cnt'    => (int)$r['cnt'],
        'income' => (float)$r['income'],
        'cost'   => (float)$r['cost'],
        'profit' => (float)$r['profit'],
    ];
}
$stmt->close();

// ===== รวมข้อมูลทั้งสองชุดเข้าด้วยกันตามช่วงเวลา (period) =====
$periods = array_unique(array_merge(array_keys($in_data), array_keys($out_data)));
rsort($periods);

$rows = [];
$sum_in = 0; $sum_out = 0; $sum_income = 0; $sum_cost = 0; $sum_profit = 0;
foreach ($periods as $p) {
    $cars_in    = $in_data[$p] ?? 0;
    $cars_out   = $out_data[$p]['cnt'] ?? 0;
    $income     = $out_data[$p]['income'] ?? 0;
    $cost       = $out_data[$p]['cost'] ?? 0;
    $profit     = $out_data[$p]['profit'] ?? 0;

    $rows[] = compact('p', 'cars_in', 'cars_out', 'income', 'cost', 'profit');

    $sum_in += $cars_in; $sum_out += $cars_out;
    $sum_income += $income; $sum_cost += $cost; $sum_profit += $profit;
}

// ===== แปลง label ของแต่ละช่วงให้อ่านง่าย =====
function format_period_label(string $p, string $view): string {
    if ($view === 'day')   return date('d/m/Y', strtotime($p));
    if ($view === 'month') { [$y, $m] = explode('-', $p); return date('m/Y', mktime(0,0,0,(int)$m,1,(int)$y)); }
    return $p; // year
}

$view_labels = ['day' => 'รายวัน', 'month' => 'รายเดือน', 'year' => 'รายปี'];
?>
<?php layout_head('สรุปรายรับ'); ?>
<?php layout_nav(); ?>

<div class="container my-4">

    <h4 class="fw-bold mb-3" style="color:var(--white)">📅 สรุปรถเข้า-ออก และยอดขาย</h4>

    <div class="card p-3 mb-4 fade-up">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-auto">
                <label class="form-label mb-1">มุมมอง</label>
                <select name="view" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($view_labels as $v => $label): ?>
                        <option value="<?= $v ?>" <?= $view === $v ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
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
                <button type="submit" class="btn btn-danger btn-sm fw-bold">🔍 ดูข้อมูล</button>
            </div>
            <?php if ($from || $to): ?>
            <div class="col-auto">
                <a href="reports.php?view=<?= $view ?>" class="btn btn-outline-secondary btn-sm">ล้างตัวกรองวันที่</a>
            </div>
            <?php endif; ?>
        </form>
    </div>

    <div class="row g-3 mb-4 text-center stagger">
        <div class="col-md-3">
            <div class="stat-card stat-revenue"><h6>รถเข้าทั้งหมด</h6><h3>🚗 <?= number_format($sum_in) ?></h3></div>
        </div>
        <div class="col-md-3">
            <div class="stat-card stat-cost"><h6>รถออก/ปิดงานแล้ว</h6><h3>✅ <?= number_format($sum_out) ?></h3></div>
        </div>
        <div class="col-md-3">
            <div class="stat-card stat-cost"><h6>รายรับรวม</h6><h3>฿<?= number_format($sum_income, 2) ?></h3></div>
        </div>
        <div class="col-md-3">
            <div class="stat-card stat-profit"><h6>กำไรสุทธิรวม</h6><h3>฿<?= number_format($sum_profit, 2) ?></h3></div>
        </div>
    </div>

    <div class="card p-3 fade-up">
        <h5 class="fw-bold mb-3" style="color:var(--white)">📊 สรุป<?= $view_labels[$view] ?></h5>
        <div class="table-responsive">
            <table class="table table-hover align-middle small">
                <thead>
                    <tr>
                        <th>ช่วงเวลา</th>
                        <th class="text-end">รถเข้า (คัน)</th>
                        <th class="text-end">รถออก/ปิดงาน (คัน)</th>
                        <th class="text-end">รายรับ</th>
                        <th class="text-end">ต้นทุน</th>
                        <th class="text-end">กำไร</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($rows) === 0): ?>
                        <tr><td colspan="6" class="text-center text-muted py-3">ไม่พบข้อมูลในช่วงเวลาที่เลือก</td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="fw-bold"><?= htmlspecialchars(format_period_label($r['p'], $view)) ?></td>
                        <td class="text-end font-monospace">🚗 <?= number_format($r['cars_in']) ?></td>
                        <td class="text-end font-monospace">✅ <?= number_format($r['cars_out']) ?></td>
                        <td class="text-end font-monospace text-danger fw-bold">฿<?= number_format($r['income'], 2) ?></td>
                        <td class="text-end font-monospace text-muted">฿<?= number_format($r['cost'], 2) ?></td>
                        <td class="text-end font-monospace fw-bold" style="color:var(--red-glow)">฿<?= number_format($r['profit'], 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <?php if (count($rows) > 0): ?>
                <tfoot>
                    <tr class="total-row fw-bold">
                        <td class="text-end">รวมทั้งหมด</td>
                        <td class="text-end">🚗 <?= number_format($sum_in) ?></td>
                        <td class="text-end">✅ <?= number_format($sum_out) ?></td>
                        <td class="text-end text-danger">฿<?= number_format($sum_income, 2) ?></td>
                        <td class="text-end text-muted">฿<?= number_format($sum_cost, 2) ?></td>
                        <td class="text-end" style="color:var(--red-glow)">฿<?= number_format($sum_profit, 2) ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
        <p class="text-muted small mt-2 mb-0">
            "รถเข้า" นับจากวันที่รับรถเข้าอู่ (time_in) · "รถออก/ปิดงาน" และยอดรายรับ-ต้นทุน-กำไร นับจากวันที่ปิดงาน (closed_at)
            จึงอาจเป็นคนละคันกันในแต่ละช่วงเวลาได้ (เช่น รับรถวันนี้ แต่ปิดงานวันถัดไป)
        </p>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php layout_foot(); ?>
