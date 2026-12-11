<?php
/**
 * migrate_v2.php — สคริปต์ backfill ครั้งเดียว (รันหลังจาก migration_v2.sql)
 *
 * หน้าที่: อ่านแถวใน `customer` เดิม (= ใบงาน) แล้วสร้าง
 *   - customers (คน)  : รวมตามเบอร์โทร
 *   - vehicles  (รถ)  : รวมตามทะเบียนที่ normalize แล้ว  ← จุดสำคัญ
 *   - vehicle_events  : event "รับรถ" ย้อนหลังของแต่ละใบงาน
 * แล้วเติม vehicle_id / customer_ref_id กลับเข้าไปในใบงานเดิม
 *
 * ปลอดภัย: รันซ้ำได้ (idempotent) ไม่ลบข้อมูลเดิมแม้แต่แถวเดียว
 * ⚠️ ลบไฟล์นี้ทิ้งหลังใช้เสร็จ
 */
include 'config.php';
include 'lib_vehicle.php';
require_login(['admin']);

$dry = !isset($_GET['run']);   // ค่าเริ่มต้น = ทดลองดูผลก่อน ไม่เขียนจริง
$log = [];
$stats = ['customers'=>0, 'vehicles'=>0, 'jobs_linked'=>0, 'events'=>0, 'merged_plates'=>0];

$rows = $conn->query("SELECT * FROM customer ORDER BY customer_id ASC")->fetch_all(MYSQLI_ASSOC);

if (!$dry) $conn->begin_transaction();

