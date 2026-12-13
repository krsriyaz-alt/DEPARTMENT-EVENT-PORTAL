<?php
ini_set('session.gc_maxlifetime', '28800');
session_start();
// Strict Login Check: Login aagama ulla vara mudiyathu
if(!isset($_SESSION['admin_logged_in']) && !isset($_SESSION['dept_logged_in']) && !isset($_SESSION['handler_logged_in'])){ 
    header("Location: event_login.php"); 
    exit; 
}

include 'db_connect.php';

// Check if user is an event handler
$is_handler = isset($_SESSION['handler_logged_in']);
$assigned_event = $is_handler ? $_SESSION['handler_event'] : '';
$is_admin_scan = isset($_SESSION['admin_logged_in']);
$is_dept_scan = isset($_SESSION['dept_logged_in']);
$logged_dept_scan = $is_dept_scan ? trim($_SESSION['logged_department']) : '';

// =========================================
// TWO-STEP VALIDATION (1st = check-in, 2nd = completion -> certificate + lunch)
// =========================================
if (!file_exists(__DIR__ . '/validation_lib.php')) { die('validation_lib.php is missing. Upload it next to scanner.php.'); }
require_once __DIR__ . '/validation_lib.php';
vl_boot($conn);
$scan_by = $is_handler ? ('Handler: ' . $assigned_event) : ($is_admin_scan ? 'Admin' : ('Dept: ' . $logged_dept_scan));

function sc_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
function sc_next_btn($label = 'Scan Next') { return "<button class='btn btn-secondary w-100 fw-bold py-2 rounded-pill mt-2' onclick='resetScanner()'>" . $label . "</button>"; }
function sc_times($i) {
    return "<div class='small text-muted mt-1'>1st validation: <b>" . sc_h(vl_fmt($i['v1'])) . "</b> &nbsp;|&nbsp; 2nd validation: <b>" . sc_h(vl_fmt($i['v2'])) . "</b></div>";
}

