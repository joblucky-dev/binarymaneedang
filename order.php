<?php
session_start();
require_once __DIR__ . '/connect.php';
require_once __DIR__ . '/cookie_helper.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/template.php';
require_once __DIR__ . '/settings_helper.php';   // ตัวออกเลขที่ออเดอร์แบบเรียงต่อเนื่อง

// 1. ตรวจสอบการล็อกอินจาก Cookie (ต้องเป็นสมาชิกเพื่อสั่งซื้อและรับ PV)
$me = get_member_cookie();
if (!$me) {
    header('Location: login.php');
    exit;
}

$lang = function_exists('get_current_lang') ? get_current_lang() : ($_GET['lang'] ?? $_COOKIE['mdg_lang'] ?? 'th');
$t = file_exists(__DIR__ . "/lang/{$lang}.php") ? require __DIR__ . "/lang/{$lang}.php" : [];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// เตรียมตะกร้าสินค้าใน Session (ไม่ยุ่งกับ Database จนกว่าจะกดยืนยันสั่งซื้อ)
if (!isset($_SESSION['mdg_cart']) || !is_array($_SESSION['mdg_cart'])) {
    $_SESSION['mdg_cart'] = [];
}

$alert_html = '';

// 2. จัดการคำสั่งเพิ่ม/ลบสินค้าในตะกร้า (ผ่าน GET หรือ POST)
$action = $_REQUEST['action'] ?? '';
$pid    = trim($_REQUEST['product_id'] ?? '');

if ($action === 'add' && $pid !== '') {
    $qty = max(1, (int)($_REQUEST['qty'] ?? 1));
    $_SESSION['mdg_cart'][$pid] = ($_SESSION['mdg_cart'][$pid] ?? 0) + $qty;
    header('Location: order.php');
    exit;
} elseif (isset($_GET['product_id']) && $action === '') {
    // กรณีกดปุ่ม "สั่งซื้อสินค้า" มาจากหน้า home.php (order.php?product_id=...)
    $pid_get = trim($_GET['product_id']);
    if ($pid_get !== '') {
        $_SESSION['mdg_cart'][$pid_get] = ($_SESSION['mdg_cart'][$pid_get] ?? 0) + 1;
        header('Location: order.php');
        exit;
    }
} elseif ($action === 'remove' && $pid !== '') {
    unset($_SESSION['mdg_cart'][$pid]);
    header('Location: order.php');
    exit;
} elseif ($action === 'clear') {
    $_SESSION['mdg_cart'] = [];
    header('Location: order.php');
    exit;
}

// 3. เชื่อมต่อฐานข้อมูล
sql_connect();

