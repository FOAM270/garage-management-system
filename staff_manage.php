<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_vehicle.php';
require_once 'crypto.php';
require_login(['admin']);
require_can('staff.manage');

// ✅ เลขบัตรในฐานข้อมูลเข้ารหัสไว้ — หน้านี้ถอดรหัสเพื่อ 'ปิดบัง' (เหลือ 4 ตัวท้าย) เท่านั้น เลขเต็มไม่ถูกส่งไปหน้าเว็บ
$staff = $conn->query(
    "SELECT u.user_id, u.username, u.name, u.first_name, u.last_name, u.phone, u.address,
            u.id_card, u.photo, u.is_active, u.role_id, r.role_name
     FROM users u JOIN Role r ON u.role_id = r.role_id ORDER BY r.role_name, u.name"
)->fetch_all(MYSQLI_ASSOC);

$roles = $conn->query("SELECT role_id, role_name FROM Role ORDER BY role_id")->fetch_all(MYSQLI_ASSOC);
$flash = take_flash();
?>
<?php layout_head('พนักงานและบัญชีผู้ใช้'); ?>
<?php layout_nav(); ?>

<div class="container my-4">
  <?php if ($flash): ?>
    <div class="alert alert-<?= $flash['type']==='ok'?'success':($flash['type']==='warn'?'warning':'danger') ?> fade-up py-2"><?= e($flash['msg']) ?></div>
  <?php endif; ?>

  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
      <h4 class="fw-bold mb-0" style="color:var(--white)">👥 จัดการทีมงาน</h4>
      <p class="text-muted small mb-0">ข้อมูลส่วนบุคคลของพนักงาน — เข้าถึงได้เฉพาะผู้ดูแลระบบ</p>
    </div>
    <button class="btn btn-danger fw-bold btn-sm" data-bs-toggle="modal" data-bs-target="#addStaff">➕ เพิ่มพนักงาน</button>
  </div>

  <div class="row g-3 stagger">
    <?php foreach ($staff as $s): ?>
    <div class="col-6 col-md-4 col-xl-3">
      <div class="card p-3 staff-card h-100">
        <?php if ($s['photo'] && is_file(STAFF_PHOTO_DIR . $s['photo'])): ?>
          <img src="assets/staff/<?= e($s['photo']) ?>" class="staff-avatar" alt="">
        <?php else: ?>
          <div class="staff-avatar-empty"><?= e(mb_substr($s['name'], 0, 1, 'UTF-8')) ?></div>
        <?php endif; ?>

        <div class="fw-bold" style="color:var(--white)"><?= e($s['name']) ?></div>
        <div class="my-1">
          <span class="<?= $s['role_name']==='admin'?'pill-role-admin':'pill-role-staff' ?>"><?= e(strtoupper($s['role_name'])) ?></span>
        </div>
        <div class="small text-muted">
          📞 <?= e($s['phone'] ?: '-') ?><br>
          🪪 <span class="font-monospace"><?php try { echo e(mask_id_card(dec_sensitive($s['id_card']))); } catch (Throwable $e) { echo '-'; } ?></span>
          <?php if (can('staff.view_idcard') && $s['id_card']): ?>
            <button class="btn btn-link btn-sm p-0 ms-1" style="font-size:.7rem"
              onclick="revealId(this, <?= (int)$s['user_id'] ?>)">แสดง</button>
          <?php endif; ?>
          <br>
          <span class="<?= $s['is_active'] ? 'text-success' : 'text-danger' ?>">
            ● <?= $s['is_active'] ? 'Active' : 'ปิดใช้งาน' ?>
          </span>
        </div>

        <div class="d-flex gap-1 justify-content-center mt-2">
          <button class="btn btn-info btn-sm text-white py-0 px-2"
            onclick='openEdit(<?= json_encode([
              "id"=>(int)$s["user_id"], "first"=>$s["first_name"] ?? "", "last"=>$s["last_name"] ?? "",
              "phone"=>$s["phone"] ?? "", "address"=>$s["address"] ?? "",
              "role"=>$s["role_name"], "active"=>(int)$s["is_active"]
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>✏️</button>
          <form method="POST" action="staff_handler.php" class="d-inline" onsubmit="return confirm('ลบพนักงานคนนี้ใช่ไหม?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_staff">
            <input type="hidden" name="user_id" value="<?= (int)$s['user_id'] ?>">
            <button class="btn btn-outline-secondary btn-sm py-0 px-2">🗑️</button>
          </form>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- ===== Modal เพิ่ม/แก้ไข (ใช้ฟอร์มเดียวกัน) ===== -->
