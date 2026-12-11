<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_vehicle.php';
require_login(['admin']);

$result = $conn->query("SELECT * FROM team_members ORDER BY id");
$team = $result->fetch_all(MYSQLI_ASSOC);

$categories = [];
foreach ($team as $m) {
    if (!in_array($m['category'], $categories, true)) $categories[] = $m['category'];
}

$status = $_GET['status'] ?? '';
$status_messages = [
    'added'   => ['ok', 'เพิ่มสมาชิกเรียบร้อยแล้ว'],
    'updated' => ['ok', 'อัปเดตข้อมูลเรียบร้อยแล้ว'],
    'deleted' => ['ok', 'ลบสมาชิกเรียบร้อยแล้ว'],
    'save_failed'   => ['err', '❌ บันทึกลงฐานข้อมูลไม่สำเร็จ ลองตรวจสอบว่าตาราง team_members ถูกสร้างแล้วหรือยัง'],
    'not_writable'  => ['err', '❌ โฟลเดอร์ assets/team/ ไม่มีสิทธิ์เขียนไฟล์ (permission ไม่พอ)'],
    'no_folder'     => ['err', '❌ สร้างโฟลเดอร์ assets/team/ ไม่ได้ — ต้องสร้างเองบนเซิร์ฟเวอร์ก่อน'],
    'move_failed'   => ['err', '❌ อัปโหลดรูปไม่สำเร็จ (ย้ายไฟล์ไม่ได้)'],
    'bad_extension' => ['err', '❌ รองรับเฉพาะไฟล์ .jpg .jpeg .png .webp เท่านั้น'],
    'too_large'     => ['err', '❌ ไฟล์รูปใหญ่เกิน 3MB'],
    'upload_error_1' => ['err', '❌ ไฟล์ใหญ่เกินค่าที่ php.ini อนุญาต (upload_max_filesize)'],
    'upload_error_2' => ['err', '❌ ไฟล์ใหญ่เกินค่าที่ฟอร์มกำหนด'],
    'upload_error_3' => ['err', '❌ อัปโหลดไม่ครบ (ไฟล์ขาดหาย) ลองอัปโหลดใหม่'],
];
?>
<?php layout_head('หน้าทีมผู้จัดทำ'); ?>
<style>
        .thumb{ width:48px; height:48px; border-radius:50%; object-fit:cover; border:2px solid var(--red-600); }
        .thumb-fallback{
            width:48px; height:48px; border-radius:50%; display:flex; align-items:center; justify-content:center;
            background:var(--black-800); border:2px solid var(--line); color:var(--gray-300); font-weight:700;
        }
    </style>
<?php layout_nav(); ?>

<div class="container my-4">
    <p class="small text-muted mb-3">หน้านี้จัดการ "ทีมผู้จัดทำระบบ" ที่แสดงในหน้า <a href="team.php" target="_blank">ทีมงาน</a> เท่านั้น — ไม่เกี่ยวกับบัญชีพนักงานในอู่ (ไปที่แท็บ <b>พนักงาน</b>)</p>
    <?php if ($status && isset($status_messages[$status])): [$type, $msg] = $status_messages[$status]; ?>
        <div class="alert <?= $type === 'ok' ? 'alert-success' : 'alert-danger' ?> py-2 fade-up">
            <?= htmlspecialchars($msg) ?>
            <?php if (!empty($_GET['detail'])): ?>
                <div class="mt-1 small font-monospace" style="opacity:.85">รายละเอียดจาก MySQL: <?= htmlspecialchars($_GET['detail']) ?></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card p-3">
                <h5 class="fw-bold mb-3" style="color:var(--white)">➕ เพิ่มสมาชิกทีมงาน</h5>
                <form method="POST" action="team_handler.php" enctype="multipart/form-data">
