<?php
// =====================================================================
// member_helper.php : ตัวช่วยเกี่ยวกับสมาชิก (สิทธิ์แอดมิน, หาตำแหน่งว่างในสายงานไบนารี)
// หมายเหตุ: ต้องเรียก sql_connect() ก่อนใช้ทุกฟังก์ชัน
// =====================================================================

// 1. เช็กว่า user นี้เป็นแอดมินไหม (ดูจากตาราง user_roles ในฐานข้อมูลสดเสมอ ไม่เชื่อ Cookie)
function is_admin_user($user_id)
{
    $rows = sql_select(
        "SELECT r.code FROM user_roles ur
         INNER JOIN roles r ON r.id = ur.roleId
         WHERE ur.userId = ? AND r.code IN ('ADMIN', 'SUPER_ADMIN', 'COMPANY_ADMIN')
         LIMIT 1",
        's',
        [$user_id]
    );
    return !empty($rows);
}

// 2. หาตำแหน่งว่างในสายงานไบนารีของ "ผู้แนะนำ" (ต้องอยู่ใต้สายของผู้แนะนำเท่านั้น)
//    $mode = 'AUTO'   : หาตำแหน่งว่างแรกจากบนลงล่าง ซ้ายก่อนขวา (มาก่อนอยู่ซ้าย มาหลังอยู่ขวา)
//    $mode = 'CHOOSE' : ผู้สมัครเลือกฝั่ง ($side) ของผู้แนะนำเอง แล้วหาตำแหน่งว่างแรกใต้ฝั่งนั้น
//    คืนค่า ['uplineId' => ..., 'side' => 'LEFT'|'RIGHT'] หรือ null ถ้าหาไม่ได้
function find_binary_slot($sponsor_id, $mode, $side = 'LEFT')
{
    // เริ่มค้นหาจากใคร: AUTO เริ่มที่ตัวผู้แนะนำ
    $queue = [$sponsor_id];

    if ($mode === 'CHOOSE') {
        $side = ($side === 'RIGHT') ? 'RIGHT' : 'LEFT';
        $kids = get_binary_children($sponsor_id);

        // ฝั่งที่เลือกยังว่างอยู่ ก็วางตรงนั้นเลย
        if (!isset($kids[$side])) {
            return ['uplineId' => $sponsor_id, 'side' => $side];
        }
        // ฝั่งนั้นมีคนแล้ว ให้ค้นหาต่อใต้คนนั้น (ยังอยู่ในสายของผู้แนะนำ)
        $queue = [$kids[$side]];
    }

    // ค้นทีละชั้น (BFS) กันวนลูปไม่รู้จบด้วยการจำกัดจำนวนคนที่ตรวจ
    $checked = 0;
    while (!empty($queue) && $checked < 20000) {
        $node = array_shift($queue);
        $checked++;

        $kids = get_binary_children($node);

        if (!isset($kids['LEFT'])) {
            return ['uplineId' => $node, 'side' => 'LEFT'];
        }
        if (!isset($kids['RIGHT'])) {
            return ['uplineId' => $node, 'side' => 'RIGHT'];
        }

        // ซ้ายขวาเต็ม ใส่ลูกทั้งสองเข้าคิว (ซ้ายก่อนขวา) แล้วไปตรวจชั้นถัดไป
        $queue[] = $kids['LEFT'];
        $queue[] = $kids['RIGHT'];
    }

    return null;
}

// 3. ดึงลูกปัจจุบันของสมาชิกหนึ่งคน คืนค่าเช่น ['LEFT' => 'member-x', 'RIGHT' => 'member-y']
function get_binary_children($member_id)
{
    $rows = sql_select(
        "SELECT memberId, side FROM binary_placement_history
         WHERE uplineId = ? AND effectiveTo IS NULL",
        's',
        [$member_id]
    );
    $kids = [];
    foreach ($rows as $r) {
        if ($r['side'] === 'LEFT' || $r['side'] === 'RIGHT') {
            $kids[$r['side']] = $r['memberId'];
        }
    }
    return $kids;
}
?>
