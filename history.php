<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_payment.php';
require_login(['admin']);

$t = $conn->query("SHOW TABLES LIKE 'payment_qr'");
$has_pay = $t && $t->num_rows > 0;

// ---------- ตัวกรอง: ช่วงเวลา + ทะเบียน + สถานะการชำระ ----------
$period    = $_GET['period'] ?? 'all';                 // all | day | month | year
$day_val   = $_GET['day_val'] ?? date('Y-m-d');
$month_val = $_GET['month_val'] ?? date('Y-m');
$year_val  = $_GET['year_val'] ?? date('Y');
$plate_q   = trim($_GET['plate'] ?? '');
$pay_f     = $_GET['pay'] ?? '';                       // '' | unpaid | partial | paid
if (!in_array($pay_f, ['', 'unpaid', 'partial', 'paid'], true)) $pay_f = '';
$page = max(1, (int)($_GET['page'] ?? 1));
$per  = 25;

$where = []; $params = []; $types = '';
if ($period === 'day' && $day_val !== '')       { $where[] = "DATE(h.closed_at) = ?"; $params[] = $day_val; $types .= 's'; }
elseif ($period === 'month' && $month_val !== ''){ $where[] = "DATE_FORMAT(h.closed_at, '%Y-%m') = ?"; $params[] = $month_val; $types .= 's'; }
elseif ($period === 'year' && $year_val !== '') { $where[] = "YEAR(h.closed_at) = ?"; $params[] = (int)$year_val; $types .= 'i'; }
if ($plate_q !== '') { $where[] = "h.plate LIKE ?"; $params[] = "%$plate_q%"; $types .= 's'; }
$where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$paid_sel = $has_pay
    ? "COALESCE((SELECT SUM(p.amount) FROM payment_qr p WHERE p.job_id = h.customer_id AND p.status = 'paid'), 0) AS paid_total,
       (SELECT p.id     FROM payment_qr p WHERE p.job_id = h.customer_id AND p.status = 'pending' ORDER BY p.id DESC LIMIT 1) AS pending_id,
       (SELECT p.amount FROM payment_qr p WHERE p.job_id = h.customer_id AND p.status = 'pending' ORDER BY p.id DESC LIMIT 1) AS pending_amount"
    : "0 AS paid_total, NULL AS pending_id, NULL AS pending_amount";

$inner = "SELECT h.id, h.closed_at, h.plate, h.total_income, h.total_cost, h.total_profit, h.mileage, h.customer_id,
                 c.name AS customer_name, u.name AS closed_by, $paid_sel
          FROM repair_history h
          LEFT JOIN customer c ON h.customer_id = c.customer_id
          LEFT JOIN users u ON h.user_id = u.user_id
          $where_sql";
$pay_where = [
    'paid'    => "WHERE t.paid_total >= t.total_income",
    'partial' => "WHERE t.paid_total > 0 AND t.paid_total < t.total_income",
    'unpaid'  => "WHERE t.paid_total <= 0 AND t.total_income > 0",
][$pay_f] ?? '';