<?php foreach ([['addStaff','add_staff','➕ เพิ่มพนักงาน',true], ['editStaff','edit_staff','✏️ แก้ไขพนักงาน',false]] as [$mid,$act,$title,$isNew]): ?>
<div class="modal fade" id="<?= $mid ?>" tabindex="-1"><div class="modal-dialog modal-lg">
  <div class="modal-content">
    <form method="POST" action="staff_handler.php" enctype="multipart/form-data" class="staff-form" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $act ?>">
      <?php if (!$isNew): ?><input type="hidden" name="user_id" id="es_id"><?php endif; ?>
      <div class="modal-header bg-secondary py-2"><h6 class="modal-title fw-bold text-white"><?= $title ?></h6>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <div class="modal-body small">
        <div class="row g-2">
          <div class="col-6"><label class="form-label mb-1">ชื่อ <span class="text-danger">*</span></label>
            <input type="text" name="first_name" <?= $isNew?'':'id="es_first"' ?> class="form-control form-control-sm" data-req="กรุณากรอกชื่อ"></div>
          <div class="col-6"><label class="form-label mb-1">นามสกุล <span class="text-danger">*</span></label>
            <input type="text" name="last_name" <?= $isNew?'':'id="es_last"' ?> class="form-control form-control-sm" data-req="กรุณากรอกนามสกุล"></div>
          <div class="col-6"><label class="form-label mb-1">เบอร์โทรศัพท์ <span class="text-danger">*</span></label>
            <input type="tel" name="phone" <?= $isNew?'':'id="es_phone"' ?> class="form-control form-control-sm" data-req="กรุณากรอกเบอร์โทรศัพท์"></div>
          <div class="col-6"><label class="form-label mb-1">เลขบัตรประชาชน <span class="text-danger">*</span></label>
            <input type="text" name="id_card" <?= $isNew?'':'id="es_idcard"' ?> maxlength="13" inputmode="numeric"
                   class="form-control form-control-sm font-monospace" <?= $isNew ? 'data-req="กรุณากรอกเลขบัตรประชาชน"' : 'placeholder="เว้นว่าง = ไม่เปลี่ยน (เลขเดิมถูกเข้ารหัสเก็บไว้)"' ?> data-idcard="1"></div>
          <div class="col-12"><label class="form-label mb-1">ที่อยู่ <span class="text-danger">*</span></label>
            <textarea name="address" <?= $isNew?'':'id="es_address"' ?> rows="2" class="form-control form-control-sm" data-req="กรุณากรอกที่อยู่"></textarea></div>
          <div class="col-6"><label class="form-label mb-1">สิทธิ์ <span class="text-danger">*</span></label>
            <select name="role_name" <?= $isNew?'':'id="es_role"' ?> class="form-select form-select-sm" data-req="กรุณาเลือกสิทธิ์">
              <option value="">-- เลือก --</option>
              <?php foreach ($roles as $r): ?><option value="<?= e($r['role_name']) ?>"><?= e(strtoupper($r['role_name'])) ?></option><?php endforeach; ?>
            </select></div>
          <?php if ($isNew): ?>
          <div class="col-6"><label class="form-label mb-1">ชื่อผู้ใช้ <span class="text-danger">*</span></label>
            <input type="text" name="username" class="form-control form-control-sm" data-req="กรุณากรอกชื่อผู้ใช้"></div>
          <div class="col-6"><label class="form-label mb-1">รหัสผ่าน (อย่างน้อย 8 ตัว) <span class="text-danger">*</span></label>
            <input type="password" name="password" class="form-control form-control-sm" data-req="กรุณากรอกรหัสผ่าน" data-min="8"></div>
          <div class="col-6"><label class="form-label mb-1">รูปหน้าตรง <span class="text-danger">*</span></label>
            <input type="file" name="photo" accept="image/*" class="form-control form-control-sm" data-req="กรุณาอัปโหลดรูปหน้าตรง"></div>
          <?php else: ?>
          <div class="col-6 d-flex align-items-end">
            <div class="form-check"><input type="checkbox" name="is_active" id="es_active" class="form-check-input" value="1">
              <label for="es_active" class="form-check-label small">เปิดใช้งานบัญชี</label></div></div>
          <div class="col-6"><label class="form-label mb-1">รหัสผ่านใหม่ (เว้นว่างถ้าไม่เปลี่ยน)</label>
            <input type="password" name="password" class="form-control form-control-sm" data-min="8"></div>
          <div class="col-6"><label class="form-label mb-1">เปลี่ยนรูปหน้าตรง</label>
            <input type="file" name="photo" accept="image/*" class="form-control form-control-sm"></div>
          <?php endif; ?>
        </div>
        <div class="alert alert-secondary py-2 small mt-3 mb-0">
          🔒 เลขบัตรประชาชนถูกเก็บแบบเข้าถึงจำกัด และแสดงเป็น *********1234 ทุกที่ในระบบ
        </div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
        <button type="submit" class="btn btn-danger btn-sm fw-bold">💾 บันทึก</button>
      </div>
    </form>
  </div>
