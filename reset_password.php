<?php
// reset_password.php - change the admin password, or reset it with a code sent by email
error_reporting(E_ALL);
ini_set('display_errors', 0);

session_set_cookie_params(0);
session_start();
include 'db_connect.php';

$title = isset($site_title) && $site_title !== '' ? $site_title : "Igorionz'2K27";

// ---------- helpers ----------
function rp_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

// a password hash is 60+ characters: make sure the column can hold it
function rp_widen_password_column($conn) {
    $r = $conn->query("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_users' AND COLUMN_NAME = 'password'");
    $n = ($r && $r->num_rows > 0) ? (int)$r->fetch_assoc()['n'] : 255;
    if ($n > 0 && $n < 255) { $conn->query("ALTER TABLE admin_users MODIFY password VARCHAR(255) NOT NULL"); }
}
// works for old plain-text passwords and for new hashed ones
function rp_password_matches($stored, $plain) {
    $stored = (string)$stored;
    if ($stored === '' || $plain === '') return false;
    $info = password_get_info($stored);
    return !empty($info['algo']) ? password_verify($plain, $stored) : hash_equals($stored, $plain);
}
function rp_mask_email($e) {
    $e = (string)$e;
    if (strpos($e, '@') === false) return '***';
    list($u, $d) = explode('@', $e, 2);
    $dp = explode('.', $d, 2);
    return substr($u, 0, 2) . str_repeat('*', max(2, strlen($u) - 2)) . '@' . substr($dp[0], 0, 1) . '***' . (isset($dp[1]) ? '.' . $dp[1] : '');
}
// returns an error text, or '' when the new password is acceptable
function rp_check_new($new, $confirm, $username) {
    if ($new !== $confirm) return 'The two new passwords do not match.';
    if (strlen($new) < 8) return 'The new password must be at least 8 characters.';
    if (strlen($new) > 72) return 'The new password is too long (maximum 72 characters).';
    if (strcasecmp($new, $username) === 0) return 'The password cannot be the same as the username.';
    if (!preg_match('/[A-Za-z]/', $new) || !preg_match('/[0-9]/', $new)) return 'Use at least one letter and one number.';
    return '';
}
function rp_throttled($key, $max, $window) {
    $now = time();
    $_SESSION[$key] = array_values(array_filter($_SESSION[$key] ?? [], function ($t) use ($now, $window) { return $t > $now - $window; }));
    return count($_SESSION[$key]) >= $max;
}
function rp_hit($key) { $_SESSION[$key][] = time(); }

$conn->query("CREATE TABLE IF NOT EXISTS password_resets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    attempts TINYINT NOT NULL DEFAULT 0,
    used TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pr_user (username)
) DEFAULT CHARSET=utf8mb4");

if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(24)); }
$csrf = $_SESSION['csrf'];