// =========================================
// AJAX: HANDLE QR SCANNING & VALIDATION
// =========================================
if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    // STEP 1: Fetch Scan Data
    if (isset($_POST['action']) && $_POST['action'] == 'fetch') {
        $serial = trim($_POST['scanned_serial'] ?? '');
        $student = vl_lookup($conn, $serial);
        if (!$student) {
            echo "<div class='alert alert-danger fw-bold'>Invalid QR Code. Registration not found!</div>";
            echo "<button class='btn btn-secondary rounded-pill w-100 mt-2 py-2 fw-bold' onclick='resetScanner()'>Try Again</button>";
            exit;
        }
        $map = vl_map($student, vl_log_one($conn, $serial));
        $name = sc_h($student['student_name']);
        $s_attr = sc_h($serial);

        // --- HANDLER: only his own event ---
        if ($is_handler) {
            if (!isset($map[$assigned_event])) {
                echo "<div class='alert alert-danger fw-bold'>This student has NOT registered for " . sc_h($assigned_event) . ".</div>" . sc_next_btn();
                exit;
            }
            $i = $map[$assigned_event]; $st = vl_status($i);
            $e_dept = vl_event_dept($conn, $assigned_event);
            $win = ($st === 'completed') ? null : vl_stage_window($conn, $e_dept, $st === 'pending' ? 1 : 2);
            $win_name = ($st === 'pending') ? '1st validation' : '2nd validation';
            $e_attr = sc_h($assigned_event);
            $html = "<div class='text-start bg-light p-3 rounded-3 border mb-3 text-center shadow-sm'>";
            $html .= "<h5 class='fw-bold text-primary mb-1'>{$name}</h5><p class='small text-muted mb-2'>Event: <strong>" . sc_h($assigned_event) . "</strong></p>";
            if ($st === 'completed') {
                $html .= "<div class='alert alert-success fw-bold py-2 mb-2'><i class='fas fa-check-double me-1'></i> Both validations completed</div>" . sc_times($i) . "</div>" . sc_next_btn();
            } elseif ($st === 'checkedin') {
                $wait = vl_wait_seconds($conn, $i['v1'], $e_dept);
                $html .= "<span class='badge bg-info text-dark mb-2'>1st validation done - " . sc_h(vl_fmt($i['v1'])) . "</span>";
                if ($win && !vl_window_ok($win)) {
                    $html .= "<div class='alert alert-warning small fw-bold py-2'><i class='fas fa-clock me-1'></i> " . sc_h(vl_window_text($win, $win_name)) . "</div>";
                    $html .= "<button class='btn btn-success fw-bold w-100 py-3 rounded-pill mb-2 fs-5' disabled>2nd Validation (Completion)</button>";
                } elseif ($wait > 0) {
                    $html .= "<div class='alert alert-warning small fw-bold py-2'><i class='fas fa-hourglass-half me-1'></i> 2nd validation opens in " . sc_h(vl_wait_text($wait)) . "</div>";
                    $html .= "<button class='btn btn-success fw-bold w-100 py-3 rounded-pill mb-2 fs-5' disabled>2nd Validation (Completion)</button>";
                } else {
                    $html .= "<button class='btn btn-success fw-bold w-100 py-3 rounded-pill shadow mb-2 fs-5' data-serial='{$s_attr}' data-event='{$e_attr}' onclick='submitAttendance(this.dataset.serial, this.dataset.event)'><i class='fas fa-check-double me-2'></i>Mark 2nd Validation (Completion)</button>";
                }
                $html .= "<button class='btn btn-outline-secondary fw-bold w-100 py-2 rounded-pill mt-2' onclick='resetScanner()'>Cancel</button></div>";
            } elseif ($win && !vl_window_ok($win)) {
                $html .= "<div class='alert alert-warning small fw-bold py-2'><i class='fas fa-clock me-1'></i> " . sc_h(vl_window_text($win, $win_name)) . "</div>";
                $html .= "<button class='btn btn-success fw-bold w-100 py-3 rounded-pill mb-2 fs-5' disabled>1st Validation (Check-in)</button>";
                $html .= "<button class='btn btn-outline-secondary fw-bold w-100 py-2 rounded-pill mt-2' onclick='resetScanner()'>Cancel</button></div>";
            } else {
                $html .= "<button class='btn btn-success fw-bold w-100 py-3 rounded-pill shadow mb-2 fs-5' data-serial='{$s_attr}' data-event='{$e_attr}' onclick='submitAttendance(this.dataset.serial, this.dataset.event)'><i class='fas fa-check-circle me-2'></i>Mark 1st Validation (Check-in)</button>";
                $html .= "<button class='btn btn-outline-secondary fw-bold w-100 py-2 rounded-pill mt-2' onclick='resetScanner()'>Cancel</button></div>";
            }
            echo $html;
            exit;
        }

        // --- ADMIN / DEPT: overview of every event + dropdown of what can be validated next ---
        if (empty($map)) {
            echo "<div class='alert alert-warning fw-bold'>This student has no events.</div>" . sc_next_btn('Scan Next QR');
            exit;
        }
        $html = "<div class='text-start bg-light p-3 rounded-3 border mb-3 shadow-sm'>";
        $html .= "<h6 class='fw-bold text-primary mb-2'>{$name} <span class='text-muted small'>(" . sc_h($serial) . ")</span></h6>";
        $html .= "<table class='table table-sm mb-2' style='font-size:12px;'><thead><tr><th>Event</th><th>1st</th><th>2nd</th></tr></thead><tbody>";
        $opts = ''; $opts_enabled = 0; $notes = []; $now_db = vl_now($conn);
        foreach ($map as $ev => $i) {
            $st = vl_status($i);
            $html .= "<tr><td>" . sc_h($ev) . "</td><td>" . sc_h(vl_fmt($i['v1'])) . "</td><td>" . sc_h(vl_fmt($i['v2'])) . "</td></tr>";
            if ($st === 'pending' || $st === 'checkedin') {
                $stg = ($st === 'pending') ? 1 : 2;
                $nm = ($stg === 1) ? '1st validation' : '2nd validation';
                $w = vl_stage_window($conn, vl_event_dept($conn, $ev), $stg, $now_db);
                if (vl_window_ok($w)) {
                    $opts .= "<option value='" . sc_h($ev) . "' data-label='Mark " . ($stg === 1 ? "1st Validation (Check-in)" : "2nd Validation (Completion)") . "'>" . sc_h($ev) . " - " . $nm . "</option>";
                    $opts_enabled++;
                } else {
                    $opts .= "<option value='" . sc_h($ev) . "' disabled>" . sc_h($ev) . " - " . $nm . " not open</option>";
                    $notes[] = sc_h($ev) . ': ' . sc_h(vl_window_text($w, $nm));
                }
            }
        }
        $html .= "</tbody></table>";
        if ($opts === '') {
            $html .= "<div class='alert alert-success fw-bold py-2 mb-0'><i class='fas fa-check-double me-1'></i> All events completed (both validations done).</div></div>" . sc_next_btn('Scan Next QR');
        } elseif ($opts_enabled === 0) {
            $html .= "<div class='alert alert-warning small fw-bold py-2 mb-0'><i class='fas fa-clock me-1'></i> Nothing can be validated for this student right now.<br>" . implode('<br>', $notes) . "</div></div>" . sc_next_btn('Scan Next QR');
        } else {
            $html .= "<select id='event_to_mark' class='form-select mb-3 border-2 border-primary' onchange='var o=this.options[this.selectedIndex]; document.getElementById(\"mark_btn_label\").textContent=o.getAttribute(\"data-label\");'>{$opts}</select>";
            $html .= "<button class='btn btn-success fw-bold w-100 py-3 rounded-pill mb-2 fs-5 shadow' data-serial='{$s_attr}' onclick='submitAttendance(this.dataset.serial, document.getElementById(\"event_to_mark\").value)'><i class='fas fa-check-circle me-2'></i><span id='mark_btn_label'>Mark 1st Validation (Check-in)</span></button>";
            $html .= "<button class='btn btn-outline-secondary fw-bold w-100 py-2 mt-2 rounded-pill' onclick='resetScanner()'>Cancel Scan</button></div>";
            // make the first option's label correct from the start
            $html .= "<img src='data:image/gif;base64,R0lGODlhAQABAAAAACw=' style='display:none' onload='var s=document.getElementById(\"event_to_mark\"); if(s){document.getElementById(\"mark_btn_label\").textContent=s.options[s.selectedIndex].getAttribute(\"data-label\");}'>";
        }
        echo $html;
        exit;
    }

    // STEP 2: Record the next validation
    if (isset($_POST['action']) && $_POST['action'] == 'mark') {
        $serial = trim($_POST['serial'] ?? '');
        $event = trim($_POST['event_name'] ?? '');
        if ($is_handler && $event !== $assigned_event) {
            echo "<div class='alert alert-danger fw-bold p-3'>You can only validate " . sc_h($assigned_event) . ".</div>";
        } else {
            $res = vl_mark($conn, $serial, $event, $scan_by);
            if ($res['ok'] && $res['stage'] === 1) {
                echo "<div class='alert alert-success fw-bold p-3 fs-5 mb-2'><i class='fas fa-check-circle me-2'></i>1st Validation recorded<div class='fs-6 fw-normal mt-1'>" . sc_h(vl_fmt($res['v1'])) . "</div></div>";
                echo "<div class='small text-muted mb-1'>The student must be scanned again at the end for the 2nd validation.</div>";
            } elseif ($res['ok']) {
                echo "<div class='alert alert-success fw-bold p-3 fs-5 mb-2'><i class='fas fa-check-double me-2'></i>2nd Validation recorded<div class='fs-6 fw-normal mt-1'>" . sc_h(vl_fmt($res['v2'])) . " (1st: " . sc_h(vl_fmt($res['v1'])) . ")</div></div>";
                echo "<div class='small text-success fw-bold mb-1'>Certificate and lunch token are now unlocked for this student.</div>";
            } elseif ($res['code'] === 'window') {
                echo "<div class='alert alert-warning fw-bold p-3 mb-2'><i class='fas fa-clock me-2'></i>Outside the allowed time<div class='fs-6 fw-normal mt-1'>" . sc_h($res['msg']) . "</div></div>";
            } elseif ($res['code'] === 'toosoon') {
                echo "<div class='alert alert-warning fw-bold p-3 mb-2'><i class='fas fa-hourglass-half me-2'></i>Too early for the 2nd validation<div class='fs-6 fw-normal mt-1'>1st validation: " . sc_h(vl_fmt($res['v1'])) . ". Try again in " . sc_h(vl_wait_text($res['wait'])) . ".</div></div>";
            } elseif ($res['code'] === 'done') {
                echo "<div class='alert alert-info fw-bold p-3 mb-2'><i class='fas fa-info-circle me-2'></i>Already completed<div class='fs-6 fw-normal mt-1'>1st: " . sc_h(vl_fmt($res['v1'])) . " | 2nd: " . sc_h(vl_fmt($res['v2'])) . "</div></div>";
            } else {
                echo "<div class='alert alert-danger fw-bold p-3 mb-2'>" . sc_h($res['msg']) . "</div>";
            }
        }
        echo "<button class='btn btn-primary rounded-pill py-3 w-100 mt-2 fw-bold shadow fs-5' onclick='location.reload()'>Scan Next Student</button>";
        exit;
    }
}

