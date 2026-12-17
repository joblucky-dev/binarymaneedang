<?php
// ระบบเลือกภาษาแบบใช้ Cookie (ไม่ยุ่งกับ Database และจำภาษาได้นาน 1 ปี)
// เพิ่มภาษาใหม่ได้ทันที แค่สร้างไฟล์ใหม่ในโฟลเดอร์ lang/ เช่น lang/lo.php

// ตรวจว่ารหัสภาษานี้มีไฟล์จริงในโฟลเดอร์ lang/ ไหม (กันคนส่งค่าแปลกๆ เข้ามา)
function is_valid_lang($code)
{
    $code = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$code);
    return $code !== '' && file_exists(__DIR__ . '/lang/' . $code . '.php');
}

// 1. ถ้าผู้ใช้กดเปลี่ยนภาษาจากลิงก์ เช่น ?lang=en หรือ ?lang=th
if (isset($_GET['lang']) && is_valid_lang($_GET['lang'])) {
    $selected = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['lang']);

    // บันทึกภาษาที่เลือกไว้ใน Cookie นาน 1 ปี
    setcookie('mdg_lang', $selected, [
        'expires'  => time() + (86400 * 365),
        'path'     => '/',
        'samesite' => 'Lax'
    ]);
    $_COOKIE['mdg_lang'] = $selected;
}

// 2. คืนรหัสภาษาปัจจุบัน (th, en หรือภาษาอื่นที่มีไฟล์ในโฟลเดอร์ lang/) ถ้าไม่มีให้ใช้ 'th'
function get_current_lang()
{
    $code = $_GET['lang'] ?? $_COOKIE['mdg_lang'] ?? 'th';
    return is_valid_lang($code) ? preg_replace('/[^a-zA-Z0-9_-]/', '', $code) : 'th';
}

// 3. โหลดคำแปลของภาษาปัจจุบันเป็น Array (ใช้แทน $t = require ... ที่เขียนซ้ำในแต่ละหน้า)
function get_lang_data($code = null)
{
    $code = $code ?: get_current_lang();
    $file = __DIR__ . '/lang/' . $code . '.php';
    $data = file_exists($file) ? require $file : [];
    return is_array($data) ? $data : [];
}

// 4. สร้างปุ่มเปลี่ยนภาษาอัตโนมัติจากไฟล์ในโฟลเดอร์ lang/
//    $keep_params = พารามิเตอร์ที่ต้องการให้ติดไปกับลิงก์ด้วย เช่น ['ref' => 'MDGC001'] (ไม่ให้หายตอนเปลี่ยนภาษา)
function get_language_links($current_lang, $keep_params = [])
{
    $links = [];
    foreach (glob(__DIR__ . '/lang/*.php') as $file) {
        $code  = basename($file, '.php');
        $data  = require $file;
        $label = (is_array($data) && isset($data['lang_name'])) ? $data['lang_name'] : strtoupper($code);

        $query = http_build_query(array_merge($keep_params, ['lang' => $code]));
        $class = ($code === $current_lang) ? 'lang-btn active' : 'lang-btn';
        $links[] = '<a href="?' . htmlspecialchars($query, ENT_QUOTES, 'UTF-8') . '" class="' . $class . '">'
                 . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
    }
    return implode(' ', $links);
}
?>