$alert = null;               // ['type' => 'danger|warning|success', 'icon', 'title', 'msg']
$view = 'change';            // change | forgot1 | forgot2 | done
$done_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $view = ($action === 'send_code' || $action === 'reset') ? 'forgot1' : 'change';

    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $alert = ['type' => 'danger', 'icon' => 'fa-shield-alt', 'title' => 'Page expired', 'msg' => 'Please try again.'];

    } elseif ($action === 'change') {
        // ------------------------------------------------ change password (current password known)
        if (rp_throttled('rp_fail', 6, 300)) {
            $alert = ['type' => 'warning', 'icon' => 'fa-hourglass-half', 'title' => 'Too many attempts', 'msg' => 'Please wait a few minutes and try again.'];
        } else {
            $username = trim((string)($_POST['username'] ?? ''));
            $current = (string)($_POST['current'] ?? '');
            $new = (string)($_POST['new'] ?? '');
            $confirm = (string)($_POST['confirm'] ?? '');
            $row = null;
            if ($username !== '' && $current !== '') {
                $q = $conn->prepare("SELECT id, password FROM admin_users WHERE username=?");
                $q->bind_param("s", $username);
                $q->execute();
                $r = $q->get_result();
                while ($r && ($x = $r->fetch_assoc())) { if (rp_password_matches($x['password'], $current)) { $row = $x; break; } }
            }
            if (!$row) {
                rp_hit('rp_fail');
                $alert = ['type' => 'danger', 'icon' => 'fa-shield-alt', 'title' => 'Not changed', 'msg' => 'The username or the current password is incorrect.'];
            } elseif (($err = rp_check_new($new, $confirm, $username)) !== '') {
                $alert = ['type' => 'danger', 'icon' => 'fa-key', 'title' => 'Choose another password', 'msg' => $err];
            } elseif (hash_equals($current, $new)) {
                $alert = ['type' => 'danger', 'icon' => 'fa-key', 'title' => 'Choose another password', 'msg' => 'The new password must be different from the current one.'];
            } else {
                rp_widen_password_column($conn);
                $hash = password_hash($new, PASSWORD_DEFAULT);
                $u = $conn->prepare("UPDATE admin_users SET password=? WHERE id=?");
                $id = (int)$row['id'];
                $u->bind_param("si", $hash, $id);
                $u->execute();
                $_SESSION['rp_fail'] = [];
                $view = 'done'; $done_msg = 'Your password was changed. Sign in with the new password.';
            }
        }

    } elseif ($action === 'send_code') {
        // ------------------------------------------------ forgot password, step 1: email a 6-digit code
        $username = trim((string)($_POST['username'] ?? ''));
        $set = $conn->query("SELECT admin_email FROM site_settings ORDER BY id DESC LIMIT 1");
        $admin_email = ($set && $set->num_rows > 0) ? trim((string)$set->fetch_assoc()['admin_email']) : '';
        if (rp_throttled('rp_send', 3, 900)) {
            $alert = ['type' => 'warning', 'icon' => 'fa-hourglass-half', 'title' => 'Too many requests', 'msg' => 'A code can be requested 3 times in 15 minutes. Please wait and try again.'];
        } elseif ($username === '') {
            $alert = ['type' => 'danger', 'icon' => 'fa-user', 'title' => 'Username needed', 'msg' => 'Enter your admin username.'];
        } elseif ($admin_email === '' || !filter_var($admin_email, FILTER_VALIDATE_EMAIL)) {
            $alert = ['type' => 'warning', 'icon' => 'fa-envelope', 'title' => 'No recovery email', 'msg' => 'No admin email is set on this site, so a code cannot be sent. Ask the site owner to set it.'];
        } else {
            rp_hit('rp_send');
            $q = $conn->prepare("SELECT id FROM admin_users WHERE username=? LIMIT 1");
            $q->bind_param("s", $username);
            $q->execute();
            $exists = (bool)($q->get_result()->num_rows > 0);
            $sent_ok = true;
            if ($exists) {
                $cq = $conn->prepare("SELECT COUNT(*) AS c FROM password_resets WHERE username=? AND created_at > (NOW() - INTERVAL 1 HOUR)");
                $cq->bind_param("s", $username);
                $cq->execute();
                if ((int)$cq->get_result()->fetch_assoc()['c'] < 3) {
                    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                    $ch = password_hash($code, PASSWORD_DEFAULT);
                    $ins = $conn->prepare("INSERT INTO password_resets (username, code_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))");
                    $ins->bind_param("ss", $username, $ch);
                    $ins->execute();
                    $rid = (int)$conn->insert_id;
                    $body = "<div style='font-family:Arial,sans-serif;max-width:480px;margin:auto;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden'>"
                          . "<div style='background:#0a1a33;color:#fff;padding:18px 22px;font-size:18px;font-weight:bold'>" . rp_h($title) . " - password reset</div>"
                          . "<div style='padding:22px;color:#0f172a'><p style='margin-top:0'>Use this code to reset the admin password:</p>"
                          . "<div style='font-size:34px;letter-spacing:8px;font-weight:bold;text-align:center;background:#f1f5f9;border-radius:12px;padding:14px'>" . $code . "</div>"
                          . "<p style='color:#64748b;font-size:13px'>The code works for 15 minutes and only once. If you did not ask for it, ignore this email - your password is unchanged.</p></div></div>";
                    if (!file_exists(__DIR__ . '/mail_helper.php')) { $sent_ok = false; }
                    else {
                        require_once __DIR__ . '/mail_helper.php';
                        $sent_ok = function_exists('sendAppMail') ? (bool)sendAppMail($admin_email, 'Admin', $title . ' - password reset code', $body, $title) : false;
                    }
                    if (!$sent_ok) { $d = $conn->prepare("DELETE FROM password_resets WHERE id=?"); $d->bind_param("i", $rid); $d->execute(); }
                }
            }
            if (!$sent_ok) {
                $alert = ['type' => 'danger', 'icon' => 'fa-envelope', 'title' => 'Email not sent', 'msg' => 'The email could not be sent right now. Check the mail settings and try again.'];
            } else {
                // the same answer whether or not the username exists
                $_SESSION['rp_user'] = $username;
                $_SESSION['rp_mail'] = rp_mask_email($admin_email);
                $view = 'forgot2';
                $alert = ['type' => 'success', 'icon' => 'fa-paper-plane', 'title' => 'Check your email', 'msg' => 'If this account exists, a 6-digit code was sent to ' . $_SESSION['rp_mail'] . '. It works for 15 minutes.'];
            }
        }

    } elseif ($action === 'reset') {
        // ------------------------------------------------ forgot password, step 2: code + new password
        $view = 'forgot2';
        $username = (string)($_SESSION['rp_user'] ?? '');
        $code = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
        $new = (string)($_POST['new'] ?? '');
        $confirm = (string)($_POST['confirm'] ?? '');
        if ($username === '') {
            $view = 'forgot1';
            $alert = ['type' => 'warning', 'icon' => 'fa-clock', 'title' => 'Start again', 'msg' => 'Request a new code first.'];
        } elseif (rp_throttled('rp_fail', 8, 300)) {
            $alert = ['type' => 'warning', 'icon' => 'fa-hourglass-half', 'title' => 'Too many attempts', 'msg' => 'Please wait a few minutes and try again.'];
        } else {
            $q = $conn->prepare("SELECT id, code_hash, attempts FROM password_resets WHERE username=? AND used=0 AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
            $q->bind_param("s", $username);
            $q->execute();
            $r = $q->get_result();
            $pr = ($r && $r->num_rows > 0) ? $r->fetch_assoc() : null;
            if (!$pr) {
                rp_hit('rp_fail');
                $alert = ['type' => 'danger', 'icon' => 'fa-clock', 'title' => 'Code not valid', 'msg' => 'The code is wrong, already used or expired. Request a new code.'];
            } elseif (strlen($code) !== 6 || !password_verify($code, $pr['code_hash'])) {
                rp_hit('rp_fail');
                $att = (int)$pr['attempts'] + 1;
                $id = (int)$pr['id'];
                $used = $att >= 5 ? 1 : 0;
                $u = $conn->prepare("UPDATE password_resets SET attempts=?, used=? WHERE id=?");
                $u->bind_param("iii", $att, $used, $id);
                $u->execute();
                $left = max(0, 5 - $att);
                $alert = ['type' => 'danger', 'icon' => 'fa-key', 'title' => 'Incorrect code', 'msg' => $left > 0 ? "That code is not right. $left attempt(s) left." : 'Too many wrong codes. Request a new code.'];
                if ($left === 0) { $view = 'forgot1'; }
            } elseif (($err = rp_check_new($new, $confirm, $username)) !== '') {
                $alert = ['type' => 'danger', 'icon' => 'fa-key', 'title' => 'Choose another password', 'msg' => $err];   // the code stays valid
            } else {
                rp_widen_password_column($conn);
                $hash = password_hash($new, PASSWORD_DEFAULT);
                $u = $conn->prepare("UPDATE admin_users SET password=? WHERE username=?");
                $u->bind_param("ss", $hash, $username);
                $u->execute();
                $d = $conn->prepare("UPDATE password_resets SET used=1 WHERE username=?");
                $d->bind_param("s", $username);
                $d->execute();
                unset($_SESSION['rp_user'], $_SESSION['rp_mail']);
                $_SESSION['rp_fail'] = [];
                $view = 'done'; $done_msg = 'Your password was reset. Sign in with the new password.';
            }
        }
    }
}
$masked = (string)($_SESSION['rp_mail'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Password - <?= rp_h($title) ?></title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link href="assets/css/poppins.css" rel="stylesheet">
    <style>
        :root { --navy: #0a1a33; --teal: #0f766e; --teal-2: #2dd4bf; --ink: #0f172a; --slate: #64748b; --line: #e2e8f0; }
        * { font-family: 'Poppins', sans-serif; box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px 16px; color: #fff; background: linear-gradient(160deg, #07142a 0%, #0a1a33 45%, #0d2a45 100%); overflow-x: hidden; }
        .backdrop { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
        .backdrop::before { content: ""; position: absolute; inset: 0; background-image: linear-gradient(rgba(255,255,255,.045) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.045) 1px, transparent 1px); background-size: 52px 52px; -webkit-mask-image: radial-gradient(ellipse at 50% 45%, #000 20%, transparent 75%); mask-image: radial-gradient(ellipse at 50% 45%, #000 20%, transparent 75%); }
        .glow { position: absolute; border-radius: 50%; filter: blur(90px); opacity: .5; animation: drift 18s ease-in-out infinite alternate; }
        .glow.g1 { width: 520px; height: 520px; background: #1d4ed8; top: -160px; left: -120px; }
        .glow.g2 { width: 460px; height: 460px; background: var(--teal); bottom: -140px; right: -100px; animation-delay: -6s; }
        @keyframes drift { from { transform: translate(0,0) scale(1); } to { transform: translate(60px,40px) scale(1.12); } }
        @keyframes cardIn { from { opacity: 0; transform: translateY(34px) scale(.96); } to { opacity: 1; transform: none; } }
        @keyframes fadeUp { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: none; } }
        @keyframes dropIn { from { opacity: 0; transform: translate(-50%, -24px); } to { opacity: 1; transform: translate(-50%, 0); } }
        @keyframes pulseRing { 0% { box-shadow: 0 0 0 0 rgba(45,212,191,.5); } 100% { box-shadow: 0 0 0 16px rgba(45,212,191,0); } }
        @keyframes spin { to { transform: rotate(360deg); } }
        @keyframes pop { 0% { transform: scale(0); } 70% { transform: scale(1.18); } 100% { transform: scale(1); } }
        .card-x { position: relative; z-index: 2; width: 100%; max-width: 460px; border-radius: 24px; overflow: hidden; color: var(--ink); background: #fff; box-shadow: 0 34px 80px rgba(0,0,0,.5); opacity: 0; animation: cardIn .8s cubic-bezier(.2,.8,.2,1) forwards; }
        .top { position: relative; padding: 28px 30px 22px; color: #fff; text-align: center; background: linear-gradient(135deg, var(--navy) 0%, #1e3a8a 60%, #2563eb 100%); overflow: hidden; }
        .top::after { content: ""; position: absolute; width: 220px; height: 220px; right: -70px; top: -90px; border-radius: 50%; background: radial-gradient(circle, rgba(255,255,255,.22), transparent 70%); }
        .logo { position: relative; z-index: 1; width: 58px; height: 58px; margin: 0 auto 12px; border-radius: 18px; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.28); animation: pulseRing 2.6s infinite; }
        .top h2 { position: relative; z-index: 1; font-weight: 700; font-size: 1.3rem; margin: 0; }
        .top p { position: relative; z-index: 1; margin: 4px 0 0; font-size: .84rem; opacity: .82; }
        .body-x { padding: 22px 30px 26px; }
        .tabs-x { display: flex; gap: 6px; background: #f1f5f9; border-radius: 14px; padding: 5px; margin-bottom: 20px; }
        .tabs-x button { flex: 1; border: 0; background: none; border-radius: 10px; padding: 9px 6px; font-weight: 600; font-size: .86rem; color: var(--slate); transition: background .25s, color .25s, box-shadow .25s; }
        .tabs-x button.on { background: #fff; color: var(--navy); box-shadow: 0 4px 12px rgba(15,23,42,.1); }
        .pane { display: none; animation: fadeUp .45s ease both; } .pane.on { display: block; }
        .field { position: relative; margin-bottom: 14px; }
        .field i.lead { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; transition: color .2s; }
        .field input { width: 100%; height: 50px; padding: 0 44px; border: 1.5px solid var(--line); border-radius: 13px; font-size: .94rem; background: #f8fafc; transition: border-color .2s, box-shadow .2s, background .2s; }
        .field input:focus { outline: none; background: #fff; border-color: var(--teal-2); box-shadow: 0 0 0 4px rgba(45,212,191,.18); }
        .field:focus-within i.lead { color: var(--teal); }
        .field .eye { position: absolute; right: 7px; top: 50%; transform: translateY(-50%); width: 36px; height: 36px; border: 0; background: none; color: #94a3b8; border-radius: 10px; }
        .field .eye:hover { background: #eef2f7; color: var(--ink); }
        .code-input { text-align: center; letter-spacing: 10px; font-size: 1.5rem !important; font-weight: 700; padding: 0 12px !important; }
        .meter { height: 6px; border-radius: 6px; background: #e2e8f0; overflow: hidden; margin: -4px 0 6px; }
        .meter i { display: block; height: 100%; width: 0; border-radius: 6px; transition: width .35s, background .35s; }
        .meter-text { font-size: .76rem; color: var(--slate); margin-bottom: 12px; min-height: 18px; }
        .btn-go { width: 100%; height: 50px; border: 0; border-radius: 13px; color: #fff; font-weight: 600; letter-spacing: .4px; background: linear-gradient(135deg, var(--navy) 0%, #1d4ed8 100%); box-shadow: 0 12px 26px rgba(29,78,216,.32); transition: transform .2s, box-shadow .2s, filter .2s; }
        .btn-go:hover { transform: translateY(-2px); filter: brightness(1.1); }
        .btn-go:active { transform: scale(.98); }
        .btn-go[disabled] { opacity: .75; pointer-events: none; }
        .btn-go .sp { display: inline-block; width: 1em; height: 1em; border: 2px solid rgba(255,255,255,.45); border-top-color: #fff; border-radius: 50%; animation: spin .7s linear infinite; vertical-align: -2px; margin-right: 8px; }
        .links { margin-top: 16px; text-align: center; font-size: .86rem; }
        .links a { color: var(--slate); text-decoration: none; font-weight: 500; } .links a:hover { color: var(--teal); }
        .hint { font-size: .8rem; color: var(--slate); margin-bottom: 14px; }
        .ok { text-align: center; padding: 14px 4px 4px; }
        .ok .tick { width: 72px; height: 72px; margin: 0 auto 14px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 2rem; color: #15803d; background: #ecfdf3; animation: pop .6s cubic-bezier(.2,.8,.2,1) both; }
        .toast-alert { position: fixed; z-index: 2000; top: 22px; left: 50%; transform: translateX(-50%); width: min(92vw, 520px); display: flex; gap: 14px; align-items: flex-start; padding: 14px 16px; border-radius: 14px; background: #fff; color: var(--ink); box-shadow: 0 18px 40px rgba(0,0,0,.35); border-left: 5px solid var(--c); animation: dropIn .5s cubic-bezier(.2,.8,.2,1) both; }
        .toast-alert.danger { --c: #dc2626; } .toast-alert.warning { --c: #d97706; } .toast-alert.success { --c: #15803d; }
        .toast-alert .ti { width: 38px; height: 38px; flex: none; border-radius: 11px; display: flex; align-items: center; justify-content: center; background: color-mix(in srgb, var(--c) 14%, white); color: var(--c); }
        .toast-alert b { display: block; font-size: .95rem; } .toast-alert span { font-size: .87rem; color: var(--slate); }
        .toast-alert button { margin-left: auto; border: 0; background: none; color: #94a3b8; font-size: 1.1rem; line-height: 1; }
        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation: none !important; transition: none !important; } .card-x { opacity: 1; } }
    </style>
</head>
<body>
<?php if ($alert): ?>
<div class="toast-alert <?= rp_h($alert['type']) ?>" id="toastAlert" role="alert">
    <div class="ti"><i class="fas <?= rp_h($alert['icon']) ?>"></i></div>
    <div><b><?= rp_h($alert['title']) ?></b><span><?= rp_h($alert['msg']) ?></span></div>
    <button type="button" aria-label="Close" onclick="this.parentNode.remove()">&times;</button>
</div>
<?php endif; ?>

<div class="backdrop"><div class="glow g1"></div><div class="glow g2"></div></div>

<div class="card-x">
    <div class="top">
        <div class="logo"><i class="fas fa-key"></i></div>
        <h2>Admin password</h2>
        <p><?= rp_h($title) ?></p>
    </div>
    <div class="body-x">
    <?php if ($view === 'done'): ?>
        <div class="ok">
            <div class="tick"><i class="fas fa-check"></i></div>
            <h5 class="fw-bold">All set</h5>
            <p class="text-muted"><?= rp_h($done_msg) ?></p>
            <a href="login.php" class="btn-go d-inline-flex align-items-center justify-content-center text-decoration-none"><i class="fas fa-right-to-bracket me-2"></i>Go to sign in</a>
        </div>
    <?php else: ?>
        <div class="tabs-x" id="tabs">
            <button type="button" data-pane="change" class="<?= $view === 'change' ? 'on' : '' ?>"><i class="fas fa-pen me-1"></i> Change password</button>
            <button type="button" data-pane="forgot" class="<?= $view !== 'change' ? 'on' : '' ?>"><i class="fas fa-envelope me-1"></i> Forgot password</button>
        </div>

        <!-- CHANGE: the current password is known -->
        <div class="pane <?= $view === 'change' ? 'on' : '' ?>" id="pane-change">
            <form method="POST" autocomplete="off" class="js-form">
                <input type="hidden" name="csrf" value="<?= rp_h($csrf) ?>"><input type="hidden" name="action" value="change">
                <div class="field"><i class="fas fa-user lead"></i><input type="text" name="username" placeholder="Admin username" required autocomplete="off"></div>
                <div class="field"><i class="fas fa-lock lead"></i><input type="password" name="current" placeholder="Current password" required autocomplete="off"><button type="button" class="eye" aria-label="Show password"><i class="fas fa-eye"></i></button></div>
                <div class="field"><i class="fas fa-key lead"></i><input type="password" name="new" class="js-new" placeholder="New password (min 8, letter + number)" required autocomplete="new-password"><button type="button" class="eye" aria-label="Show password"><i class="fas fa-eye"></i></button></div>
                <div class="meter"><i></i></div><div class="meter-text"></div>
                <div class="field"><i class="fas fa-check-double lead"></i><input type="password" name="confirm" placeholder="Repeat the new password" required autocomplete="new-password"></div>
                <button type="submit" class="btn-go"><i class="fas fa-floppy-disk me-2"></i>Change password</button>
            </form>
        </div>

        <!-- FORGOT: step 1 asks for the username and emails a code, step 2 takes the code -->
        <div class="pane <?= $view !== 'change' ? 'on' : '' ?>" id="pane-forgot">
            <?php if ($view === 'forgot2'): ?>
            <p class="hint"><i class="fas fa-envelope-open-text me-1"></i> Enter the 6-digit code sent to <b><?= rp_h($masked) ?></b> and choose a new password.</p>
            <form method="POST" autocomplete="off" class="js-form">
                <input type="hidden" name="csrf" value="<?= rp_h($csrf) ?>"><input type="hidden" name="action" value="reset">
                <div class="field"><input type="text" name="code" class="code-input" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="000000" required autocomplete="one-time-code"></div>
                <div class="field"><i class="fas fa-key lead"></i><input type="password" name="new" class="js-new" placeholder="New password (min 8, letter + number)" required autocomplete="new-password"><button type="button" class="eye" aria-label="Show password"><i class="fas fa-eye"></i></button></div>
                <div class="meter"><i></i></div><div class="meter-text"></div>
                <div class="field"><i class="fas fa-check-double lead"></i><input type="password" name="confirm" placeholder="Repeat the new password" required autocomplete="new-password"></div>
                <button type="submit" class="btn-go"><i class="fas fa-unlock-keyhole me-2"></i>Reset password</button>
            </form>
            <div class="links"><a href="reset_password.php?new=1" onclick="document.getElementById('again').submit(); return false;">Send a new code</a></div>
            <form method="POST" id="again" style="display:none"><input type="hidden" name="csrf" value="<?= rp_h($csrf) ?>"><input type="hidden" name="action" value="send_code"><input type="hidden" name="username" value="<?= rp_h($_SESSION['rp_user'] ?? '') ?>"></form>
            <?php else: ?>
            <p class="hint"><i class="fas fa-circle-info me-1"></i> We email a 6-digit code to the admin email saved on this site. It works for 15 minutes.</p>
            <form method="POST" autocomplete="off" class="js-form">
                <input type="hidden" name="csrf" value="<?= rp_h($csrf) ?>"><input type="hidden" name="action" value="send_code">
                <div class="field"><i class="fas fa-user lead"></i><input type="text" name="username" placeholder="Admin username" required autocomplete="off"></div>
                <button type="submit" class="btn-go"><i class="fas fa-paper-plane me-2"></i>Send me a code</button>
            </form>
            <?php endif; ?>
        </div>
        <div class="links"><a href="login.php"><i class="fas fa-arrow-left me-1"></i> Back to sign in</a></div>
    <?php endif; ?>
    </div>
</div>

<script>
(function () {
    // tabs
    var tabs = document.querySelectorAll('#tabs button');
    tabs.forEach(function (b) {
        b.addEventListener('click', function () {
            tabs.forEach(function (x) { x.classList.toggle('on', x === b); });
            document.querySelectorAll('.pane').forEach(function (p) { p.classList.remove('on'); });
            document.getElementById('pane-' + b.getAttribute('data-pane')).classList.add('on');
        });
    });
    // show / hide password
    document.querySelectorAll('.field .eye').forEach(function (b) {
        b.addEventListener('click', function () {
            var inp = b.parentNode.querySelector('input'), show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            b.innerHTML = '<i class="fas ' + (show ? 'fa-eye-slash' : 'fa-eye') + '"></i>';
        });
    });
    // password strength meter
    document.querySelectorAll('.js-new').forEach(function (inp) {
        var form = inp.closest('form'), bar = form.querySelector('.meter i'), txt = form.querySelector('.meter-text');
        inp.addEventListener('input', function () {
            var v = inp.value, s = 0;
            if (v.length >= 8) s++; if (v.length >= 12) s++; if (/[A-Z]/.test(v) && /[a-z]/.test(v)) s++; if (/[0-9]/.test(v)) s++; if (/[^A-Za-z0-9]/.test(v)) s++;
            var pct = v ? Math.max(12, s * 20) : 0, col = s <= 2 ? '#dc2626' : (s === 3 ? '#d97706' : '#15803d'), lab = s <= 2 ? 'Weak' : (s === 3 ? 'Okay' : 'Strong');
            bar.style.width = pct + '%'; bar.style.background = col; txt.textContent = v ? lab : ''; txt.style.color = col;
        });
    });
    // spinner on submit
    document.querySelectorAll('form.js-form').forEach(function (f) {
        f.addEventListener('submit', function () {
            var b = f.querySelector('.btn-go');
            if (b) { b.setAttribute('disabled', 'disabled'); b.innerHTML = '<span class="sp"></span>Please wait...'; }
        });
    });
    var toast = document.getElementById('toastAlert');
    if (toast) { setTimeout(function () { if (toast.parentNode) { toast.style.transition = 'opacity .5s'; toast.style.opacity = '0'; setTimeout(function () { toast.remove(); }, 500); } }, 9000); }
})();
</script>
</body>
</html>
