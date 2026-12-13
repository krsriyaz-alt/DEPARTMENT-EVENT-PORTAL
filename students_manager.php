<?php
// students_manager.php?role=admin|dept - correct student details, change their events, reset validations and lunch tokens
error_reporting(E_ALL);
ini_set('display_errors', 0);
require_once __DIR__ . '/dbm_lib.php';
dbm_start_session();
if (!file_exists(__DIR__ . '/validation_lib.php')) { die('validation_lib.php is missing. Upload it next to students_manager.php.'); }
require_once __DIR__ . '/validation_lib.php';

// ---- who is using the page (the dashboard says which role is opening it) ----
$flags = ['admin' => !empty($_SESSION['admin_logged_in']), 'dept' => !empty($_SESSION['dept_logged_in'])];
$want = (isset($_GET['role']) && is_string($_GET['role'])) ? $_GET['role'] : (string)($_POST['role'] ?? '');
$prev = (string)($_SESSION['sm_role'] ?? '');
$role = '';
if ($want !== '' && !empty($flags[$want])) { $role = $want; }
elseif ($want === '' && $prev !== '' && !empty($flags[$prev])) { $role = $prev; }
else { foreach (['dept', 'admin'] as $r) { if ($flags[$r]) { $role = $r; break; } } }
if ($role === '') { header('Location: ' . (empty($flags['dept']) ? 'login.php' : 'event_login.php')); exit; }
$_SESSION['sm_role'] = $role;

include 'db_connect.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn->set_charset('utf8mb4');
vl_boot($conn);
dbm_boot($conn);
$is_admin = ($role === 'admin');
$dept = $is_admin ? '' : trim((string)($_SESSION['logged_department'] ?? ''));
$actor = $is_admin ? 'Admin' : 'Dept: ' . $dept;
$csrf = dbm_csrf();
$home = $is_admin ? 'dashboard.php?role=admin' : 'dashboard.php?role=dept';
function h($v) { return dbm_h($v); }
function flash($t, $m) { $_SESSION['sm_flash'] = [$t, $m]; }
function go($u) { header('Location: ' . $u); exit; }
function surl($p = []) { global $role; return 'students_manager.php?' . http_build_query(['role' => $role] + $p); }

// events, their category, and the part this user may change
$all_events = [];   // name => 'tech' | 'non'
$er = $conn->query("SELECT event_name, category, department FROM event_details ORDER BY event_name");
$scope = [];        // names this user may touch
while ($er && ($e = $er->fetch_assoc())) {
    $n = trim($e['event_name']);
    $all_events[$n] = (stripos((string)$e['category'], 'non') !== false) ? 'non' : 'tech';
    if ($is_admin || strcasecmp(trim((string)$e['department']), $dept) === 0) { $scope[$n] = true; }
}
function mine($events, $scope) { foreach ($events as $ev) { if (isset($scope[$ev])) return true; } return false; }
function load_student($conn, $id) { $q = $conn->prepare("SELECT * FROM registrations WHERE id=? LIMIT 1"); $q->bind_param("i", $id); $q->execute(); $r = $q->get_result(); return ($r && $r->num_rows) ? $r->fetch_assoc() : null; }
function csv_of($list) { $list = array_values(array_unique(array_filter(array_map('trim', $list), function ($x) { return $x !== '' && $x !== 'None'; }))); return $list ? implode(',', $list) : 'None'; }

