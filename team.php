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

// โหลดไฟล์คำแปลภาษาปัจจุบันมาใช้กับข้อความที่สร้างในลูป
$lang = function_exists('get_current_lang') ? get_current_lang() : ($_GET['lang'] ?? $_COOKIE['mdg_lang'] ?? 'th');
$t = file_exists(__DIR__ . "/lang/{$lang}.php") ? require __DIR__ . "/lang/{$lang}.php" : [];

// 2. เช็กว่ากำลังดูผังของใคร (ค่าเริ่มต้นคือดูของตัวเอง หรือคลิกดูลูกทีมต่อได้)
$root_member_id = $_GET['id'] ?? $me['member_id'];

// 3. เชื่อมต่อฐานข้อมูลเฉพาะตอนดึงข้อมูลผังทีม
sql_connect();

// ดึงข้อมูลของคนที่อยู่จุดยอดสุดของผังตอนนี้
$root_rows = sql_select(
    "SELECT m.id, m.memberCode, m.commerceTier, u.displayName 
     FROM member_profiles m 
     INNER JOIN users u ON m.userId = u.id 
     WHERE m.id = ? LIMIT 1",
    "s",
    [$root_member_id]
);

if (empty($root_rows)) {
    $root_member_id = $me['member_id'];
    $root_info = [
        'id'           => $me['member_id'],
        'memberCode'   => $me['member_code'],
        'displayName'  => $me['display_name'],
        'commerceTier' => $me['commerce_tier']
    ];
} else {
    $root_info = $root_rows[0];
}

// ดึงลูกทีมฝั่งซ้าย (LEFT) และฝั่งขวา (RIGHT) ที่ยังแอคทีฟอยู่
$binary_rows = sql_select(
    "SELECT b.side, m.id, m.memberCode, m.commerceTier, u.displayName
     FROM binary_placement_history b
     INNER JOIN member_profiles m ON b.memberId = m.id
     INNER JOIN users u ON m.userId = u.id
     WHERE b.uplineId = ? AND b.effectiveTo IS NULL",
    "s",
    [$root_member_id]
);

$left_member = null;
$right_member = null;
foreach ($binary_rows as $row) {
    if ($row['side'] === 'LEFT') {
        $left_member = $row;
    } elseif ($row['side'] === 'RIGHT') {
        $right_member = $row;
    }
}

// ดึงรายชื่อผู้แนะนำตรงทั้งหมดของเรา (Direct Sponsors)
$sponsor_rows = sql_select(
    "SELECT m.id, m.memberCode, m.commerceTier, m.joinedAt, u.displayName
     FROM member_sponsor_history s
     INNER JOIN member_profiles m ON s.memberId = m.id
     INNER JOIN users u ON m.userId = u.id
     WHERE s.sponsorId = ? AND s.effectiveTo IS NULL
     ORDER BY m.joinedAt DESC",
    "s",
    [$me['member_id']]
);

// ปิดการเชื่อมต่อฐานข้อมูลทันที
sql_logout();

// 4. เตรียมโค้ด HTML ของการ์ดฝั่งซ้าย ฝั่งขวา และตารางผู้แนะนำตรง (ดึงคำแปลจาก $t)
$left_html         = build_node_card($left_member, $t['team_left_side'] ?? 'Left', $t);
$right_html        = build_node_card($right_member, $t['team_right_side'] ?? 'Right', $t);
$sponsor_list_html = build_sponsor_rows($sponsor_rows, $t);

// ปุ่มย้อนกลับไปจุดเริ่มต้น (แสดงเฉพาะตอนคลิกดูลูกทีมชั้นล่าง)
$back_to_me_btn = '';
if ($root_member_id !== $me['member_id']) {
    $btn_text = htmlspecialchars($t['team_back_root'] ?? '↑ Back');
    $back_to_me_btn = '<a href="team.php" class="btn-back-root">' . $btn_text . '</a>';
}

// 5. แสดงผลหน้า HTML (ข้อความหัวข้อทั้งหมดใช้ {{lang_...}} ใน templates/team.html อัตโนมัติ)
echo show_page(
    __DIR__ . '/templates/team.html',
    [
        'my_name'           => $me['display_name'],
        'my_code'           => $me['member_code'],
        'root_name'         => $root_info['displayName'],
        'root_code'         => $root_info['memberCode'],
        'root_tier'         => $root_info['commerceTier'],
        'back_to_me_btn'    => $back_to_me_btn,
        'left_node_card'    => $left_html,
        'right_node_card'   => $right_html,
        'direct_count'      => count($sponsor_rows),
        'sponsor_list_html' => $sponsor_list_html,
    ],
    ['back_to_me_btn', 'left_node_card', 'right_node_card', 'sponsor_list_html']
);

// --- ฟังก์ชันสร้างการ์ดสมาชิกซ้าย/ขวา ---
function build_node_card($member, $side_label, $t) {
    if (!$member) {
        $empty_title = htmlspecialchars($t['team_empty_title'] ?? 'Empty');
        $empty_sub   = htmlspecialchars($t['team_empty_sub'] ?? '');
        return '
        <div class="tree-node empty-node">
            <span class="side-badge">' . htmlspecialchars($side_label) . '</span>
            <div class="node-avatar empty">＋</div>
            <b>' . $empty_title . '</b>
            <small>' . $empty_sub . '</small>
        </div>';
    }
    $id       = htmlspecialchars($member['id']);
    $name     = htmlspecialchars($member['displayName']);
    $code     = htmlspecialchars($member['memberCode']);
    $tier     = htmlspecialchars($member['commerceTier']);
    $view_txt = htmlspecialchars($t['team_view_sub'] ?? '↓');

    return '
    <a href="team.php?id=' . $id . '" class="tree-node active-node">
        <span class="side-badge">' . htmlspecialchars($side_label) . '</span>
        <span class="tier-pill">' . $tier . '</span>
        <div class="node-avatar">👤</div>
        <b>' . $name . '</b>
        <small>' . $code . '</small>
        <span class="view-sub">' . $view_txt . '</span>
    </a>';
}

// --- ฟังก์ชันสร้างแถวรายชื่อผู้แนะนำตรง ---
function build_sponsor_rows($rows, $t) {
    if (empty($rows)) {
        $empty_msg = htmlspecialchars($t['team_no_direct'] ?? '-');
        return '<tr><td colspan="4" style="text-align:center; color:#667085; padding:20px;">' . $empty_msg . '</td></tr>';
    }
    $html = '';
    foreach ($rows as $r) {
        $date = date('d/m/Y', strtotime($r['joinedAt']));
        $html .= '<tr>
            <td><b>' . htmlspecialchars($r['memberCode']) . '</b></td>
            <td>' . htmlspecialchars($r['displayName']) . '</td>
            <td><span class="tier-pill">' . htmlspecialchars($r['commerceTier']) . '</span></td>
            <td>' . $date . '</td>
        </tr>';
    }
    return $html;
}
?>
