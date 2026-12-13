<?php
/*
 * dbm_lib.php - shared helpers for db_manager.php, students_manager.php and departments_manager.php
 *  - CSRF token, admin re-authentication ("sudo" for 15 minutes), activity log
 *  - identifier checks, table/column info, the list of CORE tables the site code depends on
 *  - SQL dump (backup), safe statement splitter, restore, automatic snapshots
 *  - guard for the SQL console
 */
if (!function_exists('dbm_boot')) {

    function dbm_start_session() {
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.gc_maxlifetime', '28800');
            session_set_cookie_params(0);
            session_start();
        }
    }
    function dbm_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

    function dbm_csrf() {
        if (empty($_SESSION['dbm_csrf'])) { $_SESSION['dbm_csrf'] = bin2hex(random_bytes(24)); }
        return $_SESSION['dbm_csrf'];
    }
    function dbm_csrf_ok() { return isset($_POST['csrf']) && is_string($_POST['csrf']) && hash_equals(dbm_csrf(), $_POST['csrf']); }

    function dbm_boot($conn) {
        $conn->query("CREATE TABLE IF NOT EXISTS admin_activity_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actor VARCHAR(120) NOT NULL DEFAULT '',
            action VARCHAR(80) NOT NULL DEFAULT '',
            detail TEXT NULL,
            KEY idx_log_at (at)
        ) DEFAULT CHARSET=utf8mb4");
    }
    function dbm_log($conn, $actor, $action, $detail) {
        $detail = mb_substr((string)$detail, 0, 2000);
        $q = $conn->prepare("INSERT INTO admin_activity_log (actor, action, detail) VALUES (?, ?, ?)");
        $q->bind_param("sss", $actor, $action, $detail);
        $q->execute();
    }

    // ---------- admin re-authentication (all database tools need it, valid 15 minutes, renewed while in use) ----------
    function dbm_password_matches($stored, $plain) {
        $stored = (string)$stored;
        if ($stored === '' || $plain === '') return false;
        $info = password_get_info($stored);
        return !empty($info['algo']) ? password_verify($plain, $stored) : hash_equals($stored, $plain);
    }
    function dbm_admin_password_ok($conn, $plain) {
        $r = $conn->query("SELECT password FROM admin_users");
        while ($r && ($x = $r->fetch_assoc())) { if (dbm_password_matches($x['password'], (string)$plain)) return true; }
        return false;
    }
    function dbm_sudo_active() { return !empty($_SESSION['dbm_sudo']) && $_SESSION['dbm_sudo'] > time(); }
    function dbm_sudo_renew() { $_SESSION['dbm_sudo'] = time() + 900; }

    // ---------- identifiers ----------
    function dbm_ident_ok($n) { return is_string($n) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $n) === 1; }
    function dbm_qi($n) { return '`' . str_replace('`', '``', (string)$n) . '`'; }

    // tables and columns the PHP code of the site depends on: they can be browsed and edited, but not renamed, and
    // dropping or emptying them needs an extra typed confirmation
    function dbm_core() {
        return [
            'admin_users' => ['id', 'username', 'password'],
            'site_settings' => ['id', 'site_title', 'is_registration_active', 'active_department', 'active_dept_email'],
            'dept_users' => ['id', 'department_name', 'username', 'password'],
            'registrations' => ['id', 'serial_number', 'student_name', 'whatsapp', 'tech_events', 'non_tech_events', 'attended_events'],
            'event_details' => ['id', 'event_name', 'category', 'department'],
            'attendance_log' => ['id', 'serial_number', 'event_name', 'stage', 'scanned_at'],
            'validation_timing' => ['department'],
            'certificate_templates' => ['id', 'department', 'name', 'config'],
            'certificate_design_presets' => ['id', 'department', 'name', 'config'],
            'certificate_fonts' => ['id', 'department', 'name', 'file'],
            'password_resets' => ['id', 'username', 'code_hash'],
            'admin_activity_log' => ['id'],
        ];
    }
    function dbm_is_core_table($t) { return array_key_exists($t, dbm_core()); }
    function dbm_is_core_col($t, $c) { $m = dbm_core(); return isset($m[$t]) && in_array($c, $m[$t], true); }

    function dbm_tables($conn) {
        $out = [];
        $r = $conn->query("SHOW TABLE STATUS");
        while ($r && ($x = $r->fetch_assoc())) {
            $out[] = ['name' => $x['Name'], 'rows' => (int)$x['Rows'], 'engine' => (string)$x['Engine'], 'size' => (int)$x['Data_length'] + (int)$x['Index_length']];
        }
        return $out;
    }
    function dbm_table_exists($conn, $t) {
        if (!dbm_ident_ok($t)) return false;
        $q = $conn->prepare("SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $q->bind_param("s", $t);
        $q->execute();
        return (int)$q->get_result()->fetch_assoc()['c'] > 0;
    }
    function dbm_columns($conn, $t) {
        $cols = [];
        $r = $conn->query("SHOW FULL COLUMNS FROM " . dbm_qi($t));
        while ($r && ($x = $r->fetch_assoc())) { $cols[] = $x; }
        return $cols;
    }
    function dbm_pk_cols($cols) { $o = []; foreach ($cols as $c) { if ($c['Key'] === 'PRI') $o[] = $c['Field']; } return $o; }
    function dbm_indexes($conn, $t) {
        $idx = [];
        $r = $conn->query("SHOW INDEX FROM " . dbm_qi($t));
        while ($r && ($x = $r->fetch_assoc())) {
            $k = $x['Key_name'];
            if (!isset($idx[$k])) $idx[$k] = ['name' => $k, 'unique' => (int)$x['Non_unique'] === 0, 'cols' => []];
            $idx[$k]['cols'][] = $x['Column_name'];
        }
        return array_values($idx);
    }
    function dbm_human_size($b) { if ($b >= 1048576) return round($b / 1048576, 1) . ' MB'; if ($b >= 1024) return round($b / 1024) . ' KB'; return $b . ' B'; }

    // column definition text from SHOW COLUMNS (used to keep a column as it is while renaming it)
    function dbm_col_def($c, $conn) {
        $d = $c['Type'];
        $d .= ($c['Null'] === 'YES') ? ' NULL' : ' NOT NULL';
        if ($c['Default'] !== null && stripos($c['Extra'], 'auto_increment') === false) {
            $def = $c['Default'];
            $d .= (preg_match('/^(CURRENT_TIMESTAMP|current_timestamp)(\(\d*\))?$/', $def)) ? ' DEFAULT ' . $def : " DEFAULT '" . $conn->real_escape_string($def) . "'";
        } elseif ($c['Default'] === null && $c['Null'] === 'YES') { $d .= ' DEFAULT NULL'; }
        if (stripos($c['Extra'], 'auto_increment') !== false) $d .= ' AUTO_INCREMENT';
        if (stripos($c['Extra'], 'on update current_timestamp') !== false) $d .= ' ON UPDATE CURRENT_TIMESTAMP';
        return $d;
    }

    // allowed column types for the "add / change column" forms
    function dbm_types() {
        return ['INT' => 0, 'BIGINT' => 0, 'SMALLINT' => 0, 'TINYINT' => 0, 'VARCHAR' => 1, 'CHAR' => 1, 'TEXT' => 0, 'MEDIUMTEXT' => 0, 'LONGTEXT' => 0,
                'DATE' => 0, 'DATETIME' => 0, 'TIMESTAMP' => 0, 'TIME' => 0, 'DECIMAL' => 2, 'FLOAT' => 0, 'DOUBLE' => 0];
    }
    // returns [sqlTypeText, error]
    function dbm_type_sql($type, $len) {
        $types = dbm_types();
        $type = strtoupper(trim((string)$type));
        if (!isset($types[$type])) return [null, 'Unknown column type.'];
        $len = trim((string)$len);
        if ($types[$type] === 1) {
            if (!ctype_digit($len) || (int)$len < 1 || (int)$len > 4000) return [null, 'Length for ' . $type . ' must be 1 - 4000.'];
            return [$type . '(' . (int)$len . ')', null];
        }
        if ($types[$type] === 2) {
            if ($len === '') $len = '10,2';
            if (!preg_match('/^\d{1,2},\d{1,2}$/', $len)) return [null, 'DECIMAL length must look like 10,2.'];
            return [$type . '(' . $len . ')', null];
        }
        return [$type, null];
    }
    // default clause: '' = none, 'NULL', 'CURRENT_TIMESTAMP' or a literal text
    function dbm_default_sql($conn, $def) {
        $def = (string)$def;
        if ($def === '') return '';
        if (strtoupper($def) === 'NULL') return ' DEFAULT NULL';
        if (strtoupper($def) === 'CURRENT_TIMESTAMP') return ' DEFAULT CURRENT_TIMESTAMP';
        return " DEFAULT '" . $conn->real_escape_string($def) . "'";
    }

    // ---------- backup: SQL dump (streamed, no mysqldump needed) ----------
    function dbm_dump_to($conn, $tables, $with_data, $emit) {
        $emit("-- Igorionz database dump\n-- Created: " . date('Y-m-d H:i:s') . "\n-- Restore with the Backup & Restore tab of Database Manager.\n\n");
        $emit("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        foreach ($tables as $t) {
            if (!dbm_ident_ok($t) || !dbm_table_exists($conn, $t)) continue;
            $cr = $conn->query("SHOW CREATE TABLE " . dbm_qi($t));
            $row = $cr ? $cr->fetch_row() : null;
            if (!$row) continue;
            $emit("-- ----------------------------\n-- Table: " . $t . "\n-- ----------------------------\n");
            $emit("DROP TABLE IF EXISTS " . dbm_qi($t) . ";\n" . $row[1] . ";\n\n");
            if (!$with_data) continue;
            $cols = []; $cr2 = $conn->query("SHOW COLUMNS FROM " . dbm_qi($t));
            while ($cr2 && ($c = $cr2->fetch_assoc())) { $cols[] = dbm_qi($c['Field']); }
            $res = $conn->query("SELECT * FROM " . dbm_qi($t), MYSQLI_USE_RESULT);
            $batch = []; $n = 0;
            while ($res && ($r = $res->fetch_row())) {
                $vals = [];
                foreach ($r as $v) { $vals[] = $v === null ? 'NULL' : "'" . $conn->real_escape_string((string)$v) . "'"; }
                $batch[] = '(' . implode(',', $vals) . ')';
                if (count($batch) >= 100) { $emit("INSERT INTO " . dbm_qi($t) . " (" . implode(',', $cols) . ") VALUES\n" . implode(",\n", $batch) . ";\n"); $batch = []; }
                $n++;
            }
            if ($res) { $res->free(); }
            if ($batch) { $emit("INSERT INTO " . dbm_qi($t) . " (" . implode(',', $cols) . ") VALUES\n" . implode(",\n", $batch) . ";\n"); }
            $emit("\n");
        }
        $emit("SET FOREIGN_KEY_CHECKS=1;\n");
    }

    // ---------- statement splitter that understands quotes and comments ----------
    function dbm_split_sql($sql) {
        $stmts = []; $cur = ''; $len = strlen($sql); $q = ''; $i = 0;
        while ($i < $len) {
            $ch = $sql[$i]; $nx = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($q !== '') {
                $cur .= $ch;
                if ($ch === '\\' && $q !== '`') { if ($i + 1 < $len) { $cur .= $sql[$i + 1]; $i++; } }
                elseif ($ch === $q) { if ($nx === $q) { $cur .= $nx; $i++; } else { $q = ''; } }
                $i++; continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') { $q = $ch; $cur .= $ch; $i++; continue; }
            if (($ch === '-' && $nx === '-' && ($i + 2 >= $len || preg_match('/\s/', $sql[$i + 2]))) || $ch === '#') {
                while ($i < $len && $sql[$i] !== "\n") { $i++; }
                continue;
            }
            if ($ch === '/' && $nx === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = ($end === false) ? $len : $end + 2;
                $cur .= ' ';
                continue;
            }
            if ($ch === ';') { if (trim($cur) !== '') $stmts[] = trim($cur); $cur = ''; $i++; continue; }
            $cur .= $ch; $i++;
        }
        if (trim($cur) !== '') $stmts[] = trim($cur);
        return $stmts;
    }

    // a restore file may only contain what a dump contains
    function dbm_restore_stmt_ok($s) {
        if (preg_match('/^SET\s+(NAMES\s+\w+|FOREIGN_KEY_CHECKS\s*=\s*[01]|SQL_MODE\s*=.*|TIME_ZONE\s*=.*|UNIQUE_CHECKS\s*=\s*[01])$/is', $s)) return true;
        if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?[A-Za-z_][A-Za-z0-9_]{0,63}`?$/i', $s)) return true;
        if (preg_match('/^CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?[A-Za-z_][A-Za-z0-9_]{0,63}`?\s*\(/is', $s) && !preg_match('/\bSELECT\b/i', $s)) return true;
        if (preg_match('/^INSERT\s+INTO\s+`?[A-Za-z_][A-Za-z0-9_]{0,63}`?\s*(\([^)]*\))?\s*VALUES\s*\(/is', $s)) return true;
        if (preg_match('/^(LOCK\s+TABLES\s+.+|UNLOCK\s+TABLES)$/is', $s)) return true;
        return false;
    }
    // returns [ok, executedCount, errorText]
    function dbm_restore($conn, $sql) {
        $stmts = dbm_split_sql($sql);
        if (!$stmts) return [false, 0, 'The file contains no SQL statements.'];
        foreach ($stmts as $k => $s) {
            if (!dbm_restore_stmt_ok($s)) return [false, 0, 'Statement ' . ($k + 1) . ' is not allowed in a restore file: ' . mb_substr(preg_replace('/\s+/', ' ', $s), 0, 80) . '...'];
        }
        @set_time_limit(120);
        $n = 0;
        try {
            foreach ($stmts as $s) { $conn->query($s); $n++; }
        } catch (Throwable $e) {
            return [false, $n, 'Stopped at statement ' . ($n + 1) . ': ' . $e->getMessage()];
        }
        return [true, $n, ''];
    }

    // ---------- snapshots (automatic safety copies before anything destructive) ----------
    function dbm_backup_dir() {
        $d = __DIR__ . '/db_backups';
        if (!is_dir($d)) { @mkdir($d, 0755, true); }
        if (is_dir($d)) {
            if (!file_exists($d . '/.htaccess')) { @file_put_contents($d . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"); }
            if (!file_exists($d . '/index.html')) { @file_put_contents($d . '/index.html', ''); }
        }
        return $d;
    }
    function dbm_snapshot($conn, $label) {
        $d = dbm_backup_dir();
        $label = preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$label)); $label = trim(substr($label, 0, 30), '-');
        $name = 'snap_' . date('Ymd_His') . '_' . ($label !== '' ? $label . '_' : '') . bin2hex(random_bytes(3)) . '.sql';
        $fh = @fopen($d . '/' . $name, 'wb');
        if (!$fh) return null;
        $tables = []; foreach (dbm_tables($conn) as $t) { $tables[] = $t['name']; }
        dbm_dump_to($conn, $tables, true, function ($s) use ($fh) { fwrite($fh, $s); });
        fclose($fh);
        $files = glob($d . '/snap_*.sql'); sort($files);                      // keep the newest 15
        while (count($files) > 15) { @unlink(array_shift($files)); }
        return $name;
    }
    function dbm_snapshots() {
        $out = []; $d = dbm_backup_dir();
        foreach (array_reverse(glob($d . '/snap_*.sql') ?: []) as $f) { $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)]; }
        return $out;
    }
    function dbm_snapshot_ok($name) { return is_string($name) && preg_match('/^snap_[0-9]{8}_[0-9]{6}_[a-z0-9-]*_?[0-9a-f]{6}\.sql$/', $name) === 1 && is_file(dbm_backup_dir() . '/' . $name); }

    // ---------- guard for the SQL console ----------
    // returns [ok, kind('read'|'write'), error]
    function dbm_console_check($sql) {
        $stmts = dbm_split_sql($sql);
        if (count($stmts) === 0) return [false, '', 'Type a statement first.'];
        if (count($stmts) > 1) return [false, '', 'Run one statement at a time.'];
        $s = $stmts[0];
        if (!preg_match('/^\s*([A-Za-z]+)/', $s, $m)) return [false, '', 'Not a valid statement.'];
        $first = strtoupper($m[1]);
        if (preg_match('/\b(INTO\s+(OUTFILE|DUMPFILE)|LOAD_FILE\s*\(|LOAD\s+DATA|GRANT\b|REVOKE\b|CREATE\s+USER|DROP\s+USER|ALTER\s+USER|SHUTDOWN|KILL\b|FLUSH\b|CREATE\s+(DATABASE|SCHEMA)|DROP\s+(DATABASE|SCHEMA)|SLEEP\s*\(|BENCHMARK\s*\()/i', $s)) {
            return [false, '', 'This statement is not allowed in the console.'];
        }
        if (in_array($first, ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN'], true)) return [true, 'read', ''];
        if (in_array($first, ['INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'ALTER', 'CREATE', 'DROP', 'TRUNCATE', 'RENAME'], true)) return [true, 'write', ''];
        return [false, '', $first . ' statements are not allowed in the console.'];
    }
}
