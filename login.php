<?php
// errors are logged, never shown to visitors on a live site
error_reporting(E_ALL);
ini_set('display_errors', 0);

ini_set('session.gc_maxlifetime', '28800');
session_set_cookie_params(0);
session_start();
include 'db_connect.php';

$title = isset($site_title) && $site_title !== '' ? $site_title : "Igorionz'2K27";
$alert = null;   // ['type' => 'danger|warning', 'icon' => '...', 'title' => '...', 'msg' => '...']

// Roles coexist in one browser: signing in as admin does not sign out a department or scanner session.

if ($_SERVER["REQUEST_METHOD"] == "POST") {

    // simple brake against password guessing (6 failed attempts in 5 minutes)
    $now = time();
    $_SESSION['login_fail'] = array_values(array_filter($_SESSION['login_fail'] ?? [], function ($t) use ($now) { return $t > $now - 300; }));
    $blocked = count($_SESSION['login_fail']) >= 6;

    if ($blocked) {
        $wait_min = max(1, (int)ceil((min($_SESSION['login_fail']) + 300 - $now) / 60));
        $alert = ['type' => 'warning', 'icon' => 'fa-hourglass-half', 'title' => 'Too many attempts', 'msg' => "Please wait about $wait_min minute(s) and try again."];
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $found = false;
        if ($username !== '' && $password !== '') {
            $q = $conn->prepare("SELECT id, password FROM admin_users WHERE username=?");
            $q->bind_param("s", $username);
            $q->execute();
            $r = $q->get_result();
            while ($r && ($row = $r->fetch_assoc())) {
                $stored = (string)$row['password'];
                $info = password_get_info($stored);
                if (!empty($info['algo'])) {                         // already a secure hash
                    $ok = password_verify($password, $stored);
                    $upgrade = $ok && password_needs_rehash($stored, PASSWORD_DEFAULT);
                } else {                                             // old plain-text password
                    $ok = ($stored !== '' && hash_equals($stored, $password));
                    $upgrade = $ok;
                }
                if ($ok) {
                    $found = true;
                    if ($upgrade) {                                  // store it as a hash from now on (login still works if this fails)
                        try {
                            $c = $conn->query("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_users' AND COLUMN_NAME = 'password'");
                            $n = ($c && $c->num_rows > 0) ? (int)$c->fetch_assoc()['n'] : 255;
                            if ($n > 0 && $n < 255) { $conn->query("ALTER TABLE admin_users MODIFY password VARCHAR(255) NOT NULL"); }
                            $h = password_hash($password, PASSWORD_DEFAULT);
                            $u = $conn->prepare("UPDATE admin_users SET password=? WHERE id=?");
                            $rid = (int)$row['id'];
                            $u->bind_param("si", $h, $rid);
                            $u->execute();
                        } catch (Throwable $e) { /* keep the old value */ }
                    }
                    break;
                }
            }
        }
        if ($found) {
            session_regenerate_id(true);
            $_SESSION['admin_logged_in'] = true;
            header("Location: dashboard.php?role=admin");
            exit;
        }
        $_SESSION['login_fail'][] = $now;
        $alert = ['type' => 'danger', 'icon' => 'fa-shield-alt', 'title' => 'Access denied', 'msg' => 'Invalid username or password.'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login - <?= htmlspecialchars($title) ?></title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link href="assets/css/poppins.css" rel="stylesheet">
    <style>
        :root { --navy: #0a1a33; --navy-2: #102a4c; --teal: #0f766e; --teal-2: #2dd4bf; --ink: #0f172a; --slate: #64748b; --line: #e2e8f0; }
        * { font-family: 'Poppins', sans-serif; box-sizing: border-box; }
        html { scrollbar-width: thin; scrollbar-color: rgba(255,255,255,.25) transparent; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px 16px; color: #fff; background: linear-gradient(160deg, #07142a 0%, #0a1a33 45%, #0d2a45 100%); overflow-x: hidden; }

        /* ---- calm animated backdrop ---- */
        .backdrop { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
        .backdrop::before { content: ""; position: absolute; inset: 0; background-image: linear-gradient(rgba(255,255,255,.045) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.045) 1px, transparent 1px); background-size: 52px 52px; -webkit-mask-image: radial-gradient(ellipse at 50% 45%, #000 20%, transparent 75%); mask-image: radial-gradient(ellipse at 50% 45%, #000 20%, transparent 75%); }
        .glow { position: absolute; border-radius: 50%; filter: blur(90px); opacity: .5; animation: drift 18s ease-in-out infinite alternate; }
        .glow.g1 { width: 520px; height: 520px; background: #1d4ed8; top: -160px; left: -120px; }
        .glow.g2 { width: 460px; height: 460px; background: var(--teal); bottom: -140px; right: -100px; animation-delay: -6s; }
        .glow.g3 { width: 300px; height: 300px; background: #6d28d9; top: 45%; left: 62%; opacity: .26; animation-delay: -11s; }
        @keyframes drift { from { transform: translate(0, 0) scale(1); } to { transform: translate(60px, 40px) scale(1.12); } }
        @keyframes fadeUp { from { opacity: 0; transform: translateY(24px); } to { opacity: 1; transform: none; } }
        @keyframes cardIn { from { opacity: 0; transform: translateY(34px) scale(.96); } to { opacity: 1; transform: none; } }
        @keyframes dropIn { from { opacity: 0; transform: translate(-50%, -24px); } to { opacity: 1; transform: translate(-50%, 0); } }
        @keyframes pulseRing { 0% { box-shadow: 0 0 0 0 rgba(45,212,191,.5); } 100% { box-shadow: 0 0 0 16px rgba(45,212,191,0); } }
        @keyframes spin { to { transform: rotate(360deg); } }
        @keyframes shake { 0%,100% { transform: translateX(0); } 20%,60% { transform: translateX(-7px); } 40%,80% { transform: translateX(7px); } }
        .rise { opacity: 0; animation: fadeUp .7s cubic-bezier(.2,.8,.2,1) forwards; animation-delay: calc(var(--i, 0) * 90ms + 250ms); }

        /* ---- card ---- */
        .login-card { position: relative; z-index: 2; width: 100%; max-width: 440px; border-radius: 24px; overflow: hidden; color: var(--ink); background: #fff; box-shadow: 0 34px 80px rgba(0,0,0,.5); opacity: 0; animation: cardIn .8s cubic-bezier(.2,.8,.2,1) forwards; }
        .card-top { position: relative; padding: 32px 30px 26px; color: #fff; text-align: center; background: linear-gradient(135deg, var(--navy) 0%, #1e3a8a 60%, #2563eb 100%); overflow: hidden; }
        .card-top::after { content: ""; position: absolute; width: 220px; height: 220px; right: -70px; top: -90px; border-radius: 50%; background: radial-gradient(circle, rgba(255,255,255,.22), transparent 70%); }
        .logo { position: relative; z-index: 1; width: 64px; height: 64px; margin: 0 auto 14px; border-radius: 20px; display: flex; align-items: center; justify-content: center; font-size: 1.7rem; background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.28); animation: pulseRing 2.6s infinite; }
        .card-top h2 { position: relative; z-index: 1; font-weight: 700; font-size: 1.45rem; margin: 0; letter-spacing: -.2px; }
        .card-top p { position: relative; z-index: 1; margin: 4px 0 0; font-size: .86rem; opacity: .82; }
        .card-body-x { padding: 28px 30px 26px; }

        .field { position: relative; margin-bottom: 16px; }
        .field i.lead { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #94a3b8; transition: color .2s; }
        .field input { width: 100%; height: 54px; padding: 0 46px; border: 1.5px solid var(--line); border-radius: 14px; font-size: .96rem; background: #f8fafc; transition: border-color .2s, box-shadow .2s, background .2s; }
        .field input:focus { outline: none; background: #fff; border-color: var(--teal-2); box-shadow: 0 0 0 4px rgba(45,212,191,.18); }
        .field:focus-within i.lead { color: var(--teal); }
        .field .eye { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); width: 38px; height: 38px; border: 0; background: none; color: #94a3b8; border-radius: 10px; }
        .field .eye:hover { background: #eef2f7; color: var(--ink); }
        .btn-signin { width: 100%; height: 54px; border: 0; border-radius: 14px; color: #fff; font-weight: 600; letter-spacing: .5px; background: linear-gradient(135deg, var(--navy) 0%, #1d4ed8 100%); box-shadow: 0 12px 26px rgba(29,78,216,.35); transition: transform .2s, box-shadow .2s, filter .2s; }
        .btn-signin:hover { transform: translateY(-2px); filter: brightness(1.1); box-shadow: 0 16px 32px rgba(29,78,216,.45); }
        .btn-signin:active { transform: scale(.98); }
        .btn-signin[disabled] { opacity: .75; pointer-events: none; }
        .btn-signin .sp { display: inline-block; width: 1em; height: 1em; border: 2px solid rgba(255,255,255,.45); border-top-color: #fff; border-radius: 50%; animation: spin .7s linear infinite; vertical-align: -2px; margin-right: 8px; }
        .links { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 18px; font-size: .86rem; }
        .links a { color: var(--slate); text-decoration: none; font-weight: 500; transition: color .2s; }
        .links a:hover { color: var(--teal); }
        .secure { margin-top: 18px; padding-top: 16px; border-top: 1px dashed var(--line); text-align: center; font-size: .78rem; color: #94a3b8; }

        /* ---- toast alert ---- */
        .toast-alert { position: fixed; z-index: 2000; top: 22px; left: 50%; transform: translateX(-50%); width: min(92vw, 520px); display: flex; gap: 14px; align-items: flex-start; padding: 14px 16px; border-radius: 14px; background: #fff; color: var(--ink); box-shadow: 0 18px 40px rgba(0,0,0,.35); border-left: 5px solid var(--c); animation: dropIn .5s cubic-bezier(.2,.8,.2,1) both, shake .45s .5s; }
        .toast-alert.danger { --c: #dc2626; } .toast-alert.warning { --c: #d97706; }
        .toast-alert .ti { width: 38px; height: 38px; flex: none; border-radius: 11px; display: flex; align-items: center; justify-content: center; background: color-mix(in srgb, var(--c) 14%, white); color: var(--c); }
        .toast-alert b { display: block; font-size: .95rem; } .toast-alert span { font-size: .87rem; color: var(--slate); }
        .toast-alert button { margin-left: auto; border: 0; background: none; color: #94a3b8; font-size: 1.1rem; line-height: 1; }

        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation: none !important; transition: none !important; } .rise, .login-card { opacity: 1; } }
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

<div class="login-card">
    <div class="card-top">
        <div class="logo"><i class="fas fa-chess-knight"></i></div>
        <h2><?= htmlspecialchars($title) ?></h2>
        <p>Admin Control Portal</p>
    </div>
    <div class="card-body-x">
        <form action="" method="POST" id="loginForm" autocomplete="off">
            <div class="field rise" style="--i:0"><i class="fas fa-user lead"></i><input type="text" id="username" name="username" placeholder="Username" required autocomplete="off" autofocus></div>
            <div class="field rise" style="--i:1"><i class="fas fa-lock lead"></i><input type="password" id="password" name="password" placeholder="Password" required autocomplete="new-password"><button type="button" class="eye" id="eye" aria-label="Show password"><i class="fas fa-eye"></i></button></div>
            <button type="submit" class="btn-signin rise" style="--i:2"><i class="fas fa-right-to-bracket me-2"></i>Sign in</button>
            <div class="links rise" style="--i:3">
                <a href="reset_password.php"><i class="fas fa-key me-1"></i> Forgot or change password?</a>
                <a href="event_login.php"><i class="fas fa-building-columns me-1"></i> Department portal</a>
            </div>
        </form>
        <div class="secure rise" style="--i:4"><i class="fas fa-lock me-1"></i> Secure admin access</div>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    var eye = document.getElementById('eye'), pw = document.getElementById('password');
    eye.addEventListener('click', function () {
        var show = pw.type === 'password';
        pw.type = show ? 'text' : 'password';
        eye.innerHTML = '<i class="fas ' + (show ? 'fa-eye-slash' : 'fa-eye') + '"></i>';
    });
    document.getElementById('loginForm').addEventListener('submit', function () {
        var b = this.querySelector('.btn-signin');
        b.setAttribute('disabled', 'disabled'); b.innerHTML = '<span class="sp"></span>Signing in...';
    });
    var toast = document.getElementById('toastAlert');
    if (toast) {
        document.getElementById('password').focus();
        setTimeout(function () { if (toast.parentNode) { toast.style.transition = 'opacity .5s'; toast.style.opacity = '0'; setTimeout(function () { toast.remove(); }, 500); } }, 8000);
    }
})();
</script>
</body>
</html>