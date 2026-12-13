<?php
ini_set('session.gc_maxlifetime', '28800');
session_set_cookie_params(0);
session_start();
include 'db_connect.php';

// ---------- columns used by the lunch counter login (safe to repeat) ----------
foreach (['lunch_username' => 'VARCHAR(100) NULL', 'lunch_password' => 'VARCHAR(255) NULL'] as $col => $def) {
    $c = $conn->query("SHOW COLUMNS FROM dept_users LIKE '$col'");
    if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE dept_users ADD COLUMN $col $def"); }
}

// ---------- global site settings ----------
$settings_res = $conn->query("SELECT * FROM site_settings WHERE id=1");
$site_settings = ($settings_res && $settings_res->num_rows > 0) ? $settings_res->fetch_assoc() : [];
$is_reg_active = isset($site_settings['is_registration_active']) ? (int)$site_settings['is_registration_active'] : 0;
$active_dept = isset($site_settings['active_department']) ? trim($site_settings['active_department']) : 'None';

// Roles coexist in one browser (admin tab + department tab + scanner): signing in as one role never signs out another.
// A role ends only when its own Logout button is pressed.

$alert = null;      // ['type' => 'danger|warning', 'icon' => '...', 'title' => '...', 'msg' => '...']
$reopen = '';       // which sign-in window to open again after a failed attempt

