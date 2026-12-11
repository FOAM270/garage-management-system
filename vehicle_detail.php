<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_vehicle.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$s = $conn->prepare(
    "SELECT v.*, c.name AS customer_name, c.phone AS customer_phone, c.address AS customer_address
     FROM vehicles v LEFT JOIN customers c ON v.customer_id = c.id WHERE v.id = ?"
);
$s->bind_param("i", $id); $s->execute();
$v = $s->get_result()->fetch_assoc(); $s->close();
if (!$v) { http_response_code(404); die('ไม่พบรถคันนี้ในระบบ'); }

$s = $conn->prepare("SELECT * FROM vehicle_events WHERE vehicle_id = ? ORDER BY created_at DESC, id DESC");
$s->bind_param("i", $id); $s->execute();
$events = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();

$s = $conn->prepare("SELECT * FROM vehicle_photos WHERE vehicle_id = ? ORDER BY created_at DESC");
$s->bind_param("i", $id); $s->execute();
$photos = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();

$photos_by_event = [];
foreach ($photos as $p) { if ($p['event_id']) $photos_by_event[$p['event_id']][] = $p; }

// ใบงาน/บิลเดิมของรถคันนี้ (ยังผูกกับระบบซ่อมเดิมอยู่)
$s = $conn->prepare("SELECT customer_id, time_in, status FROM customer WHERE vehicle_id = ? ORDER BY time_in DESC");
$s->bind_param("i", $id); $s->execute();
$jobs = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();

$flash = take_flash();
?>
<?php layout_head($v['plate_raw']); ?>
<?php layout_nav(); ?>

