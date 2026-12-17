<?php
// =====================================================================
// register.php : หน้าสมัครสมาชิก (ผ่านลิงก์ผู้แนะนำ เช่น register.php?ref=MDGC001&side=LEFT)
// ค่าตั้งต่างๆ (prefix รหัสสมาชิก, ซ้าย/ขวา, ACTIVE/PENDING) มาจากหน้าแอดมิน
// =====================================================================
session_start();

require_once __DIR__ . '/cookie_helper.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/template.php';
require_once __DIR__ . '/settings_helper.php';

// 1. ถ้าล็อกอินอยู่แล้ว ไม่ต้องสมัครซ้ำ ส่งไปหน้า me.php (ไม่ต่อ Database)
if (get_member_cookie() !== null) {
    header('Location: me.php');
    exit;
}

$t = get_lang_data();

// 2. เตรียม CSRF token (กันคนหลอกให้กดส่งฟอร์มจากเว็บอื่น)
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// 3. อ่านค่าตั้งค่าเพื่อแสดงฟอร์ม: ใช้แคชไฟล์ก่อน ถ้ายังไม่มีค่อยต่อ Database ครั้งเดียวแล้วสร้างแคช
$settings = read_settings_cache();
if ($settings === null) {
    require_once __DIR__ . '/connect.php';
    sql_connect();
    $settings = get_settings();
    sql_logout();
    write_settings_cache($settings);
}
$can_choose_side = ($settings['placement_mode'] === 'CHOOSE');

// 4. ค่าเริ่มต้นของฟอร์ม (รหัสผู้แนะนำและฝั่งมาจากลิงก์ ?ref= และ ?side=)
$form = [
    'sponsor_code' => clean_code($_POST['sponsor_code'] ?? $_GET['ref'] ?? ''),
    'display_name' => trim($_POST['display_name'] ?? ''),
    'phone'        => trim($_POST['phone'] ?? ''),
    'email'        => trim($_POST['email'] ?? ''),
    'side'         => strtoupper($_POST['side'] ?? $_GET['side'] ?? 'LEFT') === 'RIGHT' ? 'RIGHT' : 'LEFT',
];
$error_msg    = '';
$show_done    = false;
$done_message = '';

// 5. เมื่อกดปุ่ม "สมัครสมาชิก"
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password  = $_POST['password'] ?? '';
    $password2 = $_POST['password2'] ?? '';
    $phone     = preg_replace('/[\s\-()]/', '', $form['phone']);   // เก็บเฉพาะตัวเลข (และ + นำหน้า)
    $email     = strtolower($form['email']);

    // 5.1 ตรวจข้อมูลเบื้องต้น (ยังไม่ต่อ Database)
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $error_key = 'reg_err_csrf';
    } elseif (utf8_length($form['display_name']) < 2 || utf8_length($form['display_name']) > 100) {
        $error_key = 'reg_err_name';
    } elseif (!preg_match('/^\+?[0-9]{9,15}$/', $phone)) {
        $error_key = 'reg_err_phone';
    } elseif ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255)) {
        $error_key = 'reg_err_email';
    } elseif (strlen($password) < 6) {
        $error_key = 'reg_err_pass_short';
    } elseif ($password !== $password2) {
        $error_key = 'reg_err_pass_mismatch';
    } elseif ($form['sponsor_code'] === '') {
        $error_key = 'reg_err_sponsor_empty';
    } else {
        $error_key = '';
    }

    // 5.2 ข้อมูลผ่านแล้ว ค่อยเชื่อมต่อ Database เพื่อสมัครจริง
    if ($error_key === '') {
        require_once __DIR__ . '/connect.php';
        require_once __DIR__ . '/member_helper.php';
        sql_connect();

        $result = register_new_member([
            'sponsor_code' => $form['sponsor_code'],
            'display_name' => $form['display_name'],
            'phone'        => $phone,
            'email'        => $email,
            'password'     => $password,
            'side'         => $form['side'],
        ]);

        sql_logout();   // สมัครเสร็จแล้ว ปิดการเชื่อมต่อทันที

        if ($result['ok']) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));   // เปลี่ยน token ใหม่หลังสมัครสำเร็จ

            if ($result['status'] === 'ACTIVE') {
                // ใช้งานได้ทันที: ล็อกอินให้เลย แล้วไปหน้า me.php
                save_member_cookie([
                    'user_id'       => $result['user_id'],
                    'member_id'     => $result['member_id'],
                    'member_code'   => $result['member_code'],
                    'display_name'  => $form['display_name'],
                    'commerce_tier' => 'MB',
                    'is_admin'      => 0,
                ]);
                header('Location: me.php');
                exit;
            }

            // รออนุมัติ: แสดงหน้าสำเร็จพร้อมรหัสสมาชิก
            $show_done    = true;
            $done_message = ($t['reg_done_pending'] ?? 'Registered. Waiting for approval.')
                          . ' ' . ($t['reg_done_code'] ?? 'Member code') . ': ' . $result['member_code'];
        } else {
            $error_key = $result['error'];
        }
    }

    if ($error_key !== '') {
        $error_msg = $t[$error_key] ?? $error_key;
    }
}

