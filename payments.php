<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_vehicle.php';
require_once 'lib_payment.php';
require_login(['admin']);

$table_check  = $conn->query("SHOW TABLES LIKE 'payment_qr'");
$table_exists = $table_check && $table_check->num_rows > 0;

$pp_id   = pay_get_setting($conn, 'promptpay_id');
$pp_name = pay_get_setting($conn, 'promptpay_name');
$pp_ok   = pp_normalize_id($pp_id) !== null;

$rows = []; $total = 0; $pages = 1;
$sum = ['pending' => [0, 0.0], 'paid' => [0, 0.0], 'cancelled' => [0, 0.0]];
$month_paid = 0.0;
$status_f = $_GET['status'] ?? '';
$q        = trim($_GET['q'] ?? '');
$page     = max(1, (int)($_GET['page'] ?? 1));
$per      = 20;

if ($table_exists) {
    $r = $conn->query("SELECT status, COUNT(*) n, COALESCE(SUM(amount),0) t FROM payment_qr GROUP BY status");
    while ($x = $r->fetch_assoc()) {
        if (isset($sum[$x['status']])) $sum[$x['status']] = [(int)$x['n'], (float)$x['t']];
    }
    $month_paid = (float)$conn->query(
        "SELECT COALESCE(SUM(amount),0) t FROM payment_qr WHERE status='paid' AND paid_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"
    )->fetch_assoc()['t'];

    $where = []; $params = []; $types = '';
    if (in_array($status_f, ['pending', 'paid', 'cancelled'], true)) { $where[] = "p.status = ?"; $params[] = $status_f; $types .= 's'; }
    if ($q !== '') { $where[] = "p.plate LIKE ?"; $params[] = "%$q%"; $types .= 's'; }
    $where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $cs = $conn->prepare("SELECT COUNT(*) n FROM payment_qr p $where_sql");
    if ($types) $cs->bind_param($types, ...$params);
    $cs->execute(); $total = (int)$cs->get_result()->fetch_assoc()['n']; $cs->close();
    $pages  = max(1, (int)ceil($total / $per));
    $page   = min($page, $pages);
    $offset = ($page - 1) * $per;

    $sql = "SELECT p.*,
                   (SELECT h.id FROM repair_history h WHERE h.customer_id = p.job_id ORDER BY h.closed_at DESC LIMIT 1) AS history_id
            FROM payment_qr p $where_sql ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?";
    $st = $conn->prepare($sql);
    $p2 = array_merge($params, [$per, $offset]); $t2 = $types . 'ii';
    $st->bind_param($t2, ...$p2);
    $st->execute(); $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
}

