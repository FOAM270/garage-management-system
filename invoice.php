<?php
require_once 'config.php';
require_once 'layout.php';          // ใช้ asset() อย่างเดียว (หน้านี้เป็นกระดาษ ไม่ใช้เมนูหลังบ้าน)
require_once 'lib_payment.php';

$is_staff  = isset($_SESSION['user_id']);
$is_public = isset($_SESSION['lookup_plate'], $_SESSION['lookup_phone']);
if (!$is_staff && !$is_public) { header("Location: index.php"); exit(); }

function inv_deny(): void { http_response_code(403); die('คุณไม่มีสิทธิ์ดูบิลนี้'); }
/** ลูกค้าดูได้เฉพาะบิลของทะเบียน+เบอร์ที่ login มา (เทียบทะเบียนแบบ normalize แล้ว) */
function inv_owns(array $r): bool {
    return normalize_plate((string)$_SESSION['lookup_plate']) === normalize_plate((string)$r['plate'])
        && hash_equals((string)($r['phone'] ?? ''), (string)$_SESSION['lookup_phone']);
}

$mode = isset($_GET['history_id']) ? 'history' : 'current';
if ($mode === 'history') {
    $history_id = (int)($_GET['history_id'] ?? 0);
    $s = $conn->prepare(
        "SELECT h.*, c.name, c.phone, c.vin, c.address, c.brand, c.model, c.color
         FROM repair_history h LEFT JOIN customer c ON h.customer_id = c.customer_id WHERE h.id = ?"
    );
    $s->bind_param("i", $history_id); $s->execute();
    $record = $s->get_result()->fetch_assoc(); $s->close();
    if (!$record) { http_response_code(404); die('ไม่พบข้อมูลบิล'); }
    if (!$is_staff && !inv_owns($record)) inv_deny();
    $customer_id  = (int)($record['customer_id'] ?? 0);
    $total_income = (float)$record['total_income'];
    $issued_at    = $record['closed_at'];
    $mileage      = $record['mileage'];
} else {
    $history_id  = 0;
    $customer_id = (int)($_GET['customer_id'] ?? 0);
    $s = $conn->prepare("SELECT * FROM customer WHERE customer_id = ?");
    $s->bind_param("i", $customer_id); $s->execute();
    $record = $s->get_result()->fetch_assoc(); $s->close();
    if (!$record) { http_response_code(404); die('ไม่พบข้อมูลบิล'); }
    if (!$is_staff && !inv_owns($record)) inv_deny();
    $issued_at = date('Y-m-d H:i:s'); $mileage = null; $total_income = 0.0;
}

$s = $conn->prepare("SELECT item_name, qty, price, is_service FROM repair_items WHERE customer_id = ? ORDER BY id");
$s->bind_param("i", $customer_id); $s->execute();
$items = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();
if ($mode === 'current') { $total_income = array_sum(array_map(fn($i) => $i['qty'] * $i['price'], $items)); }

$plate = (string)$record['plate'];
$name = (string)($record['name'] ?? ''); $phone = (string)($record['phone'] ?? '');
$vin = (string)($record['vin'] ?? ''); $address = (string)($record['address'] ?? '');
$brand = (string)($record['brand'] ?? ''); $model = $record['model'] ? (string)$record['model'] : ''; $color = (string)($record['color'] ?? '');

// ---- ข้อมูลร้านจาก ตั้งค่า → ข้อมูลร้านและหัวบิล ----
$shop = [
    'name'    => pay_get_setting($conn, 'shop_name', 'อู่ช่างเบิ้ม'),
    'tagline' => pay_get_setting($conn, 'shop_tagline', ''),
    'address' => pay_get_setting($conn, 'shop_address', ''),
    'phone'   => pay_get_setting($conn, 'shop_phone', ''),
    'tax_id'  => pay_get_setting($conn, 'shop_tax_id', ''),
    'note'    => pay_get_setting($conn, 'bill_note', ''),
];

// ---- การชำระเงินของบิลนี้ ----
$pay_rows    = $customer_id > 0 ? pay_for_job($conn, $customer_id) : [];
$pay_paid    = pay_paid_total($pay_rows);
$balance     = max(0.0, $total_income - $pay_paid);
$pay_pending = array_values(array_filter($pay_rows, fn($r) => $r['status'] === 'pending'));
$pay_done    = array_values(array_filter($pay_rows, fn($r) => $r['status'] === 'paid'));
$pp_name     = pay_get_setting($conn, 'promptpay_name');

