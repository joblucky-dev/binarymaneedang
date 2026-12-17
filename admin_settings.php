<?php
// =====================================================================
// admin_settings.php : หน้าตั้งค่าระบบสำหรับแอดมิน
//   - รหัสสมาชิก (prefix + จำนวนหลัก)
//   - วิธีวางตำแหน่งซ้าย/ขวา (อัตโนมัติ หรือผู้สมัครเลือกเอง)
//   - สถานะหลังสมัคร (ACTIVE ทันที / PENDING รออนุมัติ) และสิทธิ์ผู้แนะนำตรงในการอนุมัติ
//   - รูปแบบเลขที่ออเดอร์สำหรับบัญชี
// =====================================================================
session_start();

require_once __DIR__ . '/connect.php';
require_once __DIR__ . '/cookie_helper.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/template.php';
require_once __DIR__ . '/settings_helper.php';
require_once __DIR__ . '/member_helper.php';

// 1. ต้องล็อกอินก่อน
$me = get_member_cookie();
if (!$me) {
    header('Location: login.php');
    exit;
}

$t = get_lang_data();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// 2. เช็กสิทธิ์แอดมินจากฐานข้อมูลสดทุกครั้ง (ไม่เชื่อ Cookie อย่างเดียว)
sql_connect();
if (!is_admin_user($me['user_id'])) {
    sql_logout();
    header('Location: me.php');
    exit;
}

$alert_html = '';

// 3. เมื่อกดบันทึก
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $new = [
        'member_code_prefix'  => strtoupper(trim($_POST['member_code_prefix'] ?? '')),
        'member_code_digits'  => (string)(int)($_POST['member_code_digits'] ?? 0),
        'placement_mode'      => $_POST['placement_mode'] ?? '',
        'register_status'     => $_POST['register_status'] ?? '',
        'sponsor_can_approve' => (($_POST['sponsor_can_approve'] ?? '0') === '1') ? '1' : '0',
        'order_no_prefix'     => strtoupper(trim($_POST['order_no_prefix'] ?? '')),
        'order_no_digits'     => (string)(int)($_POST['order_no_digits'] ?? 0),
        'order_no_reset'      => $_POST['order_no_reset'] ?? '',
    ];

    // ตรวจความถูกต้องทีละช่อง
    $err = '';
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $err = 'adm_err_csrf';
    } elseif (!preg_match('/^[A-Z0-9]{1,10}$/', $new['member_code_prefix'])) {
        $err = 'adm_err_member_prefix';
    } elseif ((int)$new['member_code_digits'] < 3 || (int)$new['member_code_digits'] > 10) {
        $err = 'adm_err_member_digits';
    } elseif (!in_array($new['placement_mode'], ['AUTO', 'CHOOSE'], true)) {
        $err = 'adm_err_invalid';
    } elseif (!in_array($new['register_status'], ['ACTIVE', 'PENDING'], true)) {
        $err = 'adm_err_invalid';
    } elseif (!preg_match('/^[A-Z0-9]{1,6}$/', $new['order_no_prefix'])) {
        $err = 'adm_err_order_prefix';
    } elseif ((int)$new['order_no_digits'] < 4 || (int)$new['order_no_digits'] > 10) {
        $err = 'adm_err_order_digits';
    } elseif (!in_array($new['order_no_reset'], ['MONTHLY', 'YEARLY', 'NEVER'], true)) {
        $err = 'adm_err_invalid';
    }

    if ($err !== '') {
        $alert_html = build_alert('error', $t[$err] ?? $err);
    } else {
        // บันทึกทุกค่าใน Transaction เดียว
        sql_query('START TRANSACTION');
        $all_ok = true;
        foreach ($new as $key => $value) {
            $ok = sql_exec(
                "INSERT INTO system_settings (settingKey, settingValue, updatedById) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), updatedById = VALUES(updatedById)",
                'sss',
                [$key, $value, $me['user_id']]
            );
            if (!$ok) {
                $all_ok = false;
                break;
            }
        }

        if ($all_ok) {
            sql_query('COMMIT');
            write_settings_cache($new);   // อัปเดตแคช เพื่อให้หน้าสมัครสมาชิกเห็นค่าใหม่ทันที
            $alert_html = build_alert('success', $t['adm_msg_saved'] ?? 'Saved.');
        } else {
            sql_query('ROLLBACK');
            $alert_html = build_alert('error', $t['adm_err_system'] ?? 'System error.');
        }
    }
}

// 4. อ่านค่าล่าสุดมาแสดงในฟอร์ม
$s = get_settings(true);
sql_logout();

// ตัวอย่างรหัสสมาชิกและเลขที่ออเดอร์ ให้แอดมินเห็นภาพก่อนบันทึก
$member_example = $s['member_code_prefix'] . str_pad('1', (int)$s['member_code_digits'], '0', STR_PAD_LEFT);
if ($s['order_no_reset'] === 'YEARLY') {
    $order_period = date('y');
} elseif ($s['order_no_reset'] === 'NEVER') {
    $order_period = '';
} else {
    $order_period = date('ym');
}
$order_example = $s['order_no_prefix'] . $order_period . '-' . str_pad('1', (int)$s['order_no_digits'], '0', STR_PAD_LEFT);

$vars = [
    'csrf_token'            => $_SESSION['csrf_token'],
    'alert_html'            => $alert_html,
    'lang_switcher'         => get_language_links(get_current_lang()),
    'member_code_prefix'    => $s['member_code_prefix'],
    'member_code_digits'    => $s['member_code_digits'],
    'member_code_example'   => $member_example,
    'order_no_prefix'       => $s['order_no_prefix'],
    'order_no_digits'       => $s['order_no_digits'],
    'order_no_example'      => $order_example,
];

// ทำเครื่องหมาย selected ให้ตัวเลือกที่ตรงกับค่าปัจจุบัน
// ชื่อตัวแปรในไฟล์ HTML เช่น {{var_sel_placement_AUTO}}
$choices = [
    'placement' => ['key' => 'placement_mode',      'options' => ['AUTO', 'CHOOSE']],
    'status'    => ['key' => 'register_status',     'options' => ['ACTIVE', 'PENDING']],
    'sponsor'   => ['key' => 'sponsor_can_approve', 'options' => ['0', '1']],
    'reset'     => ['key' => 'order_no_reset',      'options' => ['MONTHLY', 'YEARLY', 'NEVER']],
];
foreach ($choices as $name => $c) {
    foreach ($c['options'] as $opt) {
        $vars['sel_' . $name . '_' . $opt] = ($s[$c['key']] === $opt) ? 'selected' : '';
    }
}
foreach ([3, 4, 5, 6, 7, 8, 9, 10] as $n) {
    $vars['sel_mdigits_' . $n] = ((int)$s['member_code_digits'] === $n) ? 'selected' : '';
    $vars['sel_odigits_' . $n] = ((int)$s['order_no_digits'] === $n) ? 'selected' : '';
}

echo show_page(__DIR__ . '/templates/admin_settings.html', $vars, ['alert_html', 'lang_switcher']);


function build_alert($type, $msg)
{
    $bg = ($type === 'success') ? '#ecfdf3' : '#fff0f2';
    $fg = ($type === 'success') ? '#067647' : '#b42318';
    return '<div style="padding:12px 16px;border-radius:12px;margin-bottom:16px;background:' . $bg . ';color:' . $fg . ';font-size:0.9rem;">'
         . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div>';
}
?>