if ($_SERVER["REQUEST_METHOD"] == "POST") {

    // simple brake against password guessing (6 failed attempts in 5 minutes)
    $now = time();
    $_SESSION['login_fail'] = array_values(array_filter($_SESSION['login_fail'] ?? [], function ($t) use ($now) { return $t > $now - 300; }));
    $blocked = count($_SESSION['login_fail']) >= 6;
    $wait_min = $blocked ? max(1, (int)ceil((min($_SESSION['login_fail']) + 300 - $now) / 60)) : 0;

    if (isset($_POST['dept_name'])) {                       // ---- 1. DEPARTMENT LOGIN ----
        $dept_name = trim($_POST['dept_name']);
        $username = trim($_POST['username'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $reopen = 'dept:' . $dept_name;
        if ($blocked) {
            $alert = ['type' => 'warning', 'icon' => 'fa-hourglass-half', 'title' => 'Too many attempts', 'msg' => "Please wait about $wait_min minute(s) and try again."];
        } else {
            $row = null;
            if ($username !== '' && $password !== '') {
                $q = $conn->prepare("SELECT id, department_name, password FROM dept_users WHERE department_name=? AND username=?");
                $q->bind_param("ss", $dept_name, $username);
                $q->execute();
                $r = $q->get_result();
                while ($r && ($cand = $r->fetch_assoc())) {
                    $stored = (string)$cand['password'];
                    $info = password_get_info($stored);
                    $okpw = !empty($info['algo']) ? password_verify($password, $stored) : ($stored !== '' && hash_equals($stored, $password));
                    if (!$okpw) continue;
                    $row = $cand;
                    if (empty($info['algo']) || password_needs_rehash($stored, PASSWORD_DEFAULT)) {      // old plain-text password: keep it as a hash from now on
                        try {
                            $c = $conn->query("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dept_users' AND COLUMN_NAME = 'password'");
                            $n = ($c && $c->num_rows > 0) ? (int)$c->fetch_assoc()['n'] : 255;
                            if ($n > 0 && $n < 255) { $conn->query("ALTER TABLE dept_users MODIFY password VARCHAR(255) NULL"); }
                            $hh = password_hash($password, PASSWORD_DEFAULT);
                            $u = $conn->prepare("UPDATE dept_users SET password=? WHERE id=?");
                            $rid = (int)$cand['id'];
                            $u->bind_param("si", $hh, $rid);
                            $u->execute();
                        } catch (Throwable $e) { /* the old value stays; sign-in still works */ }
                    }
                    break;
                }
            }
            if ($row) {
                session_regenerate_id(true);
                $_SESSION['dept_logged_in'] = true;
                $_SESSION['logged_department'] = $row['department_name'];
                header("Location: dashboard.php?role=dept");
                exit;
            }
            $_SESSION['login_fail'][] = $now;
            $alert = ['type' => 'danger', 'icon' => 'fa-exclamation-triangle', 'title' => 'Access denied', 'msg' => 'Invalid credentials for ' . $dept_name . '.'];
        }

    } elseif (isset($_POST['handler_username'])) {          // ---- 2. EVENT HANDLER (SCANNER) LOGIN ----
        $h_user = trim($_POST['handler_username']);
        $h_pass = (string)($_POST['handler_password'] ?? '');
        $reopen = 'handler';
        if ($blocked) {
            $alert = ['type' => 'warning', 'icon' => 'fa-hourglass-half', 'title' => 'Too many attempts', 'msg' => "Please wait about $wait_min minute(s) and try again."];
        } else {
            $event = null;
            if ($h_user !== '' && $h_pass !== '') {
                $q = $conn->prepare("SELECT * FROM event_details WHERE handler_username=? AND handler_password=? LIMIT 1");
                $q->bind_param("ss", $h_user, $h_pass);
                $q->execute();
                $r = $q->get_result();
                $event = ($r && $r->num_rows > 0) ? $r->fetch_assoc() : null;
            }
            if ($event) {
                $event_dept = trim($event['department']);
                // the scanner works only while THIS handler's department is LIVE
                if ($is_reg_active == 1 && strtolower($active_dept) == strtolower($event_dept)) {
                    session_regenerate_id(true);
                        $_SESSION['handler_logged_in'] = true;
                    $_SESSION['handler_event'] = $event['event_name'];
                    header("Location: scanner.php");
                    exit;
                }
                $alert = ['type' => 'warning', 'icon' => 'fa-lock', 'title' => 'Scanner locked', 'msg' => 'Registration is currently OFF for ' . $event_dept . '. You can sign in only while your department is LIVE.'];
            } else {
                $_SESSION['login_fail'][] = $now;
                $alert = ['type' => 'danger', 'icon' => 'fa-shield-alt', 'title' => 'Access denied', 'msg' => 'Invalid event handler credentials.'];
            }
        }

    } elseif (isset($_POST['lunch_username'])) {            // ---- 3. LUNCH COUNTER LOGIN (one department only) ----
        $l_user = trim($_POST['lunch_username']);
        $l_pass = (string)($_POST['lunch_password'] ?? '');
        $reopen = 'lunch';
        if ($blocked) {
            $alert = ['type' => 'warning', 'icon' => 'fa-hourglass-half', 'title' => 'Too many attempts', 'msg' => "Please wait about $wait_min minute(s) and try again."];
        } else {
            $row = null;
            if ($l_user !== '' && $l_pass !== '') {
                $q = $conn->prepare("SELECT department_name, lunch_password FROM dept_users WHERE lunch_username=? AND lunch_password IS NOT NULL AND lunch_password <> '' LIMIT 1");
                $q->bind_param("s", $l_user);
                $q->execute();
                $r = $q->get_result();
                $cand = ($r && $r->num_rows > 0) ? $r->fetch_assoc() : null;
                if ($cand && password_verify($l_pass, $cand['lunch_password'])) { $row = $cand; }
            }
            if ($row) {
                session_regenerate_id(true);
                $_SESSION['lunch_logged_in'] = true;
                $_SESSION['lunch_department'] = $row['department_name'];
                header("Location: lunch_counter.php?role=lunch");
                exit;
            }
            $_SESSION['login_fail'][] = $now;
            $alert = ['type' => 'danger', 'icon' => 'fa-utensils', 'title' => 'Access denied', 'msg' => 'Invalid lunch counter credentials.'];
        }
    }
}

// ---------- departments (from the database) ----------
$accents = [
    ['#2563eb', '#60a5fa'], ['#0f766e', '#2dd4bf'], ['#7c3aed', '#a78bfa'],
    ['#b45309', '#fbbf24'], ['#be123c', '#fb7185'], ['#0369a1', '#38bdf8'],
];
$icons = ['fa-building-columns', 'fa-laptop-code', 'fa-microchip', 'fa-gears', 'fa-robot', 'fa-bolt'];
$departments = [];
$dept_res = $conn->query("SELECT DISTINCT department_name FROM dept_users ORDER BY department_name ASC");
$i = 0;
if ($dept_res && $dept_res->num_rows > 0) {
    $cq = $conn->prepare("SELECT COUNT(*) AS c FROM event_details WHERE LOWER(TRIM(department))=LOWER(TRIM(?))");
    while ($d_row = $dept_res->fetch_assoc()) {
        $d_name = trim($d_row['department_name']);
        $cq->bind_param("s", $d_name);
        $cq->execute();
        $e_count = (int)$cq->get_result()->fetch_assoc()['c'];
        $departments[] = [
            'name' => $d_name, 'count' => $e_count,
            'a1' => $accents[$i % count($accents)][0], 'a2' => $accents[$i % count($accents)][1],
            'icon' => $icons[$i % count($icons)],
            'live' => ($is_reg_active == 1 && strtolower($active_dept) == strtolower($d_name)),
        ];
        $i++;
    }
}
$site_title = !empty($site_settings['site_title']) ? $site_settings['site_title'] : "Igorionz'2K27";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in - <?= htmlspecialchars($site_title) ?></title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link href="assets/css/poppins.css" rel="stylesheet">
    <style>
        :root { --navy: #0a1a33; --navy-2: #102a4c; --teal: #0f766e; --teal-2: #2dd4bf; --ink: #0f172a; --slate: #64748b; --line: #e2e8f0; }
        * { font-family: 'Poppins', sans-serif; box-sizing: border-box; }
        html { scrollbar-width: thin; scrollbar-color: rgba(255,255,255,.25) transparent; }
        body { margin: 0; min-height: 100vh; color: #fff; background: linear-gradient(160deg, #07142a 0%, #0a1a33 45%, #0d2a45 100%); overflow-x: hidden; }

        /* ---- calm animated backdrop ---- */
        .backdrop { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
        .backdrop::before { content: ""; position: absolute; inset: 0; background-image: linear-gradient(rgba(255,255,255,.045) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.045) 1px, transparent 1px); background-size: 52px 52px; -webkit-mask-image: radial-gradient(ellipse at 50% 35%, #000 20%, transparent 75%); mask-image: radial-gradient(ellipse at 50% 35%, #000 20%, transparent 75%); }
        .glow { position: absolute; border-radius: 50%; filter: blur(90px); opacity: .5; animation: drift 18s ease-in-out infinite alternate; }
        .glow.g1 { width: 520px; height: 520px; background: #1d4ed8; top: -160px; left: -120px; }
        .glow.g2 { width: 460px; height: 460px; background: var(--teal); bottom: -140px; right: -100px; animation-delay: -6s; }
        .glow.g3 { width: 300px; height: 300px; background: #6d28d9; top: 45%; left: 60%; opacity: .28; animation-delay: -11s; }
        @keyframes drift { from { transform: translate(0, 0) scale(1); } to { transform: translate(60px, 40px) scale(1.12); } }
        @keyframes fadeUp { from { opacity: 0; transform: translateY(24px); } to { opacity: 1; transform: none; } }
        @keyframes dropIn { from { opacity: 0; transform: translate(-50%, -24px); } to { opacity: 1; transform: translate(-50%, 0); } }
        @keyframes liveDot { 0% { box-shadow: 0 0 0 0 rgba(34,197,94,.65); } 100% { box-shadow: 0 0 0 9px rgba(34,197,94,0); } }
        @keyframes spin { to { transform: rotate(360deg); } }
        @keyframes shake { 0%,100% { transform: translateX(0); } 20%,60% { transform: translateX(-7px); } 40%,80% { transform: translateX(7px); } }
        .rise { opacity: 0; animation: fadeUp .7s cubic-bezier(.2,.8,.2,1) forwards; animation-delay: calc(var(--i, 0) * 90ms); }

        .page { position: relative; z-index: 2; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 56px 16px 40px; }
        .brand { display: inline-flex; align-items: center; gap: 12px; margin-bottom: 18px; }
        .brand .logo { width: 46px; height: 46px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.25rem; background: linear-gradient(135deg, var(--teal) 0%, #1d4ed8 100%); box-shadow: 0 10px 24px rgba(15,118,110,.4); }
        .brand span { font-weight: 600; letter-spacing: .6px; color: #cbd5e1; }
        h1.title { font-weight: 700; font-size: clamp(1.9rem, 4vw, 2.7rem); margin: 0 0 6px; letter-spacing: -.3px; text-align: center; }
        p.sub { color: #94a3b8; text-align: center; margin-bottom: 26px; max-width: 560px; }

        /* ---- the two staff entrances ---- */
        .entrances { display: flex; flex-wrap: wrap; gap: 12px; justify-content: center; margin-bottom: 40px; }
        .entry { display: inline-flex; align-items: center; gap: 10px; padding: 12px 22px; border-radius: 14px; font-weight: 500; font-size: .95rem; color: #e2e8f0; background: rgba(255,255,255,.07); border: 1px solid rgba(255,255,255,.16); backdrop-filter: blur(8px); transition: transform .22s, background .22s, border-color .22s, box-shadow .22s; cursor: pointer; }
        .entry i { width: 30px; height: 30px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; font-size: .9rem; }
        .entry.scan i { background: rgba(59,130,246,.22); color: #93c5fd; }
        .entry.lunch i { background: rgba(45,212,191,.2); color: #5eead4; }
        .entry:hover { transform: translateY(-3px); background: rgba(255,255,255,.12); border-color: rgba(255,255,255,.3); box-shadow: 0 14px 30px rgba(0,0,0,.3); color: #fff; }
        .entry:active { transform: translateY(0) scale(.98); }

        /* ---- department cards ---- */
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; width: 100%; max-width: 1020px; }
        .dept { position: relative; text-align: left; width: 100%; padding: 22px 22px 20px; border-radius: 20px; color: #fff; background: linear-gradient(180deg, rgba(255,255,255,.09) 0%, rgba(255,255,255,.04) 100%); border: 1px solid rgba(255,255,255,.14); backdrop-filter: blur(10px); cursor: pointer; overflow: hidden; transition: transform .28s cubic-bezier(.2,.8,.2,1), box-shadow .28s, border-color .28s; box-shadow: 0 10px 28px rgba(0,0,0,.25); }
        .dept::before { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 4px; background: linear-gradient(90deg, var(--a1), var(--a2)); }
        .dept::after { content: ""; position: absolute; width: 180px; height: 180px; right: -60px; bottom: -80px; border-radius: 50%; background: radial-gradient(circle, var(--a2) 0%, transparent 70%); opacity: .12; transition: opacity .3s, transform .4s; }
        .dept:hover, .dept:focus-visible { transform: translateY(-8px); border-color: rgba(255,255,255,.34); box-shadow: 0 22px 44px rgba(0,0,0,.4), 0 0 0 1px var(--a2) inset; outline: none; }
        .dept:hover::after { opacity: .28; transform: scale(1.25); }
        .dept .top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 18px; }
        .dept .ic { width: 52px; height: 52px; border-radius: 15px; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; background: linear-gradient(135deg, var(--a1), var(--a2)); box-shadow: 0 10px 20px rgba(0,0,0,.28); transition: transform .3s; }
        .dept:hover .ic { transform: rotate(-6deg) scale(1.08); }
        .pill { display: inline-flex; align-items: center; gap: 7px; padding: 5px 11px; border-radius: 999px; font-size: 11px; font-weight: 600; letter-spacing: .6px; }
        .pill.live { background: rgba(34,197,94,.16); color: #86efac; border: 1px solid rgba(34,197,94,.4); }
        .pill.live .dot { width: 8px; height: 8px; border-radius: 50%; background: #22c55e; animation: liveDot 1.5s infinite; }
        .pill.off { background: rgba(148,163,184,.14); color: #cbd5e1; border: 1px solid rgba(148,163,184,.3); }
        .dept h3 { font-size: 1.15rem; font-weight: 700; letter-spacing: .8px; text-transform: uppercase; margin: 0 0 4px; }
        .dept .meta { color: #94a3b8; font-size: .85rem; }
        .dept .go { margin-top: 16px; display: inline-flex; align-items: center; gap: 8px; font-size: .85rem; font-weight: 600; color: var(--a2); }
        .dept .go i { transition: transform .25s; }
        .dept:hover .go i { transform: translateX(6px); }
        .empty { color: #94a3b8; text-align: center; padding: 30px; border: 1px dashed rgba(255,255,255,.2); border-radius: 16px; }
        .foot { margin-top: 40px; color: #64748b; font-size: .8rem; text-align: center; }

        /* ---- toast alert ---- */
        .toast-alert { position: fixed; z-index: 2000; top: 22px; left: 50%; transform: translateX(-50%); width: min(92vw, 520px); display: flex; gap: 14px; align-items: flex-start; padding: 14px 16px; border-radius: 14px; background: #fff; color: var(--ink); box-shadow: 0 18px 40px rgba(0,0,0,.35); border-left: 5px solid var(--c); animation: dropIn .5s cubic-bezier(.2,.8,.2,1) both, shake .45s .5s; }
        .toast-alert.danger { --c: #dc2626; } .toast-alert.warning { --c: #d97706; }
        .toast-alert .ti { width: 38px; height: 38px; flex: none; border-radius: 11px; display: flex; align-items: center; justify-content: center; background: color-mix(in srgb, var(--c) 14%, white); color: var(--c); }
        .toast-alert b { display: block; font-size: .95rem; } .toast-alert span { font-size: .87rem; color: var(--slate); }
        .toast-alert button { margin-left: auto; border: 0; background: none; color: #94a3b8; font-size: 1.1rem; line-height: 1; }

        /* ---- sign-in windows ---- */
        .modal-content { border: 0; border-radius: 22px; overflow: hidden; box-shadow: 0 30px 70px rgba(0,0,0,.45); color: var(--ink); }
        .modal.fade .modal-dialog { transform: translateY(26px) scale(.96); transition: transform .35s cubic-bezier(.2,.8,.2,1), opacity .25s; }
        .modal.show .modal-dialog { transform: none; }
        .m-head { position: relative; padding: 26px 26px 20px; color: #fff; background: linear-gradient(135deg, var(--h1), var(--h2)); }
        .m-head .badge-ic { width: 52px; height: 52px; border-radius: 16px; background: rgba(255,255,255,.18); display: flex; align-items: center; justify-content: center; font-size: 1.35rem; margin-bottom: 12px; }
        .m-head h4 { margin: 0; font-weight: 700; font-size: 1.25rem; }
        .m-head p { margin: 4px 0 0; font-size: .85rem; opacity: .85; }
        .m-head .btn-close { position: absolute; top: 16px; right: 16px; filter: invert(1); opacity: .8; }
        .m-body { padding: 24px 26px 26px; background: #fff; }
        .field { position: relative; margin-bottom: 16px; }
        .field i.lead { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #94a3b8; transition: color .2s; }
        .field input { width: 100%; height: 52px; padding: 0 46px 0 46px; border: 1.5px solid var(--line); border-radius: 14px; font-size: .95rem; background: #f8fafc; transition: border-color .2s, box-shadow .2s, background .2s; }
        .field input:focus { outline: none; background: #fff; border-color: var(--teal-2); box-shadow: 0 0 0 4px rgba(45,212,191,.18); }
        .field input:focus ~ i.lead, .field:focus-within i.lead { color: var(--teal); }
        .field .eye { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); width: 36px; height: 36px; border: 0; background: none; color: #94a3b8; border-radius: 10px; }
        .field .eye:hover { background: #eef2f7; color: var(--ink); }
        .btn-signin { width: 100%; height: 52px; border: 0; border-radius: 14px; color: #fff; font-weight: 600; letter-spacing: .4px; background: linear-gradient(135deg, var(--h1), var(--h2)); box-shadow: 0 12px 24px rgba(15,23,42,.25); transition: transform .2s, box-shadow .2s, filter .2s; }
        .btn-signin:hover { transform: translateY(-2px); filter: brightness(1.08); box-shadow: 0 16px 30px rgba(15,23,42,.32); }
        .btn-signin:active { transform: scale(.98); }
        .btn-signin[disabled] { opacity: .75; pointer-events: none; }
        .btn-signin .sp { display: inline-block; width: 1em; height: 1em; border: 2px solid rgba(255,255,255,.45); border-top-color: #fff; border-radius: 50%; animation: spin .7s linear infinite; vertical-align: -2px; margin-right: 8px; }
        .m-note { margin-top: 14px; font-size: .78rem; color: var(--slate); text-align: center; }
        .t-dept { --h1: #0a1a33; --h2: #1d4ed8; } .t-scan { --h1: #1e3a8a; --h2: #2563eb; } .t-lunch { --h1: #0b3b3a; --h2: #0f766e; }

        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation: none !important; transition: none !important; } .rise { opacity: 1; } }
    </style>
</head>
<body>
<?php if ($alert): ?>
<div class="toast-alert <?= htmlspecialchars($alert['type']) ?>" id="toastAlert" role="alert">
    <div class="ti"><i class="fas <?= htmlspecialchars($alert['icon']) ?>"></i></div>
    <div><b><?= htmlspecialchars($alert['title']) ?></b><span><?= htmlspecialchars($alert['msg']) ?></span></div>
    <button type="button" aria-label="Close" onclick="this.parentNode.remove()">&times;</button>
</div>
<?php endif; ?>

<div class="backdrop"><div class="glow g1"></div><div class="glow g2"></div><div class="glow g3"></div></div>

<main class="page">
    <div class="brand rise" style="--i:0"><div class="logo"><i class="fas fa-crown"></i></div><span><?= htmlspecialchars($site_title) ?></span></div>
    <h1 class="title rise" style="--i:1">Department Portal</h1>
    <p class="sub rise" style="--i:2">Choose your department to manage registrations, or use the dedicated sign-in for the event scanner and the lunch counter.</p>

    <div class="entrances rise" style="--i:3">
        <button type="button" class="entry scan" data-bs-toggle="modal" data-bs-target="#handlerLoginModal"><i class="fas fa-qrcode"></i> Event Scanner Login</button>
        <button type="button" class="entry lunch" data-bs-toggle="modal" data-bs-target="#lunchLoginModal"><i class="fas fa-utensils"></i> Lunch Counter Login</button>
    </div>

    <?php if (count($departments) > 0): ?>
    <div class="grid">
        <?php foreach ($departments as $n => $dept): ?>
        <button type="button" class="dept rise" data-dept="<?= htmlspecialchars($dept['name']) ?>" style="--a1: <?= $dept['a1'] ?>; --a2: <?= $dept['a2'] ?>; --i: <?= 4 + $n ?>;">
            <div class="top">
                <div class="ic"><i class="fas <?= $dept['icon'] ?>"></i></div>
                <?php if ($dept['live']): ?><span class="pill live"><span class="dot"></span> LIVE</span>
                <?php else: ?><span class="pill off"><i class="fas fa-lock"></i> OFF</span><?php endif; ?>
            </div>
            <h3><?= htmlspecialchars($dept['name']) ?></h3>
            <div class="meta"><i class="fas fa-calendar-check me-1"></i> <?= (int)$dept['count'] ?> event<?= $dept['count'] == 1 ? '' : 's' ?></div>
            <div class="go">Sign in <i class="fas fa-arrow-right"></i></div>
        </button>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty rise" style="--i:4"><i class="fas fa-circle-info me-2"></i>No departments yet. The admin creates a department by adding its first event.</div>
    <?php endif; ?>

    <div class="foot rise" style="--i:9">&copy; <?= date('Y') ?> <?= htmlspecialchars($site_title) ?> &middot; Secure staff access</div>
</main>

<!-- 1. DEPARTMENT LOGIN -->
<div class="modal fade" id="deptLoginModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 420px;">
        <div class="modal-content t-dept">
            <div class="m-head">
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                <div class="badge-ic"><i class="fas fa-building-columns"></i></div>
                <h4 id="modalDeptTitle">Department</h4>
                <p>Sign in to manage registrations, events and certificates.</p>
            </div>
            <div class="m-body">
                <form method="POST" action="" class="js-signin" autocomplete="off">
                    <input type="hidden" name="dept_name" id="hiddenDeptName">
                    <div class="field"><i class="fas fa-user lead"></i><input type="text" name="username" id="deptUser" placeholder="Username" required autocomplete="off"></div>
                    <div class="field"><i class="fas fa-lock lead"></i><input type="password" name="password" placeholder="Password" required autocomplete="new-password"><button type="button" class="eye" aria-label="Show password"><i class="fas fa-eye"></i></button></div>
                    <button type="submit" class="btn-signin"><i class="fas fa-right-to-bracket me-2"></i>Sign in</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- 2. EVENT HANDLER (SCANNER) LOGIN -->
<div class="modal fade" id="handlerLoginModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 420px;">
        <div class="modal-content t-scan">
            <div class="m-head">
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                <div class="badge-ic"><i class="fas fa-qrcode"></i></div>
                <h4>Event Scanner</h4>
                <p>For event handlers. Works only while your department is LIVE.</p>
            </div>
            <div class="m-body">
                <form method="POST" action="" class="js-signin" autocomplete="off">
                    <div class="field"><i class="fas fa-user-shield lead"></i><input type="text" name="handler_username" id="handlerUser" placeholder="Scanner username" required autocomplete="off"></div>
                    <div class="field"><i class="fas fa-lock lead"></i><input type="password" name="handler_password" placeholder="Scanner password" required autocomplete="new-password"><button type="button" class="eye" aria-label="Show password"><i class="fas fa-eye"></i></button></div>
                    <button type="submit" class="btn-signin"><i class="fas fa-qrcode me-2"></i>Open scanner</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- 3. LUNCH COUNTER LOGIN -->
<div class="modal fade" id="lunchLoginModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 420px;">
        <div class="modal-content t-lunch">
            <div class="m-head">
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                <div class="badge-ic"><i class="fas fa-utensils"></i></div>
                <h4>Lunch Counter</h4>
                <p>Validates lunch tokens for your own department's students only.</p>
            </div>
            <div class="m-body">
                <form method="POST" action="" class="js-signin" autocomplete="off">
                    <div class="field"><i class="fas fa-user lead"></i><input type="text" name="lunch_username" id="lunchUser" placeholder="Lunch counter username" required autocomplete="off"></div>
                    <div class="field"><i class="fas fa-lock lead"></i><input type="password" name="lunch_password" placeholder="Lunch counter password" required autocomplete="new-password"><button type="button" class="eye" aria-label="Show password"><i class="fas fa-eye"></i></button></div>
                    <button type="submit" class="btn-signin"><i class="fas fa-utensils me-2"></i>Open lunch counter</button>
                    <div class="m-note">The department sets this login in its dashboard (Lunch Counter).</div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    var REOPEN = <?= json_encode($reopen, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var deptModalEl = document.getElementById('deptLoginModal');
    var deptModal = bootstrap.Modal.getOrCreateInstance(deptModalEl);

    function openDept(name) {
        document.getElementById('hiddenDeptName').value = name;
        document.getElementById('modalDeptTitle').textContent = name;
        deptModal.show();
    }
    document.querySelectorAll('.dept').forEach(function (card) {
        card.addEventListener('click', function () { openDept(card.getAttribute('data-dept')); });
    });

    // cursor goes straight to the username box
    [['deptLoginModal', 'deptUser'], ['handlerLoginModal', 'handlerUser'], ['lunchLoginModal', 'lunchUser']].forEach(function (p) {
        document.getElementById(p[0]).addEventListener('shown.bs.modal', function () { document.getElementById(p[1]).focus(); });
    });

    // show / hide password
    document.querySelectorAll('.field .eye').forEach(function (b) {
        b.addEventListener('click', function () {
            var inp = b.parentNode.querySelector('input'), show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            b.innerHTML = '<i class="fas ' + (show ? 'fa-eye-slash' : 'fa-eye') + '"></i>';
        });
    });

    // spinner while signing in (prevents double submits)
    document.querySelectorAll('form.js-signin').forEach(function (f) {
        f.addEventListener('submit', function () {
            var btn = f.querySelector('.btn-signin');
            if (btn) { btn.setAttribute('disabled', 'disabled'); btn.innerHTML = '<span class="sp"></span>Signing in...'; }
        });
    });

    // after a failed attempt, open the same window again
    if (REOPEN) {
        if (REOPEN.indexOf('dept:') === 0) { openDept(REOPEN.slice(5)); }
        else if (REOPEN === 'handler') { bootstrap.Modal.getOrCreateInstance(document.getElementById('handlerLoginModal')).show(); }
        else if (REOPEN === 'lunch') { bootstrap.Modal.getOrCreateInstance(document.getElementById('lunchLoginModal')).show(); }
    }
    var toast = document.getElementById('toastAlert');
    if (toast) { setTimeout(function () { if (toast.parentNode) { toast.style.transition = 'opacity .5s'; toast.style.opacity = '0'; setTimeout(function () { toast.remove(); }, 500); } }, 8000); }
})();
</script>
</body>
</html>