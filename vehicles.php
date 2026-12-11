<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_vehicle.php';
require_login();

// ---------- ค้นหา / กรอง / เรียง / แบ่งหน้า (ข้อ 19) ----------
$q      = trim($_GET['q'] ?? '');
$fstat  = $_GET['status'] ?? '';
$sort   = $_GET['sort'] ?? 'updated';
$page   = max(1, (int)($_GET['page'] ?? 1));
$per    = 12;
$offset = ($page - 1) * $per;

$where = []; $params = []; $types = '';
if ($q !== '') {
    // ค้นได้ทั้งทะเบียน (ทั้งแบบพิมพ์ยังไงก็เจอ) ชื่อ เบอร์ ยี่ห้อ รุ่น และ vehicle id
    $where[] = "(v.plate_normalized LIKE ? OR v.plate_raw LIKE ? OR c.name LIKE ? OR c.phone LIKE ?
                 OR v.brand LIKE ? OR v.model_name LIKE ? OR v.id = ?)";
    $like = '%' . $q . '%';
    $nlike = '%' . normalize_plate($q) . '%';
    array_push($params, $nlike, $like, $like, $like, $like, $like, (int)$q);
    $types .= 'ssssssi';
}
if (is_valid_status($fstat)) { $where[] = "v.current_status = ?"; $params[] = $fstat; $types .= 's'; }
$where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$order = match ($sort) {
    'plate'    => 'v.plate_normalized ASC',
    'oldest'   => 'v.received_at ASC',
    'progress' => 'v.progress_percent DESC',
    'due'      => 'v.due_at IS NULL, v.due_at ASC',
    default    => 'v.updated_at DESC',
};

$base = "FROM vehicles v LEFT JOIN customers c ON v.customer_id = c.id $where_sql";

$cs = $conn->prepare("SELECT COUNT(*) n $base");
if ($types) $cs->bind_param($types, ...$params);
$cs->execute(); $total = (int)$cs->get_result()->fetch_assoc()['n']; $cs->close();
$pages = max(1, (int)ceil($total / $per));

$sql = "SELECT v.*, c.name AS customer_name, c.phone AS customer_phone,
        (SELECT file_name FROM vehicle_photos p WHERE p.vehicle_id = v.id ORDER BY created_at DESC LIMIT 1) AS latest_photo
        $base ORDER BY $order LIMIT ? OFFSET ?";
$st = $conn->prepare($sql);
$p2 = array_merge($params, [$per, $offset]); $t2 = $types . 'ii';
$st->bind_param($t2, ...$p2);
$st->execute(); $vehicles = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();

// ---------- การ์ดสรุป (ข้อ 12) ----------
$counts = ['total'=>0,'active'=>0,'waiting'=>0,'done'=>0,'delivering'=>0];
$cres = $conn->query("SELECT current_status, COUNT(*) n FROM vehicles GROUP BY current_status");
while ($r = $cres->fetch_assoc()) {
    $counts['total'] += (int)$r['n'];
    if (in_array($r['current_status'], ['repairing','painting','testing','cleaning','inspecting'], true)) $counts['active'] += (int)$r['n'];
    if ($r['current_status'] === 'waiting')  $counts['waiting'] += (int)$r['n'];
    if ($r['current_status'] === 'done')     $counts['done'] += (int)$r['n'];
    if ($r['current_status'] === 'qc')       $counts['delivering'] += (int)$r['n'];
}
function vq(array $ov = []): string { return '?' . http_build_query(array_merge($_GET, $ov)); }
$flash = take_flash();
?>
<?php layout_head('ติดตามรถ'); ?>
<?php layout_nav(); ?>

