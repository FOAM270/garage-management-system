<?php
require_once 'config.php';
require_once 'lib_vehicle.php';
require_once 'lib_payment.php';

// ลูกค้าเข้าได้เฉพาะรถของตัวเอง — ยึดจาก session ที่ตั้งตอน login เท่านั้น
if (!isset($_SESSION['lookup_plate']) || !isset($_SESSION['lookup_phone'])) {
    header("Location: index.php"); exit();
}
$norm  = normalize_plate($_SESSION['lookup_plate']);
$phone = $_SESSION['lookup_phone'];

$s = $conn->prepare(
    "SELECT v.*, c.name AS customer_name
     FROM vehicles v JOIN customers c ON v.customer_id = c.id
     WHERE v.plate_normalized = ? AND c.phone = ? LIMIT 1"
);
$s->bind_param("ss", $norm, $phone); $s->execute();
$v = $s->get_result()->fetch_assoc(); $s->close();

if (!$v) { session_unset(); session_destroy(); header("Location: index.php?err=notfound"); exit(); }

$vid = (int)$v['id'];
$s = $conn->prepare("SELECT * FROM vehicle_events WHERE vehicle_id = ? ORDER BY created_at DESC, id DESC LIMIT 40");
$s->bind_param("i", $vid); $s->execute();
$events = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();

$s = $conn->prepare("SELECT * FROM vehicle_photos WHERE vehicle_id = ? ORDER BY created_at DESC");
$s->bind_param("i", $vid); $s->execute();
$photos = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();

$photos_by_event = [];
foreach ($photos as $p) { if ($p['event_id']) $photos_by_event[$p['event_id']][] = $p; }
$latest = $photos[0] ?? null;
$last_update = $events[0]['created_at'] ?? $v['updated_at'];

// ---- ประวัติบิล: ทุกใบเสร็จที่เคยปิดงานของรถคันนี้ (ผูกผ่าน customer.vehicle_id) ----
$s = $conn->prepare(
    "SELECT h.id, h.closed_at, h.total_income, h.mileage
     FROM repair_history h
     JOIN customer c ON h.customer_id = c.customer_id
     WHERE c.vehicle_id = ?
     ORDER BY h.closed_at DESC"
);
$s->bind_param("i", $vid); $s->execute();
$bills = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();

// งานที่ยังไม่ปิด (กำลังซ่อมอยู่) ก็มีบิลชั่วคราวให้ดูได้เหมือนกัน
$s = $conn->prepare(
    "SELECT customer_id, time_in,
        (SELECT COALESCE(SUM(qty*price),0) FROM repair_items WHERE customer_id = customer.customer_id) AS running_total
     FROM customer WHERE vehicle_id = ? AND status = 'กำลังซ่อม'
     ORDER BY time_in DESC LIMIT 1"
);
$s->bind_param("i", $vid); $s->execute();
$open_bill = $s->get_result()->fetch_assoc(); $s->close();

// ---- ชำระเงิน: QR ที่ admin สร้างให้รถคันนี้ (ผูกกับ vehicle ของลูกค้าที่ login เท่านั้น) ----
$pay_pending = []; $pay_paid = [];
try {
    $s = $conn->prepare(
        "SELECT id, amount, note, payload, promptpay_id, status, created_at, paid_at
         FROM payment_qr WHERE vehicle_id = ? AND status IN ('pending','paid')
         ORDER BY created_at DESC, id DESC LIMIT 30"
    );
    $s->bind_param("i", $vid); $s->execute();
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $p) {
        if ($p['status'] === 'pending') { $pay_pending[] = $p; } else { $pay_paid[] = $p; }
    }
    $s->close();
} catch (Throwable $e) { /* ยังไม่ได้สร้างตาราง payment_qr — ข้ามส่วนนี้ ไม่ให้หน้าลูกค้าพัง */ }
$pp_name = $pay_pending ? pay_get_setting($conn, 'promptpay_name') : '';

