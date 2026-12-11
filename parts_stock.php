<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_vehicle.php';
require_login(['admin']);

$parts = $conn->query("SELECT * FROM parts_stock ORDER BY part_name");
$status = $_GET['status'] ?? '';
$status_messages = [
    'added'   => ['ok', 'เพิ่มอะไหล่ใหม่เรียบร้อยแล้ว'],
    'updated' => ['ok', 'อัปเดตข้อมูลอะไหล่เรียบร้อยแล้ว'],
    'deleted' => ['ok', 'ลบอะไหล่เรียบร้อยแล้ว'],
    'in_use'  => ['err', 'ลบไม่ได้ เพราะอะไหล่นี้ถูกใช้อยู่ในรายการซ่อม'],
];
?>
<?php layout_head('สต็อกอะไหล่'); ?>
<?php layout_nav(); ?>

<div class="container my-4">
    <?php if ($status && isset($status_messages[$status])): [$type, $msg] = $status_messages[$status]; ?>
        <div class="alert <?= $type === 'ok' ? 'alert-success' : 'alert-danger' ?> py-2 fade-up"><?= htmlspecialchars($msg) ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card p-3">
                <h5 class="fw-bold mb-3" style="color:var(--white)">➕ เพิ่มอะไหล่ใหม่</h5>
                <form method="POST" action="parts_handler.php">
<?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_part">
                    <div class="mb-2"><input type="text" name="part_code" class="form-control form-control-sm" placeholder="รหัสอะไหล่" required></div>
                    <div class="mb-2"><input type="text" name="part_name" class="form-control form-control-sm" placeholder="ชื่ออะไหล่" required></div>
                    <div class="mb-2"><input type="number" name="cost_price" class="form-control form-control-sm" placeholder="ราคาทุน (บาท)" required></div>
                    <div class="mb-2"><input type="number" name="sell_price" class="form-control form-control-sm" placeholder="ราคาขาย (บาท)" required></div>
                    <div class="mb-2"><input type="number" name="quantity_in_stock" class="form-control form-control-sm" placeholder="จำนวนคงเหลือ" required></div>
                    <div class="mb-2"><input type="number" name="min_alert" class="form-control form-control-sm" placeholder="แจ้งเตือนเมื่อเหลือน้อยกว่า" required></div>
                    <button class="btn btn-danger btn-sm w-100 fw-bold">บันทึกอะไหล่</button>
                </form>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card p-3">
                <h5 class="fw-bold mb-3" style="color:var(--white)">📦 รายการอะไหล่ในสต็อก</h5>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small">
                        <thead>
                            <tr>
                                <th>รหัส</th><th>ชื่ออะไหล่</th><th class="text-end">ทุน</th>
                                <th class="text-end">ขาย</th><th class="text-end">คงเหลือ</th><th class="text-center">แก้ไข</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($parts->num_rows === 0): ?>
                                <tr><td colspan="6" class="text-center text-muted py-3">ยังไม่มีอะไหล่ในระบบ</td></tr>
                            <?php endif; ?>
                            <?php while ($p = $parts->fetch_assoc()):
                                $low = $p['quantity_in_stock'] <= $p['min_alert'];
                            ?>
                            <tr class="<?= $low ? 'low-stock-row' : '' ?>">
                                <td class="font-monospace"><?= htmlspecialchars($p['part_code']) ?></td>
                                <td><?= htmlspecialchars($p['part_name']) ?></td>
                                <td class="text-end font-monospace">฿<?= number_format($p['cost_price']) ?></td>
                                <td class="text-end font-monospace">฿<?= number_format($p['sell_price']) ?></td>
                                <td class="text-end font-monospace <?= $low ? 'low-stock' : '' ?>"><?= (int)$p['quantity_in_stock'] ?></td>
                                <td class="text-center">
                                    <button type="button" class="btn btn-info btn-sm text-white py-0 px-2"
                                        onclick="openEditPart(<?= (int)$p['id'] ?>, '<?= htmlspecialchars($p['part_code'], ENT_QUOTES) ?>', '<?= htmlspecialchars($p['part_name'], ENT_QUOTES) ?>', <?= (int)$p['cost_price'] ?>, <?= (int)$p['sell_price'] ?>, <?= (int)$p['quantity_in_stock'] ?>, <?= (int)$p['min_alert'] ?>)">
                                        ✏️
                                    </button>
                                    <form method="POST" action="parts_handler.php" class="d-inline" onsubmit="return confirm('ลบอะไหล่นี้ใช่ไหม?');">
<?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_part">
                                        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <button class="btn btn-outline-secondary btn-sm py-0 px-2">🗑️</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="editPartModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="parts_handler.php">
<?= csrf_field() ?>
                <input type="hidden" name="action" value="edit_part">
                <input type="hidden" name="id" id="ep_id">
                <div class="modal-header bg-secondary text-white py-2">
                    <h6 class="modal-title fw-bold">✏️ แก้ไขข้อมูลอะไหล่</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body small">
                    <div class="mb-2"><label class="form-label mb-1">รหัสอะไหล่</label><input type="text" name="part_code" id="ep_code" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label mb-1">ชื่ออะไหล่</label><input type="text" name="part_name" id="ep_name" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label mb-1">ราคาทุน</label><input type="number" name="cost_price" id="ep_cost" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label mb-1">ราคาขาย</label><input type="number" name="sell_price" id="ep_sell" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label mb-1">คงเหลือ</label><input type="number" name="quantity_in_stock" id="ep_qty" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label mb-1">แจ้งเตือนเมื่อเหลือน้อยกว่า</label><input type="number" name="min_alert" id="ep_alert" class="form-control form-control-sm" required></div>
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
function openEditPart(id, code, name, cost, sell, qty, alertMin) {
    document.getElementById('ep_id').value = id;
    document.getElementById('ep_code').value = code;
    document.getElementById('ep_name').value = name;
    document.getElementById('ep_cost').value = cost;
    document.getElementById('ep_sell').value = sell;
    document.getElementById('ep_qty').value = qty;
    document.getElementById('ep_alert').value = alertMin;
    new bootstrap.Modal(document.getElementById('editPartModal')).show();
}
</script>
<?php layout_foot(); ?>
