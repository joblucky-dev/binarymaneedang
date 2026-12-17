<?php

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/connect.php';
require_once __DIR__ . '/cookie_helper.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/template.php';

// 1. ตรวจสอบการล็อกอินและดึงข้อมูลพื้นฐานจาก Cookie (ไม่ต่อ Database)
$me = get_member_cookie();
if (!$me) {
    header('Location: login.php');
    exit;
}

$lang = function_exists('get_current_lang') ? get_current_lang() : ($_GET['lang'] ?? $_COOKIE['mdg_lang'] ?? 'th');
$t = file_exists(__DIR__ . "/lang/{$lang}.php") ? require __DIR__ . "/lang/{$lang}.php" : [];

// 2. เชื่อมต่อฐานข้อมูลเฉพาะตอนดึงยอดเงินสด, วันหมดอายุ และจำนวนลูกทีม
sql_connect();

// ดึงยอดกระเป๋าเงิน
$wallet_rows = sql_select(
    "SELECT type, currentBalance FROM member_wallets WHERE memberId = ?",
    "s",
    [$me['member_id']]
);

$cash_balance  = 0.00;
$bonus_balance = 0.00;
foreach ($wallet_rows as $w) {
    if ($w['type'] === 'COMMISSION') {
        $cash_balance = (float)$w['currentBalance'];
    } elseif ($w['type'] === 'PURCHASE') {
        $bonus_balance = (float)$w['currentBalance'];
    }
}

// ดึงวันหมดอายุรักษายอด
$active_rows = sql_select(
    "SELECT activeUntil FROM member_active_status WHERE memberId = ? LIMIT 1",
    "s",
    [$me['member_id']]
);
$active_until_text = $t['me_no_active'] ?? '-';
if (!empty($active_rows) && !empty($active_rows[0]['activeUntil'])) {
    $active_until_text = date('d/m/Y', strtotime($active_rows[0]['activeUntil']));
}

// นับจำนวนผู้แนะนำตรง
$direct_rows = sql_select(
    "SELECT COUNT(*) AS total FROM member_sponsor_history WHERE sponsorId = ? AND effectiveTo IS NULL",
    "s",
    [$me['member_id']]
);
$direct_count = (int)($direct_rows[0]['total'] ?? 0);

// ซิงก์ข้อมูลล่าสุดจากฐานข้อมูลเฉพาะเมื่อมี flag name_synced === 0 (เช่น เพิ่งแก้ไขข้อมูลใน profile.php)
if (isset($me['name_synced']) && (int)$me['name_synced'] === 0) {
    $user_rows = sql_select(
        "SELECT displayName, phone, email FROM users WHERE id = ? LIMIT 1",
        "s",
        [$me['user_id']]
    );
    if (!empty($user_rows)) {
        if (isset($user_rows[0]['displayName']) && $user_rows[0]['displayName'] !== '') {
            $me['display_name'] = (string)$user_rows[0]['displayName'];
        }
        $me['phone'] = (string)($user_rows[0]['phone'] ?? '');
        $me['email'] = (string)($user_rows[0]['email'] ?? '');
    }
    if (function_exists('save_member_cookie')) {
        save_member_cookie([
            'user_id'       => $me['user_id'],
            'member_id'     => $me['member_id'],
            'member_code'   => $me['member_code'],
            'display_name'  => $me['display_name'],
            'phone'         => $me['phone'] ?? '',
            'email'         => $me['email'] ?? '',
            'commerce_tier' => $me['commerce_tier'],
            'is_admin'      => !empty($me['is_admin']) ? 1 : 0,
            'name_synced'   => 1,
        ]);
    }
}

// ปิดการเชื่อมต่อฐานข้อมูลทันที
sql_logout();

// 3. ส่งตัวแปรข้อมูลไปแทนที่ {{var_...}} ใน templates/me.html (คำแปล {{lang_...}} ระบบจัดการให้อัตโนมัติ)
echo show_page(__DIR__ . '/templates/me.html', [
    'display_name'  => $me['display_name'],
    'member_code'   => $me['member_code'],
    'commerce_tier' => $me['commerce_tier'],
    'active_until'  => $active_until_text,
    'cash_balance'  => number_format($cash_balance, 2),
    'bonus_balance' => number_format($bonus_balance, 2),
    'direct_count'  => $direct_count,
    // ลิงก์เมนูตั้งค่าระบบแสดงเฉพาะแอดมิน (ค่า is_admin มาจาก Cookie ใช้แค่ซ่อน/โชว์ลิงก์ หน้าแอดมินเช็กสิทธิ์จริงเองอีกครั้ง)
    'admin_menu_class' => !empty($me['is_admin']) ? '' : 'is-hidden',
]);
?>