<div class="container my-4">
  <?php if ($flash): ?>
    <div class="alert alert-<?= $flash['type']==='ok'?'success':($flash['type']==='warn'?'warning':'danger') ?> fade-up py-2"><?= e($flash['msg']) ?></div>
  <?php endif; ?>

  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h4 class="fw-bold mb-0" style="color:var(--white)">🚗 รายการรถในระบบ</h4>
    <?php if (can('vehicle.create')): ?>
    <button class="btn btn-danger fw-bold btn-sm" data-bs-toggle="modal" data-bs-target="#newVehicle">➕ เพิ่มรถเข้าระบบ</button>
    <?php endif; ?>
  </div>

  <div class="row g-2 mb-3 stagger">
    <div class="col-6 col-lg"><div class="kpi"><span class="kpi-label">รถทั้งหมด</span><span class="kpi-value"><?= $counts['total'] ?></span></div></div>
    <div class="col-6 col-lg"><div class="kpi kpi-active"><span class="kpi-label">กำลังดำเนินการ</span><span class="kpi-value"><?= $counts['active'] ?></span></div></div>
    <div class="col-6 col-lg"><div class="kpi kpi-warn"><span class="kpi-label">รออะไหล่</span><span class="kpi-value"><?= $counts['waiting'] ?></span></div></div>
    <div class="col-6 col-lg"><div class="kpi kpi-info"><span class="kpi-label">รอตรวจรับ</span><span class="kpi-value"><?= $counts['delivering'] ?></span></div></div>
    <div class="col-12 col-lg"><div class="kpi kpi-done"><span class="kpi-label">เสร็จแล้ว</span><span class="kpi-value"><?= $counts['done'] ?></span></div></div>
  </div>

  <div class="card p-3 mb-3">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-12 col-md-4">
        <label class="form-label mb-1 small">ค้นหา</label>
        <input type="text" name="q" value="<?= e($q) ?>" class="form-control form-control-sm" placeholder="ทะเบียน / ชื่อ / เบอร์ / ยี่ห้อ / รุ่น / ID">
      </div>
      <div class="col-6 col-md-3">
        <label class="form-label mb-1 small">สถานะ</label>
        <select name="status" class="form-select form-select-sm">
          <option value="">-- ทั้งหมด --</option>
          <?php foreach (vehicle_statuses() as $k => $v): ?>
            <option value="<?= $k ?>" <?= $fstat===$k?'selected':'' ?>><?= e($v[0]) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-6 col-md-3">
        <label class="form-label mb-1 small">เรียงตาม</label>
        <select name="sort" class="form-select form-select-sm">
          <option value="updated"  <?= $sort==='updated'?'selected':'' ?>>อัปเดตล่าสุด</option>
          <option value="oldest"   <?= $sort==='oldest'?'selected':'' ?>>รับรถเก่าสุด</option>
          <option value="due"      <?= $sort==='due'?'selected':'' ?>>ใกล้กำหนดส่ง</option>
          <option value="progress" <?= $sort==='progress'?'selected':'' ?>>ความคืบหน้า</option>
          <option value="plate"    <?= $sort==='plate'?'selected':'' ?>>ทะเบียน</option>
        </select>
      </div>
      <div class="col-12 col-md-2 d-flex gap-2">
        <button class="btn btn-danger btn-sm fw-bold flex-fill">🔍 ค้นหา</button>
        <?php if ($q || $fstat): ?><a href="vehicles.php" class="btn btn-outline-secondary btn-sm">✕</a><?php endif; ?>
      </div>
    </form>
  </div>

  <p class="text-muted small">พบ <?= $total ?> คัน · หน้า <?= $page ?>/<?= $pages ?></p>

  <div class="row g-3 stagger">
    <?php if (!$vehicles): ?>
      <div class="col-12"><div class="card p-5 text-center text-muted">ไม่พบรถตามเงื่อนไขที่เลือก</div></div>
    <?php endif; ?>
    <?php foreach ($vehicles as $v): ?>
    <div class="col-12 col-md-6 col-xl-4">
      <a href="vehicle_detail.php?id=<?= (int)$v['id'] ?>" class="text-decoration-none">
      <div class="card veh-card h-100">
        <div class="veh-thumb">
          <?php if ($v['latest_photo'] && is_file(VEHICLE_PHOTO_DIR . $v['latest_photo'])): ?>
            <img src="assets/vehicles/<?= e($v['latest_photo']) ?>" alt="">
          <?php else: ?><div class="veh-thumb-empty">🚗</div><?php endif; ?>
          <span class="status-badge <?= status_class($v['current_status']) ?>"><?= e(status_label($v['current_status'])) ?></span>
        </div>
        <div class="p-3">
          <div class="d-flex justify-content-between align-items-start gap-2">
            <div>
              <div class="plate-tag"><?= e($v['plate_raw']) ?></div>
              <div class="text-muted small mt-1"><?= e(trim(($v['brand'] ?? '') . ' ' . ($v['model_name'] ?? ''))) ?: '—' ?><?= $v['color'] ? ' · ' . e($v['color']) : '' ?></div>
            </div>
            <span class="text-muted small font-monospace">#<?= (int)$v['id'] ?></span>
          </div>
          <div class="mt-3">
            <div class="d-flex justify-content-between small mb-1">
              <span class="text-muted">ความคืบหน้า</span>
              <span class="fw-bold" style="color:var(--red-glow)"><?= (int)$v['progress_percent'] ?>%</span>
            </div>
            <div class="progress-track"><div class="progress-fill" style="width:<?= (int)$v['progress_percent'] ?>%"></div></div>
          </div>
          <div class="text-muted small mt-3">
            👤 <?= e($v['customer_name'] ?? '-') ?><br>
            🕒 อัปเดต <?= e(thai_date($v['updated_at'])) ?>
          </div>
        </div>
      </div></a>
    </div>
    <?php endforeach; ?>
  </div>

  <?php if ($pages > 1): ?>
  <nav class="mt-4"><ul class="pagination pagination-sm justify-content-center flex-wrap">
    <li class="page-item <?= $page<=1?'disabled':'' ?>"><a class="page-link" href="<?= e(vq(['page'=>$page-1])) ?>">‹</a></li>
    <?php for ($i = max(1,$page-2); $i <= min($pages,$page+2); $i++): ?>
      <li class="page-item <?= $i===$page?'active':'' ?>"><a class="page-link" href="<?= e(vq(['page'=>$i])) ?>"><?= $i ?></a></li>
    <?php endfor; ?>
    <li class="page-item <?= $page>=$pages?'disabled':'' ?>"><a class="page-link" href="<?= e(vq(['page'=>$page+1])) ?>">›</a></li>
  </ul></nav>
  <?php endif; ?>