function pq(array $ov = []): string { return '?' . http_build_query(array_filter(array_merge($_GET, $ov), fn($v) => $v !== '')); }
$flash = take_flash();
?>
<?php layout_head('QR และบัญชีรับเงิน'); ?>
<style>
        .pay-st{ display:inline-block; padding:.2rem .65rem; border-radius:999px; font-size:.74rem; font-weight:700; white-space:nowrap; border:1px solid transparent; }
        .pay-st-pending{ background:rgba(232,182,74,.15); color:#e8b64a; border-color:#8a6d2a; }
        .pay-st-paid{ background:rgba(60,180,100,.15); color:#5fd58a; border-color:#2f7a4a; }
        .pay-st-cancel{ background:rgba(140,140,150,.15); color:#9b9894; border-color:#4a4a52; }
    </style>
<?php layout_nav(); ?>

<div class="container my-4">
    <h4 class="fw-bold mb-3" style="color:var(--white)">💳 การชำระเงิน (QR พร้อมเพย์)</h4>

    <?php if ($flash): ?>
        <div class="alert alert-<?= $flash['type']==='ok' ? 'success' : ($flash['type']==='warn' ? 'warning' : 'danger') ?> py-2 fade-up"><?= e($flash['msg']) ?></div>
    <?php endif; ?>

    <?php if (!$table_exists): ?>
        <div class="alert alert-danger">
            ❌ ยังไม่พบตาราง <code>payment_qr</code> — รันไฟล์ <code>payment_migration.sql</code> ใน HeidiSQL/phpMyAdmin ก่อน
        </div>
    <?php else: ?>

    <div class="row g-3 mb-3 text-center stagger">
        <div class="col-6 col-md-3"><div class="stat-card stat-cost"><h6>รอชำระ (<?= $sum['pending'][0] ?> รายการ)</h6><h3 style="color:#e8b64a">฿<?= pay_money($sum['pending'][1]) ?></h3></div></div>
        <div class="col-6 col-md-3"><div class="stat-card stat-cost"><h6>รับแล้วเดือนนี้</h6><h3 style="color:#5fd58a">฿<?= pay_money($month_paid) ?></h3></div></div>
        <div class="col-6 col-md-3"><div class="stat-card stat-cost"><h6>รับแล้วทั้งหมด (<?= $sum['paid'][0] ?>)</h6><h3>฿<?= pay_money($sum['paid'][1]) ?></h3></div></div>
        <div class="col-6 col-md-3"><div class="stat-card stat-cost"><h6>ยกเลิก (<?= $sum['cancelled'][0] ?>)</h6><h3>฿<?= pay_money($sum['cancelled'][1]) ?></h3></div></div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-lg-5" id="settings">
            <div class="card p-3 h-100">
                <h6 class="fw-bold mb-2" style="color:var(--white)">⚙️ บัญชีพร้อมเพย์ของร้าน</h6>
                <?php if (!$pp_ok): ?>
                    <div class="alert alert-warning py-2 small">ยังไม่ได้ตั้งค่า — ต้องกรอกก่อนจึงจะสร้าง QR ได้</div>
                <?php else: ?>
                    <p class="small text-muted mb-2">ใช้อยู่ตอนนี้: <span class="font-monospace"><?= e(pay_mask_id($pp_id)) ?></span><?= $pp_name ? ' · ' . e($pp_name) : '' ?></p>
                <?php endif; ?>
                <form method="POST" action="payment_handler.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_settings">
                    <div class="mb-2">
                        <label class="form-label mb-1 small">เลขพร้อมเพย์ (เบอร์มือถือ 10 หลัก หรือเลขบัตร/นิติบุคคล 13 หลัก)</label>
                        <input type="text" name="promptpay_id" class="form-control form-control-sm font-monospace" inputmode="numeric" maxlength="20" required value="<?= e($pp_id) ?>" placeholder="เช่น 0812345678">
                    </div>
                    <div class="mb-2">
                        <label class="form-label mb-1 small">ชื่อบัญชี (แสดงให้ลูกค้าตรวจก่อนโอน)</label>
                        <input type="text" name="promptpay_name" class="form-control form-control-sm" maxlength="100" value="<?= e($pp_name) ?>" placeholder="เช่น อู่ช่างเบิ้ม / นายสมชาย ใจดี">
                    </div>
                    <button class="btn btn-danger btn-sm fw-bold">💾 บันทึกบัญชี</button>
                </form>
                <p class="text-muted small mt-2 mb-0">QR ที่สร้างไปแล้วจะไม่เปลี่ยนบัญชี (เก็บบัญชีตอนสร้างไว้) — ถ้าเปลี่ยนบัญชี ให้ยกเลิก QR เก่าแล้วสร้างใหม่</p>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card p-3 h-100">
                <h6 class="fw-bold mb-2" style="color:var(--white)">วิธีสร้าง QR ชำระเงิน</h6>
                <ol class="small text-muted mb-0 ps-3">
                    <li>เปิดใบเสร็จของงานนั้น (จากเมนู "ประวัติ/รายรับ" หรือหน้ารายละเอียดรถ → "ใบเสร็จ")</li>
                    <li>เลื่อนลงไปที่กล่อง <b>"💳 ชำระเงิน"</b> ใต้ใบเสร็จ (เห็นเฉพาะ admin)</li>
                    <li>กรอกยอดที่ต้องการเก็บ (ระบบเติมยอดคงเหลือให้ แก้ได้ เช่น มัดจำครึ่งหนึ่ง) แล้วกด "สร้าง QR"</li>
                    <li>ลูกค้าเห็น QR ในหน้าของตัวเองทันที สแกนจ่ายแล้ว กลับมากด "รับเงินแล้ว" ที่หน้านี้</li>
                </ol>
            </div>
        </div>
    </div>

    <div class="card p-3 mb-3">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-6 col-md-3">
                <label class="form-label mb-1 small">สถานะ</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">-- ทั้งหมด --</option>
                    <option value="pending"   <?= $status_f==='pending'?'selected':'' ?>>รอชำระ</option>
                    <option value="paid"      <?= $status_f==='paid'?'selected':'' ?>>ชำระแล้ว</option>
                    <option value="cancelled" <?= $status_f==='cancelled'?'selected':'' ?>>ยกเลิก</option>
                </select>
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label mb-1 small">ค้นหาทะเบียน</label>
                <input type="text" name="q" value="<?= e($q) ?>" class="form-control form-control-sm" placeholder="เช่น กข 1234">
            </div>
            <div class="col-12 col-md-3 d-flex gap-2">
                <button class="btn btn-danger btn-sm fw-bold flex-fill">🔍 ค้นหา</button>
                <?php if ($status_f || $q): ?><a href="payments.php" class="btn btn-outline-secondary btn-sm">✕</a><?php endif; ?>
            </div>
        </form>
    </div>

    <div class="card p-3">
        <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
            <h6 class="mb-0" style="color:var(--white)">ทั้งหมด <?= $total ?> รายการ</h6>
            <span class="text-muted small">หน้า <?= $page ?> / <?= $pages ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead>
                    <tr><th>สร้างเมื่อ</th><th>ทะเบียน</th><th>หมายเหตุ</th><th class="text-end">ยอด</th><th>สถานะ</th><th>ผู้สร้าง / ผู้รับเงิน</th><th class="text-center">จัดการ</th></tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">ยังไม่มีรายการ QR ชำระเงิน</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r): [$st_label, $st_cls] = pay_status($r['status']); ?>
                <tr>
                    <td class="font-monospace text-nowrap"><?= e(date('d/m/Y H:i', strtotime($r['created_at']))) ?></td>
                    <td class="font-monospace"><?= e($r['plate']) ?></td>
                    <td><?= e($r['note'] ?? '') ?: '<span class="text-muted">-</span>' ?></td>
                    <td class="text-end font-monospace fw-bold">฿<?= pay_money($r['amount']) ?><div class="text-muted fw-normal" style="font-size:.7rem"><?= e(pay_method_label($r['method'] ?? 'qr')) ?></div></td>
                    <td><span class="pay-st <?= $st_cls ?>"><?= e($st_label) ?></span>
                        <?php if ($r['status']==='paid' && $r['paid_at']): ?><div class="text-muted" style="font-size:.7rem"><?= e(date('d/m/Y H:i', strtotime($r['paid_at']))) ?></div><?php endif; ?>
                    </td>
                    <td class="small">
                        <?= e($r['created_by_name'] ?: '-') ?>
                        <?php if ($r['paid_by_name']): ?><div class="text-muted">รับเงิน: <?= e($r['paid_by_name']) ?></div><?php endif; ?>
                    </td>
                    <td class="text-center text-nowrap">
                        <?php if ($r['status']==='pending'): ?>
                            <button type="button" class="btn btn-info btn-sm text-white py-0 px-2 btn-show-qr"
                                data-payload="<?= e($r['payload']) ?>" data-amount="<?= e(pay_money($r['amount'])) ?>"
                                data-pp="<?= e($r['promptpay_id']) ?>" data-plate="<?= e($r['plate']) ?>">QR</button>
                            <form method="POST" action="payment_handler.php" class="d-inline" onsubmit="return confirm('ยืนยันว่าได้รับเงิน ฿<?= e(pay_money($r['amount'])) ?> แล้วใช่ไหม?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="mark_paid">
                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <button class="btn btn-warning btn-sm py-0 px-2">✅ รับเงินแล้ว</button>
                            </form>
                            <form method="POST" action="payment_handler.php" class="d-inline" onsubmit="return confirm('ยกเลิก QR นี้ใช่ไหม?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cancel_qr">
                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <button class="btn btn-outline-secondary btn-sm py-0 px-2">ยกเลิก</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($r['history_id']): ?>
                            <a href="invoice.php?history_id=<?= (int)$r['history_id'] ?>" target="_blank" class="btn btn-outline-secondary btn-sm py-0 px-2">🧾</a>
                        <?php elseif ($r['job_id']): ?>
                            <a href="invoice.php?customer_id=<?= (int)$r['job_id'] ?>" target="_blank" class="btn btn-outline-secondary btn-sm py-0 px-2">🧾</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($pages > 1): ?>
        <nav class="mt-3"><ul class="pagination pagination-sm justify-content-center flex-wrap mb-0">
            <li class="page-item <?= $page<=1?'disabled':'' ?>"><a class="page-link" href="<?= e(pq(['page'=>$page-1])) ?>">‹</a></li>
            <?php for ($i = max(1,$page-2); $i <= min($pages,$page+2); $i++): ?>
                <li class="page-item <?= $i===$page?'active':'' ?>"><a class="page-link" href="<?= e(pq(['page'=>$i])) ?>"><?= $i ?></a></li>
            <?php endfor; ?>
            <li class="page-item <?= $page>=$pages?'disabled':'' ?>"><a class="page-link" href="<?= e(pq(['page'=>$page+1])) ?>">›</a></li>
        </ul></nav>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<div class="modal fade" id="qrModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content text-center">
            <div class="modal-header bg-secondary py-2">
                <h6 class="modal-title fw-bold text-white" id="qrModalTitle">QR ชำระเงิน</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="modalQr" class="pay-qr"></div>
                <div class="fw-bold fs-5 mt-3" id="modalQrAmount"></div>
                <div class="text-muted small">ให้ลูกค้าสแกนด้วยแอปธนาคาร</div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?= pay_qr_assets() ?>
<script>
document.querySelectorAll('.btn-show-qr').forEach(function (b) {
    b.addEventListener('click', function () {
        var box = document.getElementById('modalQr');
        box.setAttribute('data-payload', this.dataset.payload);
        box.setAttribute('data-amount', this.dataset.amount);
        box.setAttribute('data-pp', this.dataset.pp);
        box.innerHTML = '';
        PayQR.draw(box);
        document.getElementById('qrModalTitle').textContent = 'QR ชำระเงิน · ' + this.dataset.plate;
        document.getElementById('modalQrAmount').textContent = '฿' + this.dataset.amount;
        new bootstrap.Modal(document.getElementById('qrModal')).show();
    });
});
</script>
<?php layout_foot(); ?>
