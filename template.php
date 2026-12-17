<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/language.php';

/**
 * ฟังก์ชันกลางสำหรับแสดงผลหน้า HTML โดยแทนที่คำแปลภาษา {{lang_...}} และตัวแปร {{var_...}}
 * @param string $html_file เส้นทางไฟล์ HTML เช่น 'templates/team.html'
 * @param array  $vars      ข้อมูลตัวแปร เช่น ['my_name' => 'สมชาย']
 * @param array  $raw_keys  รายชื่อตัวแปรที่อนุญาตให้แทรกโค้ด HTML ได้โดยตรง
 */
function show_page($html_file, $vars = [], $raw_keys = [])
{
    if (!file_exists($html_file)) {
        return "ไม่พบไฟล์หน้าเว็บ: " . htmlspecialchars($html_file);
    }

    $html = file_get_contents($html_file);
    // 1. โหลดคำแปลภาษาปัจจุบัน (th หรือ en หรือภาษาอื่นที่เพิ่มในโฟลเดอร์ lang/)
    $lang_code = function_exists('get_current_lang') ? get_current_lang() : ($_GET['lang'] ?? $_COOKIE['mdg_lang'] ?? 'th');
    $lang_file = __DIR__ . "/lang/{$lang_code}.php";
    $lang_data = file_exists($lang_file) ? require $lang_file : [];



   // แทนที่ {{lang_...}}
    foreach ($lang_data as $key => $text) {
        $html = str_replace('{{lang_' . $key . '}}', htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'), $html);
    }

   // 2. แทนที่ {{var_...}}
    foreach ($vars as $key => $value) {
        if (in_array($key, $raw_keys, true)) {
            $output = (string)$value;
        } else {
            $output = htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        }
        $html = str_replace('{{var_' . $key . '}}', $output, $html);
    }

    // ล้าง {{lang_...}} หรือ {{var_...}} ที่ตกค้างออก
    $html = preg_replace('/\{\{(lang|var)_[a-zA-Z0-9_]+\}\}/', '', $html);

    return $html;
}
?>