</div>

<?php if (can('vehicle.create')): ?>
<div class="modal fade" id="newVehicle" tabindex="-1"><div class="modal-dialog modal-lg">
  <div class="modal-content">
    <form method="POST" action="vehicle_handler.php" id="newVehForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_vehicle">
      <div class="modal-header bg-secondary py-2"><h6 class="modal-title fw-bold text-white">➕ เพิ่มรถเข้าระบบ</h6>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <div class="modal-body small">
        <div class="alert alert-secondary py-2 small mb-3">
          ⓘ ทะเบียนเดียวกัน = รถคันเดียวกัน ระบบจะตรวจสอบอัตโนมัติ<br>
          <span class="text-muted">"กข-1234" · "กข 1234" · "กข1234" ถือเป็นทะเบียนเดียวกัน</span>
        </div>
        <div class="row g-2">
          <div class="col-12">
            <label class="form-label mb-1">ทะเบียนรถ <span class="text-danger">*</span></label>
            <input type="text" name="plate" id="plateInput" class="form-control form-control-sm" required placeholder="เช่น กข 1234 กรุงเทพมหานคร">
            <div id="plateHint" class="form-text small"></div>
          </div>
          <div class="col-6 col-md-4"><label class="form-label mb-1">ยี่ห้อ</label><input type="text" name="brand" class="form-control form-control-sm"></div>
          <div class="col-6 col-md-4"><label class="form-label mb-1">รุ่น</label><input type="text" name="model_name" class="form-control form-control-sm"></div>
          <div class="col-6 col-md-4"><label class="form-label mb-1">ปีรถ</label><input type="number" name="model_year" class="form-control form-control-sm" min="1950" max="2100"></div>
          <div class="col-6 col-md-4"><label class="form-label mb-1">สี</label><input type="text" name="color" class="form-control form-control-sm"></div>
          <div class="col-12 col-md-8"><label class="form-label mb-1">เลขตัวถัง (VIN)</label><input type="text" name="vin" class="form-control form-control-sm"></div>
          <div class="col-12"><hr class="my-2"></div>
          <div class="col-12 col-md-6"><label class="form-label mb-1">ชื่อลูกค้า <span class="text-danger">*</span></label><input type="text" name="cust_name" class="form-control form-control-sm" required></div>
          <div class="col-12 col-md-6"><label class="form-label mb-1">เบอร์โทรศัพท์ <span class="text-danger">*</span></label><input type="tel" name="cust_phone" class="form-control form-control-sm" required></div>
          <div class="col-12"><label class="form-label mb-1">ที่อยู่</label><input type="text" name="cust_address" class="form-control form-control-sm"></div>
          <div class="col-12 col-md-6"><label class="form-label mb-1">กำหนดส่งคืน</label><input type="date" name="due_at" class="form-control form-control-sm"></div>
        </div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
        <button type="submit" class="btn btn-danger btn-sm fw-bold" id="newVehBtn">💾 บันทึกรถ</button>
      </div>
    </form>
  </div>
</div></div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// แสดงผล normalize ให้ผู้ใช้เห็นสดๆ (frontend เป็นแค่ตัวช่วย — ของจริงตรวจที่ server + DB)
(function(){
  var inp = document.getElementById('plateInput'), hint = document.getElementById('plateHint');
  if (!inp) return;
  inp.addEventListener('input', function(){
    var v = inp.value.replace(/[\s\-\.\_\/]+/g,'');
    hint.textContent = v ? 'ระบบจะตรวจสอบซ้ำด้วยค่า: ' + v : '';
  });
  var form = document.getElementById('newVehForm'), btn = document.getElementById('newVehBtn');
  form && form.addEventListener('submit', function(){ btn.disabled = true; btn.textContent = 'กำลังบันทึก...'; });
})();
</script>
<?php layout_foot(); ?>
