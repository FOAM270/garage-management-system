<?php
require_once 'config.php';
require_once 'layout.php';
require_once 'lib_vehicle.php';
require_login();

// ---------- สถิติภาพรวม ----------
$open_count = $conn->query("SELECT COUNT(*) c FROM customer WHERE status = 'กำลังซ่อม'")->fetch_assoc()['c'];
$low_stock_count = $conn->query("SELECT COUNT(*) c FROM parts_stock WHERE quantity_in_stock <= min_alert")->fetch_assoc()['c'];

$fin = ['total_income' => 0, 'total_cost' => 0];
if (is_admin()) {
    $fin = $conn->query("SELECT COALESCE(SUM(total_income),0) total_income, COALESCE(SUM(total_cost),0) total_cost FROM repair_history")->fetch_assoc();
}
$total_profit = ($fin['total_income'] ?? 0) - ($fin['total_cost'] ?? 0);

// ---------- งานที่กำลังเปิดอยู่ ----------
$open_jobs = $conn->query("SELECT * FROM customer WHERE status = 'กำลังซ่อม' ORDER BY time_in DESC");

// ---------- รายการอะไหล่ในสต็อก (สำหรับ dropdown เพิ่มรายการ) ----------
$parts_list = $conn->query("SELECT id, part_code, part_name, sell_price, quantity_in_stock FROM parts_stock ORDER BY part_name");
$parts_options = [];
while ($p = $parts_list->fetch_assoc()) { $parts_options[] = $p; }

$status = $_GET['status'] ?? '';
$status_messages = [
    'customer_added' => ['ok', 'รับรถเข้าอู่เรียบร้อยแล้ว'],
    'item_added'     => ['ok', 'เพิ่มรายการซ่อมเรียบร้อยแล้ว'],
    'item_deleted'   => ['ok', 'ลบรายการเรียบร้อยแล้ว'],
    'job_closed'     => ['ok', 'ปิดงานและบันทึกบิลเรียบร้อยแล้ว'],
    'not_enough_stock' => ['err', 'อะไหล่ในสต็อกไม่พอสำหรับจำนวนที่ระบุ'],
    'part_not_found' => ['err', 'ไม่พบอะไหล่ที่เลือก'],
    'no_permission'  => ['err', 'คุณไม่มีสิทธิ์เข้าถึงหน้านั้น'],
];
?>
<?php layout_head('งานวันนี้'); ?>
<?php layout_nav(); ?>

<div class="container my-4">

    <?php if ($status && isset($status_messages[$status])): [$type, $msg] = $status_messages[$status]; ?>
        <div class="alert <?= $type === 'ok' ? 'alert-success' : 'alert-danger' ?> py-2 fade-up"><?= htmlspecialchars($msg) ?></div>
    <?php endif; ?>

    <div class="row g-3 mb-4 text-center stagger">
        <div class="col-md-<?= is_admin() ? 3 : 6 ?>">
            <div class="stat-card stat-revenue">
                <h6>งานที่กำลังซ่อมอยู่</h6>
                <h3>🚗 <?= (int)$open_count ?></h3>
            </div>
        </div>
        <div class="col-md-<?= is_admin() ? 3 : 6 ?>">
            <div class="stat-card <?= $low_stock_count > 0 ? 'stat-profit' : 'stat-cost' ?>">
                <h6>อะไหล่ใกล้หมดสต็อก</h6>
                <h3 class="<?= $low_stock_count > 0 ? 'low-stock' : '' ?>">📦 <?= (int)$low_stock_count ?></h3>
            </div>
        </div>
        <?php if (is_admin()): ?>
        <div class="col-md-3">
            <div class="stat-card stat-cost">
                <h6>รายรับสะสมทั้งหมด</h6>
                <h3>฿<?= number_format($fin['total_income'], 0) ?></h3>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card stat-profit">
                <h6>กำไรสุทธิสะสม</h6>
                <h3>฿<?= number_format($total_profit, 0) ?></h3>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card p-3 mb-4">
                <h5 class="fw-bold mb-3" style="color:var(--white)">🚘 รับรถเข้าอู่ใหม่</h5>
                <form method="POST" action="customer_handler.php">
