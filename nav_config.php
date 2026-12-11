<?php
/**
 * nav_config.php — โครงเมนูทั้งเว็บอยู่ที่ไฟล์นี้ไฟล์เดียว
 *
 * ▸ เพิ่มเมนูย่อย/หน้าใหม่ = เพิ่ม 1 บรรทัดใน 'items' ของแท็บที่ต้องการ (ไม่ต้องแก้หน้าอื่นเลย)
 * ▸ ไฟล์นี้เป็น "ตารางสิทธิ์" ของทุกหน้าด้วย: หน้าที่อยู่ในนี้ถูกบังคับสิทธิ์อัตโนมัติจาก config.php
 *   (ต่อให้เขียนหน้าใหม่แล้วลืมใส่ require_login ก็ยังไม่หลุด)
 *
 * roles: admin = ผู้ดูแลระบบ, staff = พนักงาน
 * also : ไฟล์อื่นที่นับเป็นหน้าในเมนูย่อยเดียวกัน (เช่น หน้ารายละเอียดรถ)
 */
function nav_tree(): array {
    return [
        'repair' => [
            'label' => 'งานซ่อม', 'icon' => 'tool', 'roles' => ['admin', 'staff'],
            'items' => [
                ['label' => 'งานวันนี้',      'url' => 'dashboard.php',      'also' => []],
                ['label' => 'ติดตามรถ',       'url' => 'vehicles.php',       'also' => ['vehicle_detail.php']],
                ['label' => 'ประวัติการซ่อม', 'url' => 'repair_history.php', 'also' => []],
            ],
        ],
        'money' => [
            'label' => 'การเงิน', 'icon' => 'coin', 'roles' => ['admin'],
            'items' => [
                ['label' => 'สรุปรายรับ',          'url' => 'reports.php',  'also' => []],
                ['label' => 'บิลและการรับเงิน',    'url' => 'history.php',  'also' => []],
                ['label' => 'QR และบัญชีรับเงิน',  'url' => 'payments.php', 'also' => []],
            ],
        ],
        'stock' => [
            'label' => 'สต็อก', 'icon' => 'box', 'roles' => ['admin'],
            'items' => [
                ['label' => 'อะไหล่',        'url' => 'parts_stock.php',   'also' => []],
                ['label' => 'ประวัติสต็อก',  'url' => 'inventory_log.php', 'also' => []],
            ],
        ],
        'people' => [
            'label' => 'พนักงาน', 'icon' => 'users', 'roles' => ['admin'],
            'items' => [
                ['label' => 'พนักงานและบัญชีผู้ใช้', 'url' => 'staff_manage.php', 'also' => []],
            ],
        ],
        'settings' => [
            'label' => 'ตั้งค่า', 'icon' => 'settings', 'roles' => ['admin'],
            'items' => [
                ['label' => 'ข้อมูลร้านและหัวบิล', 'url' => 'settings.php',    'also' => []],
                ['label' => 'บันทึกการใช้งาน',     'url' => 'activity_log.php', 'also' => []],
                ['label' => 'หน้าทีมผู้จัดทำ',     'url' => 'team_manage.php', 'also' => []],
            ],
        ],
        // บัญชีของฉัน: ไม่แสดงเป็นแท็บบนจอคอม (อยู่ที่ชื่อผู้ใช้มุมขวา) แต่แสดงในแถบล่างบนมือถือ
        'account' => [
            'label' => 'บัญชีฉัน', 'icon' => 'user', 'roles' => ['admin', 'staff'], 'tab' => false,
            'items' => [
                ['label' => 'บัญชีของฉัน', 'url' => 'account.php', 'also' => []],
            ],
        ],
    ];
}

/** ไฟล์ => รายชื่อ role ที่เข้าได้ (สร้างจากแผนผังเมนูด้านบน) */
function nav_page_roles(): array {
    $map = [];
    foreach (nav_tree() as $sec) {
        foreach ($sec['items'] as $it) {
            foreach (array_merge([$it['url']], $it['also']) as $file) { $map[$file] = $sec['roles']; }
        }
    }
    return $map;
}

/** [คีย์แท็บ, ลำดับเมนูย่อย] ของหน้าปัจจุบัน — ไม่พบคืน [null, null] */
function nav_current(string $page): array {
    foreach (nav_tree() as $key => $sec) {
        foreach ($sec['items'] as $i => $it) {
            if ($it['url'] === $page || in_array($page, $it['also'], true)) return [$key, $i];
        }
    }
    return [null, null];
}

/** บังคับสิทธิ์ตามตารางเมนู — เรียกอัตโนมัติท้าย config.php */
function nav_enforce_access(): void {
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $map  = nav_page_roles();
    if (!isset($map[$page])) return;

    if (!isset($_SESSION['user_id'])) { header('Location: index.php'); exit(); }
    if (!in_array($_SESSION['role_name'] ?? '', $map[$page], true)) {
        if ($page === 'dashboard.php') { session_unset(); session_destroy(); header('Location: index.php'); exit(); } // กันวนลูป
        header('Location: dashboard.php?status=no_permission'); exit();
    }
}

/** ไอคอนเส้น (SVG ฝังในโค้ด ไม่ต้องโหลดไลบรารีจากภายนอก) */
function nav_icon(string $name): string {
    $p = [
        'tool'     => '<path d="M7 10h3v-3l-3.5-3.5a6 6 0 0 1 8 8l6 6a2 2 0 0 1-3 3l-6-6a6 6 0 0 1-8-8l3.5 3.5"/>',
        'coin'     => '<circle cx="12" cy="12" r="9"/><path d="M14.8 9a2 2 0 0 0-1.8-1h-2a2 2 0 1 0 0 4h2a2 2 0 1 1 0 4h-2a2 2 0 0 1-1.8-1"/><path d="M12 6v2m0 8v2"/>',
        'box'      => '<path d="M12 3l8 4.5v9l-8 4.5-8-4.5v-9z"/><path d="M12 12l8-4.5M12 12v9M12 12L4 7.5"/>',
        'users'    => '<circle cx="9" cy="7" r="4"/><path d="M3 21v-2a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v2"/><path d="M16 3.1a4 4 0 0 1 0 7.8M21 21v-2a4 4 0 0 0-3-3.9"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'user'     => '<circle cx="12" cy="7" r="4"/><path d="M5.5 21v-2a4 4 0 0 1 4-4h5a4 4 0 0 1 4 4v2"/>',
    ];
    return '<svg viewBox="0 0 24 24" aria-hidden="true">' . ($p[$name] ?? '') . '</svg>';
}
