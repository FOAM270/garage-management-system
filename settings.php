<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_payment.php';
require_login(['admin']);

$FIELDS = [   // key => [ป้ายชื่อ, ความยาวสูงสุด]
    'shop_name'    => ['ชื่อร้าน', 100],
    'shop_tagline' => ['คำอธิบายใต้ชื่อร้าน (บริการ)', 200],
    'shop_address' => ['ที่อยู่ร้าน', 250],
    'shop_phone'   => ['เบอร์โทรศัพท์', 30],
    'shop_tax_id'  => ['เลขประจำตัวผู้เสียภาษี (ถ้ามี)', 13],
    'bill_note'    => ['หมายเหตุท้ายบิล (เช่น เงื่อนไขการรับประกัน)', 250],
];
$DEFAULTS = ['shop_name' => 'อู่ช่างเบิ้ม', 'shop_tagline' => 'บริการซ่อมรถยนต์ ดัดแปลง เช็คระยะ ช่วงล่าง เครื่องยนต์', 'shop_phone' => ''];

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $vals = [];
    foreach ($FIELDS as $k => [$label, $max]) { $vals[$k] = mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max); }
    $vals['shop_tax_id'] = preg_replace('/\D/', '', $vals['shop_tax_id']);
    if ($vals['shop_name'] === '') {
        $err = 'กรุณากรอกชื่อร้าน';
    } elseif ($vals['shop_tax_id'] !== '' && strlen($vals['shop_tax_id']) !== 13) {
        $err = 'เลขประจำตัวผู้เสียภาษีต้องมี 13 หลัก (หรือเว้นว่าง)';
    } else {
        foreach ($vals as $k => $v) { pay_set_setting($conn, $k, $v); }
        log_activity($conn, 'update', 'shop_settings', null, 'แก้ไขข้อมูลร้านและหัวบิล');
        flash('ok', 'บันทึกข้อมูลร้านเรียบร้อยแล้ว — มีผลกับใบเสร็จทุกใบทันที');
        header('Location: settings.php'); exit();
    }
}
$cur = [];
foreach ($FIELDS as $k => $_) { $cur[$k] = isset($vals) ? $vals[$k] : pay_get_setting($conn, $k, $DEFAULTS[$k] ?? ''); }
$flash = take_flash();
?>
<?php layout_head('ข้อมูลร้านและหัวบิล'); ?>
<?php layout_nav(); ?>

<div class="container my-4" style="max-width:820px;">
    <h4 class="fw-bold mb-1" style="color:var(--white)">ข้อมูลร้านและหัวบิล</h4>
    <p class="text-muted small mb-3">ข้อมูลนี้แสดงบนหัวใบเสร็จ/ใบแจ้งหนี้ A4 ทุกใบ แก้ที่เดียวมีผลทุกบิล (ข้อมูลลูกค้าและรถ แก้ได้บนใบเสร็จของงานนั้น)</p>

    <?php if ($flash): ?><div class="alert alert-<?= $flash['type']==='ok' ? 'success' : 'danger' ?> py-2"><?= e($flash['msg']) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>

    <div class="card p-3">
        <form method="POST" id="setForm">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-12 col-md-6"><label class="form-label mb-1 small"><?= e($FIELDS['shop_name'][0]) ?> <span class="text-danger">*</span></label>
                    <input type="text" name="shop_name" class="form-control" maxlength="100" required value="<?= e($cur['shop_name']) ?>"></div>
                <div class="col-12 col-md-6"><label class="form-label mb-1 small"><?= e($FIELDS['shop_phone'][0]) ?></label>
                    <input type="text" name="shop_phone" class="form-control" maxlength="30" value="<?= e($cur['shop_phone']) ?>"></div>
                <div class="col-12"><label class="form-label mb-1 small"><?= e($FIELDS['shop_tagline'][0]) ?></label>
                    <input type="text" name="shop_tagline" class="form-control" maxlength="200" value="<?= e($cur['shop_tagline']) ?>"></div>
                <div class="col-12"><label class="form-label mb-1 small"><?= e($FIELDS['shop_address'][0]) ?></label>
                    <input type="text" name="shop_address" class="form-control" maxlength="250" value="<?= e($cur['shop_address']) ?>"></div>
                <div class="col-12 col-md-6"><label class="form-label mb-1 small"><?= e($FIELDS['shop_tax_id'][0]) ?></label>
                    <input type="text" name="shop_tax_id" class="form-control font-monospace" maxlength="17" inputmode="numeric" value="<?= e($cur['shop_tax_id']) ?>" placeholder="13 หลัก"></div>
                <div class="col-12"><label class="form-label mb-1 small"><?= e($FIELDS['bill_note'][0]) ?></label>
                    <input type="text" name="bill_note" class="form-control" maxlength="250" value="<?= e($cur['bill_note']) ?>"></div>
            </div>
            <div class="d-flex gap-2 align-items-center mt-3 flex-wrap">
                <button class="btn btn-danger fw-bold" id="setBtn">บันทึก</button>
                <span class="small text-muted">บัญชีรับเงินพร้อมเพย์ตั้งที่แท็บ <a href="payments.php#settings">การเงิน → QR และบัญชีรับเงิน</a></span>
            </div>
        </form>
    </div>
</div>
<script>
document.getElementById('setForm').addEventListener('submit', function () {
    var b = document.getElementById('setBtn'); setTimeout(function () { b.disabled = true; b.textContent = 'กำลังบันทึก...'; }, 0);
});
</script>
<?php layout_foot(); ?>