<?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_customer">
                    <div class="mb-2"><input type="text" name="name" class="form-control form-control-sm" placeholder="ชื่อลูกค้า" required></div>
                    <div class="mb-2"><input type="text" name="phone" class="form-control form-control-sm" placeholder="เบอร์โทรศัพท์" required></div>
                    <div class="mb-2"><input type="text" name="plate" class="form-control form-control-sm" placeholder="เลขทะเบียน (เช่น กข 1234)" required></div>
                    <div class="mb-2"><input type="text" name="vin" class="form-control form-control-sm" placeholder="เลขตัวถัง (VIN)"></div>
                    <div class="mb-2"><input type="text" name="address" class="form-control form-control-sm" placeholder="ที่อยู่"></div>
                    <div class="mb-2"><input type="number" name="tax" class="form-control form-control-sm" placeholder="เลขประจำตัวผู้เสียภาษี"></div>
                    <div class="row g-1 mb-2">
                        <div class="col-5"><input type="text" name="brand" class="form-control form-control-sm" placeholder="ยี่ห้อ"></div>
                        <div class="col-4"><input type="number" name="model" class="form-control form-control-sm" placeholder="ปีรุ่น"></div>
                        <div class="col-3"><input type="text" name="color" class="form-control form-control-sm" placeholder="สี"></div>
                    </div>
                    <button class="btn btn-danger btn-sm w-100 fw-bold">บันทึกรับรถ</button>
                </form>
            </div>
        </div>

        <div class="col-lg-8">
            <h5 class="fw-bold mb-3" style="color:var(--white)">🛠️ งานที่กำลังซ่อมอยู่ (<?= (int)$open_count ?>)</h5>

            <?php if ($open_jobs->num_rows === 0): ?>
                <div class="card p-4 text-center text-muted">ยังไม่มีงานที่เปิดอยู่ในขณะนี้</div>
            <?php endif; ?>

            <?php while ($job = $open_jobs->fetch_assoc()):
                $items_stmt = $conn->prepare("SELECT * FROM repair_items WHERE customer_id = ? ORDER BY id");
                $items_stmt->bind_param("i", $job['customer_id']);
                $items_stmt->execute();
                $items = $items_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $items_stmt->close();

                $job_income = 0; $job_cost = 0;
                foreach ($items as $it) { $job_income += $it['qty'] * $it['price']; $job_cost += $it['qty'] * $it['cost']; }
            ?>
            <div class="card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                    <div>
                        <div class="fw-bold fs-5" style="color:var(--white)">
                            <span class="font-monospace"><?= htmlspecialchars($job['plate']) ?></span> — <?= htmlspecialchars($job['name']) ?>
                        </div>
                        <div class="text-muted small">
                            <?= htmlspecialchars($job['brand']) ?> <?= htmlspecialchars((string)$job['model']) ?> · <?= htmlspecialchars($job['color']) ?>
                            · เข้ารับบริการ <?= date('d/m/Y H:i', strtotime($job['time_in'])) ?>
                        </div>
                    </div>
                    <button type="button" class="btn btn-dark btn-sm fw-bold"
                        onclick="openCloseModal(<?= (int)$job['customer_id'] ?>, '<?= htmlspecialchars($job['plate'], ENT_QUOTES) ?>')">
                        ✅ ปิดงาน / ออกบิล
                    </button>
                </div>

                <div class="table-responsive mb-2">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>รายการ</th><th class="text-end">จำนวน</th><th class="text-end">ราคา/หน่วย</th>
                                <?php if (is_admin()): ?><th class="text-end">ทุน/หน่วย</th><?php endif; ?>
                                <th class="text-end">รวม</th><th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($items) === 0): ?>
                                <tr><td colspan="6" class="text-center text-muted py-2">ยังไม่มีรายการซ่อม</td></tr>
                            <?php endif; ?>
                            <?php foreach ($items as $it): ?>
                            <tr>
                                <td><?= htmlspecialchars($it['item_name']) ?> <?= $it['is_service'] ? '<span class="badge bg-light">บริการ</span>' : '' ?></td>
                                <td class="text-end"><?= (int)$it['qty'] ?></td>
                                <td class="text-end font-monospace">฿<?= number_format($it['price'], 2) ?></td>
                                <?php if (is_admin()): ?><td class="text-end font-monospace text-muted">฿<?= number_format($it['cost'], 2) ?></td><?php endif; ?>
                                <td class="text-end font-monospace text-danger fw-bold">฿<?= number_format($it['qty'] * $it['price'], 2) ?></td>
                                <td class="text-end">
                                    <form method="POST" action="item_handler.php" onsubmit="return confirm('ลบรายการนี้ใช่ไหม?');">
