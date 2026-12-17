<?php

// 1. โหลดระบบจัดการ Cookie, ภาษา และ Template (ยังไม่เชื่อมต่อ Database จนกว่าจะกดปุ่ม Login!)
require_once __DIR__ . '/cookie_helper.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/template.php';

// 2. เช็กจาก Cookie ก่อน ถ้าเคยล็อกอินไว้แล้ว ให้เด้งไปหน้า me.php ทันที (0 Database Query)
if (get_member_cookie() !== null) {
    header('Location: me.php');
    exit;
}

// โหลดคำแปลภาษาปัจจุบัน (แก้บั๊กเดิม: ไฟล์ภาษา return array ต้องรับค่ามาเก็บไว้ด้วย)
$t = get_lang_data();

$error_msg   = '';
$success_msg = (isset($_GET['pw_changed']) && $_GET['pw_changed'] === '1')
    ? ($t['login_pw_changed'] ?? 'Password changed successfully. Please sign in again.')
    : '';
$member_code = '';

// 3. จะเชื่อมต่อ Database เฉพาะตอนที่ผู้ใช้กดปุ่ม "เข้าสู่ระบบ" เท่านั้น
if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $member_code = strtoupper(trim($_POST['memberCode'] ?? ''));
    $password    = $_POST['password'] ?? '';

    if ($member_code == '' || $password == '') {
        $error_msg = $t['err_empty_fields'] ?? 'Please fill in all fields.';
    } else {
        // เรียก connect.php และเปิดการเชื่อมต่อฐานข้อมูลเฉพาะตอนจำเป็น
        require_once __DIR__ . '/connect.php';
        require_once __DIR__ . '/member_helper.php';
        sql_connect();

        $sql = "SELECT
                    member_profiles.id AS member_id,
                    member_profiles.memberCode,
                    member_profiles.commerceTier,
                    users.id AS user_id,
                    users.passwordHash,
                    users.displayName,
                    users.status
                FROM member_profiles
                INNER JOIN users ON member_profiles.userId = users.id
                WHERE member_profiles.memberCode = ?
                LIMIT 1";

        $rows = sql_select($sql, 's', [$member_code]);

        $is_admin = false;

        if (count($rows) == 0) {
            $error_msg = $t['err_wrong_login'] ?? 'Wrong member code or password.';
        } else {
            $user = $rows[0];

            if (!password_verify($password, $user['passwordHash'])) {
                $error_msg = $t['err_wrong_login'] ?? 'Wrong member code or password.';
            } elseif ($user['status'] == 'PENDING') {
                // สมัครแล้วแต่ยังรออนุมัติ
                $error_msg = $t['err_user_pending'] ?? 'Your account is waiting for approval.';
            } elseif ($user['status'] != 'ACTIVE') {
                $error_msg = $t['err_user_inactive'] ?? 'This account is not active.';
            } else {
                // ผ่านทุกด่าน เช็กสิทธิ์แอดมินไว้ก่อนปิด Database (ใช้แค่โชว์ลิงก์เมนู ส่วนหน้าแอดมินจะเช็กซ้ำเองทุกครั้ง)
                $is_admin = is_admin_user($user['user_id']);
            }
        }

        // ปิดการเชื่อมต่อ Database ทันทีเมื่อดึงข้อมูลเสร็จ เพื่อคืนทรัพยากรให้เซิร์ฟเวอร์
        sql_logout();

        if ($error_msg == '' && isset($user)) {
            // ล็อกอินผ่าน! เก็บข้อมูลพื้นฐานของสมาชิกลงใน Cookie แบบเซ็นชื่อปลอดภัย
            // หน้าอื่นๆ จะได้อ่านจาก Cookie ได้เลยโดยไม่ต้องต่อ Database ซ้ำๆ
            save_member_cookie([
                'user_id'       => $user['user_id'],
                'member_id'     => $user['member_id'],
                'member_code'   => $user['memberCode'],
                'display_name'  => $user['displayName'],
                'commerce_tier' => $user['commerceTier'],
                'is_admin'      => $is_admin ? 1 : 0,
            ]);

            header('Location: me.php');
            exit;
        }
    }
}

// 4. แสดงหน้า Login
echo show_page(__DIR__ . '/templates/login.html', [
    'member_code'     => $member_code,
    'error_message'   => $error_msg,
    'success_message' => $success_msg,
    'lang_switcher'   => get_language_links(get_current_lang()),
], ['lang_switcher']);
?>
