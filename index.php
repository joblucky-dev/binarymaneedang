<?php
require_once 'cookie_helper.php';

// เช็กจาก Cookie ทันที (ไม่ต้องต่อ Database)
$member = get_member_cookie();

if ($member !== null) {
    header('Location: me.php');
    exit;
}

header('Location: login.php');
exit;
?>
