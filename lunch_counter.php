<?php
ini_set('session.gc_maxlifetime', '28800');
session_set_cookie_params(0);
session_start();

$is_post = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']));

// sign out of the lunch-only login
if (isset($_GET['logout'])) {
    foreach (['lunch_logged_in', 'lunch_department', 'lc_role'] as $k) { unset($_SESSION[$k]); }
    header("Location: event_login.php");
    exit;
}

// ---------- who is using this page? (exactly one role at a time) ----------
$flags = ['admin' => !empty($_SESSION['admin_logged_in']), 'dept' => !empty($_SESSION['dept_logged_in']), 'lunch' => !empty($_SESSION['lunch_logged_in'])];
$role = '';
if (!$is_post) {
    $want = (isset($_GET['role']) && is_string($_GET['role'])) ? $_GET['role'] : '';
    $prev = (string)($_SESSION['lc_role'] ?? '');
    if ($want !== '' && !empty($flags[$want])) { $role = $want; }                        // the dashboard says which role is opening the page
    elseif ($want === '' && $prev !== '' && !empty($flags[$prev])) { $role = $prev; }    // keep working in the same role
    else { foreach (['lunch', 'dept', 'admin'] as $r) { if ($flags[$r]) { $role = $r; break; } } }
    if ($role !== '') { $_SESSION['lc_role'] = $role; }
} else {
    $prev = (string)($_SESSION['lc_role'] ?? '');
    if ($prev !== '' && !empty($flags[$prev])) { $role = $prev; }
    else { foreach (['lunch', 'dept', 'admin'] as $r) { if ($flags[$r]) { $role = $r; break; } } }   // same default as opening the page
}
if ($role === '') {
    if ($is_post) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => 'Session expired. Please login again.']); exit; }
    header("Location: event_login.php");
    exit;
}

include 'db_connect.php';
if (!file_exists(__DIR__ . '/validation_lib.php')) { die('validation_lib.php is missing. Upload it next to lunch_counter.php.'); }
require_once __DIR__ . '/validation_lib.php';
vl_boot($conn);
foreach (['lunch_username' => 'VARCHAR(100) NULL', 'lunch_password' => 'VARCHAR(255) NULL'] as $col => $def) {
    $c = $conn->query("SHOW COLUMNS FROM dept_users LIKE '$col'");
    if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE dept_users ADD COLUMN $col $def"); }
}

$is_admin = ($role === 'admin');
$scope_dept = null;                                   // null = every department (admin)
if ($role === 'dept')  { $scope_dept = trim((string)($_SESSION['logged_department'] ?? '')); }
if ($role === 'lunch') { $scope_dept = trim((string)($_SESSION['lunch_department'] ?? '')); }
$who  = $is_admin ? 'Admin' : (($role === 'lunch' ? 'Lunch counter: ' : 'Dept: ') . $scope_dept);
$home = $is_admin ? 'dashboard.php?role=admin' : ($role === 'dept' ? 'dashboard.php?role=dept' : '');

// the events this user may validate lunch for
$scope_events = null;
if ($scope_dept !== null) {
    $scope_events = [];
    $eq = $conn->prepare("SELECT event_name FROM event_details WHERE LOWER(TRIM(department))=LOWER(TRIM(?))");
    $eq->bind_param("s", $scope_dept);
    $eq->execute();
    $er = $eq->get_result();
    if ($er) { while ($e = $er->fetch_assoc()) { $scope_events[] = trim($e['event_name']); } }
}