// 6. แสดงหน้าสมัครสมาชิก (ลิงก์เปลี่ยนภาษาจะพ่วง ref/side ไปด้วย ไม่ให้ลิงก์ผู้แนะนำหาย)
$keep = [];
if ($form['sponsor_code'] !== '') {
    $keep['ref'] = $form['sponsor_code'];
}
if ($can_choose_side) {
    $keep['side'] = $form['side'];
}

echo show_page(__DIR__ . '/templates/register.html', [
    'csrf_token'         => $_SESSION['csrf_token'],
    'error_message'      => $error_msg,
    'lang_switcher'      => get_language_links(get_current_lang(), $keep),
    'sponsor_code'       => $form['sponsor_code'],
    'display_name'       => $form['display_name'],
    'phone'              => $form['phone'],
    'email'              => $form['email'],
    'side_left_checked'  => $form['side'] === 'LEFT' ? 'checked' : '',
    'side_right_checked' => $form['side'] === 'RIGHT' ? 'checked' : '',
    'side_block_class'   => $can_choose_side ? '' : 'is-hidden',   // โหมดอัตโนมัติ: ซ่อนตัวเลือกฝั่ง
    'form_class'         => $show_done ? 'is-hidden' : '',
    'done_class'         => $show_done ? '' : 'is-hidden',
    'done_message'       => $done_message,
], ['lang_switcher']);


// ---------------------------------------------------------------------
// ฟังก์ชันช่วยในหน้านี้
// ---------------------------------------------------------------------

// นับจำนวนตัวอักษรภาษาไทย/อังกฤษ (นับเป็นตัวอักษร ไม่ใช่ไบต์) โดยไม่ต้องพึ่งส่วนขยาย mbstring
function utf8_length($text)
{
    return (int)preg_match_all('/./us', (string)$text);
}

// ทำความสะอาดรหัสสมาชิก: ตัวพิมพ์ใหญ่ เหลือเฉพาะ A-Z 0-9 _ -
function clean_code($text)
{
    return substr(preg_replace('/[^A-Z0-9_-]/', '', strtoupper(trim((string)$text))), 0, 64);
}

