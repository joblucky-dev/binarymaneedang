<?php
// ตัวช่วยจัดการ Cookie แบบปลอดภัย (ป้องกันการแอบแก้ข้อมูลใน Cookie)

if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}

function get_cookie_secret()
{
    return defined('COOKIE_SECRET') ? COOKIE_SECRET : 'mdg_default_secret_2026';
}

// 1. บันทึกข้อมูลสมาชิกใส่ Cookie (เก็บได้นาน 30 วัน ไม่ต้องต่อ Database บ่อย)
function save_member_cookie($member_data)
{
    // แปลงข้อมูล Array เป็นข้อความ JSON แล้วเข้ารหัส Base64
    $json = json_encode($member_data, JSON_UNESCAPED_UNICODE);
    $payload = base64_encode($json);

    // สร้างลายเซ็นดิจิทัล (HMAC) เพื่อเช็กว่าไม่มีใครแอบแก้ Cookie
    $signature = hash_hmac('sha256', $payload, get_cookie_secret());
    $cookie_value = $payload . '.' . $signature;

    // เก็บไว้ในเบราว์เซอร์ 30 วัน (httponly = true ป้องกัน JavaScript ขโมย)
    setcookie('mdg_member', $cookie_value, [
        'expires'  => time() + (86400 * 30),
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    $_COOKIE['mdg_member'] = $cookie_value;
}

// 2. อ่านข้อมูลสมาชิกจาก Cookie (อ่านจากเครื่องผู้ใช้ทันที ไม่ต้องต่อ MySQL)
function get_member_cookie()
{
    if (empty($_COOKIE['mdg_member'])) {
        return null;
    }

    $parts = explode('.', $_COOKIE['mdg_member'], 2);
    if (count($parts) !== 2) {
        return null;
    }

    list($payload, $signature) = $parts;

    // ตรวจสอบลายเซ็นว่าตรงกับกุญแจลับของเราไหม (ถ้าโดนแก้ค่า จะไม่ตรงและปัดทิ้งทันที)
    $expected_sig = hash_hmac('sha256', $payload, get_cookie_secret());
    if (!hash_equals($expected_sig, $signature)) {
        return null;
    }

    $json = base64_decode($payload);
    $data = json_decode($json, true);

    return is_array($data) ? $data : null;
}

// 3. ลบ Cookie เมื่อกดออกจากระบบ (Logout)
function clear_member_cookie()
{
    setcookie('mdg_member', '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    unset($_COOKIE['mdg_member']);
}
?>
