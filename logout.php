<?php
// logout.php?role=admin | dept | handler | lunch
// Only the role whose Logout button was pressed signs out. The others (for example the department
// dashboard open in another tab) stay signed in. Without a role, everything signs out.
ini_set('session.gc_maxlifetime', '28800');
session_set_cookie_params(0);
session_start();

$role = (isset($_GET['role']) && is_string($_GET['role'])) ? $_GET['role'] : '';
$was_admin = !empty($_SESSION['admin_logged_in']);

// Where to go afterwards: a fixed list, never a value taken from the URL (no open redirect).
$dest = ($role === 'admin' || ($role === '' && $was_admin)) ? 'login.php' : 'event_login.php';

$keys = [
    'admin'   => ['admin_logged_in'],
    'dept'    => ['dept_logged_in', 'logged_department'],
    'handler' => ['handler_logged_in', 'handler_event'],
    'lunch'   => ['lunch_logged_in', 'lunch_department'],
];
if (isset($keys[$role])) {
    foreach ($keys[$role] as $k) { unset($_SESSION[$k]); }
    unset($_SESSION['lc_role']);
} else {
    $_SESSION = [];
}

// when no role is left, end the session completely
$left = !empty($_SESSION['admin_logged_in']) || !empty($_SESSION['dept_logged_in']) || !empty($_SESSION['handler_logged_in']) || !empty($_SESSION['lunch_logged_in']);
if (!$left) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Location: ' . $dest);
exit;