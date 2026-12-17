<?php
// =====================================================================
// approve.php : หน้าอนุมัติสมาชิกใหม่ที่สถานะ PENDING
//   - แอดมิน: เห็นและอนุมัติ/ปฏิเสธได้ทุกคน
//   - ผู้แนะนำตรง: อนุมัติได้เฉพาะคนที่ตัวเองแนะนำ และเฉพาะเมื่อแอดมินเปิดสิทธิ์นี้ไว้
// =====================================================================
session_start();

require_once __DIR__ . '/connect.php';
require_once __DIR__ . '/cookie_helper.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/template.php';
require_once __DIR__ . '/settings_helper.php';
require_once __DIR__ . '/member_helper.php';

// 1. ต้องล็อกอินก่อน (เช็กจาก Cookie ไม่ต่อ Database)
$me = get_member_cookie();
if (!$me) {
    header('Location: login.php');
    exit;
}

$t = get_lang_data();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$alert_html = '';

// 2. ต่อ Database เพื่อเช็กสิทธิ์จริงและดึงรายชื่อ
sql_connect();

$is_admin    = is_admin_user($me['user_id']);
$settings    = get_settings();
$can_approve = $is_admin || $settings['sponsor_can_approve'] === '1';

// 3. เมื่อกดปุ่ม อนุมัติ / ปฏิเสธ
if ($can_approve && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $target_id = trim($_POST['member_id'] ?? '');
    $action    = $_POST['action'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $alert_html = build_alert('error', $t['appr_err_csrf'] ?? 'Session expired.');
    } elseif ($target_id === '' || !in_array($action, ['approve', 'reject'], true)) {
        $alert_html = build_alert('error', $t['appr_err_invalid'] ?? 'Invalid request.');
    } elseif ($action === 'reject' && !$is_admin) {
        // ผู้แนะนำตรงมีสิทธิ์อนุมัติอย่างเดียว ปฏิเสธได้เฉพาะแอดมิน
        $alert_html = build_alert('error', $t['appr_err_no_permission'] ?? 'No permission.');
    } else {
        // หาคนที่จะอนุมัติ ต้องยังเป็น PENDING อยู่
        $target = sql_select(
            "SELECT mp.id, mp.userId FROM member_profiles mp
             INNER JOIN users u ON u.id = mp.userId
             WHERE mp.id = ? AND u.status = 'PENDING' LIMIT 1",
            's',
            [$target_id]
        );

        // ถ้าไม่ใช่แอดมิน ต้องเป็นผู้แนะนำตรงของคนนี้จริงเท่านั้น
        $allowed = !empty($target);
        if ($allowed && !$is_admin) {
            $own = sql_select(
                "SELECT id FROM member_sponsor_history
                 WHERE memberId = ? AND sponsorId = ? AND effectiveTo IS NULL LIMIT 1",
                'ss',
                [$target_id, $me['member_id']]
            );
            $allowed = !empty($own);
        }

        if (!$allowed) {
            $alert_html = build_alert('error', $t['appr_err_not_found'] ?? 'Member not found.');
        } else {
            $new_status = ($action === 'approve') ? 'ACTIVE' : 'DISABLED';

            sql_query('START TRANSACTION');
            $ok1 = sql_exec("UPDATE users SET status = ? WHERE id = ? AND status = 'PENDING'", 'ss', [$new_status, $target[0]['userId']]);
            if ($action === 'approve') {
                $ok2 = sql_exec("UPDATE member_profiles SET approvedAt = NOW(3), approvedById = ? WHERE id = ?", 'ss', [$me['user_id'], $target_id]);
                $ok3 = true;
                $ok4 = true;
            } else {
                // ปฏิเสธสมาชิก PENDING: ปิดตำแหน่งในผังไบนารีและสายผู้แนะนำ เพื่อคืนตำแหน่งว่างให้คนถัดไป
                $ok2 = sql_exec("UPDATE binary_placement_history SET effectiveTo = NOW(3), reason = 'REJECTED' WHERE memberId = ? AND effectiveTo IS NULL", 's', [$target_id]);
                $ok3 = sql_exec("UPDATE member_sponsor_history SET effectiveTo = NOW(3), reason = 'REJECTED' WHERE memberId = ? AND effectiveTo IS NULL", 's', [$target_id]);
                $ok4 = true;
            }

            if ($ok1 && $ok2 && $ok3 && $ok4) {
                sql_query('COMMIT');
                $key = ($action === 'approve') ? 'appr_msg_approved' : 'appr_msg_rejected';
                $alert_html = build_alert('success', $t[$key] ?? 'Done.');
            } else {
                sql_query('ROLLBACK');
                $alert_html = build_alert('error', $t['appr_err_system'] ?? 'System error.');
            }
        }
    }
}

