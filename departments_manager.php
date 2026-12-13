<?php
// departments_manager.php - admin only: create departments, change their login, rename (everywhere), delete
error_reporting(E_ALL);
ini_set('display_errors', 0);
require_once __DIR__ . '/dbm_lib.php';
dbm_start_session();
if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
include 'db_connect.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn->set_charset('utf8mb4');
dbm_boot($conn);
foreach (['lunch_username' => 'VARCHAR(100) NULL', 'lunch_password' => 'VARCHAR(255) NULL'] as $col => $def) {
    $c = $conn->query("SHOW COLUMNS FROM dept_users LIKE '$col'");
    if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE dept_users ADD COLUMN $col $def"); }
}
$actor = 'Admin';
$csrf = dbm_csrf();
function h($v) { return dbm_h($v); }
function flash($t, $m) { $_SESSION['dm_flash'] = [$t, $m]; }
function go($u) { header('Location: ' . $u); exit; }

// the department password column must be able to hold a hash
function widen_dept_password($conn) {
    $r = $conn->query("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dept_users' AND COLUMN_NAME = 'password'");
    $n = ($r && $r->num_rows > 0) ? (int)$r->fetch_assoc()['n'] : 255;
    if ($n > 0 && $n < 255) { $conn->query("ALTER TABLE dept_users MODIFY password VARCHAR(255) NULL"); }
}
function find_dept($conn, $id) { $q = $conn->prepare("SELECT * FROM dept_users WHERE id=? LIMIT 1"); $q->bind_param("i", $id); $q->execute(); $r = $q->get_result(); return ($r && $r->num_rows) ? $r->fetch_assoc() : null; }
function dept_name_ok($n) { return $n !== '' && mb_strlen($n) <= 100 && !preg_match('/[<>"\'`\\\\]/u', $n); }
function dept_exists($conn, $name, $except_id = 0) { $q = $conn->prepare("SELECT COUNT(*) AS c FROM dept_users WHERE LOWER(TRIM(department_name))=LOWER(TRIM(?)) AND id<>?"); $q->bind_param("si", $name, $except_id); $q->execute(); return (int)$q->get_result()->fetch_assoc()['c'] > 0; }
function user_ok($u) { return preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $u) === 1; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!dbm_csrf_ok()) throw new Exception('Page expired. Please try again.');
        $a = (string)($_POST['action'] ?? ''); $id = (int)($_POST['id'] ?? 0);
        if ($a === 'dept_add') {
            $name = mb_strtoupper(trim((string)($_POST['name'] ?? '')), 'UTF-8'); $user = trim((string)($_POST['username'] ?? '')); $pass = (string)($_POST['password'] ?? '');
            if (!dept_name_ok($name)) throw new Exception('Department name: up to 100 characters, no quotes or angle brackets.');
            if (dept_exists($conn, $name)) throw new Exception('A department with that name already exists.');
            if (!user_ok($user)) throw new Exception('Username: 3-50 letters, numbers, dot, dash or underscore.');
            if (strlen($pass) < 6) throw new Exception('Password must be at least 6 characters.');
            widen_dept_password($conn);
            $hash = password_hash($pass, PASSWORD_DEFAULT);
            $q = $conn->prepare("INSERT INTO dept_users (department_name, username, password, dept_rules) VALUES (?, ?, ?, '')"); $q->bind_param("sss", $name, $user, $hash); $q->execute();
            dbm_log($conn, $actor, 'dept_add', $name); flash('success', "Department $name created. It appears on the sign-in page now.");
        } else {
            $d = find_dept($conn, $id);
            if (!$d) throw new Exception('Department not found.');
            $name = trim($d['department_name']);
            $live = false; $sr = $conn->query("SELECT is_registration_active, active_department FROM site_settings ORDER BY id DESC LIMIT 1");
            if ($sr && ($sx = $sr->fetch_assoc())) { $live = ((int)$sx['is_registration_active'] === 1 && strcasecmp(trim((string)$sx['active_department']), $name) === 0); }
            if ($a === 'dept_edit') {
                $user = trim((string)($_POST['username'] ?? '')); $pass = (string)($_POST['password'] ?? '');
                if (!user_ok($user)) throw new Exception('Username: 3-50 letters, numbers, dot, dash or underscore.');
                if ($pass !== '' && strlen($pass) < 6) throw new Exception('Password must be at least 6 characters.');
                if ($pass === '') { $q = $conn->prepare("UPDATE dept_users SET username=? WHERE id=?"); $q->bind_param("si", $user, $id); }
                else { widen_dept_password($conn); $hash = password_hash($pass, PASSWORD_DEFAULT); $q = $conn->prepare("UPDATE dept_users SET username=?, password=? WHERE id=?"); $q->bind_param("ssi", $user, $hash, $id); }
                $q->execute(); dbm_log($conn, $actor, 'dept_edit', $name . ($pass !== '' ? ' (password changed)' : '')); flash('success', "Login of $name saved.");
            } elseif ($a === 'dept_rename') {
                $new = mb_strtoupper(trim((string)($_POST['new'] ?? '')), 'UTF-8');
                if (!dept_name_ok($new)) throw new Exception('Department name: up to 100 characters, no quotes or angle brackets.');
                if (dept_exists($conn, $new, $id)) throw new Exception('A department with that name already exists.');
                if (strcasecmp($new, $name) === 0 && $new === $name) throw new Exception('That is already its name.');
                $snap = dbm_snapshot($conn, 'before-rename-dept');
                $conn->begin_transaction();
                try {
                    $q = $conn->prepare("UPDATE dept_users SET department_name=? WHERE id=?"); $q->bind_param("si", $new, $id); $q->execute();
                    foreach ([['event_details', 'department'], ['validation_timing', 'department'], ['certificate_templates', 'department'], ['certificate_design_presets', 'department'], ['certificate_fonts', 'department']] as $tc) {
                        if (!dbm_table_exists($conn, $tc[0])) continue;
                        $q = $conn->prepare('UPDATE ' . dbm_qi($tc[0]) . ' SET ' . dbm_qi($tc[1]) . '=? WHERE LOWER(TRIM(' . dbm_qi($tc[1]) . '))=LOWER(TRIM(?))'); $q->bind_param("ss", $new, $name); $q->execute();
                    }
                    $q = $conn->prepare("UPDATE site_settings SET active_department=? WHERE LOWER(TRIM(active_department))=LOWER(TRIM(?))"); $q->bind_param("ss", $new, $name); $q->execute();
                    $conn->commit();
                } catch (Throwable $e) { $conn->rollback(); throw $e; }
                dbm_log($conn, $actor, 'dept_rename', "$name -> $new (snapshot $snap)"); flash('success', "Renamed $name to $new everywhere (events, certificates, timing, live status). Anyone signed in as that department must sign in again.");
            } elseif ($a === 'dept_lunch_clear') {
                $q = $conn->prepare("UPDATE dept_users SET lunch_username=NULL, lunch_password=NULL WHERE id=?"); $q->bind_param("i", $id); $q->execute();
                dbm_log($conn, $actor, 'dept_lunch_login_removed', $name); flash('success', "Lunch counter login of $name removed.");
            } elseif ($a === 'dept_delete') {
                if (trim((string)($_POST['confirm'] ?? '')) !== $name) throw new Exception('Type the department name to confirm.');
                if ($live) throw new Exception('This department is LIVE right now. Turn its registration off first.');
                $ec = $conn->prepare("SELECT event_name FROM event_details WHERE LOWER(TRIM(department))=LOWER(TRIM(?))"); $ec->bind_param("s", $name); $ec->execute();
                $evn = array_column($ec->get_result()->fetch_all(MYSQLI_ASSOC), 'event_name');
                if ($evn && empty($_POST['with_events'])) throw new Exception('This department still has ' . count($evn) . ' event(s). Tick the box to delete them too.');
                $snap = dbm_snapshot($conn, 'before-delete-dept');
                $conn->begin_transaction();
                try {
                    foreach ($evn as $en) { $q = $conn->prepare("DELETE FROM attendance_log WHERE event_name=?"); $q->bind_param("s", $en); $q->execute(); }
                    foreach ([['event_details', 'department'], ['validation_timing', 'department'], ['certificate_templates', 'department'], ['certificate_design_presets', 'department'], ['certificate_fonts', 'department']] as $tc) {
                        if (!dbm_table_exists($conn, $tc[0])) continue;
                        $q = $conn->prepare('DELETE FROM ' . dbm_qi($tc[0]) . ' WHERE LOWER(TRIM(' . dbm_qi($tc[1]) . '))=LOWER(TRIM(?))'); $q->bind_param("s", $name); $q->execute();
                    }
                    $q = $conn->prepare("DELETE FROM dept_users WHERE id=?"); $q->bind_param("i", $id); $q->execute();
                    $conn->commit();
                } catch (Throwable $e) { $conn->rollback(); throw $e; }
                dbm_log($conn, $actor, 'dept_delete', "$name, " . count($evn) . " events (snapshot $snap)"); flash('success', "Department $name deleted. Students keep their registrations. A safety snapshot was saved first.");
            } else { throw new Exception('Unknown action.'); }
        }
    } catch (Throwable $e) { flash('danger', $e->getMessage()); }
    go('departments_manager.php');
}