// ---------------------------------------------------------------- actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sid = (int)($_POST['sid'] ?? 0);
    try {
        if (!dbm_csrf_ok()) throw new Exception('Page expired. Please try again.');
        $s = load_student($conn, $sid);
        if (!$s) throw new Exception('Student not found.');
        $evs = vl_events_of($s);
        if (!$is_admin && !mine($evs, $scope)) throw new Exception('This student is not registered for any of your events.');
        $a = (string)($_POST['action'] ?? '');
        $ev = trim((string)($_POST['event'] ?? ''));
        $serial = $s['serial_number'];
        $strip_att = function ($event) use ($conn, $serial, $s) {
            $att = array_values(array_filter(vl_split($s['attended_events'] ?? ''), function ($x) use ($event) { return $x !== $event; }));
            $csv = $att ? implode(',', $att) : '';
            $u = $conn->prepare("UPDATE registrations SET attended_events=? WHERE serial_number=?"); $u->bind_param("ss", $csv, $serial); $u->execute();
        };
        switch ($a) {
            case 'save_student':
                $f = function ($k, $max) { return mb_substr(trim(strip_tags((string)($_POST[$k] ?? ''))), 0, $max); };
                $name = $f('student_name', 150); $wa = preg_replace('/\D/', '', (string)($_POST['whatsapp'] ?? '')); $mail = $f('email', 150);
                if ($name === '') throw new Exception('The name cannot be empty.');
                if (!preg_match('/^[0-9]{10}$/', $wa)) throw new Exception('WhatsApp number must be exactly 10 digits.');
                if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) throw new Exception('That email address is not valid.');
                $post_t = array_map('trim', (array)($_POST['tech'] ?? [])); $post_n = array_map('trim', (array)($_POST['nontech'] ?? []));
                $cur_t = vl_split($s['tech_events'] ?? ''); $cur_n = vl_split($s['non_tech_events'] ?? '');
                $keep = function ($cur, $posted, $kind) use ($scope, $all_events) {
                    $out = [];
                    foreach ($cur as $x) { if (!isset($scope[$x]) || in_array($x, $posted, true)) $out[] = $x; }      // events outside this user's scope never change; the order stays
                    foreach ($posted as $x) { if (isset($scope[$x]) && isset($all_events[$x]) && $all_events[$x] === $kind && !in_array($x, $out, true)) $out[] = $x; }
                    return $out;
                };
                $new_t = $keep($cur_t, $post_t, 'tech'); $new_n = $keep($cur_n, $post_n, 'non');
                $removed = array_diff(array_merge($cur_t, $cur_n), $new_t, $new_n);
                $tc = csv_of($new_t); $nc = csv_of($new_n);
                $c = $f('college', 200); $ci = $f('city', 100); $co = $f('course', 100); $yr = $f('year', 20); $g = $f('gender', 20);
                $u = $conn->prepare("UPDATE registrations SET student_name=?, gender=?, whatsapp=?, email=?, college=?, city=?, course=?, year=?, tech_events=?, non_tech_events=? WHERE id=?");
                $u->bind_param("ssssssssssi", $name, $g, $wa, $mail, $c, $ci, $co, $yr, $tc, $nc, $sid); $u->execute();
                foreach ($removed as $rm) {                                                             // a removed event loses its validations too
                    $d = $conn->prepare("DELETE FROM attendance_log WHERE serial_number=? AND event_name=?"); $d->bind_param("ss", $serial, $rm); $d->execute();
                    $s['attended_events'] = implode(',', array_filter(vl_split($s['attended_events'] ?? ''), function ($x) use ($rm) { return $x !== $rm; }));
                    $strip_att($rm);
                }
                $dup = $conn->prepare("SELECT COUNT(*) AS c FROM registrations WHERE whatsapp=? AND id<>?"); $dup->bind_param("si", $wa, $sid); $dup->execute();
                $dn = (int)$dup->get_result()->fetch_assoc()['c'];
                dbm_log($conn, $actor, 'student_edit', "$serial" . ($removed ? ' removed events: ' . implode(',', $removed) : ''));
                flash('success', 'Student saved.' . ($dn ? " Note: $dn other registration(s) use the same WhatsApp number." : '')); break;
            case 'reset_v2':
                if (!isset($scope[$ev])) throw new Exception('Not your event.');
                $d = $conn->prepare("DELETE FROM attendance_log WHERE serial_number=? AND event_name=? AND stage=2"); $d->bind_param("ss", $serial, $ev); $d->execute();
                dbm_log($conn, $actor, 'reset_2nd_validation', "$serial / $ev"); flash('success', "2nd validation of $ev was reset. The student can be scanned again."); break;
            case 'reset_attendance':
                if (!isset($scope[$ev])) throw new Exception('Not your event.');
                $d = $conn->prepare("DELETE FROM attendance_log WHERE serial_number=? AND event_name=?"); $d->bind_param("ss", $serial, $ev); $d->execute();
                $strip_att($ev);
                dbm_log($conn, $actor, 'reset_attendance', "$serial / $ev"); flash('success', "Attendance of $ev was reset (both validations)."); break;
            case 'reset_lunch':
                $u = $conn->prepare("UPDATE registrations SET lunch_redeemed_at=NULL, lunch_redeemed_by='' WHERE whatsapp=?"); $wa = $s['whatsapp']; $u->bind_param("s", $wa); $u->execute();
                dbm_log($conn, $actor, 'reset_lunch', $serial); flash('success', 'Lunch token reset. The student can collect it again.'); break;
            case 'delete_student':
                if (trim((string)($_POST['confirm'] ?? '')) !== $serial) throw new Exception('Type the serial number to confirm.');
                if ($is_admin) {
                    $d = $conn->prepare("DELETE FROM attendance_log WHERE serial_number=?"); $d->bind_param("s", $serial); $d->execute();
                    $d = $conn->prepare("DELETE FROM registrations WHERE id=?"); $d->bind_param("i", $sid); $d->execute();
                    dbm_log($conn, $actor, 'student_delete', "$serial " . $s['student_name']); flash('success', 'Student deleted.'); go(surl());
                }
                // a department removes only ITS events from the student (the whole row goes when nothing is left)
                $t = array_filter(vl_split($s['tech_events'] ?? ''), function ($x) use ($scope) { return !isset($scope[$x]); });
                $n = array_filter(vl_split($s['non_tech_events'] ?? ''), function ($x) use ($scope) { return !isset($scope[$x]); });
                foreach ($evs as $x) { if (isset($scope[$x])) { $d = $conn->prepare("DELETE FROM attendance_log WHERE serial_number=? AND event_name=?"); $d->bind_param("ss", $serial, $x); $d->execute(); } }
                if (!$t && !$n) { $d = $conn->prepare("DELETE FROM registrations WHERE id=?"); $d->bind_param("i", $sid); $d->execute(); flash('success', 'Student removed from your events (no events left, the registration was deleted).'); dbm_log($conn, $actor, 'student_delete', $serial); go(surl()); }
                $tc = csv_of($t); $nc = csv_of($n); $u = $conn->prepare("UPDATE registrations SET tech_events=?, non_tech_events=? WHERE id=?"); $u->bind_param("ssi", $tc, $nc, $sid); $u->execute();
                dbm_log($conn, $actor, 'student_unregister', $serial); flash('success', 'Student removed from your events.'); go(surl());
            default: throw new Exception('Unknown action.');
        }
    } catch (Throwable $e) { flash('danger', $e->getMessage()); }
    go(surl($sid ? ['sid' => $sid] : []));
}