$year_be = (int)date('Y', strtotime($issued_at)) + 543;
$doc_no  = ($mode === 'history') ? sprintf('INV-%d-%06d', $year_be, $history_id) : sprintf('DRAFT-%06d', $customer_id);
if ($mode === 'current')        { $doc_title = 'ใบแจ้งหนี้ (ชั่วคราว)'; $state = ['งานยังไม่ปิด', 'st-open']; }
elseif ($total_income <= 0)     { $doc_title = 'ใบแจ้งหนี้';           $state = ['ไม่มียอด', 'st-open']; }
elseif ($balance <= 0.005)      { $doc_title = 'ใบเสร็จรับเงิน';       $state = ['ชำระแล้ว', 'st-paid']; }
elseif ($pay_paid > 0)          { $doc_title = 'ใบแจ้งหนี้';           $state = ['จ่ายบางส่วน', 'st-part']; }
else                            { $doc_title = 'ใบแจ้งหนี้';           $state = ['ค้างชำระ', 'st-due']; }

$flash = take_flash();
$back_url = $is_staff ? (($mode === 'history') ? 'history.php' : 'dashboard.php') : 'customer_dashboard.php';

/** ช่องข้อมูล: staff = ช่องแก้ไขได้ (เริ่มต้นอ่านอย่างเดียว) / ลูกค้า = ข้อความธรรมดา */
function inv_field(bool $edit, string $name, string $value): string {
    return $edit ? '<input type="text" class="ed" name="' . e($name) . '" value="' . e($value) . '" readonly>' : e($value);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($doc_title . ' ' . $doc_no) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="<?= e(asset('theme.css')) ?>" rel="stylesheet">
<link href="<?= e(asset('app.css')) ?>" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Sarabun:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="<?= e(asset('invoice.css')) ?>" rel="stylesheet">
</head>
<body class="inv-body">

<div class="inv-toolbar no-print">
    <a class="btn btn-outline-light btn-sm" href="<?= e($back_url) ?>">← กลับ</a>
    <span class="inv-doc-no"><?= e($doc_no) ?></span>
    <div class="inv-tools">
        <?php if ($is_staff): ?>
        <button type="button" id="btnEdit" class="btn btn-outline-warning btn-sm">✏️ แก้ข้อมูลลูกค้า/รถ</button>
        <button type="button" id="btnSave" class="btn btn-success btn-sm d-none">💾 บันทึก</button>
        <button type="button" id="btnCancel" class="btn btn-outline-secondary btn-sm d-none">ยกเลิก</button>
        <?php endif; ?>
        <?php if (is_admin()): ?><a href="settings.php" class="btn btn-outline-light btn-sm">⚙ ข้อมูลร้าน</a><?php endif; ?>
        <button type="button" onclick="window.print()" class="btn btn-danger btn-sm fw-bold">🖨 พิมพ์ / บันทึก PDF (A4)</button>
    </div>
</div>
<?php if ($flash): ?>
<div class="inv-flash no-print"><div class="alert alert-<?= $flash['type']==='ok' ? 'success' : ($flash['type']==='warn' ? 'warning' : 'danger') ?> py-2 mb-0"><?= e($flash['msg']) ?></div></div>
<?php endif; ?>

<?php if ($is_staff): ?>
<form method="POST" action="invoice_handler.php" id="invForm">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="update_invoice_header">
    <input type="hidden" name="customer_id" value="<?= (int)$customer_id ?>">
    <input type="hidden" name="history_id" value="<?= (int)$history_id ?>">
<?php endif; ?>

<main class="sheet">
    <header class="inv-head">
        <div class="inv-shop">
            <div class="inv-shop-name"><?= e($shop['name']) ?></div>
            <?php if ($shop['tagline']): ?><div><?= e($shop['tagline']) ?></div><?php endif; ?>
            <?php if ($shop['address']): ?><div><?= e($shop['address']) ?></div><?php endif; ?>
            <?php if ($shop['phone'] || $shop['tax_id']): ?>
                <div><?= $shop['phone'] ? 'โทร ' . e($shop['phone']) : '' ?><?= ($shop['phone'] && $shop['tax_id']) ? ' · ' : '' ?><?= $shop['tax_id'] ? 'เลขประจำตัวผู้เสียภาษี ' . e($shop['tax_id']) : '' ?></div>
            <?php endif; ?>
        </div>
        <div class="inv-doc">
            <div class="inv-title"><?= e($doc_title) ?></div>
            <table class="inv-meta">
                <tr><td>เลขที่</td><td><b><?= e($doc_no) ?></b></td></tr>
                <tr><td>วันที่</td><td><?= e(thai_date($issued_at)) ?></td></tr>
                <tr><td>สถานะ</td><td><span class="inv-state <?= $state[1] ?>"><?= e($state[0]) ?></span></td></tr>
            </table>
        </div>
    </header>

    <section class="inv-parties">
        <div class="inv-box">
            <h6>ลูกค้า</h6>
            <div class="inv-row"><span class="k">ชื่อ</span><span class="v"><?= inv_field($is_staff, 'name', $name) ?></span></div>
            <div class="inv-row"><span class="k">โทรศัพท์</span><span class="v"><?= e($phone) ?></span></div>
            <div class="inv-row"><span class="k">ที่อยู่</span><span class="v"><?= inv_field($is_staff, 'address', $address) ?></span></div>
        </div>
        <div class="inv-box">
            <h6>รถ</h6>
            <div class="inv-row"><span class="k">ทะเบียน</span><span class="v"><b><?= e($plate) ?></b></span></div>
            <div class="inv-row"><span class="k">ยี่ห้อ</span><span class="v"><?= inv_field($is_staff, 'brand', $brand) ?></span></div>
            <div class="inv-row"><span class="k">ปี / สี</span><span class="v" style="display:flex;gap:8px">
                <span style="flex:0 0 22mm"><?= inv_field($is_staff, 'model', $model) ?></span><span style="flex:1"><?= inv_field($is_staff, 'color', $color) ?></span></span></div>
            <div class="inv-row"><span class="k">เลขตัวถัง</span><span class="v"><?= inv_field($is_staff, 'vin', $vin) ?></span></div>
            <?php if ($mode === 'history'): ?>
            <div class="inv-row"><span class="k">เลขไมล์</span><span class="v"><?= $is_staff ? '<input type="text" class="ed" name="mileage" inputmode="numeric" value="' . e((string)$mileage) . '" readonly>' : ($mileage !== null ? e(number_format((int)$mileage)) . ' กม.' : '-') ?></span></div>
            <?php endif; ?>
        </div>
    </section>

    <table class="inv-items">
        <thead><tr><th class="n">ลำดับ</th><th>รายการ</th><th class="t">ประเภท</th><th class="q">จำนวน</th><th class="p">ราคา/หน่วย</th><th class="a">จำนวนเงิน</th></tr></thead>
        <tbody>
        <?php if ($items): ?>
            <?php foreach ($items as $i => $it): ?>
            <tr>
                <td class="n"><?= $i + 1 ?></td>
                <td><?= e($it['item_name']) ?></td>
                <td class="t"><?= $it['is_service'] ? 'ค่าแรง/บริการ' : 'อะไหล่' ?></td>
                <td class="q"><?= (int)$it['qty'] ?></td>
                <td class="p"><?= pay_money($it['price']) ?></td>
                <td class="a"><?= pay_money($it['qty'] * $it['price']) ?></td>
            </tr>
            <?php endforeach; ?>
        <?php else: ?>
            <tr><td class="n">1</td><td colspan="4">ค่าซ่อม/อะไหล่ (บิลเก่า ไม่มีรายการย่อย)</td><td class="a"><?= pay_money($total_income) ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>

    <section class="inv-bottom">
        <div class="inv-words">
            <div class="lbl">จำนวนเงิน (ตัวอักษร)</div>
            <div class="txt">(<?= e(thai_baht_text($total_income)) ?>)</div>
            <?php if ($shop['note']): ?><div class="note"><?= e($shop['note']) ?></div><?php endif; ?>
        </div>
        <table class="inv-totals">
            <tr><td>รวมเป็นเงิน</td><td><?= pay_money($total_income) ?></td></tr>
            <tr><td>ชำระแล้ว</td><td><?= pay_money($pay_paid) ?></td></tr>
            <tr class="grand"><td>คงเหลือ</td><td><?= pay_money($balance) ?> บาท</td></tr>
        </table>
    </section>

    <?php if ($pay_done): ?>
    <section class="inv-payments">
        <b>รายการรับชำระ</b>
        <table>
            <?php foreach ($pay_done as $p): ?>
            <tr><td><?= e(thai_date($p['paid_at'])) ?></td><td><?= e(pay_method_label($p['method'] ?? 'qr')) ?><?= $p['note'] ? ' · ' . e($p['note']) : '' ?></td><td><?= pay_money($p['amount']) ?></td></tr>
            <?php endforeach; ?>
        </table>
    </section>
    <?php endif; ?>

    <?php if ($pay_pending): ?>
    <section class="inv-pay">
        <h6>ชำระเงินด้วยพร้อมเพย์ (สแกนด้วยแอปธนาคาร)</h6>
        <?php foreach ($pay_pending as $p): ?>
        <div class="inv-qr-row">
            <div class="inv-qr"><?= pay_qr_box($p) ?></div>
            <div class="inv-qr-info">
                <div class="amt">฿<?= pay_money($p['amount']) ?></div>
                <?php if ($p['note']): ?><div><?= e($p['note']) ?></div><?php endif; ?>
                <div>พร้อมเพย์ <?= e(pay_mask_id($p['promptpay_id'])) ?><?= $pp_name ? ' · ' . e($pp_name) : '' ?></div>
            </div>
        </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <section class="inv-sign">
        <div class="box"><div class="line"></div>ผู้รับรถ / ลูกค้า<br>วันที่ ____/____/________</div>
        <div class="box"><div class="line"></div>ผู้รับเงิน / ผู้ออกเอกสาร<br>วันที่ ____/____/________</div>
    </section>
    <footer class="inv-foot">ขอบคุณที่ใช้บริการ <?= e($shop['name']) ?> ปลอดภัยทุกการเดินทางครับ</footer>
</main>

<?php if ($is_staff): ?></form><?php endif; ?>

<?php if (is_admin() && $customer_id > 0):
    $pp_ok = pp_normalize_id(pay_get_setting($conn, 'promptpay_id')) !== null;
    $balance_fill = $balance > 0 ? number_format($balance, 2, '.', '') : '';
?>
<div class="inv-admin no-print">
  <div class="card p-3" id="pay">
    <h5 class="fw-bold mb-3" style="color:var(--white)">💰 รับเงิน / สร้าง QR สำหรับบิลนี้ <span class="text-muted small fw-normal">(เห็นเฉพาะ admin)</span></h5>
    <div class="row g-2 text-center mb-3">
      <div class="col-4"><div class="small text-muted">ยอดบิล</div><div class="fw-bold font-monospace">฿<?= pay_money($total_income) ?></div></div>
      <div class="col-4"><div class="small text-muted">รับแล้ว</div><div class="fw-bold font-monospace" style="color:#5fd58a">฿<?= pay_money($pay_paid) ?></div></div>
      <div class="col-4"><div class="small text-muted">คงเหลือ</div><div class="fw-bold font-monospace" style="color:#e8b64a">฿<?= pay_money($balance) ?></div></div>
    </div>
    <form method="POST" action="payment_handler.php" class="row g-2 align-items-end" id="payForm">
      <?= csrf_field() ?>
      <input type="hidden" name="job_id" value="<?= (int)$customer_id ?>">
      <input type="hidden" name="back" value="invoice">
      <input type="hidden" name="back_job" value="<?= (int)$customer_id ?>">
      <input type="hidden" name="back_history" value="<?= (int)$history_id ?>">
      <div class="col-12 col-md-3"><label class="form-label mb-1 small">ยอด (บาท) <span class="text-danger">*</span></label>
        <input type="text" name="amount" id="payAmount" class="form-control font-monospace" inputmode="decimal" required value="<?= e($balance_fill) ?>" placeholder="0.00"></div>
      <div class="col-12 col-md-5"><label class="form-label mb-1 small">หมายเหตุ</label>
        <input type="text" name="note" class="form-control" maxlength="255" placeholder="เช่น มัดจำ / ยอดคงเหลือ / งวดที่ 2"></div>
      <div class="col-12 col-md-4"><label class="form-label mb-1 small">ถ้ารับเงินแล้ว: จ่ายด้วย</label>
        <select name="method" class="form-select"><option value="cash">เงินสด</option><option value="transfer">โอนธนาคาร</option></select></div>
      <div class="col-12 d-flex gap-2 flex-wrap">
        <button type="submit" name="action" value="create_qr" class="btn btn-outline-light fw-bold" <?= $pp_ok ? '' : 'disabled title="ยังไม่ได้ตั้งเลขพร้อมเพย์"' ?>>สร้าง QR ให้ลูกค้าสแกน</button>
        <button type="submit" name="action" value="record_payment" class="btn btn-danger fw-bold">บันทึกว่าได้รับเงินแล้ว</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="document.getElementById('payAmount').value='<?= e($balance_fill) ?>'">ยอดคงเหลือทั้งหมด</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="document.getElementById('payAmount').value='<?= e($balance > 0 ? number_format($balance / 2, 2, '.', '') : '') ?>'">50%</button>
      </div>
      <?php if (!$pp_ok): ?><div class="col-12"><div class="alert alert-warning py-2 small mb-0">ยังไม่ได้ตั้งเลขพร้อมเพย์ — <a href="payments.php#settings">ตั้งค่าที่ การเงิน → QR และบัญชีรับเงิน</a> (การบันทึกรับเงินสด/โอนใช้ได้ตามปกติ)</div></div><?php endif; ?>
    </form>

    <?php if ($pay_rows): ?>
    <hr>
    <div class="table-responsive">
      <table class="table table-sm align-middle small mb-0">
        <thead><tr><th>เมื่อ</th><th class="text-end">ยอด</th><th>วิธี / หมายเหตุ</th><th>สถานะ</th><th class="text-center">จัดการ</th></tr></thead>
        <tbody>
        <?php foreach ($pay_rows as $r): [$st_label, $st_cls] = pay_status($r['status']); ?>
          <tr>
            <td class="font-monospace text-nowrap"><?= e(date('d/m/Y H:i', strtotime($r['created_at']))) ?></td>
            <td class="text-end font-monospace fw-bold">฿<?= pay_money($r['amount']) ?></td>
            <td><?= e(pay_method_label($r['method'] ?? 'qr')) ?><?= $r['note'] ? ' · ' . e($r['note']) : '' ?></td>
            <td><span class="pay-st <?= $st_cls ?>"><?= e($st_label) ?></span></td>
            <td class="text-center text-nowrap">
              <?php if ($r['status'] === 'pending'): ?>
                <form method="POST" action="payment_handler.php" class="d-inline" onsubmit="return confirm('ยืนยันว่าได้รับเงิน ฿<?= e(pay_money($r['amount'])) ?> แล้วใช่ไหม?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="mark_paid"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <input type="hidden" name="back" value="invoice"><input type="hidden" name="back_job" value="<?= (int)$customer_id ?>"><input type="hidden" name="back_history" value="<?= (int)$history_id ?>">
                  <button class="btn btn-warning btn-sm py-0 px-2">✅ รับเงินแล้ว</button>
                </form>
                <form method="POST" action="payment_handler.php" class="d-inline" onsubmit="return confirm('ยกเลิก QR นี้ใช่ไหม?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="cancel_qr"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <input type="hidden" name="back" value="invoice"><input type="hidden" name="back_job" value="<?= (int)$customer_id ?>"><input type="hidden" name="back_history" value="<?= (int)$history_id ?>">
                  <button class="btn btn-outline-secondary btn-sm py-0 px-2">ยกเลิก</button>
                </form>
              <?php else: ?><span class="text-muted">-</span><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  var editBtn = document.getElementById('btnEdit'), saveBtn = document.getElementById('btnSave'),
      cancelBtn = document.getElementById('btnCancel'), form = document.getElementById('invForm');
  if (editBtn && form) {
    var inputs = form.querySelectorAll('.ed');
    editBtn.addEventListener('click', function () {
      inputs.forEach(function (el) { el.removeAttribute('readonly'); });
      if (inputs.length) inputs[0].focus();
      editBtn.classList.add('d-none'); saveBtn.classList.remove('d-none'); cancelBtn.classList.remove('d-none');
    });
    cancelBtn.addEventListener('click', function () { window.location.reload(); });
    saveBtn.addEventListener('click', function () { saveBtn.disabled = true; form.submit(); });
  }
  var pf = document.getElementById('payForm');
  if (pf) pf.addEventListener('submit', function () {
    var b = pf.querySelectorAll('button[type=submit]'); setTimeout(function () { b.forEach(function (x) { x.disabled = true; }); }, 0);
  });
})();
</script>
<?php if ($pay_pending) { echo pay_qr_assets(); } ?>
</body>
</html>