// ---------- helpers ----------
function lunch_settings($conn) {
    $r = $conn->query("SELECT lunch_enabled, lunch_info FROM site_settings ORDER BY id DESC LIMIT 1");
    $row = ($r && $r->num_rows > 0) ? $r->fetch_assoc() : ['lunch_enabled' => 0, 'lunch_info' => ''];
    return ['enabled' => (int)$row['lunch_enabled'] === 1, 'info' => (string)($row['lunch_info'] ?? ''), 'gap' => vl_min_gap($conn)];
}
// state: notfound | disabled | otherdept | noattend | incomplete | lunchwindow | used | ok
function lunch_state($conn, $serial, $scope_events, $scope_dept) {
    $set = lunch_settings($conn);
    $row = vl_lookup($conn, $serial);
    if (!$row) return ['state' => 'notfound'];
    $out = ['name' => $row['student_name'], 'serial' => $row['serial_number'], 'college' => $row['college'], 'course' => $row['course'], 'used_at' => null, 'used_by' => '', 'dept' => (string)$scope_dept, 'events' => []];
    if (!$set['enabled']) { $out['state'] = 'disabled'; return $out; }
    $map = vl_map($row, vl_log_one($conn, $serial));
    if ($scope_events === null) { $mine = array_keys($map); }
    else {
        $scope = array_flip($scope_events);
        $mine = array_values(array_filter(array_keys($map), function ($ev) use ($scope) { return isset($scope[trim($ev)]); }));
        if (count($mine) === 0) { $out['state'] = 'otherdept'; return $out; }       // not a student of this department
    }
    // already collected? (checked across every registration with the same WhatsApp number, so nobody can get two lunches)
    $u = $conn->prepare("SELECT lunch_redeemed_at, lunch_redeemed_by FROM registrations WHERE whatsapp=? AND lunch_redeemed_at IS NOT NULL ORDER BY lunch_redeemed_at ASC LIMIT 1");
    $wa = $row['whatsapp'];
    $u->bind_param("s", $wa);
    $u->execute();
    $ur = $u->get_result();
    if ($ur && $ur->num_rows > 0) { $x = $ur->fetch_assoc(); $out['state'] = 'used'; $out['used_at'] = $x['lunch_redeemed_at']; $out['used_by'] = $x['lunch_redeemed_by']; return $out; }
    $done = array_values(array_filter($mine, function ($ev) use ($map) { return $map[$ev]['v2'] !== null; }));
    if (count($done) === 0) {
        $started = false;
        foreach ($mine as $ev) { if ($map[$ev]['v1'] !== null) { $started = true; } }
        $out['state'] = $started ? 'incomplete' : 'noattend';
        return $out;
    }
    // the lunch window of the department(s) whose events this student finished
    $depts = array_map(function ($ev) use ($conn) { return vl_event_dept($conn, $ev); }, $done);
    $lw = vl_lunch_window_for($conn, $depts);
    if (!vl_window_ok($lw)) {
        $out['state'] = 'lunchwindow';
        $out['win'] = ['state' => $lw['state'], 'text' => vl_window_text($lw, 'Lunch token')];
        return $out;
    }
    $out['events'] = $done;
    $out['state'] = 'ok';
    return $out;
}
function lunch_stats($conn, $scope_events) {
    $rep = vl_report($conn, $scope_events);
    $elig = [];
    foreach ($rep['rows'] as $r) { if ($r['status'] === 'completed') { $elig[$r['whatsapp']] = true; } }
    $red = []; $recent = [];
    $q = $conn->query("SELECT student_name, serial_number, whatsapp, lunch_redeemed_at, lunch_redeemed_by FROM registrations WHERE lunch_redeemed_at IS NOT NULL ORDER BY lunch_redeemed_at DESC");
    if ($q) {
        while ($x = $q->fetch_assoc()) {
            $red[$x['whatsapp']] = true;
            if (($scope_events === null || isset($elig[$x['whatsapp']])) && count($recent) < 12) { $recent[] = $x; }
        }
    }
    $issued = count(array_intersect_key($elig, $red));
    return ['eligible' => count($elig), 'issued' => $issued, 'remaining' => max(0, count($elig) - $issued), 'recent' => $recent];
}
// lunch-counter logins per department (admin sees all, a department only its own)
function lunch_logins($conn, $is_admin, $scope_dept) {
    $out = [];
    $r = $conn->query("SELECT department_name, lunch_username, (lunch_password IS NOT NULL AND lunch_password <> '') AS has_pw FROM dept_users ORDER BY department_name");
    if ($r) {
        while ($x = $r->fetch_assoc()) {
            $dn = trim($x['department_name']);
            if (!$is_admin && strcasecmp($dn, (string)$scope_dept) !== 0) continue;
            $out[] = ['dept' => $dn, 'username' => (string)$x['lunch_username'], 'set' => ((int)$x['has_pw'] === 1 && (string)$x['lunch_username'] !== '')];
        }
    }
    return $out;
}