<div class="container my-4">
  <?php if ($flash): ?>
    <div class="alert alert-<?= $flash['type']==='ok'?'success':($flash['type']==='warn'?'warning':'danger') ?> fade-up py-2"><?= e($flash['msg']) ?></div>
  <?php endif; ?>

  <!-- ===== หัวข้อมูลรถ ===== -->
  <div class="card p-4 mb-3 fade-up">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
      <div>
        <div class="plate-tag plate-lg"><?= e($v['plate_raw']) ?></div>
        <?php if ($v['plate_province']): ?><span class="text-muted small"><?= e($v['plate_province']) ?></span><?php endif; ?>
        <div class="mt-2" style="color:var(--white)">
          <?= e(trim(($v['brand'] ?? '') . ' ' . ($v['model_name'] ?? ''))) ?: '—' ?>
          <?= $v['model_year'] ? ' · ปี ' . (int)$v['model_year'] : '' ?>
          <?= $v['color'] ? ' · ' . e($v['color']) : '' ?>
        </div>
        <?php if ($v['vin']): ?><div class="text-muted small font-monospace">VIN: <?= e($v['vin']) ?></div><?php endif; ?>
      </div>
      <div class="text-lg-end">
        <span class="status-badge status-lg <?= status_class($v['current_status']) ?>"><?= e(status_label($v['current_status'])) ?></span>
        <div class="mt-2" style="min-width:220px">
          <div class="d-flex justify-content-between small mb-1">
            <span class="text-muted">ความคืบหน้า</span>
            <span class="fw-bold" style="color:var(--red-glow)"><?= (int)$v['progress_percent'] ?>%</span>
          </div>
          <div class="progress-track"><div class="progress-fill" style="width:<?= (int)$v['progress_percent'] ?>%"></div></div>
        </div>
      </div>
    </div>

    <hr class="my-3">
    <div class="row g-3 small">
      <div class="col-6 col-md-3"><span class="text-muted d-block">ลูกค้า</span><span style="color:var(--white)"><?= e($v['customer_name'] ?? '-') ?></span></div>
      <div class="col-6 col-md-3"><span class="text-muted d-block">เบอร์โทร</span><span class="font-monospace" style="color:var(--white)"><?= e($v['customer_phone'] ?? '-') ?></span></div>
      <div class="col-6 col-md-3"><span class="text-muted d-block">วันที่รับรถ</span><span style="color:var(--white)"><?= e(thai_date($v['received_at'])) ?></span></div>
      <div class="col-6 col-md-3"><span class="text-muted d-block">กำหนดส่งคืน</span><span style="color:var(--white)"><?= e(thai_date($v['due_at'])) ?></span></div>
    </div>

    <div class="d-flex gap-2 flex-wrap mt-3">
      <?php if (can('event.create')): ?>
      <button class="btn btn-danger btn-sm fw-bold" data-bs-toggle="modal" data-bs-target="#addProgress">➕ เพิ่มความคืบหน้า</button>
      <?php endif; ?>
      <?php if (can('vehicle.edit')): ?>
      <button class="btn btn-info btn-sm text-white" data-bs-toggle="modal" data-bs-target="#editVehicle">✏️ แก้ไขข้อมูลรถ</button>
      <?php endif; ?>
      <?php if ($jobs && can('vehicle.view')): ?>
      <a href="invoice.php?customer_id=<?= (int)$jobs[0]['customer_id'] ?>" target="_blank" class="btn btn-warning btn-sm">🧾 ใบเสร็จงานล่าสุด</a>
      <?php endif; ?>
    </div>
  </div>

  <div class="row g-3">
    <!-- ===== Timeline ===== -->
    <div class="col-12 col-lg-7">
      <div class="card p-4 fade-up">
        <h6 class="fw-bold mb-4" style="color:var(--white)">🕒 Timeline การดำเนินงาน</h6>
        <?php if (!$events): ?>
          <p class="text-muted small">ยังไม่มีรายการความคืบหน้า</p>
        <?php endif; ?>
        <div class="timeline">
          <?php foreach ($events as $ev): ?>
          <div class="tl-item">
            <div class="tl-dot <?= status_class($ev['status']) ?>"></div>
            <div class="tl-body">
              <div class="tl-time"><?= e(date('H:i', strtotime($ev['created_at']))) ?> น. · <?= e(thai_date($ev['created_at'])) ?></div>
              <div class="tl-title"><?= e($ev['title']) ?></div>
              <?php if ($ev['description']): ?><div class="tl-desc"><?= nl2br(e($ev['description'])) ?></div><?php endif; ?>
              <?php if ($ev['status']): ?>
                <span class="status-badge status-sm <?= status_class($ev['status']) ?>"><?= e(status_label($ev['status'])) ?></span>
                <?php if ($ev['progress_percent'] !== null): ?><span class="text-muted small ms-1"><?= (int)$ev['progress_percent'] ?>%</span><?php endif; ?>
              <?php endif; ?>
              <?php if (!empty($photos_by_event[$ev['id']])): ?>
                <div class="tl-photos">
                  <?php foreach ($photos_by_event[$ev['id']] as $p): ?>
                    <a href="assets/vehicles/<?= e($p['file_name']) ?>" target="_blank">
                      <img src="assets/vehicles/<?= e($p['file_name']) ?>" alt=""></a>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
              <div class="tl-by">โดย: <?= e($ev['staff_name'] ?: 'ระบบ') ?></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- ===== Gallery ===== -->
    <div class="col-12 col-lg-5">
      <div class="card p-4 fade-up">
        <h6 class="fw-bold mb-3" style="color:var(--white)">📸 รูปภาพรถ (<?= count($photos) ?>)</h6>
        <?php if (!$photos): ?><p class="text-muted small">ยังไม่มีรูปภาพ</p><?php endif; ?>
        <div class="gallery">
          <?php foreach ($photos as $p): ?>
          <figure class="gal-item">
            <a href="assets/vehicles/<?= e($p['file_name']) ?>" target="_blank">
              <img src="assets/vehicles/<?= e($p['file_name']) ?>" alt="<?= e($p['caption'] ?? '') ?>"></a>
            <figcaption>
              <?= e(thai_date($p['created_at'])) ?> <?= e(date('H:i', strtotime($p['created_at']))) ?> น.<br>
              <span class="text-muted">โดย <?= e($p['staff_name'] ?: '-') ?></span>
              <?php if (can('photo.delete')): ?>
              <form method="POST" action="vehicle_handler.php" class="d-inline" onsubmit="return confirm('ลบรูปนี้ใช่ไหม?');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_photo">
                <input type="hidden" name="photo_id" value="<?= (int)$p['id'] ?>">
                <button class="btn btn-outline-secondary btn-sm py-0 px-1 ms-1" style="font-size:.65rem">🗑️</button>
              </form>
              <?php endif; ?>
            </figcaption>
          </figure>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ===== Modal: เพิ่มความคืบหน้า + ถ่ายรูป (ข้อ 23) ===== -->
