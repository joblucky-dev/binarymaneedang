<?php

$current_script = isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : (isset($PHP_SELF) ? $PHP_SELF : '');
if (preg_match("/connect\.php/", $current_script)) {
    die("Access Denied");
}

// ปิดโหมดโยน Exception ของ mysqli (PHP 8.1+ เปิดไว้เป็นค่าเริ่มต้น)
// เพื่อให้ฟังก์ชัน sql_select/sql_exec คืนค่า [] / false เมื่อผิดพลาด แทนที่หน้าเว็บจะ Fatal Error
mysqli_report(MYSQLI_REPORT_OFF);

function sql_connect($host = null, $user = null, $password = null, $db = null)
{
    global $strconnect;

    // 1. ถ้าหน้านี้เคยเชื่อมต่อ Database ไปแล้ว ให้ใช้การเชื่อมต่อเดิมทันที (ไม่ต่อซ้ำ)
    if ($strconnect && is_object($strconnect)) {
        return $strconnect;
    }

    if (file_exists(__DIR__ . '/config.php')) {
        require_once __DIR__ . '/config.php';
    }

    $host     = ($host !== null && $host !== '') ? $host : (defined('DB_HOST') ? DB_HOST : (getenv('MYSQLHOST') ?: 'localhost'));
    $user     = ($user !== null && $user !== '') ? $user : (defined('DB_USER') ? DB_USER : (getenv('MYSQLUSER') ?: 'keepbase_bimaneedang'));
    $password = ($password !== null) ? $password : (defined('DB_PASS') ? DB_PASS : (getenv('MYSQLPASSWORD') ?: ''));
    $db       = ($db !== null && $db !== '') ? $db : (defined('DB_NAME') ? DB_NAME : (getenv('MYSQLDATABASE') ?: 'keepbase_bimaneedang'));
    $port     = defined('DB_PORT') ? (int)DB_PORT : (int)(getenv('MYSQLPORT') ?: 3306);

    if (strpos($host, ':') !== false) {
        list($h, $p) = explode(':', $host, 2);
        $host = $h;
        $port = (int)$p;
    }

    $dbi = @mysqli_connect($host, $user, $password, $db, $port);
    if (!$dbi) {
        error_log('MySQL Connect Error: ' . mysqli_connect_error());
        die('Could not connect to database.');
    }

    mysqli_set_charset($dbi, 'utf8mb4');
    $strconnect = $dbi;
    return $dbi;
}

function sql_logout($id = null)
{
    global $strconnect;
    $conn = $id ?: $strconnect;
    if (!$conn) {
        return false;
    }
    $strconnect = null;
    return @mysqli_close($conn);
}

function sql_query($query, $id = null)
{
    global $strconnect;
    $conn = $id ?: $strconnect;
    if (!$conn) {
        return false;
    }

    $res = @mysqli_query($conn, $query);
    if (!$res) {
        error_log('MySQL Query Error: ' . mysqli_error($conn) . ' | Query: ' . $query);
        return false;
    }
    return $res;
}

function sql_num_rows($res)
{
    if (!$res || !is_object($res)) {
        return 0;
    }
    return mysqli_num_rows($res);
}

function sql_fetch_row(&$res, $nr = 0)
{
    if (!$res || !is_object($res)) {
        return false;
    }
    if ($nr > 0 && mysqli_data_seek($res, $nr) === false) {
        return false;
    }
    return mysqli_fetch_row($res);
}

function sql_fetch_array(&$res, $nr = 0)
{
    if (!$res || !is_object($res)) {
        return false;
    }
    if ($nr > 0 && mysqli_data_seek($res, $nr) === false) {
        return false;
    }
    return mysqli_fetch_array($res, MYSQLI_BOTH);
}

function sql_fetch_object(&$res, $nr = 0)
{
    if (!$res || !is_object($res)) {
        return false;
    }
    if ($nr > 0 && mysqli_data_seek($res, $nr) === false) {
        return false;
    }
    return mysqli_fetch_object($res);
}

function sql_free_result($res)
{
    if (!$res || !is_object($res)) {
        return false;
    }
    mysqli_free_result($res);
    return true;
}

function sql_select($sql, $types = '', $params = [], $id = null)
{
    global $strconnect;
    $conn = $id ?: $strconnect;
    if (!$conn) {
        return [];
    }

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        error_log('MySQL Prepare Error (SELECT): ' . mysqli_error($conn) . ' | SQL: ' . $sql);
        return [];
    }

    if ($types !== '' && !empty($params)) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }

    if (!mysqli_stmt_execute($stmt)) {
        error_log('MySQL Execute Error (SELECT): ' . mysqli_stmt_error($stmt) . ' | SQL: ' . $sql);
        mysqli_stmt_close($stmt);
        return [];
    }

    $result = mysqli_stmt_get_result($stmt);
    if (!$result) {
        mysqli_stmt_close($stmt);
        return [];
    }

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);
    mysqli_stmt_close($stmt);
    return $rows;
}

function sql_exec($sql, $types = '', $params = [], $id = null)
{
    global $strconnect;
    $conn = $id ?: $strconnect;
    if (!$conn) {
        return false;
    }

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        error_log('MySQL Prepare Error (EXEC): ' . mysqli_error($conn) . ' | SQL: ' . $sql);
        return false;
    }

    if ($types !== '' && !empty($params)) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }

    $ok = mysqli_stmt_execute($stmt);
    if (!$ok) {
        error_log('MySQL Execute Error (EXEC): ' . mysqli_stmt_error($stmt) . ' | SQL: ' . $sql);
    }

    mysqli_stmt_close($stmt);
    return $ok;
}

function sql_insert_id($id = null)
{
    global $strconnect;
    $conn = $id ?: $strconnect;
    if (!$conn) {
        return 0;
    }
    return mysqli_insert_id($conn);
}
?>