$st = $conn->prepare("SELECT COUNT(*) n, COALESCE(SUM(total_income),0) i, COALESCE(SUM(total_cost),0) c,
                             COALESCE(SUM(total_profit),0) p, COALESCE(SUM(GREATEST(total_income - paid_total, 0)),0) due
                      FROM ($inner) t $pay_where");
if ($types) $st->bind_param($types, ...$params);
$st->execute(); $tot = $st->get_result()->fetch_assoc(); $st->close();
$total_rows = (int)$tot['n'];
$pages = max(1, (int)ceil($total_rows / $per));
$page  = min($page, $pages);
$offset = ($page - 1) * $per;

$st = $conn->prepare("SELECT t.* FROM ($inner) t $pay_where ORDER BY t.closed_at DESC LIMIT ? OFFSET ?");
$p2 = array_merge($params, [$per, $offset]); $t2 = $types . 'ii';
$st->bind_param($t2, ...$p2);
$st->execute(); $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();

$is_filtered = ($period !== 'all') || ($plate_q !== '') || ($pay_f !== '');
$pp_ok = pp_normalize_id(pay_get_setting($conn, 'promptpay_id')) !== null;
$qs_keep = http_build_query(array_filter($_GET, fn($v) => $v !== ''));
function hq(array $ov = []): string { return '?' . http_build_query(array_filter(array_merge($_GET, $ov), fn($v) => $v !== '')); }

$status = $_GET['status'] ?? '';
$status_messages = ['history_deleted' => ['ok', 'ลบประวัติงานนี้เรียบร้อยแล้ว'], 'not_found' => ['err', 'ไม่พบประวัติที่ต้องการลบ']];
$flash = take_flash();
?>
<?php layout_head('บิลและการรับเงิน'); ?>
<?php layout_nav(); ?>

<div class="container my-4">
    <?php if ($flash): ?>
        <div class="alert alert-<?= $flash['type']==='ok' ? 'success' : ($flash['type']==='warn' ? 'warning' : 'danger') ?> py-2 fade-up"><?= e($flash['msg']) ?></div>
    <?php endif; ?>
    <?php if ($status && isset($status_messages[$status])): [$type, $msg] = $status_messages[$status]; ?>
        <div class="alert <?= $type === 'ok' ? 'alert-success' : 'alert-danger' ?> py-2 fade-up"><?= e($msg) ?></div>
    <?php endif; ?>

    <div class="row g-3 mb-3 text-center stagger">
        <div class="col-6 col-md-3"><div class="stat-card stat-cost"><h6>ยอดบิล<?= $is_filtered ? ' (ตามตัวกรอง)' : 'ทั้งหมด' ?></h6><h3>฿<?= pay_money($tot['i']) ?></h3></div></div>
        <div class="col-6 col-md-3"><div class="stat-card stat-cost"><h6>ค้างชำระ</h6><h3 style="color:#e8b64a">฿<?= pay_money($tot['due']) ?></h3></div></div>
        <div class="col-6 col-md-3"><div class="stat-card stat-cost"><h6>ต้นทุน</h6><h3>฿<?= pay_money($tot['c']) ?></h3></div></div>
        <div class="col-6 col-md-3"><div class="stat-card stat-profit"><h6>กำไรสุทธิ</h6><h3>฿<?= pay_money($tot['p']) ?></h3></div></div>
    </div>

    <?php if (!$has_pay): ?>
        <div class="alert alert-warning py-2 small">ยังไม่พบตารางการชำระเงิน — รัน <code>database/upgrade_v3.sql</code> ก่อน สถานะการชำระจึงจะแสดงถูกต้อง</div>
    <?php endif; ?>

    <div class="card p-3 mb-3">
        <form method="GET" class="row g-2 align-items-end" id="historyFilterForm">
            <div class="col-6 col-md-2">
                <label class="form-label mb-1 small">ช่วงเวลา</label>
                <select name="period" id="periodSelect" class="form-select form-select-sm">
                    <option value="all"   <?= $period==='all'?'selected':'' ?>>ทั้งหมด</option>
                    <option value="day"   <?= $period==='day'?'selected':'' ?>>รายวัน</option>
                    <option value="month" <?= $period==='month'?'selected':'' ?>>รายเดือน</option>
                    <option value="year"  <?= $period==='year'?'selected':'' ?>>รายปี</option>
                </select>
            </div>
            <div class="col-6 col-md-2 period-input" data-period="day"><label class="form-label mb-1 small">วันที่</label>
                <input type="date" name="day_val" value="<?= e($day_val) ?>" class="form-control form-control-sm"></div>
            <div class="col-6 col-md-2 period-input" data-period="month"><label class="form-label mb-1 small">เดือน</label>
                <input type="month" name="month_val" value="<?= e($month_val) ?>" class="form-control form-control-sm"></div>
            <div class="col-6 col-md-2 period-input" data-period="year"><label class="form-label mb-1 small">ปี (ค.ศ.)</label>
                <input type="number" name="year_val" value="<?= e($year_val) ?>" class="form-control form-control-sm" min="2000" max="2100"></div>
            <div class="col-6 col-md-2">
                <label class="form-label mb-1 small">การชำระเงิน</label>
                <select name="pay" class="form-select form-select-sm">
                    <option value="">ทั้งหมด</option>
                    <option value="unpaid"  <?= $pay_f==='unpaid'?'selected':'' ?>>ค้างชำระ</option>
                    <option value="partial" <?= $pay_f==='partial'?'selected':'' ?>>จ่ายบางส่วน</option>
                    <option value="paid"    <?= $pay_f==='paid'?'selected':'' ?>>ชำระแล้ว</option>
                </select>
            </div>
            <div class="col-8 col-md-3"><label class="form-label mb-1 small">ค้นหาทะเบียน</label>
                <input type="text" name="plate" value="<?= e($plate_q) ?>" class="form-control form-control-sm" placeholder="เช่น กข 1234"></div>
            <div class="col-4 col-md-1"><button class="btn btn-danger btn-sm w-100 fw-bold">กรอง</button></div>
            <?php if ($is_filtered): ?><div class="col-12 col-md-auto"><a href="history.php" class="btn btn-outline-secondary btn-sm">✕ ล้างตัวกรอง</a></div><?php endif; ?>
        </form>
    </div>

    <div class="card p-3">
        <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
            <h6 class="mb-0" style="color:var(--white)">บิลที่ปิดงานแล้ว <?= $total_rows ?> ใบ</h6>
            <span class="text-muted small">หน้า <?= $page ?> / <?= $pages ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead>
                    <tr><th>ปิดงาน</th><th>ทะเบียน / ลูกค้า</th><th class="text-end">ยอดบิล</th><th class="text-end">รับแล้ว</th><th class="text-end">คงเหลือ</th><th>การชำระเงิน</th><th class="text-center">จัดการ</th></tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="7" class="text-center text-muted py-4"><?= $is_filtered ? 'ไม่พบบิลตามเงื่อนไขที่เลือก' : 'ยังไม่มีบิลที่ปิดงาน' ?></td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r):
                    $total = (float)$r['total_income']; $paid = (float)$r['paid_total'];
                    $bal = max(0.0, $total - $paid);
                    if ($total <= 0)            { $chip = ['ไม่มียอด', 'pay-st-none']; }
                    elseif ($paid >= $total)    { $chip = ['ชำระแล้ว', 'pay-st-paid']; }
                    elseif ($paid > 0)          { $chip = ['จ่ายแล้ว ฿' . pay_money($paid), 'pay-st-part']; }
                    else                        { $chip = ['ค้างชำระ', 'pay-st-pending']; }
                ?>
                <tr>
                    <td class="text-nowrap font-monospace"><?= e(date('d/m/Y', strtotime($r['closed_at']))) ?>
                        <div class="text-muted" style="font-size:.7rem"><?= e(date('H:i', strtotime($r['closed_at']))) ?> · <?= e($r['closed_by'] ?? '-') ?></div></td>
                    <td><span class="font-monospace fw-bold"><?= e($r['plate']) ?></span>
                        <div class="text-muted"><?= e($r['customer_name'] ?? '-') ?></div></td>
                    <td class="text-end font-monospace fw-bold">฿<?= pay_money($total) ?></td>
                    <td class="text-end font-monospace" style="color:#5fd58a">฿<?= pay_money($paid) ?></td>
                    <td class="text-end font-monospace" style="color:<?= $bal > 0.005 ? '#e8b64a' : 'inherit' ?>">฿<?= pay_money($bal) ?></td>
                    <td><span class="pay-st <?= $chip[1] ?>"><?= e($chip[0]) ?></span>
                        <?php if ($r['pending_id']): ?><div class="text-muted" style="font-size:.7rem">QR รอชำระ ฿<?= pay_money($r['pending_amount']) ?></div><?php endif; ?></td>
                    <td class="text-center text-nowrap">
                        <a href="invoice.php?history_id=<?= (int)$r['id'] ?>" target="_blank" class="btn btn-outline-secondary btn-sm py-0 px-2" title="เปิดบิล A4">🧾 บิล</a>
                        <?php if ($r['pending_id']): ?>
                        <form method="POST" action="payment_handler.php" class="d-inline" onsubmit="return confirm('ยืนยันว่าได้รับเงิน ฿<?= e(pay_money($r['pending_amount'])) ?> แล้วใช่ไหม?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="mark_paid">
                            <input type="hidden" name="id" value="<?= (int)$r['pending_id'] ?>">
                            <input type="hidden" name="back" value="bills">
                            <input type="hidden" name="back_qs" value="<?= e($qs_keep) ?>">
                            <button class="btn btn-warning btn-sm py-0 px-2">✅ รับ QR แล้ว</button>
                        </form>
                        <?php endif; ?>
                        <?php if ($bal > 0.005): ?>
                        <button type="button" class="btn btn-danger btn-sm py-0 px-2 btn-collect"
                            data-job="<?= (int)$r['customer_id'] ?>" data-plate="<?= e($r['plate']) ?>" data-balance="<?= e(number_format($bal, 2, '.', '')) ?>">💰 รับเงิน</button>
                        <?php endif; ?>
                        <form method="POST" action="close_handler.php" class="d-inline"
                            onsubmit="return confirm('ลบประวัติงานนี้ถาวรใช่ไหม?\nจะลบทั้งบิล รายการอะไหล่ และข้อมูลการเข้ารับบริการครั้งนี้ กู้คืนไม่ได้\n(ประวัติการรับเงินยังเก็บไว้ในหน้า QR และบัญชีรับเงิน)');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete_history">
                            <input type="hidden" name="history_id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="return_qs" value="<?= e($qs_keep) ?>">
                            <button class="btn btn-outline-secondary btn-sm py-0 px-2" title="ลบถาวร">🗑️</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
        <nav class="mt-3"><ul class="pagination pagination-sm justify-content-center flex-wrap mb-0">
            <li class="page-item <?= $page<=1?'disabled':'' ?>"><a class="page-link" href="<?= e(hq(['page'=>$page-1])) ?>">‹</a></li>
            <?php for ($i = max(1,$page-2); $i <= min($pages,$page+2); $i++): ?>
                <li class="page-item <?= $i===$page?'active':'' ?>"><a class="page-link" href="<?= e(hq(['page'=>$i])) ?>"><?= $i ?></a></li>
            <?php endfor; ?>
            <li class="page-item <?= $page>=$pages?'disabled':'' ?>"><a class="page-link" href="<?= e(hq(['page'=>$page+1])) ?>">›</a></li>
        </ul></nav>
        <?php endif; ?>
    </div>