// 4. ดึงรายชื่อที่รออนุมัติ (แอดมินเห็นทั้งหมด / ผู้แนะนำเห็นเฉพาะคนของตัวเอง)
$pending_rows = [];
if ($can_approve) {
    if ($is_admin) {
        $pending_rows = sql_select(
            "SELECT mp.id AS member_id, mp.memberCode, u.displayName, u.phone, u.createdAt
             FROM users u INNER JOIN member_profiles mp ON mp.userId = u.id
             WHERE u.status = 'PENDING' ORDER BY u.createdAt ASC LIMIT 200"
        );
    } else {
        $pending_rows = sql_select(
            "SELECT mp.id AS member_id, mp.memberCode, u.displayName, u.phone, u.createdAt
             FROM users u
             INNER JOIN member_profiles mp ON mp.userId = u.id
             INNER JOIN member_sponsor_history sh ON sh.memberId = mp.id AND sh.effectiveTo IS NULL AND sh.sponsorId = ?
             WHERE u.status = 'PENDING' ORDER BY u.createdAt ASC LIMIT 200",
            's',
            [$me['member_id']]
        );
    }
}

sql_logout();   // เสร็จงานกับ Database แล้ว ปิดทันที

// 5. แสดงหน้าเว็บ
echo show_page(__DIR__ . '/templates/approve.html', [
    'alert_html'    => $alert_html,
    'rows_html'     => build_pending_rows($pending_rows, $t, $is_admin, $_SESSION['csrf_token']),
    'disabled_class' => $can_approve ? 'is-hidden' : '',    // แสดงข้อความ "ปิดใช้งาน" เมื่อไม่มีสิทธิ์
    'list_class'     => $can_approve ? '' : 'is-hidden',
    'lang_switcher' => get_language_links(get_current_lang()),
], ['alert_html', 'rows_html', 'lang_switcher']);


// ---------------------------------------------------------------------
// ฟังก์ชันช่วย
// ---------------------------------------------------------------------
function build_alert($type, $msg)
{
    $bg = ($type === 'success') ? '#ecfdf3' : '#fff0f2';
    $fg = ($type === 'success') ? '#067647' : '#b42318';
    return '<div style="padding:12px 16px;border-radius:12px;margin-bottom:16px;background:' . $bg . ';color:' . $fg . ';font-size:0.9rem;">'
         . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div>';
}

// ซ่อนเบอร์โทรบางส่วน (ผู้แนะนำเห็นแค่ 4 ตัวท้าย แอดมินเห็นครบ)
function mask_phone($phone, $show_all)
{
    $phone = (string)$phone;
    if ($show_all || strlen($phone) <= 4) {
        return $phone;
    }
    return str_repeat('•', strlen($phone) - 4) . substr($phone, -4);
}

function build_pending_rows($rows, $t, $is_admin, $csrf)
{
    if (empty($rows)) {
        return '<tr><td colspan="5" style="text-align:center;color:#667085;padding:24px;">'
             . htmlspecialchars($t['appr_empty'] ?? 'No pending members.', ENT_QUOTES, 'UTF-8') . '</td></tr>';
    }

    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $html = '';
    foreach ($rows as $r) {
        $btn_reject = '';
        if ($is_admin) {
            $btn_reject = '<button type="submit" name="action" value="reject" class="btn-small btn-gray"'
                . ' onclick="return confirm(\'' . $h($t['appr_confirm_reject'] ?? 'Reject?') . '\')">'
                . $h($t['appr_btn_reject'] ?? 'Reject') . '</button>';
        }
        $html .= '<tr>'
            . '<td>' . $h($r['memberCode']) . '</td>'
            . '<td>' . $h($r['displayName']) . '</td>'
            . '<td>' . $h(mask_phone($r['phone'], $is_admin)) . '</td>'
            . '<td>' . $h(date('d/m/Y H:i', strtotime($r['createdAt']))) . '</td>'
            . '<td><form method="POST" action="approve.php" style="display:flex;gap:6px;margin:0;">'
            . '<input type="hidden" name="csrf_token" value="' . $h($csrf) . '">'
            . '<input type="hidden" name="member_id" value="' . $h($r['member_id']) . '">'
            . '<button type="submit" name="action" value="approve" class="btn-small btn-red">' . $h($t['appr_btn_approve'] ?? 'Approve') . '</button>'
            . $btn_reject
            . '</form></td>'
            . '</tr>';
    }
    return $html;
}
?>
