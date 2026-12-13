<?php
/*
 * validation_lib.php - two-step attendance validation, shared by
 *   scanner.php, track.php, certificate.php, lunch_counter.php, dashboard.php
 *
 *   1st validation  (check-in)     -> attendance is recorded
 *   2nd validation  (completion)   -> unlocks the certificate for that event and the lunch token
 *
 * Every validation is stored with its exact time and who scanned it (table attendance_log).
 * Attendance that was marked before this system existed (attended_events only) counts as a
 * 1st validation with an unknown time, so those students only need the 2nd validation.
 */

if (!function_exists('vl_boot')) {

    function vl_boot($conn) {
        $conn->query("CREATE TABLE IF NOT EXISTS attendance_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            serial_number VARCHAR(60) NOT NULL,
            event_name VARCHAR(190) NOT NULL,
            stage TINYINT NOT NULL,
            scanned_at DATETIME NOT NULL,
            scanned_by VARCHAR(120) NOT NULL DEFAULT '',
            UNIQUE KEY uq_att (serial_number, event_name, stage),
            KEY idx_att_serial (serial_number)
        ) DEFAULT CHARSET=utf8mb4");
        $c = $conn->query("SHOW COLUMNS FROM site_settings LIKE 'min_gap_minutes'");
        if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE site_settings ADD COLUMN min_gap_minutes INT DEFAULT 10"); }
        foreach (['lunch_enabled' => 'TINYINT(1) DEFAULT 0', 'lunch_info' => 'TEXT NULL'] as $col => $def) {
            $c = $conn->query("SHOW COLUMNS FROM site_settings LIKE '$col'");
            if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE site_settings ADD COLUMN $col $def"); }
        }
        foreach (['lunch_redeemed_at' => 'DATETIME NULL', 'lunch_redeemed_by' => "VARCHAR(100) DEFAULT ''"] as $col => $def) {
            $c = $conn->query("SHOW COLUMNS FROM registrations LIKE '$col'");
            if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE registrations ADD COLUMN $col $def"); }
        }
        vl_timing_boot($conn);
        $c = $conn->query("SHOW COLUMNS FROM registrations LIKE 'attended_events'");
        if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE registrations ADD COLUMN attended_events TEXT NULL"); }
    }

    // minutes that must pass between the 1st and the 2nd validation (0 = no waiting)
    function vl_min_gap($conn) {
        $r = $conn->query("SELECT min_gap_minutes FROM site_settings ORDER BY id DESC LIMIT 1");
        if ($r && $r->num_rows > 0) {
            $v = $r->fetch_assoc()['min_gap_minutes'];
            if ($v !== null && $v !== '') { return max(0, min(600, (int)$v)); }
        }
        return 10;
    }

    function vl_split($csv) {
        return array_values(array_filter(array_map('trim', explode(',', (string)$csv)), function ($v) { return $v !== '' && $v !== 'None'; }));
    }

    // every event the student registered for
    function vl_events_of($row) {
        return array_values(array_unique(array_merge(vl_split($row['tech_events'] ?? ''), vl_split($row['non_tech_events'] ?? ''))));
    }

    // all log rows, indexed [serial][event][stage] = ['at'=>..., 'by'=>...]
    function vl_log_all($conn) {
        $idx = [];
        $r = $conn->query("SELECT serial_number, event_name, stage, scanned_at, scanned_by FROM attendance_log");
        if ($r) { while ($x = $r->fetch_assoc()) { $idx[$x['serial_number']][$x['event_name']][(int)$x['stage']] = ['at' => $x['scanned_at'], 'by' => $x['scanned_by']]; } }
        return $idx;
    }

    function vl_log_one($conn, $serial) {
        $idx = [];
        $q = $conn->prepare("SELECT event_name, stage, scanned_at, scanned_by FROM attendance_log WHERE serial_number=?");
        $q->bind_param("s", $serial);
        $q->execute();
        $r = $q->get_result();
        if ($r) { while ($x = $r->fetch_assoc()) { $idx[$serial][$x['event_name']][(int)$x['stage']] = ['at' => $x['scanned_at'], 'by' => $x['scanned_by']]; } }
        return $idx;
    }

    /*
     * Per registered event: ['v1' => null|time|'' , 'v2' => null|time, 'by1' => .., 'by2' => ..]
     *   null = not done, '' = done earlier but the time was never recorded (old system)
     */
    function vl_map($row, $logIndex) {
        $serial = (string)($row['serial_number'] ?? '');
        $legacy = vl_split($row['attended_events'] ?? '');
        $map = [];
        foreach (vl_events_of($row) as $ev) {
            $s1 = $logIndex[$serial][$ev][1] ?? null;
            $s2 = $logIndex[$serial][$ev][2] ?? null;
            $v1 = $s1 ? $s1['at'] : (in_array($ev, $legacy, true) ? '' : null);
            $map[$ev] = ['v1' => $v1, 'v2' => $s2 ? $s2['at'] : null, 'by1' => $s1 ? $s1['by'] : '', 'by2' => $s2 ? $s2['by'] : ''];
        }
        return $map;
    }

    function vl_status($i) {
        if ($i['v2'] !== null) return 'completed';
        if ($i['v1'] !== null) return 'checkedin';
        return 'pending';
    }

    function vl_completed($map) {
        $out = [];
        foreach ($map as $ev => $i) { if ($i['v2'] !== null) $out[] = $ev; }
        return $out;
    }

    function vl_fmt($t, $unknown = 'Earlier') {
        if ($t === null) return '-';
        if ($t === '') return $unknown;
        $ts = strtotime($t);
        return $ts ? date('d M, h:i A', $ts) : $t;
    }

    function vl_lookup($conn, $serial) {
        $q = $conn->prepare("SELECT * FROM registrations WHERE serial_number=? LIMIT 1");
        $q->bind_param("s", $serial);
        $q->execute();
        $r = $q->get_result();
        return ($r && $r->num_rows > 0) ? $r->fetch_assoc() : null;
    }

    // seconds still to wait before the 2nd validation is allowed (0 = allowed now)
    function vl_wait_seconds($conn, $v1, $dept = null) {
        if ($v1 === null || $v1 === '') return 0;
        $gap = ($dept !== null ? vl_effective_gap($conn, $dept) : vl_min_gap($conn)) * 60;
        if ($gap <= 0) return 0;
        $q = $conn->prepare("SELECT TIMESTAMPDIFF(SECOND, ?, NOW()) AS s");
        $q->bind_param("s", $v1);
        $q->execute();
        $s = (int)$q->get_result()->fetch_assoc()['s'];
        return max(0, $gap - $s);
    }

    /*
     * Records the NEXT validation for this student and event.
     * Returns ['ok'=>bool, 'code'=>..., 'stage'=>1|2, 'v1'=>.., 'v2'=>.., 'wait'=>seconds, 'msg'=>text]
     * codes: notfound | notregistered | done | toosoon | marked
     */
    function vl_mark($conn, $serial, $event, $by) {
        $row = vl_lookup($conn, $serial);
        if (!$row) return ['ok' => false, 'code' => 'notfound', 'msg' => 'Registration not found.'];
        $map = vl_map($row, vl_log_one($conn, $serial));
        if (!isset($map[$event])) return ['ok' => false, 'code' => 'notregistered', 'msg' => 'This student is not registered for this event.'];
        $i = $map[$event];
        $st = vl_status($i);
        if ($st === 'completed') return ['ok' => false, 'code' => 'done', 'v1' => $i['v1'], 'v2' => $i['v2'], 'msg' => 'Both validations are already completed.'];

        // the validation windows set by the admin / department
        $dept = vl_event_dept($conn, $event);
        $stage_next = ($st === 'pending') ? 1 : 2;
        $w = vl_stage_window($conn, $dept, $stage_next);
        if (!vl_window_ok($w)) {
            return ['ok' => false, 'code' => 'window', 'stage' => $stage_next, 'window' => $w, 'msg' => vl_window_text($w, $stage_next === 1 ? '1st validation' : '2nd validation')];
        }

        if ($st === 'pending') {
            $q = $conn->prepare("INSERT IGNORE INTO attendance_log (serial_number, event_name, stage, scanned_at, scanned_by) VALUES (?, ?, 1, NOW(), ?)");
            $q->bind_param("sss", $serial, $event, $by);
            $q->execute();
            // keep the classic attendance list in step with the 1st validation
            $att = vl_split($row['attended_events'] ?? '');
            if (!in_array($event, $att, true)) {
                $att[] = $event;
                $csv = implode(',', $att);
                $u = $conn->prepare("UPDATE registrations SET attended_events=? WHERE serial_number=?");
                $u->bind_param("ss", $csv, $serial);
                $u->execute();
            }
            $at = vl_log_one($conn, $serial)[$serial][$event][1]['at'] ?? null;
            return ['ok' => true, 'code' => 'marked', 'stage' => 1, 'v1' => $at, 'v2' => null, 'msg' => '1st validation recorded.'];
        }

        // checked in -> 2nd validation, but not before the minimum gap
        $wait = vl_wait_seconds($conn, $i['v1'], $dept);
        if ($wait > 0) return ['ok' => false, 'code' => 'toosoon', 'stage' => 2, 'v1' => $i['v1'], 'wait' => $wait, 'msg' => '2nd validation is not allowed yet.'];
        $q = $conn->prepare("INSERT IGNORE INTO attendance_log (serial_number, event_name, stage, scanned_at, scanned_by) VALUES (?, ?, 2, NOW(), ?)");
        $q->bind_param("sss", $serial, $event, $by);
        $q->execute();
        $log = vl_log_one($conn, $serial)[$serial][$event] ?? [];
        if ($q->affected_rows !== 1) return ['ok' => false, 'code' => 'done', 'v1' => $i['v1'], 'v2' => $log[2]['at'] ?? null, 'msg' => 'Both validations are already completed.'];
        return ['ok' => true, 'code' => 'marked', 'stage' => 2, 'v1' => $i['v1'], 'v2' => $log[2]['at'] ?? null, 'msg' => '2nd validation recorded.'];
    }

    // human text for a waiting time, e.g. "7 min" / "1 h 05 min"
    function vl_wait_text($sec) {
        $m = (int)ceil($sec / 60);
        return $m >= 60 ? floor($m / 60) . ' h ' . str_pad($m % 60, 2, '0', STR_PAD_LEFT) . ' min' : $m . ' min';
    }

    /*
     * Report for dashboards. $scopeEvents = null (all events) or a list of event names.
     * Returns ['rows' => [...], 'sum' => [registered, checkedin, completed, lunch]]
     */
    function vl_report($conn, $scopeEvents = null) {
        $log = vl_log_all($conn);
        $scope = $scopeEvents === null ? null : array_flip(array_map('trim', $scopeEvents));
        $rows = []; $students = []; $lunchers = []; $c1 = 0; $c2 = 0;
        $r = $conn->query("SELECT * FROM registrations ORDER BY id DESC");
        if ($r) {
            while ($row = $r->fetch_assoc()) {
                $map = vl_map($row, $log);
                $inScope = false;
                foreach ($map as $ev => $i) {
                    if ($scope !== null && !isset($scope[$ev])) continue;
                    $inScope = true;
                    $st = vl_status($i);
                    if ($st === 'pending') continue;
                    $c1++; if ($st === 'completed') $c2++;
                    $rows[] = ['serial' => $row['serial_number'], 'name' => $row['student_name'], 'college' => $row['college'], 'whatsapp' => $row['whatsapp'],
                               'event' => $ev, 'v1' => $i['v1'], 'v2' => $i['v2'], 'by1' => $i['by1'], 'by2' => $i['by2'], 'status' => $st,
                               'lunch_at' => $row['lunch_redeemed_at'] ?? null];
                }
                if ($inScope) {
                    $students[$row['whatsapp']] = true;
                    if (!empty($row['lunch_redeemed_at'])) { $lunchers[$row['whatsapp']] = true; }
                }
            }
        }
        usort($rows, function ($a, $b) { return strcmp((string)($b['v2'] ?: $b['v1']), (string)($a['v2'] ?: $a['v1'])); });
        return ['rows' => $rows, 'sum' => ['registered' => count($students), 'checkedin' => $c1, 'completed' => $c2, 'lunch' => count($lunchers)]];
    }

    // ------------------------------------------------------------------
    // Timing: when each stage is allowed. One row per department (empty = no limit).
    //   1st validation window | 2nd validation window | lunch token window | minimum gap override
    // All comparisons use the DATABASE clock (the same clock that stamps every validation).
    // ------------------------------------------------------------------
    function vl_timing_boot($conn) {
        $conn->query("CREATE TABLE IF NOT EXISTS validation_timing (
            department VARCHAR(100) NOT NULL PRIMARY KEY,
            v1_start DATETIME NULL, v1_end DATETIME NULL,
            v2_start DATETIME NULL, v2_end DATETIME NULL,
            lunch_start DATETIME NULL, lunch_end DATETIME NULL,
            gap_minutes INT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) DEFAULT CHARSET=utf8mb4");
    }

    function vl_now($conn) {
        $r = $conn->query("SELECT NOW() AS n");
        return ($r && $r->num_rows > 0) ? $r->fetch_assoc()['n'] : date('Y-m-d H:i:s');
    }

    function vl_event_dept($conn, $event) {
        $q = $conn->prepare("SELECT department FROM event_details WHERE event_name=? LIMIT 1");
        $q->bind_param("s", $event);
        $q->execute();
        $r = $q->get_result();
        return ($r && $r->num_rows > 0) ? trim((string)$r->fetch_assoc()['department']) : '';
    }

    function vl_timing_get($conn, $dept) {
        $t = ['v1_start' => null, 'v1_end' => null, 'v2_start' => null, 'v2_end' => null, 'lunch_start' => null, 'lunch_end' => null, 'gap' => null];
        $dept = trim((string)$dept);
        if ($dept === '') return $t;
        $q = $conn->prepare("SELECT v1_start, v1_end, v2_start, v2_end, lunch_start, lunch_end, gap_minutes FROM validation_timing WHERE LOWER(TRIM(department)) = LOWER(TRIM(?)) LIMIT 1");
        $q->bind_param("s", $dept);
        $q->execute();
        $r = $q->get_result();
        if ($r && $r->num_rows > 0) {
            $x = $r->fetch_assoc();
            foreach (['v1_start', 'v1_end', 'v2_start', 'v2_end', 'lunch_start', 'lunch_end'] as $k) { $t[$k] = ($x[$k] !== null && $x[$k] !== '') ? $x[$k] : null; }
            $t['gap'] = ($x['gap_minutes'] !== null && $x['gap_minutes'] !== '') ? (int)$x['gap_minutes'] : null;
        }
        return $t;
    }

    // none (no limit) | early (not open yet) | open | closed
    function vl_window($start, $end, $now) {
        if (!$start && !$end) return ['state' => 'none', 'start' => null, 'end' => null];
        $state = 'open';
        if ($start && $now < $start) { $state = 'early'; }
        elseif ($end && $now > $end) { $state = 'closed'; }
        return ['state' => $state, 'start' => $start ?: null, 'end' => $end ?: null];
    }

    // $stage: 1 (check-in), 2 (completion) or 'lunch'
    function vl_stage_window($conn, $dept, $stage, $now = null) {
        $t = vl_timing_get($conn, $dept);
        $now = $now ?: vl_now($conn);
        $keys = [1 => ['v1_start', 'v1_end'], 2 => ['v2_start', 'v2_end'], 'lunch' => ['lunch_start', 'lunch_end']];
        return vl_window($t[$keys[$stage][0]], $t[$keys[$stage][1]], $now);
    }

    function vl_window_ok($w) { return $w['state'] === 'none' || $w['state'] === 'open'; }

    function vl_window_text($w, $what) {
        if ($w['state'] === 'early') return ucfirst($what) . ' opens on ' . vl_fmt($w['start']) . '.';
        if ($w['state'] === 'closed') return ucfirst($what) . ' closed on ' . vl_fmt($w['end']) . '.';
        if ($w['state'] === 'open' && $w['end']) return ucfirst($what) . ' is open until ' . vl_fmt($w['end']) . '.';
        return ucfirst($what) . ' is open.';
    }

    function vl_effective_gap($conn, $dept) {
        $t = vl_timing_get($conn, $dept);
        return $t['gap'] !== null ? max(0, min(600, (int)$t['gap'])) : vl_min_gap($conn);
    }

    // lunch window for a student who finished events of these departments: open if ANY of them is open
    function vl_lunch_window_for($conn, $depts) {
        $now = vl_now($conn);
        $depts = array_values(array_unique(array_filter(array_map('trim', $depts), function ($d) { return $d !== ''; })));
        if (!$depts) return ['state' => 'none', 'start' => null, 'end' => null];
        $early = null; $closed = null;
        foreach ($depts as $d) {
            $w = vl_stage_window($conn, $d, 'lunch', $now);
            if (vl_window_ok($w)) return $w;
            if ($w['state'] === 'early' && ($early === null || $w['start'] < $early['start'])) { $early = $w; }
            if ($w['state'] === 'closed' && ($closed === null || $w['end'] > $closed['end'])) { $closed = $w; }
        }
        return $early ?: $closed;
    }
}