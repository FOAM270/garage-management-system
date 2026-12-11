<?php
/**
 * layout.php — โครงหน้ากลางของทุกหน้าหลังบ้าน (หัวหน้า + แถบเมนู + ท้ายหน้า)
 * ใช้ในหน้า:   layout_head('ชื่อหน้า');  [<style> เฉพาะหน้า (ถ้ามี)]  layout_nav();  ...เนื้อหา...  layout_foot();
 * หน้าไหนอยู่ในเมนูจะถูกไฮไลต์ให้เองจากชื่อไฟล์ (ดู nav_config.php)
 */
require_once __DIR__ . '/lib_vehicle.php';
require_once __DIR__ . '/nav_config.php';

/** แนบเลขเวอร์ชันท้ายไฟล์ css/js ให้เบราว์เซอร์โหลดใหม่เองเมื่อไฟล์เปลี่ยน (ไม่ต้องกด Ctrl+F5) */
function asset(string $file): string {
    $p = __DIR__ . '/' . $file;
    return $file . (is_file($p) ? '?v=' . filemtime($p) : '');
}

/** พิมพ์ส่วนต้นของ <head> (ยังไม่ปิด </head> เพื่อให้หน้าแทรก <style> ของตัวเองได้) */
function layout_head(string $title): void { ?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> - อู่ช่างเบิ้ม</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="<?= e(asset('theme.css')) ?>" rel="stylesheet">
<link href="<?= e(asset('theme_v2.css')) ?>" rel="stylesheet">
<link href="<?= e(asset('app.css')) ?>" rel="stylesheet">
<?php }

/** ปิด </head> แล้วพิมพ์แถบเมนูบน + แท็บย่อย + แถบล่างสำหรับมือถือ */
function layout_nav(): void {
    $role = $_SESSION['role_name'] ?? '';
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    [$cur_sec, $cur_item] = nav_current($page);
    $role_label = ($role === 'admin') ? 'ผู้ดูแลระบบ' : 'พนักงาน';

    $visible = [];
    foreach (nav_tree() as $key => $sec) {
        if (in_array($role, $sec['roles'], true)) $visible[$key] = $sec;
    }
?>
</head>
<body class="app">
<div class="stripe-bar"></div>
<header class="app-top">
    <div class="app-top-in">
        <a class="app-brand" href="dashboard.php">อู่ช่างเบิ้ม</a>
        <nav class="app-tabs" aria-label="เมนูหลัก">
            <?php foreach ($visible as $key => $sec): if (($sec['tab'] ?? true) === false) continue; ?>
            <a class="app-tab <?= $key === $cur_sec ? 'on' : '' ?>" href="<?= e($sec['items'][0]['url']) ?>"<?= $key === $cur_sec ? ' aria-current="page"' : '' ?>>
                <?= nav_icon($sec['icon']) ?><span><?= e($sec['label']) ?></span>
            </a>
            <?php endforeach; ?>
        </nav>
        <div class="app-user">
            <a class="app-chip <?= $cur_sec === 'account' ? 'on' : '' ?>" href="account.php" title="บัญชีของฉัน">
                <?= nav_icon('user') ?><span class="app-chip-name"><?= e(current_user_name()) ?></span>
                <small class="app-chip-role"><?= e($role_label) ?></small>
            </a>
            <a class="app-out" href="logout.php">ออกจากระบบ</a>
        </div>
    </div>
    <?php if ($cur_sec && count($visible[$cur_sec]['items'] ?? []) > 1): ?>
    <div class="app-sub"><div class="app-sub-in">
        <?php foreach ($visible[$cur_sec]['items'] as $i => $it): ?>
        <a class="app-pill <?= $i === $cur_item ? 'on' : '' ?>" href="<?= e($it['url']) ?>"><?= e($it['label']) ?></a>
        <?php endforeach; ?>
    </div></div>
    <?php endif; ?>
</header>

<nav class="app-bottom" aria-label="เมนูหลัก (มือถือ)">
    <?php foreach ($visible as $key => $sec): ?>
    <a class="<?= $key === $cur_sec ? 'on' : '' ?>" href="<?= e($sec['items'][0]['url']) ?>">
        <?= nav_icon($sec['icon']) ?><span><?= e($sec['label']) ?></span>
    </a>
    <?php endforeach; ?>
</nav>
<?php }

/** ท้ายหน้า: ปุ่มสลับมุมมองมือถือ/คอมพิวเตอร์ + ปิด </body></html> */
function layout_foot(): void {
    include __DIR__ . '/view_toggle.php';
    echo "\n</body>\n</html>\n";
}
