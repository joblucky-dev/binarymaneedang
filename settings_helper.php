<?php
// =====================================================================
// settings_helper.php : อ่านค่าตั้งค่าระบบ + ตัวรันเลขต่อเนื่อง (รหัสสมาชิก / เลขที่ออเดอร์)
// หมายเหตุ: ทุกฟังก์ชันในไฟล์นี้ต้องเรียก sql_connect() ก่อนใช้งาน
// =====================================================================

// ใช้เวลาไทยเสมอ เพราะเลขที่เอกสารบัญชีต้องอิงวันที่ตามเวลาไทย
date_default_timezone_set('Asia/Bangkok');

// ค่าเริ่มต้น (ใช้เมื่อยังไม่ได้รัน SQL หรือแอดมินยังไม่เคยตั้งค่า)
function setting_defaults()
{
    return [
        'member_code_prefix'  => 'MDGC',
        'member_code_digits'  => '3',
        'placement_mode'      => 'AUTO',
        'register_status'     => 'ACTIVE',
        'sponsor_can_approve' => '0',
        'order_no_prefix'     => 'SO',
        'order_no_digits'     => '6',
        'order_no_reset'      => 'MONTHLY',
    ];
}

// 1. อ่านค่าตั้งค่าทั้งหมดในครั้งเดียว (1 query) แล้วจำไว้ใช้ซ้ำในหน้านั้น
function get_settings($force_reload = false)
{
    static $cache = null;
    if ($cache !== null && !$force_reload) {
        return $cache;
    }

    $cache = setting_defaults();
    $rows = sql_select("SELECT settingKey, settingValue FROM system_settings");
    foreach ($rows as $r) {
        // รับเฉพาะ key ที่ระบบรู้จัก (กันค่าแปลกปลอม)
        if (array_key_exists($r['settingKey'], $cache)) {
            $cache[$r['settingKey']] = $r['settingValue'];
        }
    }
    return $cache;
}

// 2. ขอเลขถัดไปจากตัวรัน (ต้องเรียกภายใน Transaction เท่านั้น!)
//    แถวของตัวรันจะถูกล็อกจนกว่าจะ COMMIT ทำให้ 2 คนสมัครพร้อมกันก็ไม่ได้เลขซ้ำ
//    และถ้า Transaction ถูก ROLLBACK เลขจะไม่หาย (ไม่เกิดช่องว่างในเลขที่เอกสาร)
function next_running_number($seq_key)
{
    // สร้างแถวตัวรันถ้ายังไม่มี (ค่าเริ่มต้น 0)
    sql_exec("INSERT IGNORE INTO number_sequences (seqKey, seqValue) VALUES (?, 0)", 's', [$seq_key]);

    // บวก 1 และจำค่าใหม่ไว้ใน LAST_INSERT_ID() ของการเชื่อมต่อนี้
    $ok = sql_exec(
        "UPDATE number_sequences SET seqValue = LAST_INSERT_ID(seqValue + 1) WHERE seqKey = ?",
        's',
        [$seq_key]
    );
    if (!$ok) {
        throw new RuntimeException('running number update failed');
    }

    $rows = sql_select("SELECT LAST_INSERT_ID() AS v");
    $n = (int)($rows[0]['v'] ?? 0);
    if ($n < 1) {
        throw new RuntimeException('running number read failed');
    }
    return $n;
}

// 3. สร้างรหัสสมาชิกใหม่ เช่น MDGC00004 (prefix และจำนวนหลักมาจากหน้าแอดมิน)
function generate_member_code()
{
    $s = get_settings();
    $prefix = strtoupper($s['member_code_prefix']);
    $digits = max(1, (int)$s['member_code_digits']);

    // วนหาเลขที่ยังไม่ถูกใช้ (กันกรณี prefix เปลี่ยนแล้วบังเอิญซ้ำกับรหัสที่เคยสร้างมือ)
    for ($i = 0; $i < 20; $i++) {
        $n    = next_running_number('member_code');
        $code = $prefix . str_pad((string)$n, $digits, '0', STR_PAD_LEFT);
        $dup  = sql_select("SELECT id FROM member_profiles WHERE memberCode = ? LIMIT 1", 's', [$code]);
        if (empty($dup)) {
            return $code;
        }
    }
    throw new RuntimeException('cannot generate member code');
}

// 4. สร้างเลขที่ออเดอร์แบบเรียงต่อเนื่อง สำหรับส่งบัญชี
//    MONTHLY -> SO2612-000001 | YEARLY -> SO26-000001 | NEVER -> SO-000001
function generate_order_no()
{
    $s      = get_settings();
    $prefix = strtoupper($s['order_no_prefix']);
    $digits = max(1, (int)$s['order_no_digits']);
    $reset  = $s['order_no_reset'];

    if ($reset === 'YEARLY') {
        $period = date('y');
    } elseif ($reset === 'NEVER') {
        $period = '';
    } else {
        $period = date('ym'); // ค่าเริ่มต้น: รีเซ็ตทุกเดือน
    }

    // ตัวรันแยกตามงวด เช่น order_2612 (เดือนใหม่จะเริ่มนับ 1 ใหม่เอง)
    $n = next_running_number('order_' . ($period === '' ? 'all' : $period));
    return $prefix . $period . '-' . str_pad((string)$n, $digits, '0', STR_PAD_LEFT);
}

// 5. ตัวช่วยสร้าง id แบบเดียวกับที่ใช้ใน order.php / wallet.php เช่น user-1a2b3c4d5e6f7a8b
function new_id($prefix)
{
    return $prefix . '-' . bin2hex(random_bytes(8));
}

// 6. แคชค่าตั้งค่าเป็นไฟล์ (cache/settings.json) เพื่อให้หน้าที่แค่แสดงฟอร์ม เช่น register.php ไม่ต้องต่อ Database
//    แอดมินกดบันทึกที่หน้าตั้งค่า ระบบจะเขียนแคชใหม่ให้อัตโนมัติ
function settings_cache_path()
{
    return __DIR__ . '/cache/settings.json';
}

function write_settings_cache($settings)
{
    $dir = dirname(settings_cache_path());
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    // เขียนไม่ได้ก็ไม่เป็นไร (ระบบจะกลับไปอ่านจาก Database แทน)
    @file_put_contents(settings_cache_path(), json_encode($settings), LOCK_EX);
}

// คืนค่า Array ถ้ามีแคช หรือ null ถ้ายังไม่มี
function read_settings_cache()
{
    $file = settings_cache_path();
    if (!is_file($file)) {
        return null;
    }
    $data = json_decode((string)@file_get_contents($file), true);
    return is_array($data) ? array_merge(setting_defaults(), $data) : null;
}
?>