// ---------------------------------------------------------------- page data
$flash = $_SESSION['sm_flash'] ?? null; unset($_SESSION['sm_flash']);
$sid = (int)($_GET['sid'] ?? 0);
$student = null;
if ($sid) { $student = load_student($conn, $sid); if (!$student || (!$is_admin && !mine(vl_events_of($student), $scope))) { flash('danger', 'Student not found.'); go(surl()); } }
$q = trim((string)($_GET['q'] ?? '')); $pg = max(1, (int)($_GET['p'] ?? 1)); $per = 20;
$rows = []; $total = 0; $pages = 1;
if (!$student) {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $res = $conn->prepare("SELECT * FROM registrations WHERE (? = '' OR student_name LIKE ? OR serial_number LIKE ? OR whatsapp LIKE ? OR college LIKE ? OR email LIKE ?) ORDER BY id DESC");
    $res->bind_param("ssssss", $q, $like, $like, $like, $like, $like); $res->execute();
    $all = [];
    foreach ($res->get_result()->fetch_all(MYSQLI_ASSOC) as $r) { if ($is_admin || mine(vl_events_of($r), $scope)) $all[] = $r; }
    $total = count($all); $pages = max(1, (int)ceil($total / $per)); $pg = min($pg, $pages); $rows = array_slice($all, ($pg - 1) * $per, $per);
}
$log_all = vl_log_all($conn);
?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Students Manager</title>
<link href="assets/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="assets/css/fontawesome.min.css"><link href="assets/css/poppins.css" rel="stylesheet">
<style>
:root{--navy:#0a1a33;--teal:#0f766e;--ink:#0f172a;--slate:#64748b;--line:#e2e8f0}*{font-family:'Poppins',sans-serif;box-sizing:border-box}
body{background:radial-gradient(1000px 420px at 50% -10%,#e6f0fb,rgba(230,240,251,0) 70%),#f5f8fc;color:var(--ink);padding-bottom:60px}
@keyframes up{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}.in{animation:up .5s cubic-bezier(.2,.8,.2,1) both}
.head{background:linear-gradient(120deg,var(--navy),#123d63 60%,var(--teal));color:#fff;border-radius:18px;padding:16px 20px;box-shadow:0 14px 30px rgba(11,42,74,.25)}.head a{color:#fff}
.card-x{background:#fff;border:1px solid var(--line);border-radius:18px;box-shadow:0 8px 24px rgba(15,23,42,.06);padding:20px;margin-top:16px}
table.t{font-size:13px}table.t th{color:var(--slate);font-size:12px;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap}table.t td{vertical-align:middle}
.btn{transition:transform .15s}.btn:hover{transform:translateY(-1px)}.btn-teal{background:var(--teal);color:#fff;border:0}.btn-teal:hover{background:#0d6a63;color:#fff}
.chip{display:inline-block;font-size:11px;border-radius:999px;padding:2px 9px;margin:1px;background:#e0ecff;color:#1d4ed8}.chip.n{background:#e6f7f1;color:#0f766e}
.form-control,.form-select{border-radius:10px;border:1.5px solid var(--line)}.form-control:focus{border-color:#2dd4bf;box-shadow:0 0 0 .2rem rgba(45,212,191,.18)}
@media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style></head><body><div class="container mt-3" style="max-width:1100px">
<div class="head d-flex justify-content-between align-items-center flex-wrap gap-2 in"><h5 class="mb-0 fw-bold"><i class="fas fa-user-pen me-2"></i>Students Manager<?= $is_admin ? '' : ' - ' . h($dept) ?></h5>
<div class="small d-flex gap-3"><span><i class="fas fa-user-shield me-1"></i><?= h($actor) ?></span><a class="text-decoration-none" href="<?= h($home) ?>"><i class="fas fa-gauge me-1"></i>Dashboard</a></div></div>
<?php if ($flash): ?><div class="alert alert-<?= h($flash[0]) ?> py-2 fw-semibold mt-3 in"><?= h($flash[1]) ?></div><?php endif; ?>

<?php if (!$student): ?>
<div class="card-x in"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><h6 class="fw-bold mb-0"><i class="fas fa-users text-primary me-2"></i><?= $total ?> student<?= $total === 1 ? '' : 's' ?></h6>
<form class="d-flex gap-1" method="GET"><input type="hidden" name="role" value="<?= h($role) ?>"><input name="q" value="<?= h($q) ?>" class="form-control form-control-sm" placeholder="Name, serial, phone, college, email" style="width:280px"><button class="btn btn-sm btn-teal"><i class="fas fa-search"></i></button></form></div>
<div class="table-responsive"><table class="table t table-hover"><thead><tr><th>Serial</th><th>Student</th><th>College</th><th>WhatsApp</th><th>Events</th><th>Validation</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): $map = vl_map($r, $log_all); $v1 = 0; $v2 = 0; foreach ($map as $i) { if ($i['v1'] !== null) $v1++; if ($i['v2'] !== null) $v2++; } ?>
<tr><td class="fw-bold text-success"><?= h($r['serial_number']) ?></td><td class="fw-bold"><?= h($r['student_name']) ?></td><td><?= h($r['college']) ?></td><td><?= h($r['whatsapp']) ?></td>
<td><?php foreach (vl_split($r['tech_events'] ?? '') as $x) echo '<span class="chip">' . h($x) . '</span>'; foreach (vl_split($r['non_tech_events'] ?? '') as $x) echo '<span class="chip n">' . h($x) . '</span>'; ?></td>
<td class="small text-nowrap">1st: <b><?= $v1 ?></b> &middot; 2nd: <b><?= $v2 ?></b><?= !empty($r['lunch_redeemed_at']) ? ' &middot; <span class="text-success">lunch</span>' : '' ?></td>
<td><a class="btn btn-sm btn-outline-primary" href="<?= h(surl(['sid' => $r['id']])) ?>"><i class="fas fa-pen me-1"></i>Open</a></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No students found.</td></tr><?php endif; ?></tbody></table></div>
<?php if ($pages > 1): ?><nav class="d-flex gap-1 flex-wrap"><?php for ($i = 1; $i <= $pages; $i++): ?><a class="btn btn-sm <?= $i === $pg ? 'btn-teal' : 'btn-outline-secondary' ?>" href="<?= h(surl(['q' => $q, 'p' => $i])) ?>"><?= $i ?></a><?php endfor; ?></nav><?php endif; ?></div>

<?php else:
    $cur_t = vl_split($student['tech_events'] ?? ''); $cur_n = vl_split($student['non_tech_events'] ?? ''); $map = vl_map($student, $log_all);
?>
<div class="card-x in"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><h6 class="fw-bold mb-0"><a class="text-decoration-none text-muted" href="<?= h(surl()) ?>"><i class="fas fa-arrow-left me-1"></i></a> <?= h($student['student_name']) ?> <span class="text-success small"><?= h($student['serial_number']) ?></span></h6></div>
<form method="POST"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="role" value="<?= h($role) ?>"><input type="hidden" name="sid" value="<?= (int)$student['id'] ?>"><input type="hidden" name="action" value="save_student">
<div class="row g-3">
<div class="col-md-6"><label class="small fw-bold">Name</label><input class="form-control" name="student_name" value="<?= h($student['student_name']) ?>" required maxlength="150"></div>
<div class="col-md-3"><label class="small fw-bold">Gender</label><input class="form-control" name="gender" value="<?= h($student['gender'] ?? '') ?>" maxlength="20"></div>
<div class="col-md-3"><label class="small fw-bold">WhatsApp (10 digits)</label><input class="form-control" name="whatsapp" value="<?= h($student['whatsapp']) ?>" required pattern="[0-9]{10}" maxlength="10" inputmode="numeric"></div>
<div class="col-md-6"><label class="small fw-bold">Email</label><input class="form-control" type="email" name="email" value="<?= h($student['email'] ?? '') ?>" maxlength="150"></div>
<div class="col-md-6"><label class="small fw-bold">College</label><input class="form-control" name="college" value="<?= h($student['college'] ?? '') ?>" maxlength="200"></div>
<div class="col-md-4"><label class="small fw-bold">City</label><input class="form-control" name="city" value="<?= h($student['city'] ?? '') ?>" maxlength="100"></div>
<div class="col-md-5"><label class="small fw-bold">Course</label><input class="form-control" name="course" value="<?= h($student['course'] ?? '') ?>" maxlength="100"></div>
<div class="col-md-3"><label class="small fw-bold">Year</label><input class="form-control" name="year" value="<?= h($student['year'] ?? '') ?>" maxlength="20"></div></div>
<div class="row g-3 mt-1"><?php foreach (['tech' => ['Technical events', $cur_t], 'non' => ['Non-technical events', $cur_n]] as $kind => $info): ?>
<div class="col-md-6"><label class="small fw-bold d-block mb-1"><?= $info[0] ?></label>
<?php $any = false; foreach ($all_events as $en => $k): if ($k !== $kind) continue; $any = true; $mineev = isset($scope[$en]); ?>
<label class="d-block small <?= $mineev ? '' : 'text-muted' ?>"><input type="checkbox" name="<?= $kind === 'tech' ? 'tech' : 'nontech' ?>[]" value="<?= h($en) ?>" <?= in_array($en, $info[1], true) ? 'checked' : '' ?> <?= $mineev ? '' : 'disabled' ?>> <?= h($en) ?><?= $mineev ? '' : ' (other department)' ?></label>
<?php endforeach; if (!$any): ?><span class="small text-muted">No events.</span><?php endif; ?></div><?php endforeach; ?></div>
<div class="small text-muted mt-2">Removing an event also removes that event's validations of this student.</div>
<button class="btn btn-teal fw-bold mt-3"><i class="fas fa-floppy-disk me-1"></i>Save student</button></form></div>

<div class="card-x in"><h6 class="fw-bold"><i class="fas fa-clipboard-check text-primary me-2"></i>Validations &amp; lunch</h6>
<div class="table-responsive"><table class="table t"><thead><tr><th>Event</th><th>1st validation</th><th>2nd validation</th><th></th></tr></thead><tbody>
<?php foreach ($map as $en => $i): $m = isset($scope[$en]); ?><tr><td class="fw-bold"><?= h($en) ?></td><td><?= h(vl_fmt($i['v1'])) ?><div class="small text-muted"><?= h($i['by1']) ?></div></td><td><?= h(vl_fmt($i['v2'])) ?><div class="small text-muted"><?= h($i['by2']) ?></div></td>
<td class="text-nowrap"><?php if ($m && ($i['v1'] !== null || $i['v2'] !== null)): ?>
<form method="POST" class="d-inline" onsubmit="return confirm('Reset?');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="role" value="<?= h($role) ?>"><input type="hidden" name="sid" value="<?= (int)$student['id'] ?>"><input type="hidden" name="event" value="<?= h($en) ?>">
<?php if ($i['v2'] !== null): ?><button name="action" value="reset_v2" class="btn btn-sm btn-outline-warning py-0">Reset 2nd</button><?php endif; ?> <button name="action" value="reset_attendance" class="btn btn-sm btn-outline-danger py-0">Reset attendance</button></form><?php elseif (!$m): ?><span class="small text-muted">other department</span><?php endif; ?></td></tr>
<?php endforeach; if (!$map): ?><tr><td colspan="4" class="text-muted">No events.</td></tr><?php endif; ?></tbody></table></div>
<div class="d-flex align-items-center gap-3 flex-wrap mt-2"><span class="small">Lunch token: <b><?= !empty($student['lunch_redeemed_at']) ? 'given on ' . h(vl_fmt($student['lunch_redeemed_at'])) . ' (' . h($student['lunch_redeemed_by']) . ')' : 'not given' ?></b></span>
<?php if (!empty($student['lunch_redeemed_at'])): ?><form method="POST" onsubmit="return confirm('Reset the lunch token?');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="role" value="<?= h($role) ?>"><input type="hidden" name="sid" value="<?= (int)$student['id'] ?>"><input type="hidden" name="action" value="reset_lunch"><button class="btn btn-sm btn-outline-warning"><i class="fas fa-rotate-left me-1"></i>Reset lunch token</button></form><?php endif; ?></div></div>

<div class="card-x in" style="border-color:#f1b0b0;background:#fff9f9"><h6 class="fw-bold text-danger"><i class="fas fa-triangle-exclamation me-2"></i>Delete</h6>
<div class="small text-muted mb-2"><?= $is_admin ? 'Deletes the whole registration and its validations.' : 'Removes this student from YOUR events (the registration is deleted when no events remain).' ?></div>
<form method="POST" class="d-flex gap-2 flex-wrap" onsubmit="return confirm('Delete? This cannot be undone.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="role" value="<?= h($role) ?>"><input type="hidden" name="sid" value="<?= (int)$student['id'] ?>"><input type="hidden" name="action" value="delete_student">
<input name="confirm" class="form-control form-control-sm" style="width:260px" placeholder="type: <?= h($student['serial_number']) ?>" autocomplete="off" required><button class="btn btn-sm btn-danger fw-bold">Delete</button></form></div>
<?php endif; ?>
</div></body></html>
