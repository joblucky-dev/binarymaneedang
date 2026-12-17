<?php
require_once __DIR__ . '/connect.php';
require_once __DIR__ . '/cookie_helper.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/template.php';

// 1. ตรวจสอบการล็อกอินจาก Cookie (ไม่ต่อ Database)
$me = get_member_cookie();
if (!$me) {
    header('Location: login.php');
    exit;
}

$lang = function_exists('get_current_lang') ? get_current_lang() : ($_GET['lang'] ?? $_COOKIE['mdg_lang'] ?? 'th');
$t = file_exists(__DIR__ . "/lang/{$lang}.php") ? require __DIR__ . "/lang/{$lang}.php" : [];

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$alert_html = '';

// 2. เชื่อมต่อฐานข้อมูล
sql_connect();

// 3. ตรวจสอบการกดส่งฟอร์ม (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf   = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $csrf)) {
        $alert_html = build_alert('error', $t['profile_err_csrf'] ?? 'Session expired. Please refresh.');
    } elseif ($action === 'update_info') {
        // === ฟอร์มที่ 1: แก้ไขข้อมูลส่วนตัว ===
        $display_name = trim($_POST['display_name'] ?? '');
        $phone        = trim($_POST['phone'] ?? '');
        $email        = trim($_POST['email'] ?? '');

        if ($display_name === '') {
            $alert_html = build_alert('error', $t['profile_err_name_empty'] ?? 'Please enter your name.');
        } else {
            $phone_val = ($phone === '') ? null : $phone;
            $email_val = ($email === '') ? null : $email;

            $ok = sql_exec(
                "UPDATE users SET displayName = ?, phone = ?, email = ? WHERE id = ?",
                "ssss",
                [$display_name, $phone_val, $email_val, $me['user_id']]
            );

            if ($ok) {
                // อัปเดตข้อมูลล่าสุดทั้งหมดลงใน Cookie ทันที เพื่อให้ทุกหน้าที่อ่านจาก Cookie เห็นข้อมูลใหม่
                $me['display_name'] = $display_name;
                $me['phone']        = $phone_val ?? '';
                $me['email']        = $email_val ?? '';
                if (function_exists('save_member_cookie')) {
                    save_member_cookie([
                        'user_id'       => $me['user_id'],
                        'member_id'     => $me['member_id'],
                        'member_code'   => $me['member_code'],
                        'display_name'  => $display_name,
                        'phone'         => $me['phone'],
                        'email'         => $me['email'],
                        'commerce_tier' => $me['commerce_tier'],
                        'is_admin'      => !empty($me['is_admin']) ? 1 : 0,
                        'name_synced'   => 0,
                    ]);
                }
                $alert_html = build_alert('success', $t['profile_msg_info_saved'] ?? 'Profile updated successfully.');
            } else {
                $alert_html = build_alert('error', $t['profile_err_duplicate'] ?? 'Phone or email is already used.');
            }
        }
    } elseif ($action === 'change_password') {
        // === ฟอร์มที่ 2: เปลี่ยนรหัสผ่านใหม่ ===
        $old_pass     = $_POST['old_password'] ?? '';
        $new_pass     = $_POST['new_password'] ?? '';
        $confirm_pass = $_POST['confirm_password'] ?? '';

        if ($old_pass === '' || $new_pass === '' || $confirm_pass === '') {
            $alert_html = build_alert('error', $t['profile_err_pass_fields'] ?? 'Please fill all password fields.');
        } elseif (strlen($new_pass) < 6) {
            $alert_html = build_alert('error', $t['profile_err_pass_short'] ?? 'New password must be at least 6 characters.');
        } elseif ($new_pass !== $confirm_pass) {
            $alert_html = build_alert('error', $t['profile_err_pass_mismatch'] ?? 'New passwords do not match.');
        } else {
            // ดึงรหัสผ่านเดิมจากตาราง users มาตรวจสอบ
            $user_rows = sql_select("SELECT passwordHash FROM users WHERE id = ? LIMIT 1", "s", [$me['user_id']]);
            if (empty($user_rows) || !password_verify($old_pass, $user_rows[0]['passwordHash'])) {
                $alert_html = build_alert('error', $t['profile_err_old_pass'] ?? 'Current password is incorrect.');
            } else {
                $new_hash = password_hash($new_pass, PASSWORD_DEFAULT);
                $ok_pw = sql_exec("UPDATE users SET passwordHash = ? WHERE id = ?", "ss", [$new_hash, $me['user_id']]);
                if ($ok_pw) {
                    // ปิดการเชื่อมต่อ DB ล้าง Cookie และ Session แล้วส่งกลับไปหน้า login.php เพื่อเข้าสู่ระบบใหม่
                    sql_logout();
                    if (function_exists('clear_member_cookie')) {
                        clear_member_cookie();
                    }
                    $_SESSION = [];
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_destroy();
                    }
                    header('Location: login.php?pw_changed=1');
                    exit;
                }
                $alert_html = build_alert('error', $t['profile_err_system'] ?? 'Could not update password. Please try again.');
            }
        }
    }
}

// 4. ดึงข้อมูลล่าสุดจากตาราง users มาแสดงในช่องกรอก
$rows = sql_select("SELECT displayName, phone, email FROM users WHERE id = ? LIMIT 1", "s", [$me['user_id']]);
$user_info = $rows[0] ?? ['displayName' => $me['display_name'], 'phone' => '', 'email' => ''];

// ปิดการเชื่อมต่อฐานข้อมูลทันที
sql_logout();

// 5. แสดงผลหน้า HTML
echo show_page(
    __DIR__ . '/templates/profile.html',
    [
        'csrf_token'    => $_SESSION['csrf_token'],
        'alert_html'    => $alert_html,
        'member_code'   => $me['member_code'],
        'commerce_tier' => $me['commerce_tier'],
        'display_name'  => $user_info['displayName'] ?? '',
        'phone'         => $user_info['phone'] ?? '',
        'email'         => $user_info['email'] ?? '',
    ],
    ['alert_html']
);

function build_alert($type, $msg) {
    $bg    = $type === 'success' ? '#ecfdf3' : '#fff0f2';
    $color = $type === 'success' ? '#027a48' : '#b42318';
    return '<div style="padding:12px 16px; border-radius:14px; margin-bottom:16px; background:' . $bg . '; color:' . $color . '; font-size:0.88rem; font-weight:600;">' . htmlspecialchars($msg) . '</div>';
}
?>
