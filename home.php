<?php
require_once __DIR__ . '/connect.php';
require_once __DIR__ . '/cookie_helper.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/template.php';

// 1. ตรวจสอบข้อมูลสมาชิกจาก Cookie (หน้าแรกเข้าชมได้แม้ยังไม่ล็อกอิน แต่ถ้าล็อกอินแล้วจะแสดงชื่อมุมขวาบน)
$me = get_member_cookie();
$lang = function_exists('get_current_lang') ? get_current_lang() : ($_GET['lang'] ?? $_COOKIE['mdg_lang'] ?? 'th');
$t = file_exists(__DIR__ . "/lang/{$lang}.php") ? require __DIR__ . "/lang/{$lang}.php" : [];

// รับค่าค้นหาและหมวดหมู่ (ถ้ามี)
$search_q   = trim($_GET['q'] ?? '');
$category_q = trim($_GET['cat'] ?? '');

// 2. เชื่อมต่อฐานข้อมูลเพื่อดึงหมวดหมู่และรายการสินค้า
sql_connect();

// สร้างตารางหมวดหมู่และสินค้าอัตโนมัติ (หากยังไม่มีในฐานข้อมูล keepbase_bimaneedang)
sql_exec("CREATE TABLE IF NOT EXISTS `shop_categories` (
  `id` VARCHAR(36) NOT NULL,
  `nameTh` VARCHAR(150) NOT NULL,
  `nameEn` VARCHAR(150) NOT NULL,
  `sortOrder` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

sql_exec("CREATE TABLE IF NOT EXISTS `shop_products` (
  `id` VARCHAR(36) NOT NULL,
  `categoryId` VARCHAR(36) NULL,
  `sku` VARCHAR(64) NOT NULL,
  `nameTh` VARCHAR(255) NOT NULL,
  `nameEn` VARCHAR(255) NOT NULL,
  `descriptionTh` TEXT NULL,
  `descriptionEn` TEXT NULL,
  `price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `memberPrice` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `pv` INT NOT NULL DEFAULT 0,
  `stockQty` INT NOT NULL DEFAULT 0,
  `imageUrl` VARCHAR(500) NULL,
  `isActive` TINYINT(1) NOT NULL DEFAULT 1,
  `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  INDEX `idx_prod_cat` (`categoryId`, `isActive`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// ใส่ข้อมูลหมวดหมู่และสินค้าตัวอย่างอัตโนมัติหากตารางยังว่างอยู่ (ช่วยให้เห็นหน้าเว็บสวยงามทันที)
$count_prod = sql_select("SELECT COUNT(*) AS c FROM shop_products");
if ((int)($count_prod[0]['c'] ?? 0) === 0) {
    sql_exec("INSERT IGNORE INTO `shop_categories` (`id`, `nameTh`, `nameEn`, `sortOrder`) VALUES
      ('cat-health', 'สุขภาพและความงาม', 'Health & Beauty', 1),
      ('cat-coffee', 'กาแฟและเครื่องดื่ม', 'Coffee & Drinks', 2),
      ('cat-home', 'ของใช้ในบ้าน', 'Home & Living', 3),
      ('cat-agri', 'สินค้าเกษตร', 'Agriculture', 4)");

    sql_exec("INSERT IGNORE INTO `shop_products` (`id`, `categoryId`, `sku`, `nameTh`, `nameEn`, `price`, `memberPrice`, `pv`, `stockQty`, `imageUrl`) VALUES
      ('prod-001', 'cat-coffee', 'MDG-CF01', 'กาแฟมณีแดง สูตรสมุนไพร 29 ชนิด (1 กล่อง)', 'Maneedang Herbal Coffee 29 Extracts (1 Box)', 390.00, 290.00, 50, 100, ''),
      ('prod-002', 'cat-health', 'MDG-HT01', 'คอลลาเจนพลัส วิตามินซี เข้มข้น', 'Collagen Plus Vitamin C Concentrate', 890.00, 650.00, 120, 85, ''),
      ('prod-003', 'cat-health', 'MDG-SK01', 'เซรั่มบำรุงผิวหน้า มณีแดง โกลด์', 'Maneedang Gold Facial Serum', 1290.00, 890.00, 180, 50, ''),
      ('prod-004', 'cat-home', 'MDG-HM01', 'ยาสีฟันสมุนไพรสูตรเข้มข้น', 'Concentrated Herbal Toothpaste', 195.00, 145.00, 25, 200, '')");
}

// ดึงหมวดหมู่ทั้งหมด
$categories = sql_select("SELECT id, nameTh, nameEn FROM shop_categories ORDER BY sortOrder ASC");

// สร้างเงื่อนไขค้นหาสินค้า
$where_clauses = ["isActive = 1"];
$params = [];
$types  = "";

if ($category_q !== '') {
    $where_clauses[] = "categoryId = ?";
    $params[] = $category_q;
    $types   .= "s";
}

if ($search_q !== '') {
    $where_clauses[] = "(nameTh LIKE ? OR nameEn LIKE ? OR sku LIKE ?)";
    $like_val = "%{$search_q}%";
    $params[] = $like_val;
    $params[] = $like_val;
    $params[] = $like_val;
    $types   .= "sss";
}

$sql_prod = "SELECT id, sku, nameTh, nameEn, price, memberPrice, pv, stockQty, imageUrl
             FROM shop_products
             WHERE " . implode(" AND ", $where_clauses) . "
             ORDER BY createdAt DESC LIMIT 40";

$products = sql_select($sql_prod, $types, $params);

// ปิดการเชื่อมต่อฐานข้อมูลทันที
sql_logout();

// 3. เตรียมส่วนแสดงผลเมนูผู้ใช้มุมขวาบน (ดึงจาก Cookie)
if ($me) {
    $user_nav_html = '<a href="me.php" class="nav-user-pill">👤 ' . htmlspecialchars($me['display_name']) . ' (' . htmlspecialchars($me['member_code']) . ')</a>';
} else {
    $login_txt = htmlspecialchars($t['home_btn_login'] ?? 'Sign In');
    $user_nav_html = '<a href="login.php" class="nav-login-btn">' . $login_txt . '</a>';
}

// 4. สร้างปุ่มหมวดหมู่และรายการการ์ดสินค้า
$category_pills_html = build_category_pills($categories, $category_q, $lang, $t);
$product_grid_html   = build_product_cards($products, $lang, $t, (bool)$me);

// 5. แสดงผลหน้า HTML
echo show_page(
    __DIR__ . '/templates/home.html',
    [
        'user_nav_html'       => $user_nav_html,
        'search_query'        => $search_q,
        'category_pills_html' => $category_pills_html,
        'product_grid_html'   => $product_grid_html,
        'product_count'       => count($products),
    ],
    ['user_nav_html', 'category_pills_html', 'product_grid_html']
);

function build_category_pills($categories, $active_cat, $lang, $t) {
    $all_label = htmlspecialchars($t['home_cat_all'] ?? 'All');
    $active_cls = $active_cat === '' ? 'active' : '';
    $html = '<a href="home.php" class="cat-pill ' . $active_cls . '">' . $all_label . '</a>';

    foreach ($categories as $c) {
        $id   = htmlspecialchars($c['id']);
        $name = htmlspecialchars($lang === 'en' ? $c['nameEn'] : $c['nameTh']);
        $cls  = ($active_cat === $c['id']) ? 'active' : '';
        $html .= '<a href="home.php?cat=' . $id . '" class="cat-pill ' . $cls . '">' . $name . '</a>';
    }
    return $html;
}

function build_product_cards($products, $lang, $t, $is_logged_in) {
    if (empty($products)) {
        $empty_msg = htmlspecialchars($t['home_no_products'] ?? 'No products found.');
        return '<div style="grid-column:1/-1; text-align:center; padding:40px; color:#667085;">' . $empty_msg . '</div>';
    }

    $html = '';
    $member_lbl = htmlspecialchars($t['home_member_price'] ?? 'Member');
    $btn_buy    = htmlspecialchars($t['home_btn_order'] ?? 'Order Now');

    foreach ($products as $p) {
        $id           = htmlspecialchars($p['id']);
        $name         = htmlspecialchars($lang === 'en' ? $p['nameEn'] : $p['nameTh']);
        $sku          = htmlspecialchars($p['sku']);
        $price        = number_format((float)$p['price'], 0);
        $member_price = number_format((float)$p['memberPrice'], 0);
        $pv           = (int)$p['pv'];
        $img_url      = trim($p['imageUrl'] ?? '');

        if ($img_url !== '') {
            $img_box = '<img src="' . htmlspecialchars($img_url) . '" alt="' . $name . '">';
        } else {
            $img_box = '<div class="prod-placeholder">🛍️<span>' . $sku . '</span></div>';
        }

        $html .= '
        <article class="prod-card">
          <div class="prod-thumb">
            ' . $img_box . '
            <span class="pv-badge">+' . $pv . ' PV</span>
          </div>
          <div class="prod-body">
            <small class="prod-sku">' . $sku . '</small>
            <h4 class="prod-title">' . $name . '</h4>
            <div class="prod-prices">
              <span class="price-retail">฿' . $price . '</span>
              <div class="price-member">
                <small>' . $member_lbl . '</small>
                <b>฿' . $member_price . '</b>
              </div>
            </div>
            <a href="order.php?product_id=' . $id . '" class="btn-buy">' . $btn_buy . '</a>
          </div>
        </article>';
    }
    return $html;
}
?>