// ---- ตำแหน่งบน step tracker ----
$statuses    = vehicle_statuses();
$status_keys = array_keys($statuses);
$current_i   = array_search($v['current_status'], $status_keys, true);
if ($current_i === false) $current_i = 0;
?>
<!DOCTYPE html>
<html lang="th"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>รถของคุณ - อู่ช่างเบิ้ม</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Kanit:wght@500;600;700&family=Sarabun:wght@400;500;600&display=swap" rel="stylesheet">
<meta http-equiv="refresh" content="90">
<style>
  :root{
    --ink:#0d0d0f; --surface:#18181b; --surface-2:#212124; --line:#2c2c30;
    --red:#d81e3a; --red-soft:rgba(216,30,58,.14);
    --ok:#4fae7c; --ok-soft:rgba(79,174,124,.14);
    --white:#f4f2ee; --muted:#8f8c88; --dim:#57544f;
    --font-head:'Kanit',sans-serif; --font-body:'Sarabun',sans-serif;
  }
  *{ box-sizing:border-box; }
  body{
    margin:0; background:var(--ink); color:var(--white);
    font-family:var(--font-body); line-height:1.55;
    -webkit-font-smoothing:antialiased;
  }
  .wrap{ max-width:560px; margin:0 auto; padding:0 18px 64px; }

  /* header: เรียบ ไม่มีแถบสีฉูดฉาด ไม่มีปุ่มเมนูให้สับสน */
  .top{
    display:flex; justify-content:space-between; align-items:center;
    padding:18px 0; border-bottom:1px solid var(--line); margin-bottom:28px;
  }
  .top-name{ font-size:.92rem; color:var(--muted); }
  .top a{ color:var(--muted); font-size:.85rem; text-decoration:none; border-bottom:1px solid var(--line); }
  .top a:hover{ color:var(--white); border-color:var(--muted); }

  /* ทะเบียนรถ — สิ่งแรกที่ต้องเห็นและมั่นใจว่า "นี่รถของฉัน" */
  .plate{
    font-family:var(--font-head); font-weight:700; font-size:2rem;
    letter-spacing:.02em; margin:0 0 4px;
  }
  .vehicle-meta{ color:var(--muted); font-size:.92rem; margin-bottom:28px; }

  /* ประโยคสถานะ — ภาษาธรรมดา ไม่ใช้ badge/% ปนกันจนอ่านไม่ออก */
  .status-line{
    font-family:var(--font-head); font-weight:600; font-size:1.3rem;
    line-height:1.4; margin-bottom:6px;
  }
  .status-time{ color:var(--muted); font-size:.88rem; margin-bottom:32px; }

  /* ===== Step tracker — จุดเด่นเดียวของหน้านี้ ===== */
  .steps{ display:flex; gap:0; margin-bottom:36px; overflow-x:auto; padding-bottom:4px; }
  .step{ flex:1 0 auto; min-width:64px; text-align:center; position:relative; }
  .step-line{
    position:absolute; top:13px; left:-50%; width:100%; height:2px; background:var(--line); z-index:0;
  }
  .step:first-child .step-line{ display:none; }
  .step.is-done .step-line, .step.is-current .step-line{ background:var(--red); }
  .step-dot{
    width:26px; height:26px; border-radius:50%; margin:0 auto 8px; position:relative; z-index:1;
    background:var(--surface); border:2px solid var(--line);
    display:flex; align-items:center; justify-content:center;
    font-size:.7rem; font-weight:700; color:var(--dim);
  }
  .step.is-done .step-dot{ background:var(--red); border-color:var(--red); color:var(--white); }
  .step.is-current .step-dot{
    background:var(--ink); border-color:var(--red); color:var(--red);
    box-shadow:0 0 0 4px var(--red-soft);
  }
  .step.is-last.is-done .step-dot{ background:var(--ok); border-color:var(--ok); }
  .step-label{ font-size:.68rem; color:var(--dim); line-height:1.3; white-space:nowrap; }
  .step.is-current .step-label{ color:var(--white); font-weight:600; }
  .step.is-done .step-label{ color:var(--muted); }

  h2{ font-family:var(--font-head); font-size:1.05rem; font-weight:600; margin:0 0 14px; }
  .card{ background:var(--surface); border:1px solid var(--line); border-radius:12px; padding:20px; margin-bottom:16px; }

  .photo{ width:100%; border-radius:10px; display:block; }
  .photo-cap{ color:var(--muted); font-size:.85rem; margin-top:10px; }
  .photo-cap b{ color:var(--white); font-weight:500; }
  .thumbs{ display:flex; gap:8px; margin-top:12px; overflow-x:auto; }
  .thumbs img{ width:64px; height:64px; object-fit:cover; border-radius:8px; flex:0 0 auto; }

  /* Timeline — list เรียบๆ ไม่มี badge ซ้ำ ไม่มีจุดไล่สี */
  .tl{ border-left:2px solid var(--line); padding-left:18px; }
  .tl-row{ position:relative; padding-bottom:22px; }
  .tl-row:last-child{ padding-bottom:0; }
  .tl-row::before{
    content:""; position:absolute; left:-23px; top:4px; width:8px; height:8px;
    border-radius:50%; background:var(--dim);
  }
  .tl-row:first-child::before{ background:var(--red); }
  .tl-when{ font-size:.78rem; color:var(--dim); margin-bottom:2px; }
  .tl-title{ font-weight:600; margin-bottom:2px; }
  .tl-desc{ color:var(--muted); font-size:.88rem; }
  .tl-by{ color:var(--dim); font-size:.78rem; margin-top:4px; }
  .tl-photos{ display:flex; gap:6px; margin-top:8px; }
  .tl-photos img{ width:56px; height:56px; object-fit:cover; border-radius:6px; }

  .foot{ text-align:center; color:var(--dim); font-size:.78rem; margin-top:32px; }

  /* ===== ชำระเงิน ===== */
  .pay-card{ text-align:center; border-color:var(--red); }
  .pay-head{ display:inline-block; background:var(--red-soft); color:var(--red); font-size:.78rem; font-weight:600; padding:3px 12px; border-radius:999px; }
  .pay-amount{ font-family:var(--font-head); font-size:2.1rem; font-weight:700; margin:8px 0 2px; }
  .pay-note{ color:var(--muted); margin-bottom:6px; }
  .pay-qrwrap{ margin:14px 0 12px; }
  .pay-hint{ color:var(--muted); font-size:.84rem; }
  .pay-acct{ color:var(--dim); font-size:.78rem; margin-top:6px; }
  .paid-line{ display:flex; justify-content:space-between; gap:12px; padding:10px 0; border-bottom:1px solid var(--line); font-size:.9rem; }
  .paid-line:last-child{ border-bottom:none; }
  .paid-line .ok{ color:var(--ok); font-weight:600; white-space:nowrap; }

  /* ===== ประวัติบิล ===== */
  .bill-list{ display:flex; flex-direction:column; }
  .bill-row{
    display:flex; justify-content:space-between; align-items:center; gap:12px;
    padding:14px 0; border-bottom:1px solid var(--line); text-decoration:none; color:inherit;
  }
  .bill-row:last-child{ border-bottom:none; }
  .bill-row:hover .bill-amt{ color:var(--red); }
  .bill-date{ font-weight:500; }
  .bill-sub{ color:var(--dim); font-size:.82rem; margin-top:2px; }
  .bill-amt{ font-family:var(--font-head); font-weight:600; font-size:1.05rem; white-space:nowrap; transition:color .15s; }
  .bill-tag{
    display:inline-block; font-size:.72rem; font-weight:600; padding:2px 8px; border-radius:5px;
    background:var(--ok-soft); color:var(--ok); margin-top:2px;
  }
  .bill-tag.open{ background:var(--red-soft); color:var(--red); }

  @media (prefers-reduced-motion: no-preference){
    .wrap{ animation:rise .4s ease-out; }
    @keyframes rise{ from{ opacity:0; transform:translateY(8px);} to{ opacity:1; transform:none; } }
  }