// ---------- AJAX ----------
if ($is_post) {
    header('Content-Type: application/json');
    $a = $_POST['action'];
    $serial = trim($_POST['serial'] ?? '');
    $stats = function () use ($conn, $scope_events) { return lunch_stats($conn, $scope_events); };

    if ($a === 'lookup') {
        echo json_encode(['ok' => true, 'r' => lunch_state($conn, $serial, $scope_events, $scope_dept), 'stats' => $stats()]);
        exit;
    }
    if ($a === 'redeem') {
        $st = lunch_state($conn, $serial, $scope_events, $scope_dept);
        if ($st['state'] !== 'ok') { echo json_encode(['ok' => true, 'r' => $st, 'stats' => $stats()]); exit; }
        $u = $conn->prepare("UPDATE registrations SET lunch_redeemed_at=NOW(), lunch_redeemed_by=? WHERE serial_number=? AND lunch_redeemed_at IS NULL");
        $u->bind_param("ss", $who, $serial);
        $u->execute();
        if ($u->affected_rows !== 1) { echo json_encode(['ok' => true, 'r' => lunch_state($conn, $serial, $scope_events, $scope_dept), 'stats' => $stats()]); exit; }
        $st = lunch_state($conn, $serial, $scope_events, $scope_dept);
        $st['state'] = 'issued';
        echo json_encode(['ok' => true, 'r' => $st, 'stats' => $stats()]);
        exit;
    }
    if ($a === 'undo') {
        $st0 = lunch_state($conn, $serial, $scope_events, $scope_dept);
        if (!in_array($st0['state'], ['used', 'ok'], true)) { echo json_encode(['ok' => true, 'r' => $st0, 'stats' => $stats()]); exit; }
        $u = $conn->prepare("UPDATE registrations SET lunch_redeemed_at=NULL, lunch_redeemed_by='' WHERE whatsapp=(SELECT w FROM (SELECT whatsapp w FROM registrations WHERE serial_number=? LIMIT 1) t)");
        $u->bind_param("s", $serial);
        $u->execute();
        echo json_encode(['ok' => true, 'r' => lunch_state($conn, $serial, $scope_events, $scope_dept), 'stats' => $stats()]);
        exit;
    }
    if ($a === 'settings') {
        if (!$is_admin) { echo json_encode(['ok' => false, 'error' => 'Only the admin can change lunch token settings.']); exit; }
        $en = (isset($_POST['enabled']) && $_POST['enabled'] === '1') ? 1 : 0;
        $info = mb_substr(trim($_POST['info'] ?? ''), 0, 500);
        $gap = max(0, min(600, (int)($_POST['gap'] ?? 10)));
        $u = $conn->prepare("UPDATE site_settings SET lunch_enabled=?, lunch_info=?, min_gap_minutes=? ORDER BY id DESC LIMIT 1");
        $u->bind_param("isi", $en, $info, $gap);
        $u->execute();
        echo json_encode(['ok' => true, 'settings' => lunch_settings($conn), 'stats' => $stats()]);
        exit;
    }
    if ($a === 'login_save' || $a === 'login_clear') {
        if ($role === 'lunch') { echo json_encode(['ok' => false, 'error' => 'Not allowed for the lunch counter login.']); exit; }
        $dept = $is_admin ? trim($_POST['dept'] ?? '') : (string)$scope_dept;      // a department can only change its own
        $dq = $conn->prepare("SELECT department_name, lunch_username, lunch_password FROM dept_users WHERE LOWER(TRIM(department_name))=LOWER(TRIM(?)) LIMIT 1");
        $dq->bind_param("s", $dept);
        $dq->execute();
        $dr = $dq->get_result();
        $cur = ($dr && $dr->num_rows > 0) ? $dr->fetch_assoc() : null;
        if (!$cur) { echo json_encode(['ok' => false, 'error' => 'Department not found.']); exit; }
        $dname = $cur['department_name'];
        if ($a === 'login_clear') {
            $u = $conn->prepare("UPDATE dept_users SET lunch_username=NULL, lunch_password=NULL WHERE department_name=?");
            $u->bind_param("s", $dname);
            $u->execute();
            echo json_encode(['ok' => true, 'logins' => lunch_logins($conn, $is_admin, $scope_dept)]);
            exit;
        }
        $user = trim($_POST['username'] ?? '');
        $pass = (string)($_POST['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.-]{3,40}$/', $user)) { echo json_encode(['ok' => false, 'error' => 'Username: 3-40 letters, numbers, dot, dash or underscore.']); exit; }
        $has_old = ((string)$cur['lunch_password'] !== '' && (string)$cur['lunch_username'] === $user);
        if ($pass === '' && !$has_old) { echo json_encode(['ok' => false, 'error' => 'Enter a password (minimum 6 characters).']); exit; }
        if ($pass !== '' && strlen($pass) < 6) { echo json_encode(['ok' => false, 'error' => 'Password must be at least 6 characters.']); exit; }
        $uq = $conn->prepare("SELECT department_name FROM dept_users WHERE lunch_username=? AND department_name<>? LIMIT 1");
        $uq->bind_param("ss", $user, $dname);
        $uq->execute();
        $ur = $uq->get_result();
        if ($ur && $ur->num_rows > 0) { echo json_encode(['ok' => false, 'error' => 'That username is already used by another department.']); exit; }
        if ($pass === '') {
            $u = $conn->prepare("UPDATE dept_users SET lunch_username=? WHERE department_name=?");
            $u->bind_param("ss", $user, $dname);
        } else {
            $hash = password_hash($pass, PASSWORD_DEFAULT);
            $u = $conn->prepare("UPDATE dept_users SET lunch_username=?, lunch_password=? WHERE department_name=?");
            $u->bind_param("sss", $user, $hash, $dname);
        }
        $u->execute();
        echo json_encode(['ok' => true, 'logins' => lunch_logins($conn, $is_admin, $scope_dept)]);
        exit;
    }
    if ($a === 'stats') { echo json_encode(['ok' => true, 'stats' => $stats()]); exit; }
    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit;
}

