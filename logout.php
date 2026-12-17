<?php
require_once 'cookie_helper.php';

// ลบ Cookie ข้อมูลสมาชิกออก (ไม่ต้องต่อ Database)
clear_member_cookie();

header('Location: login.php');
exit;
?>