<?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_member">
                    <div class="mb-2"><input type="text" name="name" class="form-control form-control-sm" placeholder="ชื่อ-นามสกุล" required></div>
                    <div class="mb-2"><input type="text" name="role" class="form-control form-control-sm" placeholder="ตำแหน่ง เช่น หัวหน้าทีม" required></div>
                    <div class="mb-2">
                        <input type="text" name="category" class="form-control form-control-sm" list="cat-list" placeholder="กลุ่ม/แท็บ เช่น ทีมพัฒนาระบบ" required>
                        <datalist id="cat-list">
                            <?php foreach ($categories as $c): ?><option value="<?= htmlspecialchars($c) ?>"><?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="mb-2">
                        <label class="form-label mb-1">รูปภาพ (jpg/png/webp ไม่เกิน 3MB)</label>
                        <input type="file" name="photo" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.webp">
                    </div>
                    <button class="btn btn-danger btn-sm w-100 fw-bold">บันทึกสมาชิก</button>
                </form>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card p-3">
                <h5 class="fw-bold mb-3" style="color:var(--white)">👥 รายชื่อสมาชิกทีมงานทั้งหมด</h5>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small">
                        <thead><tr><th></th><th>ชื่อ</th><th>ตำแหน่ง</th><th>กลุ่ม</th><th class="text-center">จัดการ</th></tr></thead>
                        <tbody>
                            <?php if (count($team) === 0): ?>
                                <tr><td colspan="5" class="text-center text-muted py-3">ยังไม่มีสมาชิกในระบบ</td></tr>
                            <?php endif; ?>
                            <?php foreach ($team as $m):
                                $photo_path = $m['photo'] ? "assets/team/" . $m['photo'] : '';
                                $has_photo = $photo_path && file_exists($photo_path);
                            ?>
                            <tr>
                                <td>
                                    <?php if ($has_photo): ?>
                                        <img src="<?= htmlspecialchars($photo_path) ?>" class="thumb">
                                    <?php else: ?>
                                        <div class="thumb-fallback"><?= htmlspecialchars(mb_substr($m['name'], 0, 1, 'UTF-8')) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($m['name']) ?></td>
                                <td><?= htmlspecialchars($m['role']) ?></td>
                                <td><span class="pill pill-done"><?= htmlspecialchars($m['category']) ?></span></td>
                                <td class="text-center">
                                    <button type="button" class="btn btn-info btn-sm text-white py-0 px-2"
                                        onclick="openEditMember(<?= (int)$m['id'] ?>, '<?= htmlspecialchars($m['name'], ENT_QUOTES) ?>', '<?= htmlspecialchars($m['role'], ENT_QUOTES) ?>', '<?= htmlspecialchars($m['category'], ENT_QUOTES) ?>')">✏️</button>
                                    <form method="POST" action="team_handler.php" class="d-inline" onsubmit="return confirm('ลบสมาชิกนี้ใช่ไหม?');">
<?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_member">
                                        <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                        <button class="btn btn-outline-secondary btn-sm py-0 px-2">🗑️</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="editMemberModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="team_handler.php" enctype="multipart/form-data">
<?= csrf_field() ?>
                <input type="hidden" name="action" value="edit_member">
                <input type="hidden" name="id" id="em_id">
                <div class="modal-header bg-secondary text-white py-2">
                    <h6 class="modal-title fw-bold">✏️ แก้ไขข้อมูลสมาชิก</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body small">
                    <div class="mb-2"><label class="form-label mb-1">ชื่อ-นามสกุล</label><input type="text" name="name" id="em_name" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label mb-1">ตำแหน่ง</label><input type="text" name="role" id="em_role" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label mb-1">กลุ่ม/แท็บ</label><input type="text" name="category" id="em_category" class="form-control form-control-sm" list="cat-list" required></div>
                    <div class="mb-2">
                        <label class="form-label mb-1">เปลี่ยนรูปใหม่ (เว้นว่างถ้าไม่เปลี่ยน)</label>
                        <input type="file" name="photo" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.webp">
                    </div>
                </div>
                <div class="modal-footer py-1">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
                    <button type="submit" class="btn btn-dark btn-sm fw-bold">💾 บันทึก</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function openEditMember(id, name, role, category) {
    document.getElementById('em_id').value = id;
    document.getElementById('em_name').value = name;
    document.getElementById('em_role').value = role;
    document.getElementById('em_category').value = category;
    new bootstrap.Modal(document.getElementById('editMemberModal')).show();
}
</script>
<?php layout_foot(); ?>