$flash = $_SESSION['dm_flash'] ?? null; unset($_SESSION['dm_flash']);
$live_dept = ''; $sr = $conn->query("SELECT is_registration_active, active_department FROM site_settings ORDER BY id DESC LIMIT 1");
if ($sr && ($sx = $sr->fetch_assoc()) && (int)$sx['is_registration_active'] === 1) { $live_dept = trim((string)$sx['active_department']); }
$depts = $conn->query("SELECT * FROM dept_users ORDER BY department_name")->fetch_all(MYSQLI_ASSOC);
$ev_count = []; $er = $conn->query("SELECT LOWER(TRIM(department)) AS d, COUNT(*) AS c FROM event_details GROUP BY LOWER(TRIM(department))"); while ($er && ($x = $er->fetch_assoc())) { $ev_count[$x['d']] = (int)$x['c']; }
?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Departments Manager</title>
<link href="assets/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="assets/css/fontawesome.min.css"><link href="assets/css/poppins.css" rel="stylesheet">
<style>
:root{--navy:#0a1a33;--teal:#0f766e;--ink:#0f172a;--slate:#64748b;--line:#e2e8f0}*{font-family:'Poppins',sans-serif;box-sizing:border-box}
body{background:radial-gradient(1000px 420px at 50% -10%,#e6f0fb,rgba(230,240,251,0) 70%),#f5f8fc;color:var(--ink);padding-bottom:60px}
@keyframes up{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}.in{animation:up .5s cubic-bezier(.2,.8,.2,1) both}
.head{background:linear-gradient(120deg,var(--navy),#123d63 60%,var(--teal));color:#fff;border-radius:18px;padding:16px 20px;box-shadow:0 14px 30px rgba(11,42,74,.25)}.head a{color:#fff}
.card-x{background:#fff;border:1px solid var(--line);border-radius:18px;box-shadow:0 8px 24px rgba(15,23,42,.06);padding:20px;margin-top:16px}
.btn{transition:transform .15s}.btn:hover{transform:translateY(-1px)}.btn-teal{background:var(--teal);color:#fff;border:0}.btn-teal:hover{background:#0d6a63;color:#fff}
.form-control{border-radius:10px;border:1.5px solid var(--line)}.live{background:#e8f8ee;color:#15803d;border-radius:999px;padding:2px 10px;font-size:11px;font-weight:700}
.dz{border:1px dashed #f1b0b0;background:#fff7f7;border-radius:12px;padding:12px}.mono{font-family:Consolas,monospace;font-size:12px}
@media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style></head><body><div class="container mt-3" style="max-width:1100px">
<div class="head d-flex justify-content-between align-items-center flex-wrap gap-2 in"><h5 class="mb-0 fw-bold"><i class="fas fa-building-columns me-2"></i>Departments Manager</h5><div class="small d-flex gap-3"><span><i class="fas fa-user-shield me-1"></i>Admin</span><a class="text-decoration-none" href="dashboard.php?role=admin"><i class="fas fa-gauge me-1"></i>Dashboard</a></div></div>
<?php if ($flash): ?><div class="alert alert-<?= h($flash[0]) ?> py-2 fw-semibold mt-3 in"><?= h($flash[1]) ?></div><?php endif; ?>

<div class="card-x in"><h6 class="fw-bold"><i class="fas fa-plus text-success me-2"></i>Create a department</h6>
<form method="POST" class="row g-2"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="dept_add">
<div class="col-md-4"><input name="name" class="form-control" placeholder="Department name (e.g. BCA)" required maxlength="100"></div><div class="col-md-3"><input name="username" class="form-control" placeholder="Login username" required autocomplete="off"></div>
<div class="col-md-3"><input name="password" type="password" class="form-control" placeholder="Password (min 6)" required autocomplete="new-password"></div><div class="col-md-2 d-grid"><button class="btn btn-teal fw-bold"><i class="fas fa-plus me-1"></i>Create</button></div></form>
<div class="small text-muted mt-2">The department then appears on the sign-in page. Add its events in Manage Events.</div></div>

<?php foreach ($depts as $d): $n = trim($d['department_name']); $isl = ($live_dept !== '' && strcasecmp($live_dept, $n) === 0); $pwinfo = password_get_info((string)$d['password']); $ec = $ev_count[strtolower($n)] ?? 0; ?>
<div class="card-x in"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
<div><span class="fw-bold fs-5"><?= h($n) ?></span> <?php if ($isl): ?><span class="live">LIVE</span><?php endif; ?>
<div class="small text-muted"><i class="fas fa-calendar-check me-1"></i><?= $ec ?> event<?= $ec === 1 ? '' : 's' ?> &middot; login: <b class="mono"><?= h($d['username']) ?></b> &middot; password: <?= !empty($pwinfo['algo']) ? '<span class="text-success">hashed</span>' : '<span class="text-warning">plain text (old) - change it to secure it</span>' ?> &middot; lunch login: <?= !empty($d['lunch_username']) ? '<b class="mono">' . h($d['lunch_username']) . '</b>' : '<span class="text-muted">none</span>' ?></div></div></div>
<div class="row g-3 mt-1"><div class="col-lg-6"><form method="POST" class="row g-2"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="dept_edit"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<div class="col-md-5"><input name="username" class="form-control form-control-sm" value="<?= h($d['username']) ?>" required autocomplete="off"></div><div class="col-md-5"><input name="password" type="password" class="form-control form-control-sm" placeholder="new password (optional)" autocomplete="new-password"></div><div class="col-md-2 d-grid"><button class="btn btn-sm btn-teal fw-bold">Save login</button></div></form></div>
<div class="col-lg-6"><form method="POST" class="row g-2"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="dept_rename"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<div class="col-md-8"><input name="new" class="form-control form-control-sm" placeholder="new department name" required maxlength="100"></div><div class="col-md-4 d-grid"><button class="btn btn-sm btn-outline-secondary" onclick="return confirm('Rename everywhere? A safety snapshot is saved first.');">Rename</button></div></form></div></div>
<details class="mt-3"><summary class="small text-danger fw-semibold" style="cursor:pointer">Danger zone</summary><div class="dz mt-2 d-flex flex-wrap gap-3 align-items-end">
<?php if (!empty($d['lunch_username'])): ?><form method="POST" onsubmit="return confirm('Remove the lunch counter login?');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="dept_lunch_clear"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><button class="btn btn-sm btn-outline-warning">Remove lunch login</button></form><?php endif; ?>
<form method="POST" class="d-flex flex-wrap gap-2 align-items-center" onsubmit="return confirm('Delete this department? A safety snapshot is saved first.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="dept_delete"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<input name="confirm" class="form-control form-control-sm" style="width:220px" placeholder="type: <?= h($n) ?>" autocomplete="off" required><?php if ($ec): ?><label class="small"><input type="checkbox" name="with_events" value="1"> also delete its <?= $ec ?> event(s)</label><?php endif; ?><button class="btn btn-sm btn-danger fw-bold"><i class="fas fa-trash me-1"></i>Delete department</button></form></div>
<div class="small text-muted mt-1">Deleting removes the login, timing, certificate templates, designs and font records of this department. Students keep their registrations.</div></details></div>
<?php endforeach; if (!$depts): ?><div class="card-x text-center text-muted">No departments yet.</div><?php endif; ?>
</div></body></html>