$set = lunch_settings($conn);
$stats = lunch_stats($conn, $scope_events);
$boot = json_encode(['settings' => $set, 'stats' => $stats, 'isAdmin' => $is_admin, 'role' => $role, 'scope' => (string)$scope_dept, 'who' => $who, 'logins' => lunch_logins($conn, $is_admin, $scope_dept)],
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Lunch Counter</title>
<script src="https://unpkg.com/html5-qrcode"></script>
<link href="assets/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="assets/css/fontawesome.min.css">
<link href="assets/css/poppins.css" rel="stylesheet">
<style>
    :root {
        --navy: #0b2a4a; --navy-2: #123d63; --teal: #0f766e; --teal-2: #14b8a6;
        --ink: #0f172a; --slate: #64748b; --line: #e2e8f0; --bg: #f5f8fc;
        --ok: #15803d; --ok-bg: #effaf3; --warn: #b45309; --warn-bg: #fff8eb; --bad: #b91c1c; --bad-bg: #fef2f2; --info: #0369a1;
    }
    * { box-sizing: border-box; }
    body { background: radial-gradient(1200px 500px at 50% -10%, #e6f0fb 0%, rgba(230,240,251,0) 70%), var(--bg); font-family: 'Poppins', sans-serif; color: var(--ink); padding-bottom: 60px; }

    /* ---- entrance animations ---- */
    @keyframes fadeUp   { from { opacity: 0; transform: translateY(22px); } to { opacity: 1; transform: none; } }
    @keyframes popIn    { 0% { opacity: 0; transform: scale(.88); } 60% { transform: scale(1.04); } 100% { opacity: 1; transform: scale(1); } }
    @keyframes shimmer  { 0% { transform: translateX(-120%); } 100% { transform: translateX(220%); } }
    @keyframes scanMove { 0%, 100% { top: 6%; } 50% { top: 92%; } }
    @keyframes pulseRing{ 0% { box-shadow: 0 0 0 0 rgba(20,184,166,.45); } 100% { box-shadow: 0 0 0 16px rgba(20,184,166,0); } }
    @keyframes tilePulse{ 0% { transform: scale(1); } 40% { transform: scale(1.06); } 100% { transform: scale(1); } }
    @keyframes rowIn    { from { opacity: 0; transform: translateX(-14px); } to { opacity: 1; transform: none; } }
    @keyframes spin     { to { transform: rotate(360deg); } }
    @keyframes tick     { 0% { transform: scale(0) rotate(-30deg); } 70% { transform: scale(1.2) rotate(6deg); } 100% { transform: scale(1) rotate(0); } }
    @keyframes shake    { 0%,100% { transform: translateX(0); } 20%,60% { transform: translateX(-6px); } 40%,80% { transform: translateX(6px); } }
    .animate-in { opacity: 0; animation: fadeUp .65s cubic-bezier(.2,.8,.2,1) forwards; }
    .d1 { animation-delay: .05s; } .d2 { animation-delay: .15s; } .d3 { animation-delay: .25s; } .d4 { animation-delay: .35s; } .d5 { animation-delay: .45s; }

    /* ---- header ---- */
    .head { position: relative; overflow: hidden; background: linear-gradient(120deg, var(--navy) 0%, var(--navy-2) 55%, var(--teal) 100%); color: #fff; border-radius: 18px; padding: 16px 20px; box-shadow: 0 14px 30px rgba(11,42,74,.25); }
    .head::after { content: ""; position: absolute; top: 0; bottom: 0; width: 38%; left: 0; background: linear-gradient(100deg, rgba(255,255,255,0), rgba(255,255,255,.16), rgba(255,255,255,0)); animation: shimmer 5.5s ease-in-out infinite; pointer-events: none; }
    .head h5 { letter-spacing: .3px; }
    .head .badge-icon { width: 38px; height: 38px; border-radius: 12px; background: rgba(255,255,255,.14); display: inline-flex; align-items: center; justify-content: center; margin-right: 10px; animation: pulseRing 2.4s infinite; }
    .head .btn-light { color: var(--navy); }
    .scope-chip { background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.28); border-radius: 999px; padding: 3px 12px; font-weight: 600; font-size: 12px; letter-spacing: .3px; }
    .lg-row { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border-radius: 12px; border: 1px solid var(--line); margin-bottom: 8px; transition: background .2s, transform .2s; animation: rowIn .45s ease both; }
    .lg-row:hover { background: #f8fafc; transform: translateX(3px); }
    .lg-chip { font-size: 11px; font-weight: 600; border-radius: 999px; padding: 3px 10px; }
    .lg-chip.on { background: var(--ok-bg); color: var(--ok); } .lg-chip.off { background: #f1f5f9; color: var(--slate); }

    /* ---- stat tiles ---- */
    .stat { position: relative; text-align: center; border-radius: 16px; padding: 16px 8px 14px; background: #fff; border: 1px solid var(--line); box-shadow: 0 6px 18px rgba(15,23,42,.05); transition: transform .25s, box-shadow .25s; overflow: hidden; }
    .stat:hover { transform: translateY(-4px); box-shadow: 0 14px 28px rgba(15,23,42,.10); }
    .stat::before { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 4px; background: var(--c, var(--navy-2)); }
    .stat i { color: var(--c, var(--navy-2)); font-size: 1.05rem; margin-bottom: 6px; display: block; opacity: .9; }
    .stat b { display: block; font-size: 2rem; line-height: 1.05; color: var(--ink); font-variant-numeric: tabular-nums; }
    .stat span { font-size: 12px; color: var(--slate); font-weight: 500; letter-spacing: .3px; text-transform: uppercase; }
    .stat.pulse { animation: tilePulse .6s ease; }
    .s-blue { --c: #1d4ed8; } .s-green { --c: var(--ok); } .s-amber { --c: #d97706; }

    /* ---- cards ---- */
    .panel-card { background: #fff; border: 1px solid var(--line); border-radius: 18px; box-shadow: 0 8px 24px rgba(15,23,42,.06); padding: 20px; transition: box-shadow .3s; }
    .panel-card:hover { box-shadow: 0 14px 34px rgba(15,23,42,.09); }
    .panel-title { font-weight: 600; color: var(--navy); }
    .form-control, .form-select { border: 1.5px solid var(--line); border-radius: 12px; transition: border-color .2s, box-shadow .2s; }
    .form-control:focus { border-color: var(--teal-2); box-shadow: 0 0 0 .22rem rgba(20,184,166,.18); }
    .input-group .form-control { border-top-left-radius: 12px; border-bottom-left-radius: 12px; }

    /* ---- buttons ---- */
    .btn { transition: transform .18s, box-shadow .18s, background-color .2s; }
    .btn:hover { transform: translateY(-2px); }
    .btn:active { transform: translateY(0) scale(.98); }
    .btn-success { background: linear-gradient(135deg, var(--teal) 0%, #0e8f84 100%); border-color: var(--teal); box-shadow: 0 6px 16px rgba(15,118,110,.28); }
    .btn-success:hover, .btn-success:focus { background: linear-gradient(135deg, #0d6a63 0%, var(--teal) 100%); border-color: #0d6a63; }
    .btn-outline-success { color: var(--teal); border-color: var(--teal); }
    .btn-outline-success:hover { background: var(--teal); border-color: var(--teal); }
    .btn[disabled] { opacity: .65; }
    .btn .spin { display: inline-block; width: 1em; height: 1em; border: 2px solid rgba(255,255,255,.5); border-top-color: #fff; border-radius: 50%; animation: spin .7s linear infinite; vertical-align: -2px; margin-right: 6px; }

    /* ---- switch ---- */
    .form-check-input { cursor: pointer; transition: background-position .2s, background-color .25s, border-color .25s; }
    .form-check-input:checked { background-color: var(--teal); border-color: var(--teal); }
    .form-check-input:focus { box-shadow: 0 0 0 .22rem rgba(20,184,166,.22); border-color: var(--teal-2); }
    #swLabel { transition: color .25s; min-width: 30px; display: inline-block; }

    /* ---- scanner frame ---- */
    .scan-frame { position: relative; border-radius: 18px; overflow: hidden; background: linear-gradient(160deg, var(--navy) 0%, #0a1f36 100%); padding: 10px; box-shadow: inset 0 0 0 2px rgba(20,184,166,.35), 0 10px 24px rgba(11,42,74,.25); min-height: 120px; }
    #reader { width: 100%; border-radius: 12px; overflow: hidden; background: transparent; border: 0 !important; }
    #reader video { border-radius: 12px; }
    .scan-line { position: absolute; left: 7%; right: 7%; height: 3px; top: 6%; border-radius: 3px; background: linear-gradient(90deg, rgba(20,184,166,0), var(--teal-2), rgba(20,184,166,0)); box-shadow: 0 0 16px 2px rgba(20,184,166,.7); animation: scanMove 2.8s ease-in-out infinite; pointer-events: none; }
    .corner { position: absolute; width: 26px; height: 26px; border: 3px solid var(--teal-2); pointer-events: none; }
    .corner.tl { top: 12px; left: 12px; border-right: 0; border-bottom: 0; border-top-left-radius: 8px; }
    .corner.tr { top: 12px; right: 12px; border-left: 0; border-bottom: 0; border-top-right-radius: 8px; }
    .corner.bl { bottom: 12px; left: 12px; border-right: 0; border-top: 0; border-bottom-left-radius: 8px; }
    .corner.br { bottom: 12px; right: 12px; border-left: 0; border-top: 0; border-bottom-right-radius: 8px; }
    .scan-frame.idle .scan-line { display: none; }
    .scan-hint { color: var(--slate); font-size: 12.5px; }

    /* ---- result cards ---- */
    .res { border-radius: 18px; padding: 22px 18px; text-align: center; animation: popIn .45s cubic-bezier(.2,.8,.2,1) both; border: 1.5px solid transparent; }
    .res-icon { width: 62px; height: 62px; border-radius: 50%; margin: 0 auto 10px; display: flex; align-items: center; justify-content: center; font-size: 1.9rem; background: #fff; animation: tick .55s .12s cubic-bezier(.2,.8,.2,1) both; }
    .res-title { font-weight: 700; font-size: 1.15rem; }
    .res-sub { margin-top: 4px; font-size: .92rem; color: var(--slate); }
    .res.ok { background: var(--ok-bg); border-color: #bbe7c9; } .res.ok .res-icon { color: var(--ok); box-shadow: 0 6px 16px rgba(21,128,61,.2); } .res.ok .res-title { color: var(--ok); }
    .res.issued { background: linear-gradient(160deg, #ecfdf5, #d9f6ea); border-color: #86d9b0; } .res.issued .res-icon { color: var(--teal); box-shadow: 0 0 0 0 rgba(15,118,110,.5); animation: tick .55s .12s cubic-bezier(.2,.8,.2,1) both, pulseRing 1.6s .7s 2; } .res.issued .res-title { color: var(--teal); }
    .res.bad { background: var(--bad-bg); border-color: #f5c2c2; animation: popIn .45s both, shake .45s .45s; } .res.bad .res-icon { color: var(--bad); box-shadow: 0 6px 16px rgba(185,28,28,.15); } .res.bad .res-title { color: var(--bad); }
    .res.warn { background: var(--warn-bg); border-color: #f4d9a6; } .res.warn .res-icon { color: var(--warn); box-shadow: 0 6px 16px rgba(180,83,9,.15); } .res.warn .res-title { color: var(--warn); }
    .res.loading { background: #f1f5f9; border-color: var(--line); } .res.loading .res-icon { box-shadow: none; animation: none; }
    .res.loading .res-icon i { animation: spin 1s linear infinite; color: var(--navy-2); }

    /* ---- recent table ---- */
    table { font-size: 13px; }
    .table thead th { color: var(--slate); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .4px; border-bottom: 2px solid var(--line); }
    #recentBody tr { animation: rowIn .45s ease both; }
    #recentBody tr:nth-child(2) { animation-delay: .05s; } #recentBody tr:nth-child(3) { animation-delay: .10s; } #recentBody tr:nth-child(4) { animation-delay: .15s; } #recentBody tr:nth-child(5) { animation-delay: .20s; } #recentBody tr:nth-child(n+6) { animation-delay: .25s; }
    #recentBody tr:hover { background: #f8fafc; }
    #settingsMsg { transition: opacity .3s; }

    @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation: none !important; transition: none !important; } .animate-in { opacity: 1; } }
</style>
</head>
<body>
<div class="container mt-3" style="max-width: 760px;">
    <div class="head d-flex justify-content-between align-items-center mb-3 animate-in d1">
        <h5 class="mb-0 fw-bold d-flex align-items-center"><span class="badge-icon"><i class="fas fa-utensils"></i></span> Lunch Counter</h5>
        <div class="small d-flex align-items-center gap-2 flex-wrap justify-content-end">
            <span class="scope-chip"><i class="fas fa-<?= $scope_dept === null ? 'globe' : 'building' ?> me-1"></i><?= $scope_dept === null ? 'All departments' : htmlspecialchars($scope_dept) . ' only' ?></span>
            <span><i class="fas fa-user-shield me-1"></i><?= htmlspecialchars($who) ?></span>
            <?php if ($home !== ''): ?><a href="<?= htmlspecialchars($home) ?>" class="btn btn-sm btn-light rounded-pill fw-bold">Dashboard</a>
            <?php else: ?><a href="lunch_counter.php?logout=1" class="btn btn-sm btn-light rounded-pill fw-bold"><i class="fas fa-right-from-bracket me-1"></i>Logout</a><?php endif; ?>
        </div>
    </div>

    <div class="row g-2 mb-3 animate-in d2">
        <div class="col-4"><div class="stat s-blue"><i class="fas fa-user-check"></i><b id="stEligible">0</b><span>Eligible</span></div></div>
        <div class="col-4"><div class="stat s-green"><i class="fas fa-utensils"></i><b id="stIssued">0</b><span>Lunch given</span></div></div>
        <div class="col-4"><div class="stat s-amber"><i class="fas fa-hourglass-half"></i><b id="stRemaining">0</b><span>Remaining</span></div></div>
    </div>

    <?php if ($is_admin): ?>
    <div class="panel-card mb-3 animate-in d3">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div><b class="panel-title">Lunch tokens for students</b><div class="small text-muted">When ON, a student sees a lunch token on <code>track.php</code> after the <b>2nd validation</b> of any event.</div></div>
            <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" id="swEnabled" style="transform: scale(1.4);"><label class="form-check-label ms-2 fw-semibold" for="swEnabled" id="swLabel">OFF</label></div>
        </div>
        <textarea id="lunchInfo" class="form-control mt-3" rows="2" placeholder="Shown on the token, e.g. Lunch 12:30 PM - 2:00 PM, Dining Hall"></textarea>
        <div class="d-flex align-items-center gap-2 mt-3 flex-wrap">
            <label class="small fw-semibold mb-0" for="gapMin"><i class="fas fa-hourglass-half me-1 text-success"></i> Minimum wait between 1st and 2nd validation:</label>
            <input type="number" id="gapMin" class="form-control form-control-sm" style="width: 90px;" min="0" max="600" value="10">
            <span class="small text-muted">minutes (0 = no waiting)</span>
        </div>
        <button class="btn btn-success rounded-pill px-4 fw-bold mt-2" id="btnSaveSettings"><i class="fas fa-save me-1"></i> Save</button>
        <span class="small text-muted ms-2" id="settingsMsg"></span>
    </div>
    <?php endif; ?>

    <?php if ($role !== 'lunch'): ?>
    <div class="panel-card mb-3 animate-in d3">
        <b class="panel-title"><i class="fas fa-key me-1"></i> Lunch counter login</b>
        <div class="small text-muted mb-3">Give this login to the person at the lunch counter. They sign in from the Department Portal &rarr; <b>Lunch Counter Login</b> and can validate <b><?= $is_admin ? "only their own department's" : htmlspecialchars($scope_dept) ?></b> students.</div>
        <div id="loginList"></div>
        <div class="row g-2 align-items-end mt-1">
            <?php if ($is_admin): ?><div class="col-md-3"><select id="lgDept" class="form-select form-select-sm"></select></div><?php endif; ?>
            <div class="<?= $is_admin ? 'col-md-3' : 'col-md-5' ?>"><input id="lgUser" class="form-control form-control-sm" placeholder="Username" autocomplete="off"></div>
            <div class="col-md-4"><input id="lgPass" type="password" class="form-control form-control-sm" placeholder="Password (min 6)" autocomplete="new-password"></div>
            <div class="col-md-2 d-grid"><button class="btn btn-success btn-sm fw-bold" id="btnSaveLogin"><i class="fas fa-save me-1"></i>Save</button></div>
        </div>
        <div class="small mt-2" id="lgMsg"></div>
    </div>
    <?php endif; ?>

    <div class="panel-card mb-3 animate-in d4">
        <div id="readerBox">
            <div class="scan-frame idle" id="scanFrame">
                <div id="reader"></div>
                <div class="scan-line"></div>
                <span class="corner tl"></span><span class="corner tr"></span><span class="corner bl"></span><span class="corner br"></span>
            </div>
            <button class="btn btn-outline-success w-100 rounded-pill fw-bold mt-2" id="btnSwitch"><i class="fas fa-sync-alt me-1"></i> Switch camera</button>
            <div class="scan-hint mt-2"><i class="fas fa-info-circle"></i> Scan the student's QR code (the same QR from registration or the lunch token). The camera needs a secure (https) address.</div>
        </div>
        <div class="input-group mt-3">
            <input type="text" id="manualSerial" class="form-control" placeholder="or type the serial number, e.g. IGO-AB12CD" autocomplete="off">
            <button class="btn btn-success fw-bold" id="btnManual"><i class="fas fa-search me-1"></i> Check</button>
        </div>
        <div id="result" class="mt-3"></div>
    </div>

    <div class="panel-card animate-in d5">
        <b class="panel-title">Recent lunch tokens given</b>
        <div class="table-responsive mt-2"><table class="table table-sm mb-0"><thead><tr><th>Student</th><th>Serial</th><th>Time</th><th>By</th></tr></thead><tbody id="recentBody"></tbody></table></div>
    </div>
</div>

<script src="assets/js/jquery-3.7.1.min.js"></script>
<script>
var BOOT = <?= $boot ?>;
var scanner = null, facing = 'environment', busy = false;

function post(data) {
    return $.ajax({ type: 'POST', url: 'lunch_counter.php', data: data, dataType: 'json' });
}
function fmtTime(t) {
    if (!t) return '';
    var d = new Date(String(t).replace(' ', 'T'));
    return isNaN(d) ? t : d.toLocaleString([], { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}
function animateNum($el, to) {
    var from = parseInt($el.text(), 10) || 0;
    if (from === to) { $el.text(to); return; }
    $el.closest('.stat').removeClass('pulse'); void $el[0].offsetWidth; $el.closest('.stat').addClass('pulse');
    if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) { $el.text(to); return; }
    var t0 = null, dur = 750;
    function step(ts) {
        if (t0 === null) t0 = ts;
        var p = Math.min(1, (ts - t0) / dur), e = 1 - Math.pow(1 - p, 3);
        $el.text(Math.round(from + (to - from) * e));
        if (p < 1) requestAnimationFrame(step); else $el.text(to);
    }
    requestAnimationFrame(step);
}
function setStats(s) {
    animateNum($('#stEligible'), s.eligible); animateNum($('#stIssued'), s.issued); animateNum($('#stRemaining'), s.remaining);
    var tb = $('#recentBody').empty();
    if (!s.recent.length) { tb.append($('<tr>').append($('<td colspan="4" class="text-muted text-center py-3">').text('Nothing issued yet.'))); return; }
    s.recent.forEach(function (r) {
        tb.append($('<tr>').append($('<td>').text(r.student_name), $('<td>').text(r.serial_number), $('<td>').text(fmtTime(r.lunch_redeemed_at)), $('<td>').text(r.lunch_redeemed_by)));
    });
}
function setSettings(st) {
    $('#swEnabled').prop('checked', st.enabled); $('#swLabel').text(st.enabled ? 'ON' : 'OFF').toggleClass('text-success', st.enabled);
    if (document.activeElement !== document.getElementById('lunchInfo')) $('#lunchInfo').val(st.info);
    if (document.activeElement !== document.getElementById('gapMin')) $('#gapMin').val(st.gap);
}
function line(cls, icon, title, sub) {
    return $('<div class="res ' + cls + '">').append(
        $('<div class="res-icon">').append($('<i class="fas ' + icon + '">')),
        $('<div class="res-title">').text(title),
        sub ? $('<div class="res-sub">').text(sub) : '');
}
function showLoading() { $('#result').empty().append(line('loading', 'fa-circle-notch', 'Checking...', '')); }
function scanIdle(on) { $('#scanFrame').toggleClass('idle', !!on); }
function showResult(r) {
    var box = $('#result').empty(), serial = r.serial;
    var who = r.name ? (r.name + ' (' + r.serial + ')') : '';
    if (r.state === 'notfound') box.append(line('bad', 'fa-times-circle', 'Not found', 'No registration with that serial number.'));
    else if (r.state === 'otherdept') box.append(line('bad', 'fa-user-slash', 'Not a ' + (BOOT.scope || 'this department') + ' student', who + ' - no registered event of this department. Lunch is validated at their own department counter.'));
    else if (r.state === 'lunchwindow') box.append(line('warn', r.win.state === 'early' ? 'fa-hourglass-half' : 'fa-ban', r.win.text, who + ' - ' + (r.win.state === 'early' ? 'not time for lunch yet.' : 'lunch time is over.')));
    else if (r.state === 'disabled') box.append(line('warn', 'fa-pause-circle', 'Lunch tokens are switched OFF', 'The admin has to switch them ON first.'));
    else if (r.state === 'noattend') box.append(line('bad', 'fa-ban', 'No attendance marked yet', who + ' - not eligible for lunch.'));
    else if (r.state === 'incomplete') box.append(line('warn', 'fa-hourglass-half', '2nd validation pending', who + ' - checked in only. Lunch unlocks after the 2nd validation.'));
    else if (r.state === 'used') {
        var el = line('bad', 'fa-exclamation-triangle', 'Lunch token ALREADY USED', who + ' - collected on ' + fmtTime(r.used_at) + (r.used_by ? ' (' + r.used_by + ')' : ''));
        el.append($('<button class="btn btn-sm btn-outline-secondary rounded-pill mt-2">').text('Undo (given by mistake)').on('click', function () { if (confirm('Undo this lunch token? The student will be able to collect it again.')) post({ action: 'undo', serial: serial }).done(function (x) { setStats(x.stats); showResult(x.r); }); }));
        box.append(el);
    } else if (r.state === 'ok') {
        var ok = line('ok', 'fa-check-circle', 'Eligible - ' + r.name, (r.college || '') + (r.course ? ' | ' + r.course : ''));
        ok.append($('<button class="btn btn-success btn-lg rounded-pill px-5 fw-bold shadow mt-3">').html('<i class="fas fa-utensils me-2"></i>Give lunch').on('click', function () {
            var b = $(this).prop('disabled', true).html('<span class="spin"></span>Giving...');
            post({ action: 'redeem', serial: serial }).done(function (x) { setStats(x.stats); showResult(x.r); }).fail(function () { b.prop('disabled', false); alert('Network problem - try again.'); });
        }));
        box.append(ok);
    } else if (r.state === 'issued') {
        box.append(line('issued', 'fa-utensils', 'Lunch given to ' + r.name, 'Token recorded at ' + fmtTime(r.used_at) + '.'));
    }
    box.append($('<button class="btn btn-outline-success w-100 rounded-pill fw-bold mt-3">').html('<i class="fas fa-qrcode me-1"></i> Scan next').on('click', function () { box.empty(); $('#manualSerial').val(''); startScan(); }));
}
function lookup(serial) {
    serial = String(serial || "").trim(); if (!serial || busy) return; busy = true; scanIdle(true); showLoading();
    post({ action: 'lookup', serial: serial }).done(function (x) { setStats(x.stats); showResult(x.r); }).fail(function (xhr) {
        var m = 'Network problem - try again.'; try { m = JSON.parse(xhr.responseText).error || m; } catch (e) {}
        $('#result').empty().append(line('bad', 'fa-times-circle', m));
    }).always(function () { busy = false; });
}
function startScan() {
    if (typeof Html5Qrcode === 'undefined') return;
    if (!scanner) scanner = new Html5Qrcode('reader');
    scanIdle(false);
    scanner.start({ facingMode: facing }, { fps: 10, qrbox: { width: 240, height: 240 } }, function (txt) {
        scanner.stop().then(function () { lookup(txt); }).catch(function () { lookup(txt); });
    }, function () {}).catch(function () { scanIdle(true); /* camera not available (needs https) - the manual box still works */ });
}
$('#btnSwitch').on('click', function () {
    if (!scanner) return;
    scanner.stop().then(function () { facing = facing === 'environment' ? 'user' : 'environment'; startScan(); }).catch(function () { startScan(); });
});
$('#btnManual').on('click', function () { if (scanner) { try { scanner.stop(); } catch (e) {} } lookup($('#manualSerial').val()); });
$('#manualSerial').on('keydown', function (e) { if (e.key === 'Enter') $('#btnManual').click(); });
$('#swEnabled').on('change', function () { $('#swLabel').text(this.checked ? 'ON' : 'OFF'); });
$('#btnSaveSettings').on('click', function () {
    post({ action: 'settings', enabled: $('#swEnabled').is(':checked') ? '1' : '0', info: $('#lunchInfo').val(), gap: $('#gapMin').val() }).done(function (x) {
        if (!x.ok) { alert(x.error); return; }
        setSettings(x.settings); setStats(x.stats); $('#settingsMsg').text('Saved').css('color', '#1d6b34'); setTimeout(function () { $('#settingsMsg').text(''); }, 2000);
    });
});
function renderLogins(list) {
    var box = $('#loginList').empty();
    if (!box.length) return;
    if (BOOT.isAdmin) { var sel = $('#lgDept').empty(); list.forEach(function (l) { sel.append($('<option>').val(l.dept).text(l.dept)); }); }
    list.forEach(function (l) {
        var row = $('<div class="lg-row">').append(
            $('<div class="fw-semibold flex-grow-1">').text(l.dept),
            $('<span class="lg-chip ' + (l.set ? 'on' : 'off') + '">').text(l.set ? 'Login: ' + l.username : 'No login yet'));
        if (l.set) {
            row.append($('<button class="btn btn-sm btn-outline-secondary rounded-pill py-0">').text('Edit').on('click', function () { if (BOOT.isAdmin) $('#lgDept').val(l.dept); $('#lgUser').val(l.username).focus(); }));
            row.append($('<button class="btn btn-sm btn-outline-danger rounded-pill py-0">').text('Remove').on('click', function () {
                if (!confirm('Remove the lunch counter login of ' + l.dept + '?')) return;
                post({ action: 'login_clear', dept: l.dept }).done(function (x) { if (x.ok) { renderLogins(x.logins); msg('Login removed', true); } else msg(x.error, false); });
            }));
        }
        box.append(row);
    });
}
function msg(t, good) { $('#lgMsg').text(t).css('color', good ? '#15803d' : '#b91c1c'); setTimeout(function () { $('#lgMsg').text(''); }, 3500); }
$('#btnSaveLogin').on('click', function () {
    post({ action: 'login_save', dept: $('#lgDept').val() || '', username: $('#lgUser').val(), password: $('#lgPass').val() }).done(function (x) {
        if (x.ok) { renderLogins(x.logins); $('#lgPass').val(''); msg('Lunch counter login saved', true); } else msg(x.error, false);
    }).fail(function () { msg('Network problem - try again.', false); });
});
setStats(BOOT.stats); setSettings(BOOT.settings); renderLogins(BOOT.logins || []); startScan();
</script>
</body>
</html>