<?php if (can('event.create')): ?>
<div class="modal fade" id="addProgress" tabindex="-1"><div class="modal-dialog modal-lg">
  <div class="modal-content">
    <form method="POST" action="vehicle_handler.php" enctype="multipart/form-data" id="progForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add_progress">
      <input type="hidden" name="vehicle_id" value="<?= (int)$v['id'] ?>">
      <div class="modal-header bg-secondary py-2"><h6 class="modal-title fw-bold text-white">➕ เพิ่มความคืบหน้า</h6>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <div class="modal-body small">
        <div class="mb-3">
          <label class="form-label mb-2">สถานะใหม่ <span class="text-danger">*</span></label>
          <div class="status-picker">
            <?php foreach (vehicle_statuses() as $k => $st): ?>
            <label class="sp-opt">
              <input type="radio" name="status" value="<?= $k ?>" <?= $v['current_status']===$k?'checked':'' ?> required>
              <span class="status-badge status-sm <?= $st[2] ?>"><?= e($st[0]) ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="row g-2">
          <div class="col-12 col-md-8">
            <label class="form-label mb-1">หัวข้อ (เว้นว่างได้ ระบบจะใช้ชื่อสถานะ)</label>
            <input type="text" name="title" class="form-control form-control-sm" placeholder="เช่น เปลี่ยนผ้าเบรคเสร็จแล้ว">
          </div>
          <div class="col-12 col-md-4">
            <label class="form-label mb-1">ความคืบหน้า %</label>
            <input type="number" name="progress" min="0" max="100" class="form-control form-control-sm" placeholder="อัตโนมัติ">
          </div>
          <div class="col-12">
            <label class="form-label mb-1">รายละเอียด</label>
            <textarea name="description" rows="2" class="form-control form-control-sm" placeholder="อธิบายสิ่งที่ทำ..."></textarea>
          </div>
          <div class="col-12">
            <label class="form-label mb-1">📷 รูปภาพรถ ณ ปัจจุบัน</label>
            <div class="d-flex gap-2 flex-wrap">
              <!-- capture="environment" = เปิดกล้องหลังบนมือถือทันที -->
              <label class="btn btn-info btn-sm text-white mb-0">
                📷 ถ่ายรูป
                <input type="file" name="photos[]" accept="image/*" capture="environment" hidden class="photo-input">
              </label>
              <label class="btn btn-secondary btn-sm mb-0">
                🖼️ เลือกจากเครื่อง (หลายรูปได้)
                <input type="file" name="photos[]" accept="image/*" multiple hidden class="photo-input">
              </label>
            </div>
            <div id="preview" class="preview-grid mt-2"></div>
            <input type="text" name="photo_caption" class="form-control form-control-sm mt-2" placeholder="คำอธิบายรูป (ไม่บังคับ)">
          </div>
        </div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
        <button type="submit" class="btn btn-danger btn-sm fw-bold" id="progBtn">💾 บันทึกความคืบหน้า</button>
      </div>
    </form>
  </div>
</div></div>
<?php endif; ?>

<!-- ===== Modal: แก้ไขข้อมูลรถ ===== -->
<?php if (can('vehicle.edit')): ?>
<div class="modal fade" id="editVehicle" tabindex="-1"><div class="modal-dialog">
  <div class="modal-content">
    <form method="POST" action="vehicle_handler.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update_vehicle">
      <input type="hidden" name="vehicle_id" value="<?= (int)$v['id'] ?>">
      <div class="modal-header bg-secondary py-2"><h6 class="modal-title fw-bold text-white">✏️ แก้ไขข้อมูลรถ</h6>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <div class="modal-body small">
        <p class="text-muted small">ⓘ Vehicle ID #<?= (int)$v['id'] ?> จะคงเดิมเสมอ ประวัติทั้งหมดไม่หาย</p>
        <div class="row g-2">
          <div class="col-12"><label class="form-label mb-1">ทะเบียนรถ <span class="text-danger">*</span></label>
            <input type="text" name="plate" value="<?= e(trim($v['plate_raw'] . ' ' . ($v['plate_province'] ?? ''))) ?>" class="form-control form-control-sm" required></div>
          <div class="col-6"><label class="form-label mb-1">ยี่ห้อ</label><input type="text" name="brand" value="<?= e($v['brand']) ?>" class="form-control form-control-sm"></div>
          <div class="col-6"><label class="form-label mb-1">รุ่น</label><input type="text" name="model_name" value="<?= e($v['model_name']) ?>" class="form-control form-control-sm"></div>
          <div class="col-6"><label class="form-label mb-1">ปีรถ</label><input type="number" name="model_year" value="<?= e($v['model_year']) ?>" class="form-control form-control-sm"></div>
          <div class="col-6"><label class="form-label mb-1">สี</label><input type="text" name="color" value="<?= e($v['color']) ?>" class="form-control form-control-sm"></div>
          <div class="col-12"><label class="form-label mb-1">เลขตัวถัง (VIN)</label><input type="text" name="vin" value="<?= e($v['vin']) ?>" class="form-control form-control-sm"></div>
          <div class="col-12"><label class="form-label mb-1">กำหนดส่งคืน</label>
            <input type="date" name="due_at" value="<?= $v['due_at'] ? date('Y-m-d', strtotime($v['due_at'])) : '' ?>" class="form-control form-control-sm"></div>
        </div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
        <button type="submit" class="btn btn-danger btn-sm fw-bold">💾 บันทึก</button>
      </div>
    </form>
  </div>
</div></div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Preview รูปก่อนอัปโหลด + กันกดปุ่มซ้ำ (ข้อ 22)
(function(){
  var prev = document.getElementById('preview');
  document.querySelectorAll('.photo-input').forEach(function(inp){
    inp.addEventListener('change', function(){
      Array.prototype.forEach.call(inp.files, function(f){
        var r = new FileReader();
        r.onload = function(e){
          var d = document.createElement('div'); d.className = 'pv';
          d.innerHTML = '<img src="'+e.target.result+'"><span>'+f.name.slice(0,18)+'</span>';
          prev.appendChild(d);
        };
        r.readAsDataURL(f);
      });
    });
  });
  var f = document.getElementById('progForm'), b = document.getElementById('progBtn');
  f && f.addEventListener('submit', function(){ b.disabled = true; b.textContent = 'กำลังบันทึก...'; });
})();
</script>
<?php layout_foot(); ?>