// สมัครสมาชิกจริง: ทำทุกอย่างใน Transaction เดียว ถ้าขั้นไหนพลาดจะยกเลิกทั้งหมด (ไม่เหลือข้อมูลครึ่งๆ กลางๆ)
// คืนค่า ['ok' => true, ...ข้อมูลสมาชิก] หรือ ['ok' => false, 'error' => 'คีย์ข้อความภาษา']
function register_new_member($d)
{
    $lock_name = 'mdg_register_lock';

    // ล็อกทั้งระบบทีละ 1 คน กัน 2 คนสมัครพร้อมกันแล้วได้ตำแหน่งในสายงานซ้ำกัน
    $got = sql_select("SELECT GET_LOCK(?, 10) AS got", 's', [$lock_name]);
    if ((int)($got[0]['got'] ?? 0) !== 1) {
        return ['ok' => false, 'error' => 'reg_err_busy'];
    }

    try {
        $settings = get_settings(true);   // อ่านค่าล่าสุดจาก Database (ไม่เชื่อแคช)

        sql_must(sql_query('START TRANSACTION'));

        // (1) ตรวจผู้แนะนำ: ต้องมีอยู่จริงและบัญชีใช้งานได้
        $sp = sql_select(
            "SELECT mp.id, u.status FROM member_profiles mp
             INNER JOIN users u ON u.id = mp.userId
             WHERE mp.memberCode = ? LIMIT 1",
            's',
            [$d['sponsor_code']]
        );
        if (empty($sp)) {
            sql_query('ROLLBACK');
            return ['ok' => false, 'error' => 'reg_err_sponsor_notfound'];
        }
        if ($sp[0]['status'] !== 'ACTIVE') {
            sql_query('ROLLBACK');
            return ['ok' => false, 'error' => 'reg_err_sponsor_inactive'];
        }
        $sponsor_id = $sp[0]['id'];

        // (2) เบอร์โทรและอีเมลต้องไม่ซ้ำ (ตาราง users กำหนด UNIQUE ไว้)
        if (!empty(sql_select("SELECT id FROM users WHERE phone = ? LIMIT 1", 's', [$d['phone']]))) {
            sql_query('ROLLBACK');
            return ['ok' => false, 'error' => 'reg_err_phone_dup'];
        }
        if ($d['email'] !== '' && !empty(sql_select("SELECT id FROM users WHERE email = ? LIMIT 1", 's', [$d['email']]))) {
            sql_query('ROLLBACK');
            return ['ok' => false, 'error' => 'reg_err_email_dup'];
        }

        // (3) หาตำแหน่งในสายงานไบนารี (อยู่ใต้ผู้แนะนำเท่านั้น)
        $slot = find_binary_slot($sponsor_id, $settings['placement_mode'], $d['side']);
        if ($slot === null) {
            sql_query('ROLLBACK');
            return ['ok' => false, 'error' => 'reg_err_no_slot'];
        }

        // (4) ออกรหัสสมาชิกใหม่ และกำหนดสถานะตามที่แอดมินตั้งไว้
        $member_code = generate_member_code();
        $status      = ($settings['register_status'] === 'PENDING') ? 'PENDING' : 'ACTIVE';

        $user_id   = new_id('user');
        $member_id = new_id('member');
        $email_db  = ($d['email'] === '') ? null : $d['email'];   // ว่าง = NULL (ถ้าเก็บเป็น '' อีเมลจะซ้ำกันเอง)

        // (5) บันทึกข้อมูลทั้งหมด
        sql_must(sql_exec(
            "INSERT INTO users (id, email, passwordHash, displayName, phone, status) VALUES (?, ?, ?, ?, ?, ?)",
            'ssssss',
            [$user_id, $email_db, password_hash($d['password'], PASSWORD_DEFAULT), $d['display_name'], $d['phone'], $status]
        ));

        sql_must(sql_exec(
            "INSERT INTO member_profiles (id, userId, memberCode, commerceTier, approvedAt)
             VALUES (?, ?, ?, 'MB', CASE WHEN ? = 'ACTIVE' THEN NOW(3) ELSE NULL END)",
            'ssss',
            [$member_id, $user_id, $member_code, $status]
        ));

        sql_must(sql_exec(
            "INSERT INTO member_sponsor_history (id, memberId, sponsorId, effectiveFrom, reason)
             VALUES (?, ?, ?, NOW(3), 'REGISTER')",
            'sss',
            [new_id('spon'), $member_id, $sponsor_id]
        ));

        sql_must(sql_exec(
            "INSERT INTO binary_placement_history (id, memberId, uplineId, side, effectiveFrom, reason)
             VALUES (?, ?, ?, ?, NOW(3), 'REGISTER')",
            'ssss',
            [new_id('bin'), $member_id, $slot['uplineId'], $slot['side']]
        ));

        // กระเป๋าเงิน 2 ใบ (PURCHASE และ COMMISSION) เริ่มที่ 0 บาท
        foreach (['PURCHASE', 'COMMISSION'] as $wallet_type) {
            sql_must(sql_exec(
                "INSERT INTO member_wallets (id, memberId, type, currency, currentBalance) VALUES (?, ?, ?, 'THB', 0.00)",
                'sss',
                [new_id('wallet'), $member_id, $wallet_type]
            ));
        }

        sql_must(sql_query('COMMIT'));

        return [
            'ok'          => true,
            'status'      => $status,
            'user_id'     => $user_id,
            'member_id'   => $member_id,
            'member_code' => $member_code,
        ];
    } catch (Throwable $e) {
        sql_query('ROLLBACK');
        error_log('Register error: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'reg_err_system'];
    } finally {
        sql_select("SELECT RELEASE_LOCK(?) AS r", 's', [$lock_name]);
    }
}

// ถ้าคำสั่ง SQL ล้มเหลว (คืนค่า false) ให้โยน Error เพื่อให้ Transaction ถูกยกเลิก
function sql_must($ok)
{
    if ($ok === false) {
        throw new RuntimeException('SQL failed');
    }
    return $ok;
}
?>