try {
    $plate_map = [];    // normalized plate => vehicle id
    $phone_map = [];    // phone => customer id

    foreach ($rows as $r) {
        $job_id = (int)$r['customer_id'];
        $phone  = trim((string)$r['phone']);
        $raw    = trim((string)$r['plate']);
        $norm   = normalize_plate($raw);
        $split  = split_plate_province($raw);

        if ($norm === '') { $log[] = "⚠️ ใบงาน #$job_id ไม่มีทะเบียน ข้ามไป"; continue; }

        // ---------- ลูกค้า ----------
        $cust_id = $phone_map[$phone] ?? null;
        if ($cust_id === null && $phone !== '') {
            $s = $conn->prepare("SELECT id FROM customers WHERE phone = ?");
            $s->bind_param("s", $phone); $s->execute();
            $found = $s->get_result()->fetch_assoc(); $s->close();
            if ($found) {
                $cust_id = (int)$found['id'];
            } elseif (!$dry) {
                $s = $conn->prepare("INSERT INTO customers (name, phone, address, tax_id) VALUES (?,?,?,?)");
                $tax = (string)($r['tax'] ?? '');
                $s->bind_param("ssss", $r['name'], $phone, $r['address'], $tax);
                $s->execute(); $cust_id = $s->insert_id; $s->close();
                $stats['customers']++;
            } else { $stats['customers']++; }
            if ($cust_id) $phone_map[$phone] = $cust_id;
        }

        // ---------- รถ ----------
        $veh_id = $plate_map[$norm] ?? null;
        if ($veh_id === null) {
            $s = $conn->prepare("SELECT id FROM vehicles WHERE plate_normalized = ?");
            $s->bind_param("s", $norm); $s->execute();
            $found = $s->get_result()->fetch_assoc(); $s->close();
            if ($found) {
                $veh_id = (int)$found['id'];
            } elseif (!$dry) {
                $status = ($r['status'] === 'กำลังซ่อม') ? 'repairing' : 'delivered';
                $prog   = status_default_progress($status);
                $year   = ($r['model'] ?? 0) ? (int)$r['model'] : null;
                $s = $conn->prepare(
                    "INSERT INTO vehicles (plate_raw, plate_normalized, plate_province, customer_id,
                     brand, model_year, color, vin, current_status, progress_percent, received_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?)"
                );
                $s->bind_param("sssisisssis", $split['plate'], $norm, $split['province'], $cust_id,
                    $r['brand'], $year, $r['color'], $r['vin'], $status, $prog, $r['time_in']);
                $s->execute(); $veh_id = $s->insert_id; $s->close();
                $stats['vehicles']++;
            } else { $stats['vehicles']++; }
            if ($veh_id) $plate_map[$norm] = $veh_id;
        } else {
            $stats['merged_plates']++;
            $log[] = "🔗 ใบงาน #$job_id ทะเบียน '$raw' → รวมเข้ากับรถคันเดิม (normalized: $norm)";
        }

        // ---------- ผูกใบงานเดิมขึ้นไป ----------
        if (!$dry && $veh_id) {
            $s = $conn->prepare("UPDATE customer SET vehicle_id = ?, customer_ref_id = ? WHERE customer_id = ?");
            $s->bind_param("iii", $veh_id, $cust_id, $job_id);
            $s->execute(); $s->close();

            $title = 'รับรถเข้าอู่';
            $desc  = 'ข้อมูลย้อนหลังจากระบบเดิม (ใบงาน #' . $job_id . ')';
            $etype = 'created'; $est = 'received'; $eprog = 5;
            $s = $conn->prepare(
                "INSERT INTO vehicle_events (vehicle_id, job_id, event_type, title, description, status, progress_percent, staff_name, created_at)
                 VALUES (?,?,?,?,?,?,?,?,?)"
            );
            $sname = 'ระบบ (นำเข้าข้อมูลเดิม)';
            $s->bind_param("iissssiss", $veh_id, $job_id, $etype, $title, $desc, $est, $eprog, $sname, $r['time_in']);
            $s->execute(); $s->close();
            $stats['events']++;
        }
        $stats['jobs_linked']++;
    }

    if (!$dry) { $conn->commit(); }
} catch (Throwable $ex) {
    if (!$dry) $conn->rollback();
    die('<pre style="color:red">Migration ล้มเหลว ยกเลิกทั้งหมดแล้ว (rollback)\n' . e($ex->getMessage()) . '</pre>');
}
?>
<!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Migration V2</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="theme.css" rel="stylesheet"><link href="theme_v2.css" rel="stylesheet">
</head><body>
<div class="stripe-bar"></div>
<div class="container my-5" style="max-width:820px">
    <h3 class="fw-bold" style="color:var(--white)">🔄 Migration V2 — นำเข้าข้อมูลเดิมเข้าสู่ระบบติดตามรถ</h3>

    <?php if ($dry): ?>
        <div class="alert alert-warning mt-3">
            <strong>โหมดทดลอง (ยังไม่เขียนข้อมูลจริง)</strong><br>
            ตรวจผลด้านล่างให้เรียบร้อยก่อน แล้วค่อยกดปุ่มเริ่มทำจริง
        </div>
    <?php else: ?>
        <div class="alert alert-success mt-3"><strong>✅ ทำจริงเรียบร้อยแล้ว</strong> — ข้อมูลเดิมไม่ถูกลบแม้แต่แถวเดียว</div>
    <?php endif; ?>

    <div class="card p-3 mb-3">
        <h6 class="fw-bold" style="color:var(--white)">สรุปผล</h6>
        <table class="table table-sm small mb-0">
            <tr><td>ใบงานเดิมทั้งหมด</td><td class="text-end font-monospace"><?= count($rows) ?></td></tr>
            <tr><td>ลูกค้าที่จะสร้าง (รวมตามเบอร์โทร)</td><td class="text-end font-monospace"><?= $stats['customers'] ?></td></tr>
            <tr><td>รถที่จะสร้าง (รวมตามทะเบียน)</td><td class="text-end font-monospace"><?= $stats['vehicles'] ?></td></tr>
            <tr><td class="text-warning">ใบงานที่ทะเบียนซ้ำ → รวมเป็นรถคันเดียว</td><td class="text-end font-monospace text-warning"><?= $stats['merged_plates'] ?></td></tr>
            <tr><td>ใบงานที่จะถูกผูกกับรถ</td><td class="text-end font-monospace"><?= $stats['jobs_linked'] ?></td></tr>
        </table>
    </div>

    <?php if ($log): ?>
    <div class="card p-3 mb-3">
        <h6 class="fw-bold" style="color:var(--white)">รายละเอียด</h6>
        <div class="small font-monospace" style="max-height:320px;overflow:auto">
            <?php foreach ($log as $l): ?><div><?= e($l) ?></div><?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($dry): ?>
        <a href="?run=1" class="btn btn-danger fw-bold"
           onclick="return confirm('สำรองฐานข้อมูลแล้วใช่ไหม? กดตกลงเพื่อเริ่มนำเข้าจริง');">▶ เริ่มนำเข้าจริง</a>
    <?php else: ?>
        <a href="vehicles.php" class="btn btn-danger fw-bold">ไปหน้ารายการรถ →</a>
        <p class="text-muted small mt-3">⚠️ ลบไฟล์ migrate_v2.php ทิ้งได้แล้วเพื่อความปลอดภัย</p>
    <?php endif; ?>
</div>
</body></html>