</div>

<div class="modal fade" id="collectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="payment_handler.php" id="collectForm">
                <?= csrf_field() ?>
                <input type="hidden" name="job_id" id="cf_job">
                <input type="hidden" name="back" value="bills">
                <input type="hidden" name="back_qs" value="<?= e($qs_keep) ?>">
                <div class="modal-header bg-secondary py-2"><h6 class="modal-title fw-bold text-white">💰 รับเงิน</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
                <div class="modal-body small">
                    <div class="mb-2">ทะเบียน <b id="cf_plate"></b> · คงเหลือ <b id="cf_bal" style="color:#e8b64a"></b></div>
                    <div class="row g-2">
                        <div class="col-6"><label class="form-label mb-1">ยอดที่รับ (บาท)</label>
                            <input type="text" name="amount" id="cf_amount" class="form-control font-monospace" inputmode="decimal" required></div>
                        <div class="col-6"><label class="form-label mb-1">หมายเหตุ</label>
                            <input type="text" name="note" class="form-control" maxlength="255" placeholder="เช่น งวดที่ 2"></div>
                        <div class="col-12"><label class="form-label mb-1">ถ้ารับเงินแล้ว: จ่ายด้วย</label>
                            <select name="method" class="form-select form-select-sm">
                                <option value="cash">เงินสด</option><option value="transfer">โอนธนาคาร</option></select></div>
                    </div>
                    <?php if (!$pp_ok): ?><div class="alert alert-warning py-2 mt-3 mb-0">ยังไม่ได้ตั้งเลขพร้อมเพย์ — ปุ่ม "สร้าง QR" จะใช้ไม่ได้จนกว่าจะตั้งที่ <a href="payments.php#settings">QR และบัญชีรับเงิน</a></div><?php endif; ?>
                </div>
                <div class="modal-footer py-2 flex-wrap gap-2">
                    <button type="submit" name="action" value="create_qr" class="btn btn-outline-light btn-sm">สร้าง QR ให้ลูกค้าสแกน</button>
                    <button type="submit" name="action" value="record_payment" class="btn btn-danger btn-sm fw-bold">บันทึกว่าได้รับเงินแล้ว</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    var sel = document.getElementById('periodSelect'), inputs = document.querySelectorAll('.period-input');
    function sync() { inputs.forEach(function (el) { el.style.display = (el.dataset.period === sel.value) ? '' : 'none'; }); }
    sel.addEventListener('change', sync); sync();

    document.querySelectorAll('.btn-collect').forEach(function (b) {
        b.addEventListener('click', function () {
            document.getElementById('cf_job').value = this.dataset.job;
            document.getElementById('cf_plate').textContent = this.dataset.plate;
            document.getElementById('cf_bal').textContent = '฿' + Number(this.dataset.balance).toLocaleString('en-US', { minimumFractionDigits: 2 });
            document.getElementById('cf_amount').value = this.dataset.balance;
            new bootstrap.Modal(document.getElementById('collectModal')).show();
        });
    });
    document.getElementById('collectForm').addEventListener('submit', function () {
        var btns = this.querySelectorAll('button[type=submit]');
        setTimeout(function () { btns.forEach(function (x) { x.disabled = true; }); }, 0);
    });
})();
</script>
<?php layout_foot(); ?>