// =========================================
// HANDLER'S EVENT STUDENTS (with both validation times)
// =========================================
$event_students = [];
$total_registered = 0;
$total_checkedin = 0;
$total_completed = 0;

if ($is_handler && !empty($assigned_event)) {
    $log_all = vl_log_all($conn);
    $res = $conn->query("SELECT * FROM registrations ORDER BY id DESC");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $map = vl_map($row, $log_all);
            if (!isset($map[$assigned_event])) continue;          // strictly this handler's event
            $i = $map[$assigned_event];
            $row['v1'] = $i['v1']; $row['v2'] = $i['v2']; $row['st'] = vl_status($i);
            $event_students[] = $row;
            $total_registered++;
            if ($row['st'] !== 'pending') $total_checkedin++;
            if ($row['st'] === 'completed') $total_completed++;
        }
    }
}
$handler_attendance_list = array_values(array_filter($event_students, function ($s) { return $s['st'] !== 'pending'; }));

// =========================================
// ADMIN (all events) / DEPT (own events) - one row per student and event
// =========================================
$attendance_rows = [];
if ($is_admin_scan || $is_dept_scan) {
    $scope_events = null;
    if ($is_dept_scan) {
        $scope_events = [];
        $safe_dept_scan = $conn->real_escape_string($logged_dept_scan);
        $ev_res = $conn->query("SELECT event_name FROM event_details WHERE LOWER(TRIM(department))=LOWER(TRIM('$safe_dept_scan'))");
        if ($ev_res) { while ($ev_row = $ev_res->fetch_assoc()) { $scope_events[] = trim($ev_row['event_name']); } }
    }
    $attendance_rows = vl_report($conn, $scope_events)['rows'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Event Scanner</title>
    <script src="https://unpkg.com/html5-qrcode"></script>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link href="assets/css/poppins.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="assets/css/buttons.bootstrap5.min.css">
    <style>
        body { background: #ffffff; font-family: 'Poppins', sans-serif; padding-bottom: 50px; }
        .scanner-card { background: white; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); padding: 20px; }
        #reader { width: 100%; border-radius: 15px; overflow: hidden; border: 3px solid #8E54E9; background: black;}
        .header-bg { background: linear-gradient(135deg, #4776E6 0%, #8E54E9 100%); color: white; padding: 15px; border-radius: 15px; margin-bottom: 20px; box-shadow: 0 5px 15px rgba(142, 84, 233, 0.3); }
        .stat-card { background: white; border-radius: 15px; padding: 15px; text-align: center; box-shadow: 0 5px 15px rgba(0,0,0,0.05); border: 1px solid #eee; }
        .table-custom { background: white; border-radius: 15px; overflow: hidden; box-shadow: 0 5px 15px rgba(0,0,0,0.05); }
        .table-custom thead { background: #4776E6; color: white; }
        .table-custom th { font-weight: 600; border: none; padding: 15px; }
        .table-custom td { padding: 15px; vertical-align: middle; border-bottom: 1px solid #eee; }
    </style>
</head>
<body>

<div class="container mt-4" style="max-width: 600px;">
    
    <!-- SCANNER SECTION -->
    <div class="scanner-card text-center mb-4">
        <div class="header-bg d-flex justify-content-between align-items-center">
            <h5 class="mb-0 fw-bold"><i class="fas fa-qrcode me-2"></i> Event Scanner</h5>
            <a href="logout.php?role=handler" class="btn btn-sm btn-light rounded-pill fw-bold text-danger px-3"><i class="fas fa-power-off"></i> Logout</a>
        </div>
        
        <?php if($is_handler): ?>
            <h4 class="fw-bold text-primary mb-3"><?= htmlspecialchars($assigned_event) ?></h4>
        <?php endif; ?>
        
        <div id="scanner_container">
            <div id="reader"></div>
            <!-- Custom Camera Toggle Button -->
            <button class="btn btn-outline-primary fw-bold mt-3 rounded-pill w-100 py-2" onclick="switchCamera()">
                <i class="fas fa-sync-alt me-1"></i> Switch Front/Back Camera
            </button>
            <p class="text-muted small mt-3"><i class="fas fa-info-circle"></i> Point camera at Student's QR Code</p>
        </div>
        
        <div id="scan_result" class="mt-3" style="display: none;"></div>
    </div>
</div>

<div class="container mt-4" style="max-width: 950px;">
    <!-- EXCLUSIVE EVENT DASHBOARD (ONLY FOR HANDLERS) -->
    <?php if($is_handler): ?>
        <h5 class="fw-bold text-dark mt-5 mb-3"><i class="fas fa-clipboard-list text-primary me-2"></i> Your Event Dashboard</h5>
        
        <div class="row g-3 mb-4">
            <div class="col-4">
                <div class="stat-card border-bottom border-primary border-4">
                    <h6 class="text-muted small fw-bold text-uppercase mb-1">Registered</h6>
                    <h2 class="fw-bold text-primary mb-0"><?= $total_registered ?></h2>
                </div>
            </div>
            <div class="col-4">
                <div class="stat-card border-bottom border-info border-4">
                    <h6 class="text-muted small fw-bold text-uppercase mb-1">1st Validation</h6>
                    <h2 class="fw-bold text-info mb-0"><?= $total_checkedin ?></h2>
                </div>
            </div>
            <div class="col-4">
                <div class="stat-card border-bottom border-success border-4">
                    <h6 class="text-muted small fw-bold text-uppercase mb-1">Completed (2nd)</h6>
                    <h2 class="fw-bold text-success mb-0"><?= $total_completed ?></h2>
                </div>
            </div>
        </div>

        <div class="table-custom">
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th>S.No</th>
                            <th>Student Details</th>
                            <th class="text-center">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if($total_registered > 0): ?>
                            <?php $i=1; foreach($event_students as $st): ?>
                                <tr>
                                    <td class="text-muted fw-bold">#<?= $i++ ?></td>
                                    <td>
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($st['student_name']) ?></div>
                                        <div class="small text-muted"><?= htmlspecialchars($st['college']) ?></div>
                                        <div class="small text-primary"><i class="fab fa-whatsapp"></i> <?= htmlspecialchars($st['whatsapp']) ?></div>
                                    </td>
                                    <td class="text-center">
                                        <?php if($st['st'] === 'completed'): ?>
                                            <span class="badge bg-success rounded-pill px-3 py-2"><i class="fas fa-check-double"></i> Completed</span>
                                        <?php elseif($st['st'] === 'checkedin'): ?>
                                            <span class="badge bg-info text-dark rounded-pill px-3 py-2"><i class="fas fa-check"></i> 1st done</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark rounded-pill px-3 py-2"><i class="fas fa-clock"></i> Pending</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="3" class="text-center text-muted py-4">No students registered for this event yet.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <h5 class="fw-bold text-dark mt-5 mb-3"><i class="fas fa-user-check text-success me-2"></i> Attendance List</h5>
        <div class="d-flex justify-content-end mb-2" id="handlerAttExportBtnContainer"></div>
        <div class="table-custom">
            <div class="table-responsive">
                <table id="handlerAttendanceTable" class="table mb-0">
                    <thead>
                        <tr><th>S.No</th><th>Student Name</th><th>College</th><th>Mobile</th><th>1st Validation</th><th>2nd Validation</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                        <?php if(count($handler_attendance_list) > 0): ?>
                            <?php $hi=1; foreach($handler_attendance_list as $hst): ?>
                                <tr>
                                    <td class="text-muted fw-bold">#<?= $hi++ ?></td>
                                    <td class="fw-bold text-dark"><?= htmlspecialchars($hst['student_name']) ?></td>
                                    <td><?= htmlspecialchars($hst['college']) ?></td>
                                    <td><?= htmlspecialchars($hst['whatsapp']) ?></td>
                                    <td><?= htmlspecialchars(vl_fmt($hst['v1'])) ?></td>
                                    <td><?= htmlspecialchars(vl_fmt($hst['v2'])) ?></td>
                                    <td><?= $hst['st'] === 'completed' ? 'Completed' : '1st done' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">No validation recorded yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <?php if($is_admin_scan || $is_dept_scan): ?>
        <h5 class="fw-bold text-dark mt-4 mb-3"><i class="fas fa-user-check text-success me-2"></i> Attendance List<?= $is_dept_scan ? ' - ' . htmlspecialchars($logged_dept_scan) : '' ?></h5>
        <div class="d-flex justify-content-end mb-2" id="scanAttExportBtnContainer"></div>
        <div class="table-custom">
            <div class="table-responsive">
                <table id="scanAttendanceTable" class="table mb-0">
                    <thead>
                        <tr><th>Serial No</th><th>Student Name</th><th>College</th><th>Mobile</th><th>Event</th><th>1st Validation</th><th>2nd Validation</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                        <?php if(count($attendance_rows) > 0): ?>
                            <?php foreach($attendance_rows as $ar): ?>
                                <tr>
                                    <td class="fw-bold text-success">#<?= htmlspecialchars($ar['serial']) ?></td>
                                    <td class="fw-bold text-dark"><?= htmlspecialchars($ar['name']) ?></td>
                                    <td><?= htmlspecialchars($ar['college']) ?></td>
                                    <td><?= htmlspecialchars($ar['whatsapp']) ?></td>
                                    <td><?= htmlspecialchars($ar['event']) ?></td>
                                    <td><?= htmlspecialchars(vl_fmt($ar['v1'])) ?></td>
                                    <td><?= htmlspecialchars(vl_fmt($ar['v2'])) ?></td>
                                    <td><?= $ar['status'] === 'completed' ? 'Completed' : '1st done' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="8" class="text-center text-muted py-4">No validation recorded yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

</div>

<script src="assets/js/jquery-3.7.1.min.js"></script>
<script src="assets/js/jquery.dataTables.min.js"></script>
<script src="assets/js/dataTables.bootstrap5.min.js"></script>
<script src="assets/js/dataTables.buttons.min.js"></script>
<script src="assets/js/buttons.bootstrap5.min.js"></script>
<script src="assets/js/jszip.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/pdfmake@0.1.53/build/pdfmake.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/pdfmake@0.1.53/build/vfs_fonts.js"></script>
<script src="assets/js/buttons.html5.min.js"></script>
<script>
    let html5QrCode;
    let currentFacingMode = "environment"; // Default to Back Camera

    function initScanner() {
        html5QrCode = new Html5Qrcode("reader");
        startCamera();
    }

    function startCamera() {
        html5QrCode.start(
            { facingMode: currentFacingMode },
            { fps: 10, qrbox: {width: 250, height: 250} },
            onScanSuccess,
            (errorMessage) => { /* Ignore background scan errors */ }
        ).catch(err => {
            console.error("Camera access failed", err);
            alert("Camera permission denied or camera not found. Please allow camera access.");
        });
    }

    function switchCamera() {
        if (html5QrCode) {
            html5QrCode.stop().then(() => {
                currentFacingMode = currentFacingMode === "environment" ? "user" : "environment";
                startCamera();
            });
        }
    }

    function onScanSuccess(decodedText, decodedResult) {
        html5QrCode.stop(); // Stop camera instantly after valid scan
        $('#scanner_container').hide();
        $('#scan_result').show().html("<div class='text-primary fw-bold my-4 fs-5'><i class='fas fa-spinner fa-spin me-2'></i> Fetching Student Details...</div>");
        
        $.ajax({
            type: "POST", url: "scanner.php",
            data: { action: 'fetch', scanned_serial: decodedText },
            success: function(response) { $('#scan_result').html(response); }
        });
    }

    function submitAttendance(serialNo, selectedEvent) {
        if(!selectedEvent) { alert('Event missing!'); return; }
        $('#scan_result').html("<div class='text-success fw-bold my-4 fs-5'><i class='fas fa-spinner fa-spin me-2'></i> Updating Database...</div>");
        $.ajax({
            type: "POST", url: "scanner.php",
            data: { action: 'mark', serial: serialNo, event_name: selectedEvent },
            success: function(response) { $('#scan_result').html(response); }
        });
    }

    function resetScanner() {
        $('#scan_result').hide().html('');
        $('#scanner_container').show();
        startCamera(); // Restart camera
    }

    $(document).ready(function() {
        initScanner();

        var exportFmt = { format: { body: function(data, row, column, node) { return $('<div>').html(data).text().trim(); } } };

        if ($('#handlerAttendanceTable').length) {
            var handlerAttTable;
            try {
                handlerAttTable = $('#handlerAttendanceTable').DataTable({ "paging": false, "scrollY": "350px", "scrollCollapse": true });
            } catch (e) { handlerAttTable = $.fn.DataTable.isDataTable('#handlerAttendanceTable') ? $('#handlerAttendanceTable').DataTable() : null; }
            var handlerAttTitle = <?= json_encode((($is_handler ? $assigned_event : '')) . '_Attendance') ?>;
            if (handlerAttTable) {
                try {
                    new $.fn.dataTable.Buttons(handlerAttTable, { buttons: [{ extend: 'excelHtml5', text: '<i class="fas fa-file-excel me-1"></i> Excel', className: 'btn btn-success btn-sm fw-bold rounded-pill px-3 shadow-sm', title: handlerAttTitle, exportOptions: exportFmt }] }).container().appendTo('#handlerAttExportBtnContainer');
                } catch (e) { console.error('Handler attendance Excel button failed', e); }
                try {
                    new $.fn.dataTable.Buttons(handlerAttTable, { buttons: [{ extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf me-1"></i> PDF', className: 'btn btn-danger btn-sm fw-bold rounded-pill px-3 shadow-sm ms-2', title: handlerAttTitle, orientation: 'portrait', pageSize: 'A4', exportOptions: exportFmt }] }).container().appendTo('#handlerAttExportBtnContainer');
                } catch (e) { console.error('Handler attendance PDF button failed', e); }
            }
        }

        if ($('#scanAttendanceTable').length) {
            var scanAttTable;
            try {
                scanAttTable = $('#scanAttendanceTable').DataTable({ "paging": false, "scrollY": "400px", "scrollCollapse": true });
            } catch (e) { scanAttTable = $.fn.DataTable.isDataTable('#scanAttendanceTable') ? $('#scanAttendanceTable').DataTable() : null; }
            var scanAttTitle = <?= json_encode((($is_dept_scan ? $logged_dept_scan : 'Overall')) . '_Attendance') ?>;
            if (scanAttTable) {
                try {
                    new $.fn.dataTable.Buttons(scanAttTable, { buttons: [{ extend: 'excelHtml5', text: '<i class="fas fa-file-excel me-1"></i> Excel', className: 'btn btn-success btn-sm fw-bold rounded-pill px-3 shadow-sm', title: scanAttTitle, exportOptions: exportFmt }] }).container().appendTo('#scanAttExportBtnContainer');
                } catch (e) { console.error('Scan attendance Excel button failed', e); }
                try {
                    new $.fn.dataTable.Buttons(scanAttTable, { buttons: [{ extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf me-1"></i> PDF', className: 'btn btn-danger btn-sm fw-bold rounded-pill px-3 shadow-sm ms-2', title: scanAttTitle, orientation: 'landscape', pageSize: 'A4', exportOptions: exportFmt }] }).container().appendTo('#scanAttExportBtnContainer');
                } catch (e) { console.error('Scan attendance PDF button failed', e); }
            }
        }
    });
</script>
</body>
</html>