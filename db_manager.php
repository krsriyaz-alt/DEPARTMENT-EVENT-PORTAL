<?php
// db_manager.php - admin-only database manager (tables, rows, structure, SQL console, backup / restore)
error_reporting(E_ALL);
ini_set('display_errors', 0);
require_once __DIR__ . '/dbm_lib.php';
dbm_start_session();
if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
include 'db_connect.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn->set_charset('utf8mb4');
dbm_boot($conn);

$actor = 'Admin';
$csrf = dbm_csrf();
function h($v) { return dbm_h($v); }
function flash($t, $m) { $_SESSION['dbm_flash'] = [$t, $m]; }
function go($u) { header('Location: ' . $u); exit; }
function url($p = []) { return 'db_manager.php' . ($p ? '?' . http_build_query($p) : ''); }

// ---------------------------------------------------------------- 1. re-authentication (15 minutes, renewed while you work)
if (!dbm_sudo_active()) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unlock') {
        $now = time();
        $_SESSION['dbm_fail'] = array_values(array_filter($_SESSION['dbm_fail'] ?? [], function ($t) use ($now) { return $t > $now - 300; }));
        if (!dbm_csrf_ok()) { $err = 'Page expired. Please try again.'; }
        elseif (count($_SESSION['dbm_fail']) >= 6) { $err = 'Too many attempts. Please wait a few minutes.'; }
        elseif (dbm_admin_password_ok($conn, (string)($_POST['password'] ?? ''))) { dbm_sudo_renew(); dbm_log($conn, $actor, 'unlock', 'Database Manager opened'); go($_SERVER['REQUEST_URI']); }
        else { $_SESSION['dbm_fail'][] = $now; $err = 'Incorrect admin password.'; }
    }
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Database Manager - confirm it is you</title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="assets/css/fontawesome.min.css"><link href="assets/css/poppins.css" rel="stylesheet">
    <style>*{font-family:'Poppins',sans-serif}body{min-height:100vh;display:flex;align-items:center;justify-content:center;background:linear-gradient(160deg,#07142a,#0d2a45);padding:20px}
    .c{width:100%;max-width:420px;background:#fff;border-radius:22px;overflow:hidden;box-shadow:0 30px 70px rgba(0,0,0,.45)}.t{background:linear-gradient(135deg,#0a1a33,#1e3a8a);color:#fff;padding:26px;text-align:center}
    .t i{font-size:1.8rem;margin-bottom:8px}.b{padding:24px}.f{height:50px;border-radius:13px}.go{width:100%;height:50px;border:0;border-radius:13px;color:#fff;font-weight:600;background:linear-gradient(135deg,#0a1a33,#1d4ed8)}</style></head>
    <body><div class="c"><div class="t"><i class="fas fa-database"></i><h5 class="mb-1 fw-bold">Database Manager</h5><div class="small opacity-75">Confirm it is you to continue</div></div>
    <div class="b"><?php if ($err): ?><div class="alert alert-danger py-2 small"><?= h($err) ?></div><?php endif; ?>
    <form method="POST"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="unlock">
    <input type="password" name="password" class="form-control f mb-3" placeholder="Admin password" required autofocus autocomplete="current-password">
    <button class="go"><i class="fas fa-unlock-keyhole me-2"></i>Open Database Manager</button></form>
    <div class="text-center mt-3 small"><a href="dashboard.php?role=admin" class="text-decoration-none text-muted"><i class="fas fa-arrow-left me-1"></i>Back to dashboard</a></div></div></div></body></html><?php
    exit;
}
dbm_sudo_renew();

if (isset($_GET['lock'])) { unset($_SESSION['dbm_sudo']); go('dashboard.php?role=admin'); }

// ---------------------------------------------------------------- 2. downloads
if (isset($_GET['download'])) {
    $what = (string)$_GET['download'];
    $name = 'igorionz_' . date('Ymd_His') . '.sql';
    if ($what === 'snap' && dbm_snapshot_ok($_GET['f'] ?? '')) {
        dbm_log($conn, $actor, 'download', 'snapshot ' . $_GET['f']);
        header('Content-Type: application/sql; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $_GET['f'] . '"'); header('Cache-Control: no-store');
        readfile(dbm_backup_dir() . '/' . $_GET['f']); exit;
    }
    $tables = [];
    if ($what === 'all') { foreach (dbm_tables($conn) as $t) { $tables[] = $t['name']; } $name = 'igorionz_full_' . date('Ymd_His') . '.sql'; }
    elseif ($what === 'table' && dbm_table_exists($conn, (string)($_GET['t'] ?? ''))) { $tables = [$_GET['t']]; $name = 'table_' . $_GET['t'] . '_' . date('Ymd_His') . '.sql'; }
    if ($tables) {
        $with = empty($_GET['nodata']);
        dbm_log($conn, $actor, 'download', ($with ? 'data+structure ' : 'structure only ') . implode(',', $tables));
        header('Content-Type: application/sql; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $name . '"'); header('Cache-Control: no-store');
        dbm_dump_to($conn, $tables, $with, function ($s) { echo $s; });
        exit;
    }
    go(url());
}

// ---------------------------------------------------------------- 3. actions
$sql_result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!dbm_csrf_ok()) { flash('danger', 'Page expired. Please try again.'); go(url()); }
    $a = (string)($_POST['action'] ?? '');
    $back = (string)($_POST['back'] ?? '');
    if (strpos($back, 'db_manager.php') !== 0) { $back = url(); }
    $tbl = (string)($_POST['t'] ?? '');
    $need_table = function () use ($conn, &$tbl) { if (!dbm_table_exists($conn, $tbl)) { throw new Exception('Table not found.'); } return $tbl; };
    $confirm_ok = function ($expect) { return trim((string)($_POST['confirm'] ?? '')) === $expect; };
    $core_ok = function ($is_core) { return !$is_core || !empty($_POST['core_ok']); };
    $bind_exec = function ($sql, $vals) use ($conn) {
        $st = $conn->prepare($sql);
        if ($vals) { $st->bind_param(str_repeat('s', count($vals)), ...$vals); }
        $st->execute();
        return $st;
    };
    // values coming from the row form
    $row_values = function ($cols, $insert) {
        $names = []; $vals = []; $f = $_POST['f'] ?? []; $n = $_POST['n'] ?? [];
        foreach ($cols as $c) {
            $col = $c['Field']; $type = strtolower($c['Type']);
            $auto = stripos($c['Extra'], 'auto_increment') !== false;
            if (!empty($n[$col]) && $c['Null'] === 'YES') { $names[] = $col; $vals[] = null; continue; }
            if (!isset($f[$col])) continue;
            $v = (string)$f[$col];
            if ($v === '') {
                if ($insert && ($auto || $c['Default'] !== null || $c['Null'] === 'YES')) continue;
                if (!$insert && $c['Null'] === 'YES' && preg_match('/int|decimal|float|double|date|time|year/', $type)) { $names[] = $col; $vals[] = null; continue; }
            }
            if (preg_match('/^(datetime|timestamp)/', $type) && strpos($v, 'T') !== false) { $v = str_replace('T', ' ', $v); if (strlen($v) === 16) $v .= ':00'; }
            $names[] = $col; $vals[] = $v;
        }
        return [$names, $vals];
    };
    $pk_where = function ($cols) {
        $pk = dbm_pk_cols($cols); if (!$pk) throw new Exception('This table has no primary key, so rows cannot be edited here. Add a primary key in Structure.');
        $w = []; $vals = [];
        foreach ($pk as $p) { if (!isset($_POST['pk'][$p])) throw new Exception('Row identity missing.'); $w[] = dbm_qi($p) . '=?'; $vals[] = (string)$_POST['pk'][$p]; }
        return [implode(' AND ', $w), $vals];
    };

    try {
        switch ($a) {
            // ----- tables
            case 'create_table':
                $n = trim((string)($_POST['name'] ?? ''));
                if (!dbm_ident_ok($n)) throw new Exception('Table name: letters, numbers and underscore only (start with a letter).');
                if (dbm_table_exists($conn, $n)) throw new Exception('A table with that name already exists.');
                $conn->query("CREATE TABLE " . dbm_qi($n) . " (id INT AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                dbm_log($conn, $actor, 'create_table', $n); flash('success', "Table $n created with an id column. Add its columns in Structure."); go(url(['v' => 'structure', 't' => $n]));
            case 'rename_table':
                $need_table(); $new = trim((string)($_POST['new'] ?? ''));
                if (dbm_is_core_table($tbl)) throw new Exception('This table is used by the site code, so it cannot be renamed.');
                if (!dbm_ident_ok($new) || dbm_table_exists($conn, $new)) throw new Exception('Choose a new, unused table name.');
                dbm_snapshot($conn, 'before-rename-table');
                $conn->query("RENAME TABLE " . dbm_qi($tbl) . " TO " . dbm_qi($new));
                dbm_log($conn, $actor, 'rename_table', "$tbl -> $new"); flash('success', "Renamed $tbl to $new."); go(url());
            case 'truncate_table':
            case 'drop_table':
                $need_table();
                if (!$confirm_ok($tbl)) throw new Exception('Type the table name to confirm.');
                if (!$core_ok(dbm_is_core_table($tbl))) throw new Exception('This table is used by the site. Tick the extra confirmation box to continue.');
                $snap = dbm_snapshot($conn, ($a === 'drop_table' ? 'before-drop-' : 'before-empty-') . $tbl);
                $conn->query(($a === 'drop_table' ? 'DROP TABLE ' : 'TRUNCATE TABLE ') . dbm_qi($tbl));
                dbm_log($conn, $actor, $a, $tbl . ' (snapshot ' . $snap . ')'); flash('success', ($a === 'drop_table' ? "Table $tbl dropped." : "Table $tbl emptied.") . ' A safety snapshot was saved first (Backup tab).'); go(url());

            // ----- rows
            case 'row_insert':
                $need_table(); $cols = dbm_columns($conn, $tbl);
                list($names, $vals) = $row_values($cols, true);
                $sql = $names ? 'INSERT INTO ' . dbm_qi($tbl) . ' (' . implode(',', array_map('dbm_qi', $names)) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')' : 'INSERT INTO ' . dbm_qi($tbl) . ' () VALUES ()';
                $st = $bind_exec($sql, $vals);
                dbm_log($conn, $actor, 'row_insert', $tbl . ' id ' . $st->insert_id); flash('success', 'Row added.'); break;
            case 'row_update':
                $need_table(); $cols = dbm_columns($conn, $tbl);
                list($names, $vals) = $row_values($cols, false);
                list($w, $wv) = $pk_where($cols);
                if (!$names) throw new Exception('Nothing to change.');
                $set = implode(',', array_map(function ($c) { return dbm_qi($c) . '=?'; }, $names));
                $bind_exec('UPDATE ' . dbm_qi($tbl) . " SET $set WHERE $w", array_merge($vals, $wv));
                dbm_log($conn, $actor, 'row_update', $tbl . ' ' . json_encode($_POST['pk'])); flash('success', 'Row saved.'); break;
            case 'row_delete':
                $need_table(); $cols = dbm_columns($conn, $tbl); list($w, $wv) = $pk_where($cols);
                $st = $bind_exec('DELETE FROM ' . dbm_qi($tbl) . " WHERE $w", $wv);
                dbm_log($conn, $actor, 'row_delete', $tbl . ' ' . json_encode($_POST['pk'])); flash('success', $st->affected_rows . ' row deleted.'); break;

            // ----- structure
            case 'col_add':
            case 'col_modify':
                $need_table(); $cols = dbm_columns($conn, $tbl); $names = array_column($cols, 'Field');
                $c = trim((string)($_POST['col'] ?? ''));
                list($ty, $er) = dbm_type_sql($_POST['type'] ?? '', $_POST['len'] ?? '');
                if ($er) throw new Exception($er);
                if (!dbm_ident_ok($c)) throw new Exception('Column name: letters, numbers and underscore only (start with a letter).');
                $null = !empty($_POST['null']) ? ' NULL' : ' NOT NULL';
                $def = dbm_default_sql($conn, $_POST['default'] ?? '');
                if (!empty($_POST['null']) === false && strtoupper(trim((string)($_POST['default'] ?? ''))) === 'NULL') throw new Exception('A NOT NULL column cannot default to NULL.');
                if ($a === 'col_add') {
                    if (in_array($c, $names, true)) throw new Exception('That column already exists.');
                    $after = trim((string)($_POST['after'] ?? ''));
                    $pos = ($after === '__first') ? ' FIRST' : (in_array($after, $names, true) ? ' AFTER ' . dbm_qi($after) : '');
                    $conn->query('ALTER TABLE ' . dbm_qi($tbl) . ' ADD COLUMN ' . dbm_qi($c) . ' ' . $ty . $null . $def . $pos);
                    dbm_log($conn, $actor, 'col_add', "$tbl.$c $ty"); flash('success', "Column $c added.");
                } else {
                    if (!in_array($c, $names, true)) throw new Exception('Column not found.');
                    if (!$core_ok(dbm_is_core_col($tbl, $c))) throw new Exception('The site code uses this column. Tick the extra confirmation box to change it.');
                    $extra = ''; foreach ($cols as $x) { if ($x['Field'] === $c && stripos($x['Extra'], 'auto_increment') !== false) $extra = ' AUTO_INCREMENT'; }
                    dbm_snapshot($conn, 'before-change-column');
                    $conn->query('ALTER TABLE ' . dbm_qi($tbl) . ' MODIFY COLUMN ' . dbm_qi($c) . ' ' . $ty . $null . $def . $extra);
                    dbm_log($conn, $actor, 'col_modify', "$tbl.$c $ty"); flash('success', "Column $c updated.");
                }
                $back = url(['v' => 'structure', 't' => $tbl]); break;
            case 'col_rename':
                $need_table(); $cols = dbm_columns($conn, $tbl); $old = trim((string)($_POST['old'] ?? '')); $new = trim((string)($_POST['new'] ?? ''));
                $cur = null; foreach ($cols as $x) { if ($x['Field'] === $old) $cur = $x; }
                if (!$cur) throw new Exception('Column not found.');
                if (dbm_is_core_col($tbl, $old)) throw new Exception('The site code uses this column name, so it cannot be renamed.');
                if (!dbm_ident_ok($new) || in_array($new, array_column($cols, 'Field'), true)) throw new Exception('Choose a new, unused column name.');
                dbm_snapshot($conn, 'before-rename-column');
                $conn->query('ALTER TABLE ' . dbm_qi($tbl) . ' CHANGE ' . dbm_qi($old) . ' ' . dbm_qi($new) . ' ' . dbm_col_def($cur, $conn));
                dbm_log($conn, $actor, 'col_rename', "$tbl.$old -> $new"); flash('success', "Column renamed to $new."); $back = url(['v' => 'structure', 't' => $tbl]); break;
            case 'col_drop':
                $need_table(); $cols = dbm_columns($conn, $tbl); $c = trim((string)($_POST['col'] ?? ''));
                if (!in_array($c, array_column($cols, 'Field'), true)) throw new Exception('Column not found.');
                if (!$confirm_ok($c)) throw new Exception('Type the column name to confirm.');
                if (!$core_ok(dbm_is_core_col($tbl, $c))) throw new Exception('The site code uses this column. Tick the extra confirmation box to drop it.');
                $snap = dbm_snapshot($conn, 'before-drop-column');
                $conn->query('ALTER TABLE ' . dbm_qi($tbl) . ' DROP COLUMN ' . dbm_qi($c));
                dbm_log($conn, $actor, 'col_drop', "$tbl.$c (snapshot $snap)"); flash('success', "Column $c dropped. A safety snapshot was saved first."); $back = url(['v' => 'structure', 't' => $tbl]); break;
            case 'idx_add':
                $need_table(); $cols = array_column(dbm_columns($conn, $tbl), 'Field'); $nm = trim((string)($_POST['name'] ?? '')); $pick = (array)($_POST['cols'] ?? []);
                $pick = array_values(array_filter($pick, function ($x) use ($cols) { return in_array($x, $cols, true); }));
                if (!dbm_ident_ok($nm) || !$pick) throw new Exception('Give the index a name and choose at least one column.');
                $conn->query('ALTER TABLE ' . dbm_qi($tbl) . (!empty($_POST['unique']) ? ' ADD UNIQUE INDEX ' : ' ADD INDEX ') . dbm_qi($nm) . ' (' . implode(',', array_map('dbm_qi', $pick)) . ')');
                dbm_log($conn, $actor, 'idx_add', "$tbl $nm"); flash('success', "Index $nm added."); $back = url(['v' => 'structure', 't' => $tbl]); break;
            case 'idx_drop':
                $need_table(); $nm = trim((string)($_POST['name'] ?? ''));
                $names = array_column(dbm_indexes($conn, $tbl), 'name');
                if ($nm === 'PRIMARY' || !in_array($nm, $names, true)) throw new Exception('Index not found.');
                $conn->query('ALTER TABLE ' . dbm_qi($tbl) . ' DROP INDEX ' . dbm_qi($nm));
                dbm_log($conn, $actor, 'idx_drop', "$tbl $nm"); flash('success', "Index $nm dropped."); $back = url(['v' => 'structure', 't' => $tbl]); break;
            case 'pk_set':
                $need_table(); $cols = dbm_columns($conn, $tbl); $names = array_column($cols, 'Field');
                $pick = array_values(array_filter((array)($_POST['cols'] ?? []), function ($x) use ($names) { return in_array($x, $names, true); }));
                if (!$pick) throw new Exception('Choose at least one column for the primary key.');
                dbm_snapshot($conn, 'before-primary-key');
                $conn->query('ALTER TABLE ' . dbm_qi($tbl) . (dbm_pk_cols($cols) ? ' DROP PRIMARY KEY,' : '') . ' ADD PRIMARY KEY (' . implode(',', array_map('dbm_qi', $pick)) . ')');
                dbm_log($conn, $actor, 'pk_set', "$tbl " . implode(',', $pick)); flash('success', 'Primary key saved.'); $back = url(['v' => 'structure', 't' => $tbl]); break;

            // ----- SQL console (the result is shown on the same page)
            case 'sql_run':
                $sql = (string)($_POST['sql'] ?? '');
                list($okc, $kind, $erc) = dbm_console_check($sql);
                if (!$okc) { $sql_result = ['error' => $erc, 'sql' => $sql]; break; }
                if ($kind === 'write') {
                    if (empty($_POST['write_ok'])) { $sql_result = ['error' => 'This statement changes data or structure. Tick the confirmation box to run it.', 'sql' => $sql]; break; }
                    $snap = dbm_snapshot($conn, 'before-sql');
                }
                $stmt = dbm_split_sql($sql)[0];
                $res = $conn->query($stmt);
                $aff = $conn->affected_rows;     // read it BEFORE the log insert below overwrites it
                dbm_log($conn, $actor, 'sql_' . $kind, mb_substr(preg_replace('/\s+/', ' ', $stmt), 0, 400));
                if ($res instanceof mysqli_result) {
                    $fields = array_map(function ($f) { return $f->name; }, $res->fetch_fields()); $rows = []; $more = false;
                    while ($r = $res->fetch_row()) { if (count($rows) >= 500) { $more = true; break; } $rows[] = $r; }
                    $sql_result = ['sql' => $sql, 'fields' => $fields, 'rows' => $rows, 'more' => $more];
                } else { $sql_result = ['sql' => $sql, 'msg' => 'Done. Rows affected: ' . $aff . (isset($snap) && $snap ? '. A safety snapshot was saved first.' : '')]; }
                break;

            // ----- backup / restore / snapshots
            case 'snap_create':
                $n = dbm_snapshot($conn, 'manual'); if (!$n) throw new Exception('Could not write the snapshot (is the folder writable?).');
                dbm_log($conn, $actor, 'snapshot', $n); flash('success', 'Snapshot saved: ' . $n); break;
            case 'snap_delete':
                if (!dbm_snapshot_ok($_POST['f'] ?? '')) throw new Exception('Snapshot not found.');
                @unlink(dbm_backup_dir() . '/' . $_POST['f']); dbm_log($conn, $actor, 'snapshot_delete', $_POST['f']); flash('success', 'Snapshot deleted.'); break;
            case 'snap_restore':
            case 'restore_upload':
                if (!$confirm_ok('RESTORE')) throw new Exception('Type RESTORE to confirm.');
                if ($a === 'snap_restore') {
                    if (!dbm_snapshot_ok($_POST['f'] ?? '')) throw new Exception('Snapshot not found.');
                    $sql = file_get_contents(dbm_backup_dir() . '/' . $_POST['f']); $src = $_POST['f'];
                } else {
                    $fl = $_FILES['sqlfile'] ?? null;
                    if (!$fl || $fl['error'] !== UPLOAD_ERR_OK) throw new Exception($fl && $fl['error'] === UPLOAD_ERR_INI_SIZE ? 'The file is larger than this server allows (' . ini_get('upload_max_filesize') . ').' : 'Choose a .sql file to upload.');
                    if (!preg_match('/\.sql$/i', $fl['name']) || $fl['size'] > 20 * 1048576) throw new Exception('Upload a .sql file (up to 20 MB).');
                    $sql = file_get_contents($fl['tmp_name']); $src = $fl['name'];
                    if (strpos($sql, "\0") !== false) throw new Exception('That does not look like a SQL text file.');
                }
                $pre = dbm_snapshot($conn, 'before-restore');
                list($okr, $cnt, $er) = dbm_restore($conn, (string)$sql);
                dbm_boot($conn);
                if (!$okr) { dbm_log($conn, $actor, 'restore_failed', "$src: $er (pre-restore snapshot $pre)"); throw new Exception($er . ' Your data before the restore is in snapshot ' . $pre . '.'); }
                dbm_log($conn, $actor, 'restore', "$src: $cnt statements (pre-restore snapshot $pre)"); flash('success', "Restore finished ($cnt statements). The state before it was saved as $pre."); break;
            default: flash('danger', 'Unknown action.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    if ($sql_result === null) { go($back); }
}

// ---------------------------------------------------------------- 4. page data
$view = (string)($_GET['v'] ?? 'tables');
if (!in_array($view, ['tables', 'browse', 'structure', 'sql', 'backup', 'log'], true)) { $view = 'tables'; }
if ($sql_result !== null) { $view = 'sql'; }
$t = (string)($_GET['t'] ?? '');
if (($view === 'browse' || $view === 'structure') && !dbm_table_exists($conn, $t)) { flash('danger', 'Table not found.'); go(url()); }
$flash = $_SESSION['dbm_flash'] ?? null; unset($_SESSION['dbm_flash']);
$tables = dbm_tables($conn);
function tabs($view, $t) {
    $items = [['tables', 'fa-table-list', 'Tables'], ['sql', 'fa-terminal', 'SQL'], ['backup', 'fa-box-archive', 'Backup & Restore'], ['log', 'fa-clock-rotate-left', 'Activity']];
    $o = '<div class="tabs">';
    foreach ($items as $i) { $on = ($view === $i[0]) || ($i[0] === 'tables' && in_array($view, ['browse', 'structure'], true)); $o .= '<a class="tab' . ($on ? ' on' : '') . '" href="' . h(url(['v' => $i[0]])) . '"><i class="fas ' . $i[1] . ' me-1"></i>' . $i[2] . '</a>'; }
    return $o . '</div>';
}
function cell($v) { if ($v === null) return '<em class="text-muted">NULL</em>'; $s = (string)$v; return '<span title="' . h($s) . '">' . h(mb_strlen($s) > 80 ? mb_substr($s, 0, 80) . '...' : $s) . '</span>'; }
function back_field($u) { return '<input type="hidden" name="back" value="' . h($u) . '">'; }
?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Database Manager</title>
<link href="assets/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="assets/css/fontawesome.min.css"><link href="assets/css/poppins.css" rel="stylesheet">
<style>
:root{--navy:#0a1a33;--teal:#0f766e;--ink:#0f172a;--slate:#64748b;--line:#e2e8f0}*{font-family:'Poppins',sans-serif;box-sizing:border-box}
body{background:radial-gradient(1000px 420px at 50% -10%,#e6f0fb,rgba(230,240,251,0) 70%),#f5f8fc;color:var(--ink);padding-bottom:60px}
@keyframes up{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}.in{animation:up .5s cubic-bezier(.2,.8,.2,1) both}
.head{background:linear-gradient(120deg,var(--navy),#123d63 60%,var(--teal));color:#fff;border-radius:18px;padding:16px 20px;box-shadow:0 14px 30px rgba(11,42,74,.25)}
.head a{color:#fff}.card-x{background:#fff;border:1px solid var(--line);border-radius:18px;box-shadow:0 8px 24px rgba(15,23,42,.06);padding:20px}
.tabs{display:flex;gap:6px;flex-wrap:wrap;background:#eef2f7;border-radius:14px;padding:5px;margin:16px 0}.tab{padding:9px 16px;border-radius:10px;text-decoration:none;color:var(--slate);font-weight:600;font-size:.88rem;transition:.2s}
.tab:hover{color:var(--navy)}.tab.on{background:#fff;color:var(--navy);box-shadow:0 4px 12px rgba(15,23,42,.1)}
table.t{font-size:13px}table.t th{color:var(--slate);font-size:12px;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap}table.t td{vertical-align:middle}
.btn{transition:transform .15s}.btn:hover{transform:translateY(-1px)}.btn-teal{background:var(--teal);color:#fff;border:0}.btn-teal:hover{background:#0d6a63;color:#fff}
.core{background:#fff3cd;color:#8a6d1f;font-size:11px;border-radius:999px;padding:2px 9px;font-weight:600}.danger-zone{border:1px dashed #f1b0b0;background:#fff7f7;border-radius:12px;padding:12px;margin-top:8px}
textarea.sql{font-family:Consolas,monospace;font-size:13px;min-height:130px}.mono{font-family:Consolas,monospace;font-size:12px}
@media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style></head><body>
<div class="container mt-3" style="max-width:1180px">
<div class="head d-flex justify-content-between align-items-center flex-wrap gap-2 in"><h5 class="mb-0 fw-bold"><i class="fas fa-database me-2"></i>Database Manager</h5>
<div class="small d-flex gap-3 align-items-center"><span><i class="fas fa-user-shield me-1"></i>Admin</span><a class="text-decoration-none" href="dashboard.php?role=admin"><i class="fas fa-gauge me-1"></i>Dashboard</a><a class="text-decoration-none" href="db_manager.php?lock=1"><i class="fas fa-lock me-1"></i>Lock now</a></div></div>
<?= tabs($view, $t) ?>
<?php if ($flash): ?><div class="alert alert-<?= h($flash[0]) ?> py-2 fw-semibold in"><?= h($flash[1]) ?></div><?php endif; ?>

<?php if ($view === 'tables'): ?>
<div class="card-x in"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><h6 class="fw-bold mb-0"><i class="fas fa-table-list text-primary me-2"></i><?= count($tables) ?> tables</h6>
<form method="POST" class="d-flex gap-2"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="create_table"><input name="name" class="form-control form-control-sm" placeholder="new_table_name" required style="width:200px"><button class="btn btn-teal btn-sm fw-bold"><i class="fas fa-plus me-1"></i>Create table</button></form></div>
<div class="table-responsive"><table class="table t table-hover"><thead><tr><th>Table</th><th>Rows</th><th>Engine</th><th>Size</th><th>Actions</th></tr></thead><tbody>
<?php foreach ($tables as $tb): $core = dbm_is_core_table($tb['name']); ?>
<tr><td class="fw-bold"><?= h($tb['name']) ?> <?php if ($core): ?><span class="core" title="The site code uses this table">core</span><?php endif; ?></td><td><?= (int)$tb['rows'] ?></td><td><?= h($tb['engine']) ?></td><td><?= h(dbm_human_size($tb['size'])) ?></td>
<td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="<?= h(url(['v' => 'browse', 't' => $tb['name']])) ?>"><i class="fas fa-table me-1"></i>Browse</a>
<a class="btn btn-sm btn-outline-secondary" href="<?= h(url(['v' => 'structure', 't' => $tb['name']])) ?>"><i class="fas fa-sitemap me-1"></i>Structure</a>
<a class="btn btn-sm btn-outline-success" href="<?= h(url(['download' => 'table', 't' => $tb['name']])) ?>"><i class="fas fa-download me-1"></i>Export</a>
<details class="d-inline-block ms-1"><summary class="btn btn-sm btn-outline-danger"><i class="fas fa-triangle-exclamation me-1"></i>Danger</summary>
<div class="danger-zone position-absolute bg-white shadow" style="z-index:5;width:340px">
<?php if (!$core): ?><form method="POST" class="mb-2"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="rename_table"><input type="hidden" name="t" value="<?= h($tb['name']) ?>"><div class="input-group input-group-sm"><input name="new" class="form-control" placeholder="new name" required><button class="btn btn-outline-secondary">Rename</button></div></form><?php endif; ?>
<form method="POST" onsubmit="return confirm('Continue? A safety snapshot is saved first.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="t" value="<?= h($tb['name']) ?>">
<input name="confirm" class="form-control form-control-sm mb-2" placeholder="type: <?= h($tb['name']) ?>" autocomplete="off" required>
<?php if ($core): ?><label class="small d-block mb-2 text-danger"><input type="checkbox" name="core_ok" value="1"> The site uses this table - I understand</label><?php endif; ?>
<button name="action" value="truncate_table" class="btn btn-sm btn-warning fw-bold">Empty table</button> <button name="action" value="drop_table" class="btn btn-sm btn-danger fw-bold">Drop table</button></form></div></details></td></tr>
<?php endforeach; ?></tbody></table></div></div>

<?php elseif ($view === 'browse'):
    $cols = dbm_columns($conn, $t); $pk = dbm_pk_cols($cols); $colnames = array_column($cols, 'Field');
    $per = 25; $pg = max(1, (int)($_GET['p'] ?? 1)); $q = trim((string)($_GET['q'] ?? ''));
    $sort = in_array($_GET['s'] ?? '', $colnames, true) ? $_GET['s'] : ($pk[0] ?? $colnames[0] ?? ''); $dir = (($_GET['d'] ?? '') === 'desc') ? 'DESC' : 'ASC';
    $where = ''; $params = [];
    if ($q !== '') { $parts = []; foreach ($cols as $c) { $parts[] = 'CAST(' . dbm_qi($c['Field']) . ' AS CHAR) LIKE ?'; $params[] = '%' . addcslashes($q, '%_\\') . '%'; } $where = ' WHERE ' . implode(' OR ', $parts); }
    $cst = $conn->prepare('SELECT COUNT(*) AS c FROM ' . dbm_qi($t) . $where); if ($params) { $cst->bind_param(str_repeat('s', count($params)), ...$params); } $cst->execute(); $total = (int)$cst->get_result()->fetch_assoc()['c'];
    $pages = max(1, (int)ceil($total / $per)); $pg = min($pg, $pages);
    $sst = $conn->prepare('SELECT * FROM ' . dbm_qi($t) . $where . ($sort !== '' ? ' ORDER BY ' . dbm_qi($sort) . " $dir" : '') . ' LIMIT ' . (int)$per . ' OFFSET ' . (int)(($pg - 1) * $per)); if ($params) { $sst->bind_param(str_repeat('s', count($params)), ...$params); } $sst->execute(); $rows = $sst->get_result()->fetch_all(MYSQLI_ASSOC);
    $self = ['v' => 'browse', 't' => $t, 'q' => $q, 's' => $sort, 'd' => strtolower($dir)];
    $edit = null;
    if (isset($_GET['edit']) && $pk) { $ed = json_decode(base64_decode((string)$_GET['edit'], true) ?: '', true); if (is_array($ed)) { $w = []; $v = []; foreach ($pk as $p) { if (!isset($ed[$p])) { $w = []; break; } $w[] = dbm_qi($p) . '=?'; $v[] = (string)$ed[$p]; } if ($w) { $es = $conn->prepare('SELECT * FROM ' . dbm_qi($t) . ' WHERE ' . implode(' AND ', $w) . ' LIMIT 1'); $es->bind_param(str_repeat('s', count($v)), ...$v); $es->execute(); $edit = $es->get_result()->fetch_assoc() ?: null; } } }
    function field_html($c, $val, $isnew) {
        $type = strtolower($c['Type']); $name = 'f[' . h($c['Field']) . ']'; $auto = stripos($c['Extra'], 'auto_increment') !== false; $o = '<div class="col-md-4"><label class="small fw-bold mb-1">' . h($c['Field']) . ' <span class="text-muted fw-normal">' . h($c['Type']) . '</span></label>';
        $dis = ($auto && !$isnew) ? ' disabled' : '';
        if ($val !== null && preg_match('/^(datetime|timestamp)/', $type)) { $val = str_replace(' ', 'T', substr((string)$val, 0, 16)); }
        if (preg_match('/text/', $type)) { $o .= '<textarea class="form-control form-control-sm" rows="3" name="' . $name . '"' . $dis . '>' . h($val) . '</textarea>'; }
        elseif (preg_match('/^enum\((.*)\)$/i', $c['Type'], $m)) { preg_match_all("/'((?:[^']|'')*)'/", $m[1], $mm); $o .= '<select class="form-select form-select-sm" name="' . $name . '">'; foreach ($mm[1] as $ev) { $ev = str_replace("''", "'", $ev); $o .= '<option' . ($ev === (string)$val ? ' selected' : '') . '>' . h($ev) . '</option>'; } $o .= '</select>'; }
        else { $it = preg_match('/^(datetime|timestamp)/', $type) ? 'datetime-local' : (preg_match('/^date$/', $type) ? 'date' : (preg_match('/^time/', $type) ? 'time' : (preg_match('/int|decimal|float|double/', $type) ? 'number" step="any' : 'text'))); $o .= '<input type="' . $it . '" class="form-control form-control-sm" name="' . $name . '" value="' . h($val) . '"' . ($auto && $isnew ? ' placeholder="auto"' : '') . $dis . '>'; }
        if ($c['Null'] === 'YES') { $o .= '<label class="small text-muted"><input type="checkbox" name="n[' . h($c['Field']) . ']" value="1"' . ($val === null && !$isnew ? ' checked' : '') . '> NULL</label>'; }
        return $o . '</div>';
    }
?>
<div class="card-x in"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
<h6 class="fw-bold mb-0"><a href="<?= h(url()) ?>" class="text-decoration-none text-muted"><i class="fas fa-arrow-left me-1"></i></a> <i class="fas fa-table text-primary me-1"></i><?= h($t) ?> <span class="text-muted fw-normal small">(<?= $total ?> rows)</span></h6>
<div class="d-flex gap-2 flex-wrap"><form class="d-flex gap-1" method="GET"><input type="hidden" name="v" value="browse"><input type="hidden" name="t" value="<?= h($t) ?>"><input name="q" value="<?= h($q) ?>" class="form-control form-control-sm" placeholder="Search all columns"><button class="btn btn-sm btn-outline-secondary"><i class="fas fa-search"></i></button></form>
<a class="btn btn-sm btn-outline-secondary" href="<?= h(url(['v' => 'structure', 't' => $t])) ?>"><i class="fas fa-sitemap me-1"></i>Structure</a>
<?php if ($pk): ?><a class="btn btn-sm btn-teal" href="<?= h(url($self + ['add' => 1])) ?>"><i class="fas fa-plus me-1"></i>Add row</a><?php endif; ?></div></div>
<?php if (!$pk): ?><div class="alert alert-warning py-2 small">This table has no primary key, so its rows are read-only here. Add a primary key in <a href="<?= h(url(['v' => 'structure', 't' => $t])) ?>">Structure</a> to edit them.</div><?php endif; ?>
<?php if ($pk && (isset($_GET['add']) || $edit)): $isnew = !$edit; ?>
<form method="POST" class="p-3 mb-3 rounded-3" style="background:#f8fafc;border:1px solid var(--line)"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="action" value="<?= $isnew ? 'row_insert' : 'row_update' ?>"><?= back_field(url($self)) ?>
<?php if (!$isnew): foreach ($pk as $p): ?><input type="hidden" name="pk[<?= h($p) ?>]" value="<?= h($edit[$p]) ?>"><?php endforeach; endif; ?>
<div class="fw-bold mb-2"><?= $isnew ? 'Add a row' : 'Edit row' ?></div><div class="row g-2"><?php foreach ($cols as $c) { echo field_html($c, $isnew ? ($c['Default'] ?? null) : $edit[$c['Field']], $isnew); } ?></div>
<div class="mt-3 d-flex gap-2"><button class="btn btn-teal fw-bold"><i class="fas fa-floppy-disk me-1"></i>Save</button><a class="btn btn-outline-secondary" href="<?= h(url($self)) ?>">Cancel</a></div></form>
<?php endif; ?>
<div class="table-responsive"><table class="table t table-hover"><thead><tr><?php if ($pk): ?><th></th><?php endif; foreach ($colnames as $cn): $nd = ($sort === $cn && $dir === 'ASC') ? 'desc' : 'asc'; ?><th><a class="text-decoration-none text-reset" href="<?= h(url(['v' => 'browse', 't' => $t, 'q' => $q, 's' => $cn, 'd' => $nd])) ?>"><?= h($cn) ?><?= $sort === $cn ? ($dir === 'ASC' ? ' &uarr;' : ' &darr;') : '' ?></a></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($rows as $r): $pkv = []; foreach ($pk as $p) { $pkv[$p] = $r[$p]; } ?>
<tr><?php if ($pk): ?><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary py-0" href="<?= h(url($self + ['edit' => base64_encode(json_encode($pkv))])) ?>">Edit</a>
<form method="POST" class="d-inline" onsubmit="return confirm('Delete this row?');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="row_delete"><input type="hidden" name="t" value="<?= h($t) ?>"><?= back_field(url($self)) ?><?php foreach ($pkv as $pn => $pvv): ?><input type="hidden" name="pk[<?= h($pn) ?>]" value="<?= h($pvv) ?>"><?php endforeach; ?><button class="btn btn-sm btn-outline-danger py-0">Delete</button></form></td><?php endif; ?>
<?php foreach ($colnames as $cn): ?><td><?= cell($r[$cn]) ?></td><?php endforeach; ?></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="<?= count($colnames) + 1 ?>" class="text-center text-muted py-4">No rows.</td></tr><?php endif; ?></tbody></table></div>
<?php if ($pages > 1): ?><nav class="d-flex gap-1 flex-wrap"><?php for ($i = 1; $i <= $pages; $i++): ?><a class="btn btn-sm <?= $i === $pg ? 'btn-teal' : 'btn-outline-secondary' ?>" href="<?= h(url($self + ['p' => $i])) ?>"><?= $i ?></a><?php endfor; ?></nav><?php endif; ?></div>

<?php elseif ($view === 'structure'):
    $cols = dbm_columns($conn, $t); $idx = dbm_indexes($conn, $t); $core = dbm_is_core_table($t); $types = dbm_types();
    $back = url(['v' => 'structure', 't' => $t]);
    $typeform = function ($sel = '', $len = '', $null = false, $def = '') use ($types) { $o = '<select name="type" class="form-select form-select-sm">'; foreach (array_keys($types) as $ty) { $o .= '<option' . ($ty === $sel ? ' selected' : '') . '>' . $ty . '</option>'; } return $o . '</select>'; };
?>
<div class="card-x in mb-3"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><h6 class="fw-bold mb-0"><a href="<?= h(url()) ?>" class="text-decoration-none text-muted"><i class="fas fa-arrow-left me-1"></i></a> <i class="fas fa-sitemap text-primary me-1"></i><?= h($t) ?> <?php if ($core): ?><span class="core">core</span><?php endif; ?></h6>
<a class="btn btn-sm btn-outline-primary" href="<?= h(url(['v' => 'browse', 't' => $t])) ?>"><i class="fas fa-table me-1"></i>Browse rows</a></div>
<?php if ($core): ?><div class="alert alert-warning py-2 small"><i class="fas fa-triangle-exclamation me-1"></i>The site code uses this table. Columns marked <span class="core">core</span> cannot be renamed, and changing or dropping them needs an extra confirmation.</div><?php endif; ?>
<div class="table-responsive"><table class="table t table-hover"><thead><tr><th>#</th><th>Column</th><th>Type</th><th>Null</th><th>Default</th><th>Extra</th><th></th></tr></thead><tbody>
<?php foreach ($cols as $i => $c): $cc = dbm_is_core_col($t, $c['Field']); ?>
<tr><td><?= $i + 1 ?></td><td class="fw-bold"><?= h($c['Field']) ?> <?= $c['Key'] === 'PRI' ? '<i class="fas fa-key text-warning" title="primary key"></i>' : '' ?> <?= $cc ? '<span class="core">core</span>' : '' ?></td><td class="mono"><?= h($c['Type']) ?></td><td><?= h($c['Null']) ?></td><td><?= cell($c['Default']) ?></td><td><?= h($c['Extra']) ?></td>
<td class="text-nowrap"><details class="d-inline-block"><summary class="btn btn-sm btn-outline-secondary py-0">Change</summary><div class="danger-zone position-absolute bg-white shadow" style="z-index:5;width:380px;border-color:#cbd5e1;background:#fff">
<form method="POST" class="mb-2"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="col_modify"><input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="col" value="<?= h($c['Field']) ?>"><?= back_field($back) ?>
<div class="row g-1"><div class="col-6"><?= $typeform(strtoupper(preg_replace('/\(.*$/', '', $c['Type']))) ?></div><div class="col-6"><input name="len" class="form-control form-control-sm" placeholder="length" value="<?= h(preg_match('/\((.*)\)/', $c['Type'], $lm) ? $lm[1] : '') ?>"></div>
<div class="col-6"><input name="default" class="form-control form-control-sm" placeholder="default (NULL / text)" value="<?= h($c['Default']) ?>"></div><div class="col-6"><label class="small"><input type="checkbox" name="null" value="1" <?= $c['Null'] === 'YES' ? 'checked' : '' ?>> allow NULL</label></div></div>
<?php if ($cc): ?><label class="small d-block text-danger mt-1"><input type="checkbox" name="core_ok" value="1"> The site uses this column - I understand</label><?php endif; ?><button class="btn btn-sm btn-teal mt-2">Update type</button></form>
<?php if (!$cc): ?><form method="POST" class="mb-2"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="col_rename"><input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="old" value="<?= h($c['Field']) ?>"><?= back_field($back) ?><div class="input-group input-group-sm"><input name="new" class="form-control" placeholder="new name" required><button class="btn btn-outline-secondary">Rename</button></div></form><?php endif; ?>
<form method="POST" onsubmit="return confirm('Drop this column and its data? A safety snapshot is saved first.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="col_drop"><input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="col" value="<?= h($c['Field']) ?>"><?= back_field($back) ?>
<input name="confirm" class="form-control form-control-sm mb-1" placeholder="type: <?= h($c['Field']) ?>" autocomplete="off" required><?php if ($cc): ?><label class="small d-block text-danger"><input type="checkbox" name="core_ok" value="1"> The site uses this column - I understand</label><?php endif; ?><button class="btn btn-sm btn-danger mt-1">Drop column</button></form></div></details></td></tr>
<?php endforeach; ?></tbody></table></div></div>

<div class="row g-3"><div class="col-lg-6"><div class="card-x in h-100"><h6 class="fw-bold"><i class="fas fa-plus text-success me-2"></i>Add a column</h6>
<form method="POST"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="col_add"><input type="hidden" name="t" value="<?= h($t) ?>"><?= back_field($back) ?>
<div class="row g-2"><div class="col-md-6"><input name="col" class="form-control form-control-sm" placeholder="column_name" required></div><div class="col-md-6"><?= $typeform() ?></div>
<div class="col-md-4"><input name="len" class="form-control form-control-sm" placeholder="length (VARCHAR 255)"></div><div class="col-md-4"><input name="default" class="form-control form-control-sm" placeholder="default (optional)"></div>
<div class="col-md-4"><select name="after" class="form-select form-select-sm"><option value="">at the end</option><option value="__first">first</option><?php foreach ($cols as $c): ?><option value="<?= h($c['Field']) ?>">after <?= h($c['Field']) ?></option><?php endforeach; ?></select></div>
<div class="col-12"><label class="small"><input type="checkbox" name="null" value="1" checked> allow NULL (leave unticked to make it required)</label></div></div><button class="btn btn-teal btn-sm fw-bold mt-2"><i class="fas fa-plus me-1"></i>Add column</button></form></div></div>
<div class="col-lg-6"><div class="card-x in h-100"><h6 class="fw-bold"><i class="fas fa-bolt text-warning me-2"></i>Indexes &amp; primary key</h6>
<table class="table t"><tbody><?php foreach ($idx as $ix): ?><tr><td class="fw-bold"><?= h($ix['name']) ?></td><td><?= $ix['unique'] ? 'unique' : 'index' ?></td><td class="mono"><?= h(implode(', ', $ix['cols'])) ?></td><td><?php if ($ix['name'] !== 'PRIMARY'): ?><form method="POST" class="d-inline" onsubmit="return confirm('Drop this index?');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="idx_drop"><input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="name" value="<?= h($ix['name']) ?>"><?= back_field($back) ?><button class="btn btn-sm btn-outline-danger py-0">Drop</button></form><?php endif; ?></td></tr><?php endforeach; if (!$idx): ?><tr><td class="text-muted">No indexes.</td></tr><?php endif; ?></tbody></table>
<form method="POST"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="t" value="<?= h($t) ?>"><?= back_field($back) ?><div class="row g-2"><div class="col-12"><select name="cols[]" multiple class="form-select form-select-sm" size="4"><?php foreach ($cols as $c): ?><option><?= h($c['Field']) ?></option><?php endforeach; ?></select><div class="small text-muted">Hold Ctrl to choose several columns.</div></div>
<div class="col-6"><input name="name" class="form-control form-control-sm" placeholder="index_name"></div><div class="col-6"><label class="small"><input type="checkbox" name="unique" value="1"> unique</label></div></div>
<button name="action" value="idx_add" class="btn btn-sm btn-teal mt-2">Add index</button> <button name="action" value="pk_set" class="btn btn-sm btn-outline-warning mt-2" onclick="return confirm('Make the chosen columns the primary key?');">Set as primary key</button></form></div></div></div>

<?php elseif ($view === 'sql'): $sv = $sql_result['sql'] ?? ''; ?>
<div class="card-x in"><h6 class="fw-bold"><i class="fas fa-terminal text-primary me-2"></i>SQL console</h6>
<div class="small text-muted mb-2">One statement at a time. Reading (SELECT, SHOW, DESCRIBE) is free. Anything that changes data or structure needs the confirmation box and saves a safety snapshot first.</div>
<form method="POST"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="sql_run"><textarea name="sql" class="form-control sql" placeholder="SELECT * FROM registrations LIMIT 20" required><?= h($sv) ?></textarea>
<div class="d-flex align-items-center gap-3 flex-wrap mt-2"><button class="btn btn-teal fw-bold"><i class="fas fa-play me-1"></i>Run</button><label class="small"><input type="checkbox" name="write_ok" value="1"> I understand this changes data or structure</label></div></form>
<?php if ($sql_result): ?><hr><?php if (!empty($sql_result['error'])): ?><div class="alert alert-danger py-2"><?= h($sql_result['error']) ?></div>
<?php elseif (isset($sql_result['msg'])): ?><div class="alert alert-success py-2"><?= h($sql_result['msg']) ?></div>
<?php else: ?><div class="small text-muted mb-2"><?= count($sql_result['rows']) ?> row(s)<?= $sql_result['more'] ? ' (first 500 shown)' : '' ?></div><div class="table-responsive"><table class="table t table-hover"><thead><tr><?php foreach ($sql_result['fields'] as $f): ?><th><?= h($f) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach ($sql_result['rows'] as $r): ?><tr><?php foreach ($r as $v): ?><td><?= cell($v) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; endif; ?></div>

<?php elseif ($view === 'backup'): $snaps = dbm_snapshots(); ?>
<div class="row g-3"><div class="col-lg-6"><div class="card-x in h-100"><h6 class="fw-bold"><i class="fas fa-download text-success me-2"></i>Download a backup</h6>
<p class="small text-muted">A .sql file with every table (structure and data). Keep it somewhere safe - it contains passwords and student data.</p>
<a class="btn btn-teal fw-bold" href="<?= h(url(['download' => 'all'])) ?>"><i class="fas fa-database me-1"></i>Download full backup</a>
<a class="btn btn-outline-secondary" href="<?= h(url(['download' => 'all', 'nodata' => 1])) ?>">Structure only</a></div></div>
<div class="col-lg-6"><div class="card-x in h-100"><h6 class="fw-bold"><i class="fas fa-upload text-danger me-2"></i>Restore from a .sql file</h6>
<p class="small text-muted">Replaces the tables found in the file. Only dump-style statements are accepted. The current state is saved as a snapshot first. Max <?= h(ini_get('upload_max_filesize')) ?>.</p>
<form method="POST" enctype="multipart/form-data" onsubmit="return confirm('Restore now? Tables in the file will be replaced.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="restore_upload"><input type="hidden" name="back" value="db_manager.php?v=backup">
<input type="file" name="sqlfile" accept=".sql" class="form-control form-control-sm mb-2" required><input name="confirm" class="form-control form-control-sm mb-2" placeholder="type: RESTORE" autocomplete="off" required><button class="btn btn-danger fw-bold"><i class="fas fa-rotate-left me-1"></i>Restore</button></form></div></div></div>
<div class="card-x in mt-3"><div class="d-flex justify-content-between align-items-center mb-2"><h6 class="fw-bold mb-0"><i class="fas fa-camera text-primary me-2"></i>Snapshots <span class="text-muted fw-normal small">(automatic safety copies, the newest 15 are kept)</span></h6>
<form method="POST"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="snap_create"><input type="hidden" name="back" value="db_manager.php?v=backup"><button class="btn btn-sm btn-teal fw-bold"><i class="fas fa-plus me-1"></i>Take a snapshot now</button></form></div>
<div class="table-responsive"><table class="table t table-hover"><thead><tr><th>File</th><th>When</th><th>Size</th><th></th></tr></thead><tbody>
<?php foreach ($snaps as $s): ?><tr><td class="mono"><?= h($s['name']) ?></td><td><?= h(date('d M Y, h:i A', $s['time'])) ?></td><td><?= h(dbm_human_size($s['size'])) ?></td><td class="text-nowrap">
<a class="btn btn-sm btn-outline-success py-0" href="<?= h(url(['download' => 'snap', 'f' => $s['name']])) ?>">Download</a>
<form method="POST" class="d-inline" onsubmit="return confirm('Restore this snapshot? Your current data is snapshotted first.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="back" value="db_manager.php?v=backup"><input type="hidden" name="f" value="<?= h($s['name']) ?>"><input type="hidden" name="confirm" value="RESTORE"><button name="action" value="snap_restore" class="btn btn-sm btn-outline-danger py-0">Restore</button>
<button name="action" value="snap_delete" class="btn btn-sm btn-outline-secondary py-0" onclick="return confirm('Delete this snapshot?');">Delete</button></form></td></tr>
<?php endforeach; if (!$snaps): ?><tr><td colspan="4" class="text-center text-muted py-3">No snapshots yet.</td></tr><?php endif; ?></tbody></table></div></div>

<?php else: $log = $conn->query("SELECT at, actor, action, detail FROM admin_activity_log ORDER BY id DESC LIMIT 200")->fetch_all(MYSQLI_ASSOC); ?>
<div class="card-x in"><h6 class="fw-bold"><i class="fas fa-clock-rotate-left text-primary me-2"></i>Activity log <span class="text-muted fw-normal small">(last 200 actions of the database tools)</span></h6>
<div class="table-responsive"><table class="table t table-hover"><thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th></tr></thead><tbody>
<?php foreach ($log as $l): ?><tr><td class="text-nowrap"><?= h($l['at']) ?></td><td><?= h($l['actor']) ?></td><td><span class="badge bg-secondary"><?= h($l['action']) ?></span></td><td class="mono"><?= h($l['detail']) ?></td></tr><?php endforeach; if (!$log): ?><tr><td colspan="4" class="text-center text-muted py-3">Nothing yet.</td></tr><?php endif; ?></tbody></table></div></div>
<?php endif; ?>
</div><script src="assets/js/bootstrap.bundle.min.js"></script></body></html>
