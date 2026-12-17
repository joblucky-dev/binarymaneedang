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

$lang = function_exists('get_current_lang') ? get_current_lang() : ($_GET['lang'] ?? $_COOKIE['mdg_lang'] ?? 'th');
$t = file_exists(__DIR__ . "/lang/{$lang}.php") ? require __DIR__ . "/lang/{$lang}.php" : [];

// สร้าง CSRF Token ป้องกันการยิงฟอร์มถอนเงินซ้ำหรือจากเว็บอื่น
if (empty($_SESSION)) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$alert_html = '';

// 2. เชื่อมต่อฐานข้อมูล (ใช้โครงสร้างตารางจริง member_wallets: type, currentBalance)
sql_connect();

// สร้างตารางประวัติคำขอถอนเงินอัตโนมัติ (หากยังไม่มีในฐานข้อมูล)
sql_exec("CREATE TABLE IF NOT EXISTS `member_withdrawal_requests` (
  `id` VARCHAR(36) NOT NULL,
  `memberId` VARCHAR(36) NOT NULL,
  `amount` DECIMAL(18,2) NOT NULL,
  `bankName` VARCHAR(100) NOT NULL,
  `accountNumber` VARCHAR(50) NOT NULL,
  `accountName` VARCHAR(150) NOT NULL,
  `status` ENUM('PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
  `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  INDEX `idx_withdraw_member` (`memberId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// 3. หากมีการกดส่งฟอร์มขอถอนเงิน (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf         = $_POST['csrf_token'] ?? '';
    $amount       = (float)($_POST['amount'] ?? 0);
    $bank_name    = trim($_POST['bank_name'] ?? '');
    $account_no   = trim($_POST['account_no'] ?? '');
    $account_name = trim($_POST['account_name'] ?? '');

    // เช็กยอดเงินสดคงเหลือล่าสุดจากตาราง member_wallets (type = 'COMMISSION')
    $check_rows = sql_select(
        "SELECT id, currentBalance FROM member_wallets WHERE memberId = ? AND type = 'COMMISSION' LIMIT 1",
        "s",
        [$me['member_id']]
    );
    $current_commission = !empty($check_rows) ? (float)$check_rows[0]['currentBalance'] : 0.00;
    $wallet_id          = $check_rows[0]['id'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $csrf)) {
        $alert_html = build_alert('error', $t['wallet_err_csrf'] ?? 'Session expired.');
    } elseif ($amount < 100) {
        $alert_html = build_alert('error', $t['wallet_err_min'] ?? 'Minimum withdrawal is 100 THB.');
    } elseif ($amount > $current_commission) {
        $alert_html = build_alert('error', $t['wallet_err_insufficient'] ?? 'Insufficient balance.');
    } elseif ($bank_name === '' || $account_no === '' || $account_name === '') {
        $alert_html = build_alert('error', $t['wallet_err_fields'] ?? 'Please fill in all bank details.');
    } else {
        // หักยอดเงินจากกระเป๋า COMMISSION และบันทึกคำขอถอนเงินใน Transaction เดียว
        sql_query('START TRANSACTION');
        $req_id = 'wd-' . bin2hex(random_bytes(8));
        $ok_deduct = sql_exec(
            "UPDATE member_wallets SET currentBalance = currentBalance - ? WHERE id = ? AND currentBalance >= ?",
            "dsd",
            [$amount, $wallet_id, $amount]
        );

        if ($ok_deduct) {
            $ok_insert = sql_exec(
                "INSERT INTO member_withdrawal_requests (id, memberId, amount, bankName, accountNumber, accountName, status)
                 VALUES (?, ?, ?, ?, ?, ?, 'PENDING')",
                "ssdsss",
                [$req_id, $me['member_id'], $amount, $bank_name, $account_no, $account_name]
            );
            if ($ok_insert) {
                sql_query('COMMIT');
                $alert_html = build_alert('success', $t['wallet_msg_success'] ?? 'Withdrawal request submitted.');
            } else {
                sql_query('ROLLBACK');
                $alert_html = build_alert('error', $t['wallet_err_insufficient'] ?? 'System error. Please try again.');
            }
        } else {
            sql_query('ROLLBACK');
            $alert_html = build_alert('error', $t['wallet_err_insufficient'] ?? 'Insufficient balance.');
        }
    }
}