// สร้างตารางคำสั่งซื้ออัตโนมัติ (หากยังไม่มีในฐานข้อมูล keepbase_bimaneedang)
sql_exec("CREATE TABLE IF NOT EXISTS `shop_orders` (
  `id` VARCHAR(36) NOT NULL,
  `orderNo` VARCHAR(32) NOT NULL UNIQUE,
  `memberId` VARCHAR(36) NOT NULL,
  `totalAmount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `totalPv` INT NOT NULL DEFAULT 0,
  `paymentMethod` ENUM('WALLET', 'TRANSFER') NOT NULL DEFAULT 'WALLET',
  `shippingName` VARCHAR(150) NOT NULL,
  `shippingPhone` VARCHAR(50) NOT NULL,
  `shippingAddress` TEXT NOT NULL,
  `status` ENUM('PENDING', 'PAID', 'SHIPPED', 'CANCELLED') NOT NULL DEFAULT 'PENDING',
  `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  INDEX `idx_order_member` (`memberId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

sql_exec("CREATE TABLE IF NOT EXISTS `shop_order_items` (
  `id` VARCHAR(36) NOT NULL,
  `orderId` VARCHAR(36) NOT NULL,
  `productId` VARCHAR(36) NOT NULL,
  `sku` VARCHAR(64) NOT NULL,
  `productName` VARCHAR(255) NOT NULL,
  `unitPrice` DECIMAL(12,2) NOT NULL,
  `unitPv` INT NOT NULL,
  `qty` INT NOT NULL,
  `lineTotal` DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (`id`),
  INDEX `idx_item_order` (`orderId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// อัปเดตจำนวนสินค้าในตะกร้า (ถ้ากดปุ่มอัปเดตจำนวน)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'update_qty') {
    $quantities = $_POST['qty'] ?? [];
    foreach ($quantities as $item_id => $q_val) {
        $q_int = (int)$q_val;
        if ($q_int <= 0) {
            unset($_SESSION['mdg_cart'][$item_id]);
        } else {
            $_SESSION['mdg_cart'][$item_id] = $q_int;
        }
    }
    $alert_html = build_alert('success', $t['order_msg_updated'] ?? 'Cart updated.');
}

// 4. ดึงรายละเอียดสินค้าที่อยู่ในตะกร้าจากฐานข้อมูล
$cart_items   = [];
$total_amount = 0.00;
$total_pv     = 0;

if (!empty($_SESSION['mdg_cart'])) {
    $ids = array_keys($_SESSION['mdg_cart']);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('s', count($ids));

    $prod_rows = sql_select(
        "SELECT id, sku, nameTh, nameEn, memberPrice, pv, stockQty FROM shop_products WHERE id IN ($placeholders) AND isActive = 1",
        $types,
        $ids
    );

    foreach ($prod_rows as $p) {
        $qty = (int)($_SESSION['mdg_cart'][$p['id']] ?? 1);
        $line_total = (float)$p['memberPrice'] * $qty;
        $line_pv    = (int)$p['pv'] * $qty;

        $total_amount += $line_total;
        $total_pv     += $line_pv;

        $cart_items[] = [
            'id'         => $p['id'],
            'sku'        => $p['sku'],
            'name'       => $lang === 'en' ? $p['nameEn'] : $p['nameTh'],
            'price'      => (float)$p['memberPrice'],
            'pv'         => (int)$p['pv'],
            'qty'        => $qty,
            'line_total' => $line_total,
            'line_pv'    => $line_pv,
        ];
    }
}

// 5. ประมวลผลเมื่อกดปุ่ม "ยืนยันการสั่งซื้อ" (Checkout)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'checkout') {
    $csrf      = $_POST['csrf_token'] ?? '';
    $ship_name = trim($_POST['shipping_name'] ?? '');
    $ship_tel  = trim($_POST['shipping_phone'] ?? '');
    $ship_addr = trim($_POST['shipping_address'] ?? '');
    $pay_type  = ($_POST['payment_method'] ?? 'TRANSFER') === 'WALLET' ? 'WALLET' : 'TRANSFER';

    if (!hash_equals($_SESSION['csrf_token'], $csrf)) {
        $alert_html = build_alert('error', $t['order_err_csrf'] ?? 'Session expired.');
    } elseif (empty($cart_items)) {
        $alert_html = build_alert('error', $t['order_err_empty'] ?? 'Your cart is empty.');
    } elseif ($ship_name === '' || $ship_tel === '' || $ship_addr === '') {
        $alert_html = build_alert('error', $t['order_err_shipping'] ?? 'Please fill in shipping address.');
    } else {
        // ทำทุกขั้น (หักเงิน, ออกเลขที่บิล, บันทึกบิล) ใน Transaction เดียว ถ้าพลาดจะยกเลิกทั้งหมด
        sql_query('START TRANSACTION');
        $can_create_order = true;
        $order_status = 'PENDING';

        // หากเลือกชำระด้วยกระเป๋า PURCHASE ให้เช็กและหักยอดเงินทันที
        if ($pay_type === 'WALLET') {
            $w_rows = sql_select(
                "SELECT id, currentBalance FROM member_wallets WHERE memberId = ? AND type = 'PURCHASE' LIMIT 1",
                "s",
                [$me['member_id']]
            );
            $w_bal = !empty($w_rows) ? (float)$w_rows[0]['currentBalance'] : 0.00;
            $w_id  = $w_rows[0]['id'] ?? '';

            if ($w_bal < $total_amount) {
                $can_create_order = false;
                $alert_html = build_alert('error', $t['order_err_wallet_low'] ?? 'Insufficient Purchase Wallet balance.');
            } else {
                $deduct_ok = sql_exec(
                    "UPDATE member_wallets SET currentBalance = currentBalance - ? WHERE id = ? AND currentBalance >= ?",
                    "dsd",
                    [$total_amount, $w_id, $total_amount]
                );
                if ($deduct_ok) {
                    $order_status = 'PAID';
                } else {
                    $can_create_order = false;
                    $alert_html = build_alert('error', $t['order_err_wallet_low'] ?? 'Insufficient Purchase Wallet balance.');
                }
            }
        }

        if ($can_create_order) {
            $order_id = 'ord-' . bin2hex(random_bytes(8));
            $order_ok = false;
            $order_no = '';

            try {
                // เลขที่ออเดอร์ออกจากตัวรันต่อเนื่อง (ตั้งรูปแบบได้ที่หน้าแอดมิน) เช่น SO2612-000001
                $order_no = generate_order_no();

                $order_ok = sql_exec(
                    "INSERT INTO shop_orders (id, orderNo, memberId, totalAmount, totalPv, paymentMethod, shippingName, shippingPhone, shippingAddress, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    "sssdisssss",
                    [$order_id, $order_no, $me['member_id'], $total_amount, $total_pv, $pay_type, $ship_name, $ship_tel, $ship_addr, $order_status]
                );

                foreach ($cart_items as $item) {
                    if (!$order_ok) {
                        break;
                    }
                    $item_row_id = 'oi-' . bin2hex(random_bytes(8));
                    $order_ok = sql_exec(
                        "INSERT INTO shop_order_items (id, orderId, productId, sku, productName, unitPrice, unitPv, qty, lineTotal)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        "sssssdiid",
                        [$item_row_id, $order_id, $item['id'], $item['sku'], $item['name'], $item['price'], $item['pv'], $item['qty'], $item['line_total']]
                    );
                    if ($order_ok && $order_status === 'PAID') {
                        // ตัดสต็อกสินค้าเมื่อชำระเงินแล้ว (ไม่ให้ติดลบ)
                        $order_ok = sql_exec(
                            "UPDATE shop_products SET stockQty = stockQty - ? WHERE id = ? AND stockQty >= ?",
                            "isi",
                            [$item['qty'], $item['id'], $item['qty']]
                        );
                    }
                }
            } catch (Throwable $e) {
                error_log('Order error: ' . $e->getMessage());
                $order_ok = false;
            }

            if ($order_ok) {
                sql_query('COMMIT');

                // ล้างตะกร้าสินค้าและแสดงข้อความสำเร็จ
                $_SESSION['mdg_cart'] = [];
                $cart_items   = [];
                $total_amount = 0.00;
                $total_pv     = 0;

                $success_text = ($t['order_msg_success'] ?? 'Order created!') . ' (' . $order_no . ')';
                $alert_html = build_alert('success', $success_text);
            } else {
                // บันทึกไม่สำเร็จ: ยกเลิกทั้งหมด (เงินที่หักไว้จะถูกคืน และเลขที่บิลไม่ถูกใช้)
                sql_query('ROLLBACK');
                $alert_html = build_alert('error', $t['order_err_system'] ?? 'Could not create the order. Please try again.');
            }
        } else {
            // หักเงินไม่ผ่าน (ยอดไม่พอ) ยกเลิก Transaction ที่เริ่มไว้
            sql_query('ROLLBACK');
        }
    }
}