</div></div>
<?php endforeach; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
var CSRF = <?= json_encode(csrf_token()) ?>;
function revealId(btn, userId){
  if (!confirm('ดูเลขบัตรประชาชนเต็ม? การดูจะถูกบันทึกลง Audit log')) return;
  btn.disabled = true;
  var fd = new FormData();
  fd.append('action', 'reveal_idcard'); fd.append('user_id', userId); fd.append('csrf_token', CSRF);
  fetch('staff_handler.php', { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (d.ok) { btn.previousElementSibling.textContent = d.id; btn.remove(); }
      else { alert(d.msg || 'แสดงไม่ได้'); btn.disabled = false; }
    })
    .catch(function () { alert('เชื่อมต่อไม่ได้ หรือเซสชันหมดอายุ กรุณารีเฟรชหน้า'); btn.disabled = false; });
}

function openEdit(d){
  document.getElementById('es_id').value      = d.id;
  document.getElementById('es_first').value   = d.first;
  document.getElementById('es_last').value    = d.last;
  document.getElementById('es_phone').value   = d.phone;
  document.getElementById('es_address').value = d.address;
  document.getElementById('es_idcard').value  = '';
  document.getElementById('es_role').value    = d.role;
  document.getElementById('es_active').checked = d.active === 1;
  new bootstrap.Modal(document.getElementById('editStaff')).show();
}

// Validation ฝั่ง frontend — เป็นแค่ UX ช่วยเตือนเร็ว ของจริงตรวจซ้ำที่ server เสมอ
function checksumThaiId(id){
  id = id.replace(/\D/g,''); if (id.length !== 13) return false;
  var sum = 0; for (var i=0;i<12;i++) sum += parseInt(id[i],10) * (13-i);
  return ((11 - (sum % 11)) % 10) === parseInt(id[12],10);
}
document.querySelectorAll('.staff-form').forEach(function(form){
  form.addEventListener('submit', function(ev){
    var bad = false;
    form.querySelectorAll('.field-error').forEach(function(x){ x.remove(); });
    form.querySelectorAll('[data-req],[data-min],[data-idcard]').forEach(function(el){
      var msg = '';
      if (el.hasAttribute('data-req') && !el.value.trim()) msg = el.dataset.req;
      else if (el.dataset.min && el.value && el.value.length < +el.dataset.min) msg = 'ต้องยาวอย่างน้อย ' + el.dataset.min + ' ตัวอักษร';
      else if (el.dataset.idcard && el.value.trim() && !checksumThaiId(el.value)) msg = 'เลขบัตรประชาชนไม่ถูกต้อง';
      el.classList.toggle('is-invalid', !!msg);
      if (msg){ var d = document.createElement('div'); d.className='field-error'; d.textContent=msg; el.after(d); bad = true; }
    });
    if (bad) ev.preventDefault();
    else { var b = form.querySelector('button[type=submit]'); b.disabled = true; b.textContent = 'กำลังบันทึก...'; }
  });
});
</script>
<?php layout_foot(); ?>