<?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_item">
                                        <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                                        <button class="btn btn-outline-secondary btn-sm py-0 px-1">✕</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="total-row fw-bold">
                                <td colspan="<?= is_admin() ? 3 : 2 ?>" class="text-end">รวมยอด</td>
                                <td class="text-end text-warning">฿<?= number_format($job_income, 2) ?></td>
                                <td></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="row g-2">
                    <div class="col-md-6">
                        <form method="POST" action="item_handler.php" class="d-flex gap-1">
<?= csrf_field() ?>
                            <input type="hidden" name="action" value="add_part_item">
                            <input type="hidden" name="customer_id" value="<?= (int)$job['customer_id'] ?>">
                            <select name="part_id" class="form-select form-select-sm" required>
                                <option value="">-- เลือกอะไหล่จากสต็อก --</option>
                                <?php foreach ($parts_options as $p): ?>
                                <option value="<?= (int)$p['id'] ?>">
                                    <?= htmlspecialchars($p['part_code']) ?> - <?= htmlspecialchars($p['part_name']) ?>
                                    (คงเหลือ <?= (int)$p['quantity_in_stock'] ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="number" name="qty" min="1" value="1" class="form-control form-control-sm" style="max-width:80px" required>
                            <button class="btn btn-info btn-sm text-nowrap">+ อะไหล่</button>
                        </form>
                    </div>
                    <div class="col-md-6">
                        <form method="POST" action="item_handler.php" class="d-flex gap-1">
<?= csrf_field() ?>
                            <input type="hidden" name="action" value="add_service_item">
                            <input type="hidden" name="customer_id" value="<?= (int)$job['customer_id'] ?>">
                            <input type="text" name="item_name" class="form-control form-control-sm" placeholder="ค่าแรง/บริการ" required>
                            <input type="number" name="qty" min="1" value="1" class="form-control form-control-sm" style="max-width:60px" required>
                            <input type="number" step="0.01" name="price" class="form-control form-control-sm" placeholder="ราคา" style="max-width:90px" required>
                            <button class="btn btn-secondary btn-sm text-nowrap">+ บริการ</button>
                        </form>
                    </div>
                </div>
            </div>
            <?php endwhile; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="closeJobModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="close_handler.php">
<?= csrf_field() ?>
                <input type="hidden" name="action" value="close_job">
                <input type="hidden" name="customer_id" id="close_customer_id">
                <div class="modal-header bg-secondary text-white py-2">
                    <h6 class="modal-title fw-bold">✅ ปิดงานซ่อม — <span id="close_plate_label"></span></h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body small">
                    <p class="text-muted">ระบบจะรวมยอดรายการซ่อมทั้งหมดของงานนี้ และบันทึกเป็นบิลปิดงาน</p>
                    <div class="mb-2">
                        <label class="form-label mb-1">เลขไมล์ปัจจุบัน (กม.)</label>
                        <input type="number" name="mileage" class="form-control form-control-sm" required>
                    </div>
                </div>
                <div class="modal-footer py-1">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
                    <button type="submit" class="btn btn-dark btn-sm fw-bold">💾 ยืนยันปิดงาน</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function openCloseModal(customerId, plate) {
    document.getElementById('close_customer_id').value = customerId;
    document.getElementById('close_plate_label').textContent = plate;
    new bootstrap.Modal(document.getElementById('closeJobModal')).show();
}
</script>
<?php layout_foot(); ?>