// 4. ดึงยอดกระเป๋าเงินทั้ง 2 ประเภท (COMMISSION และ PURCHASE)
$wallet_rows = sql_select(
    "SELECT type, currentBalance FROM member_wallets WHERE memberId = ?",
    "s",
    [$me['member_id']]
);

$commission_balance = 0.00;
$purchase_balance   = 0.00;
foreach ($wallet_rows as $w) {
    if ($w['type'] === 'COMMISSION') {
        $commission_balance = (float)$w['currentBalance'];
    } elseif ($w['type'] === 'PURCHASE') {
        $purchase_balance = (float)$w['currentBalance'];
    }
}

// 5. ดึงประวัติการถอนเงินล่าสุด 15 รายการ
$history_rows = sql_select(
    "SELECT amount, bankName, accountNumber, status, createdAt
     FROM member_withdrawal_requests
     WHERE memberId = ?
     ORDER BY createdAt DESC LIMIT 15",
    "s",
    [$me['member_id']]
);

// ปิดการเชื่อมต่อฐานข้อมูลทันที
sql_logout();

// 6. สร้างแถวตารางประวัติการถอนเงิน
$history_html = build_history_rows($history_rows, $t);

// 7. ส่งข้อมูลไปแสดงผลใน templates/wallet.html
echo show_page(
    __DIR__ . '/templates/wallet.html',
    [
        'csrf_token'         => $_SESSION['csrf_token'],
        'alert_html'         => $alert_html,
        'commission_balance' => number_format($commission_balance, 2),
        'purchase_balance'   => number_format($purchase_balance, 2),
        'default_acc_name'   => $me['display_name'],
        'history_rows_html'  => $history_html,
    ],
    ['alert_html', 'history_rows_html']
);

function build_alert($type, $msg) {
    $bg = $type === 'success' ? '#ecfdf3' : '#fff0f2';
    $color = $type === 'success' ? '#027a48' : '#b42318';
    return '<div style="padding:12px 16px; border-radius:14px; margin-bottom:16px; background:' . $bg . '; color:' . $color . '; font-size:0.88rem; font-weight:600;">' . htmlspecialchars($msg) . '</div>';
}

function build_history_rows($rows, $t) {
    if (empty($rows)) {
        $empty_msg = htmlspecialchars($t['wallet_no_history'] ?? 'No withdrawal history');
        return '<tr><td colspan="4" style="text-align:center; color:#667085; padding:20px;">' . $empty_msg . '</td></tr>';
    }
    $html = '';
    foreach ($rows as $r) {
        $date = date('d/m/Y H:i', strtotime($r['createdAt']));
        $amt  = number_format((float)$r['amount'], 2);
        $bank = htmlspecialchars($r['bankName'] . ' (' . $r['accountNumber'] . ')');
        
        if ($r['status'] === 'APPROVED') {
            $status_label = htmlspecialchars($t['wallet_status_approved'] ?? 'Approved');
            $badge_style  = 'background:#ecfdf3; color:#027a48;';
        } elseif ($r['status'] === 'REJECTED') {
            $status_label = htmlspecialchars($t['wallet_status_rejected'] ?? 'Rejected');
            $badge_style  = 'background:#fff0f2; color:#b42318;';
        } else {
            $status_label = htmlspecialchars($t['wallet_status_pending'] ?? 'Pending');
            $badge_style  = 'background:#fffaeb; color:#b54708;';
        }

        $html .= '<tr>
            <td>' . $date . '</td>
            <td>' . $bank . '</td>
            <td><b>฿' . $amt . '</b></td>
            <td><span style="padding:3px 10px; border-radius:12px; font-size:0.75rem; font-weight:700; ' . $badge_style . '">' . $status_label . '</span></td>
        </tr>';
    }
    return $html;
}
?>