</style>
</head><body>
<div class="wrap">

  <div class="top">
    <span class="top-name">สวัสดีคุณ<?= e($v['customer_name']) ?></span>
    <a href="logout.php">ออกจากระบบ</a>
  </div>

  <div class="plate"><?= e($v['plate_raw']) ?></div>
  <div class="vehicle-meta">
    <?= e(trim(($v['brand'] ?? '') . ' ' . ($v['model_name'] ?? ''))) ?>
    <?= $v['color'] ? ' · ' . e($v['color']) : '' ?>
  </div>

  <div class="status-line"><?= e(status_sentence($v['current_status'])) ?></div>
  <div class="status-time">อัปเดตล่าสุด <?= e(thai_datetime($last_update, false)) ?></div>

  <div class="steps">
    <?php foreach ($status_keys as $i => $key):
      $cls = $i < $current_i ? 'is-done' : ($i === $current_i ? 'is-current' : '');
      $cls .= ($i === count($status_keys) - 1) ? ' is-last' : '';
    ?>
    <div class="step <?= $cls ?>">
      <div class="step-line"></div>
      <div class="step-dot"><?= $i < $current_i ? '✓' : $i + 1 ?></div>
      <div class="step-label"><?= e($statuses[$key][0]) ?></div>
    </div>
    <?php endforeach; ?>
  </div>

  <?php if ($v['due_at']): ?>
  <div class="card" style="padding:14px 20px; margin-bottom:28px;">
    <span style="color:var(--muted); font-size:.88rem;">คาดว่าจะเสร็จ </span>
    <b><?= e(thai_date($v['due_at'])) ?></b>
  </div>
  <?php endif; ?>

  <?php if ($pay_pending || $pay_paid): ?>
  <h2 id="pay">ชำระเงิน</h2>
  <?php foreach ($pay_pending as $p): ?>
  <div class="card pay-card">
    <span class="pay-head">รอชำระ</span>
    <div class="pay-amount">฿<?= pay_money($p['amount']) ?></div>
    <?php if ($p['note']): ?><div class="pay-note"><?= e($p['note']) ?></div><?php endif; ?>
    <div class="pay-qrwrap"><?= pay_qr_box($p) ?></div>
    <div class="pay-hint">สแกนด้วยแอปธนาคารที่รองรับพร้อมเพย์ ยอดเงินถูกกำหนดไว้ใน QR แล้ว<br>เมื่อโอนเสร็จ ทางร้านจะยืนยันการรับเงินให้</div>
    <div class="pay-acct">บัญชีพร้อมเพย์ <?= e(pay_mask_id($p['promptpay_id'])) ?><?= $pp_name ? ' · ' . e($pp_name) : '' ?></div>
  </div>
  <?php endforeach; ?>
  <?php if ($pay_paid): ?>
  <div class="card" style="padding:6px 20px;">
    <?php foreach (array_slice($pay_paid, 0, 5) as $p): ?>
    <div class="paid-line">
      <div><?= $p['note'] ? e($p['note']) : 'ชำระเงิน' ?><div style="color:var(--dim);font-size:.78rem;"><?= e(thai_date($p['paid_at'])) ?></div></div>
      <div class="ok">✓ ฿<?= pay_money($p['amount']) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>

  <?php if ($latest): ?>
  <h2>รูปรถล่าสุด</h2>
  <div class="card">
    <a href="assets/vehicles/<?= e($latest['file_name']) ?>" target="_blank">
      <img src="assets/vehicles/<?= e($latest['file_name']) ?>" class="photo" alt="รูปรถล่าสุด"></a>
    <div class="photo-cap"><?= e(thai_datetime($latest['created_at'])) ?> · โดย <b><?= e($latest['staff_name'] ?: 'ทีมงาน') ?></b></div>
    <?php if (count($photos) > 1): ?>
    <div class="thumbs">
      <?php foreach (array_slice($photos, 1, 6) as $p): ?>
        <a href="assets/vehicles/<?= e($p['file_name']) ?>" target="_blank">
          <img src="assets/vehicles/<?= e($p['file_name']) ?>" alt=""></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <h2>ความคืบหน้าโดยละเอียด</h2>
  <div class="card">
    <?php if (!$events): ?>
      <p style="color:var(--muted); margin:0;">ยังไม่มีรายการอัปเดต</p>
    <?php endif; ?>
    <div class="tl">
      <?php foreach ($events as $ev): ?>
      <div class="tl-row">
        <div class="tl-when"><?= e(thai_date($ev['created_at'])) ?> · <?= e(date('H:i', strtotime($ev['created_at']))) ?> น.</div>
        <div class="tl-title"><?= e($ev['title']) ?></div>
        <?php if ($ev['description']): ?><div class="tl-desc"><?= nl2br(e($ev['description'])) ?></div><?php endif; ?>
        <?php if (!empty($photos_by_event[$ev['id']])): ?>
          <div class="tl-photos">
            <?php foreach ($photos_by_event[$ev['id']] as $p): ?>
              <a href="assets/vehicles/<?= e($p['file_name']) ?>" target="_blank">
                <img src="assets/vehicles/<?= e($p['file_name']) ?>" alt=""></a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <div class="tl-by">โดย <?= e($ev['staff_name'] ?: 'ทีมงาน') ?></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <?php if ($bills || $open_bill): ?>
  <h2>ประวัติบิล</h2>
  <div class="card" style="padding:6px 20px;">
    <div class="bill-list">
      <?php if ($open_bill): ?>
      <a class="bill-row" href="invoice.php?customer_id=<?= (int)$open_bill['customer_id'] ?>" target="_blank">
        <div>
          <div class="bill-date">งานปัจจุบัน</div>
          <div class="bill-sub">เข้ารับบริการ <?= e(thai_date($open_bill['time_in'])) ?></div>
          <span class="bill-tag open">ยังไม่ปิดงาน</span>
        </div>
        <div class="bill-amt">฿<?= number_format((float)$open_bill['running_total'], 2) ?></div>
      </a>
      <?php endif; ?>

      <?php foreach ($bills as $b): ?>
      <a class="bill-row" href="invoice.php?history_id=<?= (int)$b['id'] ?>" target="_blank">
        <div>
          <div class="bill-date"><?= e(thai_date($b['closed_at'])) ?></div>
          <div class="bill-sub"><?= $b['mileage'] !== null ? number_format($b['mileage']) . ' กม.' : '' ?></div>
          <span class="bill-tag">ปิดงานแล้ว</span>
        </div>
        <div class="bill-amt">฿<?= number_format((float)$b['total_income'], 2) ?></div>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <p class="foot">หน้านี้อัปเดตอัตโนมัติทุก 1-2 นาที</p>
</div>
<?php if ($pay_pending) { echo pay_qr_assets(); } ?>
</body></html>
