<?php
require_once 'config.php';

$result = $conn->query("SELECT * FROM team_members ORDER BY id");
$team_members = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];

function initials($name) {
    $parts = preg_split('/\s+/', trim($name));
    $first = mb_substr($parts[0] ?? '', 0, 1, 'UTF-8');
    return $first ?: '?';
}

$categories = [];
foreach ($team_members as $m) {
    $cat = $m['category'] ?: 'ทั่วไป';
    if (!in_array($cat, $categories, true)) $categories[] = $cat;
}

function slug($text) {
    return 'tab-' . md5($text);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ทีมงานผู้จัดทำ - อู่ช่างเบิ้ม</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="theme.css" rel="stylesheet">
    <style>
        .team-photo{
            width:140px; height:140px; border-radius:50%;
            object-fit:cover; margin:0 auto 1rem;
            border:3px solid var(--red-600);
            box-shadow:0 8px 24px rgba(216,30,58,.35);
            display:block;
        }
        .team-photo-fallback{
            width:140px; height:140px; border-radius:50%;
            margin:0 auto 1rem;
            display:flex; align-items:center; justify-content:center;
            font-family:var(--font-display); font-size:2.6rem; font-weight:700;
            background:linear-gradient(135deg, var(--red-600), var(--red-700));
            color:var(--white);
            border:3px solid var(--red-500);
            box-shadow:0 8px 24px rgba(216,30,58,.35);
        }
        .team-card{ text-align:center; }
        .team-card .role{ color:var(--red-500); font-family:var(--font-display); font-size:.85rem; font-weight:600; }
        .team-tabs{ max-width:700px; margin:0 auto 2.5rem; }
    </style>
</head>
<body>

<div class="stripe-bar"></div>

<nav class="navbar navbar-dark bg-dark shadow-sm">
    <div class="container">
        <a class="navbar-brand fw-bold" href="index.php">🔧 อู่ช่างเบิ้ม Management</a>
        <a href="index.php" class="btn btn-outline-light btn-sm">⬅ กลับหน้าแรก</a>
    </div>
</nav>

<div class="container my-5">
    <div class="text-center mb-4 fade-up">
        <h2 class="fw-bold" style="color:var(--white)">👥 ทีมงาน<span style="color:var(--red-500)">ผู้จัดทำ</span></h2>
        <p class="text-muted">ระบบจัดการอู่ซ่อมรถ "อู่ช่างเบิ้ม"</p>
    </div>

    <?php if (count($team_members) === 0): ?>
        <div class="card p-4 text-center text-muted">ยังไม่มีข้อมูลสมาชิกทีมงาน</div>
    <?php else: ?>

    <ul class="nav nav-pills nav-justified team-tabs" id="team-tabs" role="tablist">
        <li class="nav-item">
            <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#pane-all" type="button">ทั้งหมด</button>
        </li>
        <?php foreach ($categories as $cat): ?>
        <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#<?= slug($cat) ?>" type="button"><?= htmlspecialchars($cat) ?></button>
        </li>
        <?php endforeach; ?>
    </ul>

    <div class="tab-content">
        <?php
        function render_member_card($m) {
            $photo_path = $m['photo'] ? "assets/team/" . $m['photo'] : '';
            ?>
            <div class="col-md-4 col-lg-3">
                <div class="card p-4 team-card h-100">
                    <?php if ($photo_path && file_exists($photo_path)): ?>
                        <img src="<?= htmlspecialchars($photo_path) ?>" class="team-photo" alt="<?= htmlspecialchars($m['name']) ?>">
                    <?php else: ?>
                        <div class="team-photo-fallback"><?= htmlspecialchars(initials($m['name'])) ?></div>
                    <?php endif; ?>
                    <div class="fw-bold fs-6" style="color:var(--white)"><?= htmlspecialchars($m['name']) ?></div>
                    <div class="role mt-1"><?= htmlspecialchars($m['role']) ?></div>
                </div>
            </div>
            <?php
        }
        ?>

        <div class="tab-pane fade show active" id="pane-all">
            <div class="row g-4 stagger">
                <?php foreach ($team_members as $m) render_member_card($m); ?>
            </div>
        </div>

        <?php foreach ($categories as $cat): ?>
        <div class="tab-pane fade" id="<?= slug($cat) ?>">
            <div class="row g-4 stagger">
                <?php foreach ($team_members as $m):
                    if (($m['category'] ?: 'ทั่วไป') === $cat) render_member_card($m);
                endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <?php include 'view_toggle.php'; ?>
</body>
</html>