// 6. ดึงยอดกระเป๋า PURCHASE ล่าสุดเพื่อแสดงให้สมาชิกเห็น และดึงประวัติคำสั่งซื้อล่าสุด 10 รายการ
$wallet_rows = sql_select(
    "SELECT currentBalance FROM member_wallets WHERE memberId = ? AND type = 'PURCHASE' LIMIT 1",
    "s",
    [$me['member_id']]
);
$purchase_wallet_bal = !empty($wallet_rows) ? (float)$wallet_rows[0]['currentBalance'] : 0.00;

$recent_orders = sql_select(
    "SELECT orderNo, totalAmount, totalPv, paymentMethod, status, createdAt
     FROM shop_orders
     WHERE memberId = ?
     ORDER BY createdAt DESC LIMIT 10",
    "s",
    [$me['member_id']]
);

// ปิดการเชื่อมต่อฐานข้อมูลทันที
sql_logout();

// 7. สร้าง HTML ตารางตะกร้าและประวัติคำสั่งซื้อ
$cart_rows_html    = build_cart_rows($cart_items, $t);
$history_rows_html = build_order_history($recent_orders, $t);

echo show_page(
    __DIR__ . '/templates/order.html',
    [
        'csrf_token'          => $_SESSION['csrf_token'],
        'alert_html'          => $alert_html,
        'cart_rows_html'      => $cart_rows_html,
        'total_amount'        => number_format($total_amount, 2),
        'total_pv'            => number_format($total_pv),
        'purchase_wallet_bal' => number_format($purchase_wallet_bal, 2),
        'default_ship_name'   => $me['display_name'],
        'order_history_html'  => $history_rows_html,
    ],
    ['alert_html', 'cart_rows_html', 'order_history_html']
);

function build_alert($type, $msg) {
    $bg = $type === 'success' ? '#ecfdf3' : '#fff0f2';
    $color = $type === 'success' ? '#027a48' : '#b42318';
    return '<div style="padding:12px 16px; border-radius:14px; margin-bottom:16px; background:' . $bg . '; color:' . $color . '; font-size:0.9rem; font-weight:600;">' . htmlspecialchars($msg) . '</div>';
}

function build_cart_rows($items, $t) {
    if (empty($items)) {
        $empty_txt = htmlspecialchars($t['order_cart_empty'] ?? 'Your cart is empty.');
        return '<tr><td colspan="5" style="text-align:center; color:#667085; padding:24px;">' . $empty_txt . '</td></tr>';
    }
    $html = '';
    $del_txt = htmlspecialchars($t['order_btn_remove'] ?? 'Remove');
    foreach ($items as $it) {
        $id    = htmlspecialchars($it['id']);
        $name  = htmlspecialchars($it['name']);
        $sku   = htmlspecialchars($it['sku']);
        $price = number_format($it['price'], 2);
        $sub   = number_format($it['line_total'], 2);
        $qty   = (int)$it['qty'];

        $html .= '<tr>
            <td><b>' . $name . '</b><br><small style="color:#667085;">' . $sku . ' (+' . $it['pv'] . ' PV)</small></td>
            <td>฿' . $price . '</td>
            <td><input type="number" name="qty[' . $id . ']" value="' . $qty . '" min="1" max="99" style="width:62px; padding:6px; border:1px solid #d7dce5; border-radius:8px; text-align:center;"></td>
            <td><b>฿' . $sub . '</b></td>
            <td><a href="order.php?action=remove&product_id=' . $id . '" style="color:#d71920; font-size:0.82rem; font-weight:600;">' . $del_txt . '</a></td>
        </tr>';
    }
    return $html;
}

function build_order_history($rows, $t) {
    if (empty($rows)) {
        $empty_txt = htmlspecialchars($t['order_no_history'] ?? 'No orders yet.');
        return '<tr><td colspan="5" style="text-align:center; color:#667085; padding:20px;">' . $empty_txt . '</td></tr>';
    }
    $html = '';
    foreach ($rows as $r) {
        $date = date('d/m/Y H:i', strtotime($r['createdAt']));
        $no   = htmlspecialchars($r['orderNo']);
        $amt  = number_format((float)$r['totalAmount'], 2);
        $pv   = number_format((int)$r['totalPv']);

        if ($r['status'] === 'PAID' || $r['status'] === 'SHIPPED') {
            $st_label = htmlspecialchars($t['order_status_paid'] ?? $r['status']);
            $st_style = 'background:#ecfdf3; color:#027a48;';
        } else {
            $st_label = htmlspecialchars($t['order_status_pending'] ?? 'Pending');
            $st_style = 'background:#fffaeb; color:#b54708;';
        }

        $html .= '<tr>
            <td><b>' . $no . '</b></td>
            <td>' . $date . '</td>
            <td>฿' . $amt . '</td>
            <td>+' . $pv . ' PV</td>
            <td><span style="padding:3px 10px; border-radius:12px; font-size:0.75rem; font-weight:700; ' . $st_style . '">' . $st_label . '</span></td>
        </tr>';
    }
    return $html;
}
?>
