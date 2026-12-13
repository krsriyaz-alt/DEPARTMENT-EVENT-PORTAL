<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('session.gc_maxlifetime', '28800');
session_set_cookie_params(0); session_start();

$current_role = isset($_GET['role']) ? $_GET['role'] : '';

if ($current_role === '') {
    if (!empty($_SESSION['admin_logged_in'])) { header("Location: dashboard.php?role=admin"); exit; }
    elseif (!empty($_SESSION['dept_logged_in'])) { header("Location: dashboard.php?role=dept"); exit; }
    else { header("Location: login.php"); exit; }
}

if ($current_role === 'admin' && empty($_SESSION['admin_logged_in'])) { header("Location: login.php"); exit; }
if ($current_role === 'dept' && empty($_SESSION['dept_logged_in'])) { header("Location: event_login.php"); exit; }

$is_admin = ($current_role === 'admin');

if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > 21600) {
    $redirect_url = $is_admin ? 'login.php' : 'event_login.php';
    session_unset(); session_destroy(); header("Location: " . $redirect_url); exit;
}
$_SESSION['last_activity'] = time(); 

include 'db_connect.php'; 
if (!file_exists(__DIR__ . '/validation_lib.php')) { die('validation_lib.php is missing. Upload it next to dashboard.php.'); }
require_once __DIR__ . '/validation_lib.php';
vl_boot($conn);
if (!function_exists('h')) { function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
require 'mail_helper.php';

if (isset($_GET['ajax_status'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $st_res = $conn->query("SELECT is_registration_active, active_department FROM site_settings ORDER BY id DESC LIMIT 1");
    $st_row = $st_res ? $st_res->fetch_assoc() : null;
    echo json_encode(['active' => (int)($st_row['is_registration_active'] ?? 0), 'dept' => $st_row['active_department'] ?? 'None']);
    exit;
}

// --- IMPORTANT DATABASE FIX: Ensure only ONE row exists in site_settings ---
$check_rows = $conn->query("SELECT id FROM site_settings");
if ($check_rows && $check_rows->num_rows > 1) {
    $conn->query("DELETE FROM site_settings WHERE id != 1");
} elseif ($check_rows && $check_rows->num_rows == 0) {
    $conn->query("INSERT INTO site_settings (id, site_title, is_registration_active, active_department) VALUES (1, 'Igorionz\'2K25', 0, 'None')");
}

checkAndSendPeriodicReport($conn);

$check_title_col = $conn->query("SHOW COLUMNS FROM dept_users LIKE 'dept_event_title'");
if($check_title_col && $check_title_col->num_rows == 0) { $conn->query("ALTER TABLE dept_users ADD COLUMN dept_event_title VARCHAR(255) DEFAULT ''"); }
$check_main_title_col = $conn->query("SHOW COLUMNS FROM dept_users LIKE 'dept_main_title'");
if($check_main_title_col && $check_main_title_col->num_rows == 0) { $conn->query("ALTER TABLE dept_users ADD COLUMN dept_main_title VARCHAR(255) DEFAULT ''"); }
$check_hod_col = $conn->query("SHOW COLUMNS FROM dept_users LIKE 'hod_name'");
if($check_hod_col && $check_hod_col->num_rows == 0) { $conn->query("ALTER TABLE dept_users ADD COLUMN hod_name VARCHAR(255) DEFAULT ''"); $conn->query("ALTER TABLE dept_users ADD COLUMN hod_signature VARCHAR(255) DEFAULT ''"); }
$check_ctpl_col = $conn->query("SHOW COLUMNS FROM dept_users LIKE 'cert_template_id'");
if($check_ctpl_col && $check_ctpl_col->num_rows == 0) { $conn->query("ALTER TABLE dept_users ADD COLUMN cert_template_id INT DEFAULT 0"); }

$conn->query("CREATE TABLE IF NOT EXISTS certificate_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    department VARCHAR(100) NOT NULL,
    name VARCHAR(150) NOT NULL,
    config LONGTEXT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");
$conn->query("CREATE TABLE IF NOT EXISTS certificate_design_presets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    department VARCHAR(100) NOT NULL,
    name VARCHAR(150) NOT NULL,
    config LONGTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)");

$logged_dept = isset($_SESSION['logged_department']) ? $_SESSION['logged_department'] : "";
$logged_dept_sql = $conn->real_escape_string($logged_dept);

checkAndSendAdminPeriodicAlert($conn);

if (isset($_GET['ajax_trigger_mail']) && $is_admin) {
    $set_res = $conn->query("SELECT admin_email, email_notify_status, admin_alert_interval_minutes FROM site_settings ORDER BY id DESC LIMIT 1");
    $set = $set_res ? $set_res->fetch_assoc() : null;
    if ($set && $set['email_notify_status'] == 1 && !empty($set['admin_email'])) {
        $alert_interval = (!empty($set['admin_alert_interval_minutes']) && (int)$set['admin_alert_interval_minutes'] > 0) ? (int)$set['admin_alert_interval_minutes'] : 30;
        sendAdminReportMail($conn, $set['admin_email'], false, $alert_interval);
        $conn->query("UPDATE site_settings SET last_admin_alert_sent_at = NOW() ORDER BY id DESC LIMIT 1");
        echo "mail attempted to: " . $set['admin_email'];
    } else { echo "alert is OFF or admin_email is empty - nothing sent"; }
    exit; 
}

$update_msg = "";

// ---- PNG-only image saver (signatures / certificate images). Returns [saved_filename|null, error|null] ----
if (!function_exists('upload_limit_bytes')) {
    // the smaller of PHP's upload_max_filesize / post_max_size (minus a little for the other form fields)
    function upload_limit_bytes() {
        $conv = function ($v) { $v = trim((string)$v); $n = (int)$v; $u = strtolower(substr($v, -1)); if ($u === 'g') $n *= 1073741824; elseif ($u === 'm') $n *= 1048576; elseif ($u === 'k') $n *= 1024; return $n; };
        $a = $conv(ini_get('upload_max_filesize')); $b = $conv(ini_get('post_max_size'));
        $m = min($a > 0 ? $a : PHP_INT_MAX, $b > 0 ? $b : PHP_INT_MAX);
        return $m === PHP_INT_MAX ? 0 : max(0, $m - 100 * 1024);
    }
}
if (!function_exists('upload_err_text')) {
    function upload_err_text($c) {
        switch ($c) {
            case UPLOAD_ERR_INI_SIZE: case UPLOAD_ERR_FORM_SIZE:
                return 'The file is larger than this server allows (limit ' . ini_get('upload_max_filesize') . '). Please use a smaller PNG.';
            case UPLOAD_ERR_PARTIAL: return 'The upload was interrupted. Please try again.';
            case UPLOAD_ERR_NO_TMP_DIR: case UPLOAD_ERR_CANT_WRITE: return 'The server could not store the upload (temporary folder problem). Please try again or contact your host.';
            default: return 'The upload failed (error code ' . $c . '). Please try again.';
        }
    }
}
if (!function_exists('png_inspect')) {
    // PNG ONLY. Returns [ok, end_offset_of_IEND, reason]. Accepts real-world PNGs (padding after IEND, bad CRC in
    // non-essential chunks) but checks what matters: signature, IHDR, CRC of essential chunks, IEND.
    function png_inspect($path) {
        $size = @filesize($path);
        if ($size === false || $size < 45) return [false, 0, 'the file is empty or too small to be an image'];
        if ($size > 8 * 1024 * 1024) return [false, 0, 'the image is larger than 8 MB'];
        $d = @file_get_contents($path);
        if ($d === false) return [false, 0, 'the file could not be read'];
        if (substr($d, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            if (substr($d, 0, 3) === "\xFF\xD8\xFF") return [false, 0, 'this is a JPEG photo, not a PNG - open it in any image editor and save/export it as PNG'];
            if (substr($d, 0, 3) === 'GIF') return [false, 0, 'this is a GIF, not a PNG'];
            if (substr($d, 0, 4) === 'RIFF') return [false, 0, 'this looks like a WEBP image, not a PNG'];
            if (substr($d, 0, 2) === 'BM') return [false, 0, 'this is a BMP image, not a PNG'];
            return [false, 0, 'it is not a PNG image (wrong file signature)'];
        }
        $off = 8; $first = true;
        while ($off + 12 <= $size) {
            $len = unpack('N', substr($d, $off, 4))[1];
            $type = substr($d, $off + 4, 4);
            if (!preg_match('/^[A-Za-z]{4}$/', $type)) return [false, 0, 'damaged PNG (bad chunk header)'];
            if ($len < 0 || $off + 12 + $len > $size) return [false, 0, 'damaged PNG (the file is cut off - upload it again)'];
            if ($first) {
                if ($type !== 'IHDR' || $len !== 13) return [false, 0, 'damaged PNG (missing image header)'];
                $w = unpack('N', substr($d, $off + 8, 4))[1];
                $h = unpack('N', substr($d, $off + 12, 4))[1];
                if ($w < 1 || $h < 1 || $w > 20000 || $h > 20000 || $w * $h > 60000000) return [false, 0, 'the image is too large in pixels (' . $w . ' x ' . $h . ')'];
                $first = false;
            }
            if ((ord($type[0]) & 0x20) === 0) {   // essential (upper-case) chunk -> CRC must be right
                $crc = unpack('N', substr($d, $off + 8 + $len, 4))[1];
                if (sprintf('%u', crc32(substr($d, $off + 4, 4 + $len))) !== sprintf('%u', $crc)) return [false, 0, 'damaged PNG (the image data is corrupted)'];
            }
            $off += 12 + $len;
            if ($type === 'IEND') return [true, $off, ''];
        }
        return [false, 0, 'damaged PNG (the file is cut off - upload it again)'];
    }
}
if (!function_exists('png_file_is_valid')) {
    function png_file_is_valid($path) { $r = png_inspect($path); return $r[0]; }
}
if (!function_exists('uploads_dir_ready')) {
    // creates the folder and drops an empty index.html so it can never be browsed as a file list
    function uploads_dir_ready($dir) {
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
        if (is_dir($dir) && !file_exists($dir . 'index.html')) { @file_put_contents($dir . 'index.html', ''); }
    }
}
if (!function_exists('save_png_upload')) {
    function save_png_upload($field, $prefix) {
        if (!isset($_FILES[$field]) || $_FILES[$field]['error'] == UPLOAD_ERR_NO_FILE) return [null, null];
        $f = $_FILES[$field];
        if ($f['error'] != UPLOAD_ERR_OK) return [null, upload_err_text($f['error'])];
        list($ok, $end, $why) = png_inspect($f['tmp_name']);
        if (!$ok) return [null, 'Only PNG images are allowed - this file is not a usable PNG: ' . $why . '.'];
        $dir = 'uploads/';
        uploads_dir_ready($dir);
        $prefix = preg_replace('/[^a-z0-9_]/', '', strtolower(str_replace(' ', '_', $prefix)));
        $name = $prefix . '_' . time() . '_' . mt_rand(100, 999) . '.png';
        $data = @file_get_contents($f['tmp_name']);
        // keep only the real PNG (anything after IEND is thrown away)
        if ($data === false || @file_put_contents($dir . $name, substr($data, 0, $end)) === false) return [null, 'Could not save the image on the server (check that the uploads folder is writable).'];
        return [$name, null];
    }
}
// a file bigger than PHP's post_max_size makes PHP drop the WHOLE form silently - tell the user instead of doing nothing
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && !empty($_SERVER['CONTENT_LENGTH'])) {
    $update_msg = "<div class='alert alert-danger alert-dismissible fade show shadow-lg premium-alert' role='alert' style='border-radius: 15px;'><i class='fas fa-exclamation-circle me-2'></i> <strong>Nothing was saved.</strong> The file you chose is too big for this server (limit " . ini_get('post_max_size') . "). Please choose a smaller PNG.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
}

// ---------- validation & lunch timing: save / clear (admin: any department, department: only its own) ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && (isset($_POST['save_timing']) || isset($_POST['clear_timing']))) {
    $tm_target = $is_admin ? trim($_POST['timing_dept'] ?? '') : trim($logged_dept);
    $tm_code = 'error'; $tm_canon = '';
    $tq = $conn->prepare("SELECT department_name FROM dept_users WHERE LOWER(TRIM(department_name))=LOWER(TRIM(?)) LIMIT 1");
    $tq->bind_param("s", $tm_target);
    $tq->execute();
    $tr = $tq->get_result();
    if ($tr && $tr->num_rows > 0) {
        $tm_canon = trim($tr->fetch_assoc()['department_name']);
        if (isset($_POST['clear_timing'])) {
            $dq = $conn->prepare("DELETE FROM validation_timing WHERE LOWER(TRIM(department))=LOWER(TRIM(?))");
            $dq->bind_param("s", $tm_canon);
            $dq->execute();
            $tm_code = 'cleared';
        } else {
            $tm_vals = []; $tm_ok = true;
            foreach (['v1_start', 'v1_end', 'v2_start', 'v2_end', 'lunch_start', 'lunch_end'] as $k) {
                $v = trim((string)($_POST[$k] ?? ''));
                if ($v === '') { $tm_vals[$k] = null; continue; }
                $v = str_replace('T', ' ', $v);
                if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $v)) { $tm_ok = false; $tm_vals[$k] = null; continue; }
                $tm_vals[$k] = strlen($v) === 16 ? $v . ':00' : $v;
            }
            foreach ([['v1_start', 'v1_end'], ['v2_start', 'v2_end'], ['lunch_start', 'lunch_end']] as $pair) {
                if ($tm_vals[$pair[0]] && $tm_vals[$pair[1]] && $tm_vals[$pair[0]] >= $tm_vals[$pair[1]]) { $tm_ok = false; }   // it must open before it closes
            }
            $gap_in = trim((string)($_POST['gap'] ?? ''));
            $tm_gap = ($gap_in === '') ? null : max(0, min(600, (int)$gap_in));
            if (!$tm_ok) { $tm_code = 'invalid'; }
            else {
                $uq = $conn->prepare("INSERT INTO validation_timing (department, v1_start, v1_end, v2_start, v2_end, lunch_start, lunch_end, gap_minutes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE v1_start=VALUES(v1_start), v1_end=VALUES(v1_end), v2_start=VALUES(v2_start), v2_end=VALUES(v2_end), lunch_start=VALUES(lunch_start), lunch_end=VALUES(lunch_end), gap_minutes=VALUES(gap_minutes)");
                $uq->bind_param("sssssssi", $tm_canon, $tm_vals['v1_start'], $tm_vals['v1_end'], $tm_vals['v2_start'], $tm_vals['v2_end'], $tm_vals['lunch_start'], $tm_vals['lunch_end'], $tm_gap);
                $uq->execute();
                $tm_code = 'saved';
            }
        }
    }
    header("Location: dashboard.php?role=" . ($is_admin ? 'admin' : 'dept') . "&timing=" . $tm_code . ($is_admin && $tm_canon !== '' ? "&tdept=" . urlencode($tm_canon) : '') . "#validationSection");
    exit;
}

if ($is_admin) {
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['admin_force_deactivate'])) {
        $close_status_res = $conn->query("SELECT * FROM site_settings ORDER BY id DESC LIMIT 1");
        $close_status = $close_status_res ? $close_status_res->fetch_assoc() : [];
        $close_dept = $close_status['active_department'] ?? 'None';
        $close_email = $close_status['active_dept_email'] ?? '';
        $close_start = $close_status['activation_started_at'] ?? '';
        $close_display_title = !empty($close_status['site_title']) ? $close_status['site_title'] : "Igorionz";

        if (!empty($close_email) && !empty($close_start)) {
            $safe_close_start = $conn->real_escape_string($close_start);
            $final_total_res = $conn->query("SELECT COUNT(*) as c FROM registrations WHERE reg_date >= '$safe_close_start'");
            $final_total = $final_total_res ? (int)$final_total_res->fetch_assoc()['c'] : 0;
            $close_subject = "Registration Closed by Admin - $close_dept Department ($final_total total)";
            $close_html = "<html><head><style>body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #333; background-color: #f4f7f6; padding: 20px; }</style></head><body><div style='max-width: 600px; margin: 0 auto; background: white; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.1);'><div style='background: linear-gradient(135deg, #636e72 0%, #2d3436 100%); padding: 20px; text-align: center;'><h1 style='color: white; margin: 0; font-size: 22px;'>🛑 Registration Closed</h1><p style='color: rgba(255,255,255,0.85); margin: 5px 0 0 0;'>$close_dept Department</p></div><div style='padding: 30px; text-align: center;'><p style='font-size: 15px; color: #333;'>Registration has been forcefully turned <b>OFF</b> by the Admin for <b>$close_dept</b> department.</p><div style='display: inline-block; background: #f4f7ff; border: 2px dashed #4a00e0; border-radius: 10px; padding: 15px 25px; margin-top: 15px;'><p style='margin: 0; font-size: 13px; color: #555;'>Final Total Registered</p><h2 style='margin: 5px 0 0 0; color: #4a00e0; font-size: 30px;'>$final_total</h2></div></div><div style='background: #f1f1f1; text-align: center; padding: 15px; font-size: 12px; color: #888;'>This is an automated notification from $close_display_title.</div></div></body></html>";
            sendAppMail($close_email, $close_dept, $close_subject, $close_html, $close_display_title);
        }
        $conn->query("UPDATE site_settings SET active_department='None', active_dept_email='', is_registration_active=0 ORDER BY id DESC LIMIT 1");
        $update_msg = "<div class='alert alert-warning alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-power-off me-2'></i> <strong>Admin Override!</strong> Registration portal has been forcefully turned off.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }

    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_title'])) {
        $new_title = $conn->real_escape_string($_POST['new_site_title']);
        $conn->query("UPDATE site_settings SET site_title='$new_title' ORDER BY id DESC LIMIT 1");
        $site_title = htmlspecialchars($new_title); 
        $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert' role='alert'><i class='fas fa-check-circle me-2 text-success'></i> <strong>Updated!</strong> Website title changed to <b>$site_title</b> successfully.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_rules'])) {
        $new_rules = $conn->real_escape_string($_POST['site_rules']);
        $conn->query("UPDATE site_settings SET site_rules='$new_rules' ORDER BY id DESC LIMIT 1");
        $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert' role='alert'><i class='fas fa-check-circle me-2 text-success'></i> <strong>Updated!</strong> Rules & Guidelines updated successfully.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_email_settings'])) {
        $email = $conn->real_escape_string($_POST['admin_email']);
        $status = isset($_POST['notify_status']) ? 1 : 0;
        $prev_status = $_POST['prev_notify_status'];
        $alert_interval = isset($_POST['admin_alert_interval_minutes']) && (int)$_POST['admin_alert_interval_minutes'] > 0 ? (int)$_POST['admin_alert_interval_minutes'] : 30;
        $conn->query("UPDATE site_settings SET admin_email='$email', email_notify_status='$status', admin_alert_interval_minutes='$alert_interval' ORDER BY id DESC LIMIT 1");
        if ($status == 1 && $prev_status == 0) { sendAdminReportMail($conn, $email, true, $alert_interval); }
        $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert' role='alert'><i class='fas fa-check-circle me-2 text-success'></i> <strong>Updated!</strong> Email tracking settings saved successfully.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_single_student'])) {
        $del_wp = $conn->real_escape_string($_POST['del_whatsapp']);
        $conn->query("DELETE FROM registrations WHERE whatsapp='$del_wp'");
        $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert' role='alert'><i class='fas fa-trash-alt me-2 text-danger'></i> <strong>Deleted!</strong> Student entry removed successfully.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_all_students'])) {
        $conn->query("DELETE FROM registrations");
        $update_msg = "<div class='alert alert-danger alert-dismissible fade show shadow-lg premium-alert' role='alert'><i class='fas fa-exclamation-triangle me-2'></i> <strong>Database Cleared!</strong> All student registrations deleted.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
} else {
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_event_info'])) {
        $ev_update = $conn->real_escape_string($_POST['event_to_update']); 
        $venue = $conn->real_escape_string($_POST['venue']); 
        $event_time = $conn->real_escape_string($_POST['event_time']); 
        $conn->query("UPDATE event_details SET venue='$venue', event_time='$event_time' WHERE event_name='$ev_update' AND department='$logged_dept_sql'");
        $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert' role='alert'><i class='fas fa-check-circle me-2'></i> Event <b>$ev_update</b> details updated successfully.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_dept_rules'])) {
        $new_rules = $conn->real_escape_string($_POST['dept_rules']);
        $conn->query("UPDATE dept_users SET dept_rules='$new_rules' WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$logged_dept_sql'))");
        $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-check-circle me-2'></i> <strong>Updated!</strong> Department Rules updated successfully.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_dept_title'])) {
        $new_dept_title = $conn->real_escape_string($_POST['dept_event_title']);
        $new_dept_main_title = $conn->real_escape_string($_POST['dept_main_title']);
        $conn->query("UPDATE dept_users SET dept_event_title='$new_dept_title', dept_main_title='$new_dept_main_title' WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$logged_dept_sql'))");
        $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-check-circle me-2'></i> <strong>Updated!</strong> Event Titles updated successfully.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_hod_signature'])) {
        $new_hod_name = $conn->real_escape_string($_POST['hod_name']);
        $sig_sql_extra = "";
        list($sig_name, $sig_err) = save_png_upload('hod_signature', 'hod_' . $logged_dept);
        if ($sig_name !== null) { $sig_sql_extra = ", hod_signature='" . $conn->real_escape_string($sig_name) . "'"; }
        $conn->query("UPDATE dept_users SET hod_name='$new_hod_name'$sig_sql_extra WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$logged_dept_sql'))");
        if ($sig_err !== null) {
            $update_msg = "<div class='alert alert-warning alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-exclamation-triangle me-2'></i> <strong>HOD name saved, but the signature was NOT changed.</strong> $sig_err<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
        } else {
            $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-check-circle me-2'></i> <strong>Updated!</strong> HOD details saved successfully.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
        }
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['activate_registration'])) {
        $handler_email = $conn->real_escape_string($_POST['handler_email']);
        $invitation_text = isset($_POST['invitation_text']) ? $conn->real_escape_string($_POST['invitation_text']) : '';
        $report_interval = isset($_POST['report_interval_minutes']) && (int)$_POST['report_interval_minutes'] > 0 ? (int)$_POST['report_interval_minutes'] : 15;
        
        $poster_name = "";
        if(isset($_FILES['poster_image']) && $_FILES['poster_image']['error'] == 0) {
            $target_dir = "uploads/";
            if(!is_dir($target_dir)) { mkdir($target_dir, 0777, true); }
            $ext = pathinfo($_FILES['poster_image']['name'], PATHINFO_EXTENSION);
            $poster_name = preg_replace('/[^a-z0-9_]/', '', strtolower(str_replace(' ', '_', $logged_dept))) . "_poster_" . time() . "." . $ext;
            move_uploaded_file($_FILES['poster_image']['tmp_name'], $target_dir . $poster_name);
        }

        $current_status_res = $conn->query("SELECT * FROM site_settings ORDER BY id DESC LIMIT 1");
        $current_status = $current_status_res ? $current_status_res->fetch_assoc() : [];
        
        if ($current_status['is_registration_active'] == 1 && $current_status['active_department'] != $logged_dept) {
            $conflict_dept = $current_status['active_department'];
            $conflict_email = $current_status['active_dept_email'];
            $sub = "Registration Activation Request from $logged_dept";
            $msg = "Hello <b>$conflict_dept</b> Department,<br><br>The <b>$logged_dept</b> department is trying to activate the registration portal, but it is currently locked by your department.<br><br>If your registration process is complete, please login to the dashboard and <b>Turn Off</b> the registration to allow other departments to proceed.<br><br>Thank you!";
            sendAppMail($conflict_email, $conflict_dept, $sub, $msg, "Admin Portal");
            $update_msg = "<div class='alert alert-danger alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-lock me-2'></i> <strong>Access Denied!</strong> Registration is currently active for <b>$conflict_dept</b> department. They haven't turned it off yet. A request email has been sent to them.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
        } else {
            $conn->query("UPDATE site_settings SET active_department='$logged_dept_sql', active_dept_email='$handler_email', is_registration_active=1, report_interval_minutes='$report_interval', activation_started_at=NOW(), last_report_sent_at=NOW() ORDER BY id DESC LIMIT 1");
            $update_dept_sql = "UPDATE dept_users SET invitation_text='$invitation_text'";
            if(!empty($poster_name)) { $update_dept_sql .= ", poster_image='$poster_name'"; }
            $update_dept_sql .= " WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$logged_dept_sql'))";
            $conn->query($update_dept_sql);

            $start_subject = "Registration Started - $logged_dept Department";
            $start_html = "<html><head><style>body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #333; background-color: #f4f7f6; padding: 20px; }</style></head><body><div style='max-width: 600px; margin: 0 auto; background: white; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.1);'><div style='background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); padding: 20px; text-align: center;'><h1 style='color: white; margin: 0; font-size: 22px;'><i>🚀</i> Registration is LIVE!</h1><p style='color: rgba(255,255,255,0.85); margin: 5px 0 0 0;'>$logged_dept Department</p></div><div style='padding: 30px;'><p style='font-size: 15px; line-height: 1.5;'>Hello,<br><br>Registration has just been turned <b>ON</b> for <b>$logged_dept</b> department. Students can now register on the main portal.</p><p style='font-size: 15px; line-height: 1.5;'>You will receive an update email every <b>$report_interval minute(s)</b> showing the total registrations so far, for as long as registration stays active.</p></div><div style='background: #f1f1f1; text-align: center; padding: 15px; font-size: 12px; color: #888;'>This is an automated notification.</div></div></body></html>";
            sendAppMail($handler_email, $logged_dept, $start_subject, $start_html, $logged_dept);
            $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-satellite-dish me-2'></i> <strong>Activated!</strong> Registration portal is now LIVE for <b>$logged_dept</b> department.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
        }
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['deactivate_registration'])) {
        $close_status_res = $conn->query("SELECT * FROM site_settings ORDER BY id DESC LIMIT 1");
        $close_status = $close_status_res ? $close_status_res->fetch_assoc() : [];
        $close_dept = $close_status['active_department'] ?? 'None';
        $close_email = $close_status['active_dept_email'] ?? '';
        $close_start = $close_status['activation_started_at'] ?? '';
        $close_display_title = !empty($close_status['site_title']) ? $close_status['site_title'] : "Igorionz";

        if (!empty($close_email) && !empty($close_start)) {
            $safe_close_start = $conn->real_escape_string($close_start);
            $final_total_res = $conn->query("SELECT COUNT(*) as c FROM registrations WHERE reg_date >= '$safe_close_start'");
            $final_total = $final_total_res ? (int)$final_total_res->fetch_assoc()['c'] : 0;
            $close_subject = "Registration Closed - $close_dept Department ($final_total total)";
            $close_html = "<html><head><style>body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #333; background-color: #f4f7f6; padding: 20px; }</style></head><body><div style='max-width: 600px; margin: 0 auto; background: white; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.1);'><div style='background: linear-gradient(135deg, #636e72 0%, #2d3436 100%); padding: 20px; text-align: center;'><h1 style='color: white; margin: 0; font-size: 22px;'>🛑 Registration Closed</h1><p style='color: rgba(255,255,255,0.85); margin: 5px 0 0 0;'>$close_dept Department</p></div><div style='padding: 30px; text-align: center;'><p style='font-size: 15px; color: #333;'>Registration has been turned <b>OFF</b> for <b>$close_dept</b> department.</p><div style='display: inline-block; background: #f4f7ff; border: 2px dashed #4a00e0; border-radius: 10px; padding: 15px 25px; margin-top: 15px;'><p style='margin: 0; font-size: 13px; color: #555;'>Final Total Registered</p><h2 style='margin: 5px 0 0 0; color: #4a00e0; font-size: 30px;'>$final_total</h2></div></div><div style='background: #f1f1f1; text-align: center; padding: 15px; font-size: 12px; color: #888;'>This is an automated notification from $close_display_title.</div></div></body></html>";
            sendAppMail($close_email, $close_dept, $close_subject, $close_html, $close_display_title);
        }
        $conn->query("UPDATE site_settings SET active_department='None', active_dept_email='', is_registration_active=0 ORDER BY id DESC LIMIT 1");
        $update_msg = "<div class='alert alert-info alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-power-off me-2'></i> <strong>Deactivated!</strong> Registration portal has been successfully turned off.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_poster_only'])) {
        if(isset($_FILES['poster_image_live']) && $_FILES['poster_image_live']['error'] == 0) {
            $target_dir = "uploads/";
            if(!is_dir($target_dir)) { mkdir($target_dir, 0777, true); }
            $ext = pathinfo($_FILES['poster_image_live']['name'], PATHINFO_EXTENSION);
            $poster_name = preg_replace('/[^a-z0-9_]/', '', strtolower(str_replace(' ', '_', $logged_dept))) . "_poster_" . time() . "." . $ext;
            move_uploaded_file($_FILES['poster_image_live']['tmp_name'], $target_dir . $poster_name);
            $conn->query("UPDATE dept_users SET poster_image='$poster_name' WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$logged_dept_sql'))");
            $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-image me-2'></i> <strong>Updated!</strong> Event poster has been uploaded.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
        }
    }
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_poster'])) {
        $existing_poster_res = $conn->query("SELECT poster_image FROM dept_users WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$logged_dept_sql')) LIMIT 1");
        if ($existing_poster_res && $existing_poster_res->num_rows > 0) {
            $existing_poster = $existing_poster_res->fetch_assoc()['poster_image'];
            if (!empty($existing_poster) && file_exists("uploads/" . $existing_poster)) { unlink("uploads/" . $existing_poster); }
        }
        $conn->query("UPDATE dept_users SET poster_image='' WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$logged_dept_sql'))");
        $update_msg = "<div class='alert alert-info alert-dismissible fade show shadow-lg premium-alert'><i class='fas fa-trash-alt me-2'></i> <strong>Removed!</strong> Event poster has been deleted.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
}

$welcome_name = $is_admin ? "Admin" : $logged_dept . " Department";
$current_rules = ""; $admin_email_val = ""; $notify_status_val = 0; $site_title = "Igorionz'2K25";
$admin_alert_interval_val = 30; $report_interval_val = 15; $is_active_val = 0; $act_dept_val = 'None';

$settings_res = $conn->query("SELECT * FROM site_settings ORDER BY id DESC LIMIT 1");
if($settings_res && $settings_res->num_rows > 0) {
    $set_data = $settings_res->fetch_assoc();
    $site_title = isset($set_data['site_title']) ? $set_data['site_title'] : "Igorionz'2K25";
    $current_rules = isset($set_data['site_rules']) ? $set_data['site_rules'] : "";
    $admin_email_val = isset($set_data['admin_email']) ? $set_data['admin_email'] : "";
    $notify_status_val = isset($set_data['email_notify_status']) ? $set_data['email_notify_status'] : 0;
    $admin_alert_interval_val = (!empty($set_data['admin_alert_interval_minutes']) && (int)$set_data['admin_alert_interval_minutes'] > 0) ? (int)$set_data['admin_alert_interval_minutes'] : 30;
    $report_interval_val = (!empty($set_data['report_interval_minutes']) && (int)$set_data['report_interval_minutes'] > 0) ? (int)$set_data['report_interval_minutes'] : 15;
    $is_active_val = isset($set_data['is_registration_active']) ? $set_data['is_registration_active'] : 0;
    $act_dept_val = isset($set_data['active_department']) ? $set_data['active_department'] : 'None';
}

$current_dept_rules = ""; $current_dept_title = ""; $current_dept_main_title = ""; $current_poster_image = "";
$current_hod_name = ""; $current_hod_signature = "";
$cert_live_name = "Classic Gold (built-in default)"; $cert_live_custom = false;
if (!$is_admin && !empty($logged_dept)) {
    $dr_res = $conn->query("SELECT * FROM dept_users WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$logged_dept_sql'))");
    if ($dr_res && $dr_res->num_rows > 0) {
        $dr_data = $dr_res->fetch_assoc();
        $current_dept_rules = isset($dr_data['dept_rules']) ? $dr_data['dept_rules'] : ''; $current_dept_title = isset($dr_data['dept_event_title']) ? $dr_data['dept_event_title'] : '';
        $current_dept_main_title = isset($dr_data['dept_main_title']) ? $dr_data['dept_main_title'] : ''; $current_poster_image = isset($dr_data['poster_image']) ? $dr_data['poster_image'] : '';
        $current_hod_name = isset($dr_data['hod_name']) ? $dr_data['hod_name'] : ''; $current_hod_signature = isset($dr_data['hod_signature']) ? $dr_data['hod_signature'] : '';
        $cert_tid = isset($dr_data['cert_template_id']) ? (int)$dr_data['cert_template_id'] : 0;
        if ($cert_tid > 0) {
            try {
                $ctq = $conn->prepare("SELECT name FROM certificate_templates WHERE id=? AND LOWER(TRIM(department))=LOWER(TRIM(?))");
                if ($ctq) {
                    $ctq->bind_param("is", $cert_tid, $logged_dept);
                    $ctq->execute();
                    $ctr = $ctq->get_result();
                    if ($ctr && $ctr->num_rows > 0) { $cert_live_name = $ctr->fetch_assoc()['name']; $cert_live_custom = true; }
                }
            } catch (Throwable $e) {}
        }
    }
}

// ---------- FETCH ALL DEPARTMENTS CERTIFICATE STATUS FOR ADMIN ----------
$admin_dept_certs = [];
if ($is_admin) {
    $all_tpls_by_dept = [];
    $tpl_all_res = $conn->query("SELECT id, department, name, updated_at FROM certificate_templates ORDER BY id ASC");
    if ($tpl_all_res) {
        while ($trow = $tpl_all_res->fetch_assoc()) {
            $dk = strtoupper(trim($trow['department']));
            if ($dk === '') continue;
            if (!isset($all_tpls_by_dept[$dk])) $all_tpls_by_dept[$dk] = [];
            $all_tpls_by_dept[$dk][] = $trow;
        }
    }

    $dept_map = [];
    $du_res = $conn->query("SELECT department_name, cert_template_id, hod_name, hod_signature FROM dept_users ORDER BY department_name ASC");
    if ($du_res) {
        while ($du = $du_res->fetch_assoc()) {
            $dname = trim($du['department_name']);
            if ($dname === '') continue;
            $dk = strtoupper($dname);
            $dept_map[$dk] = [
                'dept' => $dname,
                'active_id' => (int)($du['cert_template_id'] ?? 0),
                'hod_name' => $du['hod_name'] ?? '',
                'hod_signature' => $du['hod_signature'] ?? '',
            ];
        }
    }
    $ev_dept_res = $conn->query("SELECT DISTINCT department FROM event_details WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC");
    if ($ev_dept_res) {
        while ($ed = $ev_dept_res->fetch_assoc()) {
            $dname = trim($ed['department']);
            $dk = strtoupper($dname);
            if ($dk !== '' && !isset($dept_map[$dk])) {
                $dept_map[$dk] = ['dept' => $dname, 'active_id' => 0, 'hod_name' => '', 'hod_signature' => ''];
            }
        }
    }
    foreach ($all_tpls_by_dept as $dk => $tlist) {
        if (!isset($dept_map[$dk])) {
            $dept_map[$dk] = ['dept' => $tlist[0]['department'], 'active_id' => 0, 'hod_name' => '', 'hod_signature' => ''];
        }
    }

    foreach ($dept_map as $dk => $dinfo) {
        $tpls = isset($all_tpls_by_dept[$dk]) ? $all_tpls_by_dept[$dk] : [];
        $active_name = 'Classic Gold (Default)';
        $is_custom_live = false;
        foreach ($tpls as $t) {
            if ((int)$t['id'] === $dinfo['active_id'] && $dinfo['active_id'] > 0) {
                $active_name = $t['name'];
                $is_custom_live = true;
                break;
            }
        }
        $dinfo['active_name'] = $active_name;
        $dinfo['is_custom_live'] = $is_custom_live;
        $dinfo['templates'] = $tpls;
        $admin_dept_certs[] = $dinfo;
    }
}

$events_count = []; $icons = []; $admin_event_details = []; $dept_events = [];
$icon_pool = ['fas fa-rocket', 'fas fa-bolt', 'fas fa-star', 'fas fa-camera', 'fas fa-crown', 'fas fa-fire', 'fas fa-laptop-code', 'fas fa-gamepad', 'fas fa-trophy', 'fas fa-cube', 'fas fa-magic', 'fas fa-robot'];
$icon_idx = 0;

$details_sql = $conn->query("SELECT * FROM event_details");
if ($details_sql && $details_sql->num_rows > 0) {
    while($d_row = $details_sql->fetch_assoc()) {
        $e_name = trim($d_row['event_name']); $t_val = trim($d_row['event_time']); $e_dept = trim($d_row['department']);
        if ($is_admin || $e_dept == $logged_dept) {
            $events_count[$e_name] = 0; $icons[$e_name] = $icon_pool[$icon_idx % count($icon_pool)]; $icon_idx++;
            $admin_event_details[$e_name] = [
                'venue' => (isset($d_row['venue']) && $d_row['venue'] != '-' && trim($d_row['venue']) != '') ? trim($d_row['venue']) : '',
                'time' => ($t_val != '' && $t_val != '-' && strtolower($t_val) != 'not set') ? $t_val : '',
                'organizer' => (isset($d_row['organizer_name']) && $d_row['organizer_name'] != '-' && trim($d_row['organizer_name']) != '') ? trim($d_row['organizer_name']) : '',
                'coordinator' => (isset($d_row['coordinator_name']) && $d_row['coordinator_name'] != '-' && trim($d_row['coordinator_name']) != '') ? trim($d_row['coordinator_name']) : '',
                'phone' => (isset($d_row['phone']) && $d_row['phone'] != '-' && trim($d_row['phone']) != '') ? trim($d_row['phone']) : ''
            ];
            if (!$is_admin && $e_dept == $logged_dept) { $dept_events[] = $e_name; }
        }
    }
}

if (!$is_admin && $_SERVER["REQUEST_METHOD"] == "POST" && (isset($_POST['delete_all_dept_students']) || isset($_POST['delete_single_dept_student']))) {
    $target_whatsapp = isset($_POST['del_whatsapp']) ? $conn->real_escape_string($_POST['del_whatsapp']) : null;
    $raw_rows_res = $conn->query("SELECT * FROM registrations" . ($target_whatsapp !== null ? " WHERE whatsapp='$target_whatsapp'" : ""));
    if ($raw_rows_res) {
        while ($rrow = $raw_rows_res->fetch_assoc()) {
            $t_ev = array_filter(array_map('trim', explode(',', $rrow['tech_events'])), function($v){ return $v !== 'None' && $v !== ''; });
            $nt_ev = array_filter(array_map('trim', explode(',', $rrow['non_tech_events'])), function($v){ return $v !== 'None' && $v !== ''; });
            $remaining_t = array_diff($t_ev, $dept_events); $remaining_nt = array_diff($nt_ev, $dept_events);
            if (empty($remaining_t) && empty($remaining_nt)) { $conn->query("DELETE FROM registrations WHERE id=" . (int)$rrow['id']); } else {
                $new_t = $conn->real_escape_string(empty($remaining_t) ? 'None' : implode(', ', $remaining_t));
                $new_nt = $conn->real_escape_string(empty($remaining_nt) ? 'None' : implode(', ', $remaining_nt));
                $conn->query("UPDATE registrations SET tech_events='$new_t', non_tech_events='$new_nt' WHERE id=" . (int)$rrow['id']);
            }
        }
    }
    $deleted_scope = $target_whatsapp !== null ? "That student's" : "Your department's";
    $update_msg = "<div class='alert alert-success alert-dismissible fade show shadow-lg premium-alert' role='alert'><i class='fas fa-trash-alt me-2 text-danger'></i> <strong>Deleted!</strong> $deleted_scope registration(s) for your events were removed.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
}

$sql = "SELECT * FROM registrations ORDER BY id ASC"; $raw_result = $conn->query($sql); $all_grouped_students = [];
if ($raw_result && $raw_result->num_rows > 0) {
    while($row = $raw_result->fetch_assoc()) {
        $key = $row['whatsapp']; 
        if (!isset($all_grouped_students[$key])) { $all_grouped_students[$key] = $row; } else {
            $ex_tech = array_map('trim', explode(',', $all_grouped_students[$key]['tech_events'])); $nw_tech = array_map('trim', explode(',', $row['tech_events']));
            $merged_t = array_filter(array_unique(array_merge($ex_tech, $nw_tech)), function($v) { return $v !== 'None' && $v !== ''; });
            $all_grouped_students[$key]['tech_events'] = empty($merged_t) ? 'None' : implode(', ', $merged_t);
            $ex_non = array_map('trim', explode(',', $all_grouped_students[$key]['non_tech_events'])); $nw_non = array_map('trim', explode(',', $row['non_tech_events']));
            $merged_n = array_filter(array_unique(array_merge($ex_non, $nw_non)), function($v) { return $v !== 'None' && $v !== ''; });
            $all_grouped_students[$key]['non_tech_events'] = empty($merged_n) ? 'None' : implode(', ', $merged_n);
        }
    }
}
$all_students = array_reverse(array_values($all_grouped_students)); $display_students = [];

$chart_tech_count = 0;
$chart_nontech_count = 0;

if ($is_admin) { 
    $display_students = $all_students; 
    foreach($all_students as $student) {
        $t_arr = array_filter(array_map('trim', explode(',', $student['tech_events'])), function($v){ return $v !== 'None' && $v !== ''; });
        $nt_arr = array_filter(array_map('trim', explode(',', $student['non_tech_events'])), function($v){ return $v !== 'None' && $v !== ''; });
        $chart_tech_count += count($t_arr);
        $chart_nontech_count += count($nt_arr);

        foreach($t_arr as $e) { if(isset($events_count[$e])) $events_count[$e]++; }
        foreach($nt_arr as $e) { if(isset($events_count[$e])) $events_count[$e]++; }
    }
} else {
    foreach($all_students as $student) {
        $t_ev = array_filter(array_map('trim', explode(',', $student['tech_events'])), function($v){ return $v !== 'None' && $v !== ''; }); 
        $nt_ev = array_filter(array_map('trim', explode(',', $student['non_tech_events'])), function($v){ return $v !== 'None' && $v !== ''; });
        $student_all_events = array_merge($t_ev, $nt_ev); $intersect = array_intersect($student_all_events, $dept_events);
        if (count($intersect) > 0) { 
            $filtered_t = array_intersect($t_ev, $dept_events); $filtered_nt = array_intersect($nt_ev, $dept_events);
            $student['tech_events'] = empty($filtered_t) ? 'None' : implode(', ', $filtered_t);
            $student['non_tech_events'] = empty($filtered_nt) ? 'None' : implode(', ', $filtered_nt);
            
            $chart_tech_count += count($filtered_t);
            $chart_nontech_count += count($filtered_nt);

            foreach($filtered_t as $e) { if(isset($events_count[$e])) $events_count[$e]++; }
            foreach($filtered_nt as $e) { if(isset($events_count[$e])) $events_count[$e]++; }
            $display_students[] = $student; 
        }
    }
}

$attendance_students = [];
foreach($display_students as $att_student) {
    $attended_raw = isset($att_student['attended_events']) ? $att_student['attended_events'] : '';
    $attended_arr = array_filter(array_map('trim', explode(',', $attended_raw)), function($v){ return $v !== '' && $v !== 'None'; });
    $relevant_attended = $is_admin ? $attended_arr : array_intersect($attended_arr, $dept_events);
    if (!empty($relevant_attended)) {
        $att_student['relevant_attended'] = array_values($relevant_attended);
        $attendance_students[] = $att_student;
    }
}

$college_counts = [];
foreach($display_students as $student) {
    $cname = strtoupper(trim($student['college']));
    if($cname != '') { if(!isset($college_counts[$cname])) { $college_counts[$cname] = 0; } $college_counts[$cname]++; }
}
$total_colleges = count($college_counts); arsort($college_counts); 
$drill_down_data = [];
foreach($display_students as $student) {
    $cname = strtoupper(trim($student['college'])); $dept = trim($student['course']);
    if($cname == '') $cname = 'UNKNOWN COLLEGE'; if($dept == '') $dept = 'UNKNOWN DEPT';
    if(!isset($drill_down_data[$cname])) { $drill_down_data[$cname] = []; }
    if(!isset($drill_down_data[$cname][$dept])) { $drill_down_data[$cname][$dept] = []; }
    $drill_down_data[$cname][$dept][] = $student;
}

$chart_colleges_labels = json_encode(array_keys(array_slice($college_counts, 0, 5)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
$chart_colleges_data = json_encode(array_values(array_slice($college_counts, 0, 5)));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?= h(isset($site_title) ? $site_title : "Igorionz'2K25") ?> - Dashboard</title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link rel="stylesheet" href="assets/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="assets/css/buttons.bootstrap5.min.css">
    <link href="assets/css/poppins.css" rel="stylesheet">
    
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>

    <style>
        * { font-family: 'Poppins', sans-serif; transition: background-color 0.3s ease, color 0.3s ease; }
        body { background: #ffffff; min-height: 100vh; }
        @keyframes gradientBG { 0% { background-position: 0% 50%; } 50% { background-position: 100% 50%; } 100% { background-position: 0% 50%; } }
        .glass-navbar { background: #ffffff; border: 1px solid #e9ecef; border-radius: 20px; margin: 20px; padding: 15px 25px; box-shadow: 0 10px 25px rgba(0, 0, 0, 0.07); animation: slideDown 0.8s cubic-bezier(0.25, 0.8, 0.25, 1) forwards; }
        @keyframes slideDown { from { transform: translateY(-50px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        .navbar-brand { color: #333 !important; font-weight: 700; }
        .event-card { border-radius: 20px; color: white; padding: 25px; transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); box-shadow: 0 10px 20px rgba(0,0,0,0.2); position: relative; overflow: hidden; border: 2px solid transparent; cursor: pointer; opacity: 0; animation: popIn 0.6s forwards; min-height: 155px; display: flex; flex-direction: column; justify-content: center; }
        .event-card:hover, .event-card.active-filter { transform: translateY(-12px) scale(1.03); box-shadow: 0 20px 40px rgba(0,0,0,0.3); border: 2px solid rgba(255,255,255,0.8); }
        .event-card i.bg-icon { position: absolute; right: -20px; bottom: -20px; font-size: 110px; opacity: 0.15; transform: rotate(-15deg); transition: 0.4s; }
        .event-card:hover i.bg-icon { transform: rotate(0deg) scale(1.1); opacity: 0.25; }
        .col-xl-2:nth-child(1) .event-card { animation-delay: 0.1s; } .col-xl-2:nth-child(2) .event-card { animation-delay: 0.2s; } .col-xl-2:nth-child(3) .event-card { animation-delay: 0.3s; } .col-xl-2:nth-child(4) .event-card { animation-delay: 0.4s; } .col-xl-2:nth-child(5) .event-card { animation-delay: 0.5s; } .col-xl-2:nth-child(6) .event-card { animation-delay: 0.6s; }
        @keyframes popIn { from { opacity: 0; transform: scale(0.8) translateY(20px); } to { opacity: 1; transform: scale(1) translateY(0); } }
        .card-grad-1 { background: linear-gradient(135deg, #FF416C 0%, #FF4B2B 100%); } .card-grad-2 { background: linear-gradient(135deg, #4776E6 0%, #8E54E9 100%); } .card-grad-3 { background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); } .card-grad-4 { background: linear-gradient(135deg, #f12711 0%, #f5af19 100%); } .card-grad-5 { background: linear-gradient(135deg, #8E2DE2 0%, #4A00E0 100%); } .card-grad-6 { background: linear-gradient(135deg, #fc4a1a 0%, #f7b733 100%); }
        .main-card { border-radius: 25px; border: 1px solid rgba(255,255,255,0.4); box-shadow: 0 20px 50px rgba(0,0,0,0.15); background: rgba(255, 255, 255, 0.95); backdrop-filter: blur(20px); animation: fadeIn 1s ease forwards; animation-delay: 0.4s; opacity: 0; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        .form-control, .form-select { border-radius: 12px; border: 2px solid #e2e8f0; padding: 12px; background: rgba(255,255,255,0.9); transition: 0.3s; }
        .form-control:focus, .form-select:focus { border-color: #8E54E9; box-shadow: 0 0 0 4px rgba(142, 84, 233, 0.15); background: white; }
        .update-card, .admin-info-card { background: rgba(255, 255, 255, 0.95); border-radius: 20px; } .update-card { border-left: 6px solid #FF416C; } .admin-info-card { border-left: 6px solid #11998e; } 
        .table-responsive { padding: 25px; } .table thead th { border: none; color: #555; text-transform: uppercase; font-size: 0.85rem; font-weight: 700; padding-bottom: 15px; } .table tbody tr { background: #ffffff; box-shadow: 0 4px 10px rgba(0,0,0,0.03); transition: all 0.3s ease; border-radius: 15px; } .table tbody tr:hover { transform: translateY(-4px) scale(1.01); box-shadow: 0 10px 25px rgba(0,0,0,0.1); background: #f8faff; z-index: 10; position: relative; } .table tbody td { border: none; padding: 18px 15px; vertical-align: middle; color: #444; font-weight: 500;} .table tbody tr td:first-child { border-top-left-radius: 15px; border-bottom-left-radius: 15px; } .table tbody tr td:last-child { border-top-right-radius: 15px; border-bottom-right-radius: 15px; }
        /* Fix duplicate header row in DataTables scrollY mode */
        .dataTables_scrollBody thead tr, .dt-scroll-body thead tr, tr.dt-scroll-sizing { height: 0 !important; }
        .dataTables_scrollBody thead th, .dt-scroll-body thead th, tr.dt-scroll-sizing th, tr.dt-scroll-sizing td { height: 0 !important; max-height: 0 !important; padding-top: 0 !important; padding-bottom: 0 !important; border: none !important; margin: 0 !important; line-height: 0 !important; font-size: 0 !important; color: transparent !important; overflow: hidden !important; }
        .dataTables_scrollBody thead th *, .dt-scroll-body thead th *, tr.dt-scroll-sizing * { display: none !important; }
        .badge-event { padding: 6px 12px; border-radius: 20px; font-size: 11px; margin: 2px; display: inline-block; font-weight: 600; letter-spacing: 0.5px; }
        .badge-tech { background: linear-gradient(135deg, #00c6ff 0%, #0072ff 100%); color: white; box-shadow: 0 4px 10px rgba(0, 114, 255, 0.3); } .badge-non-tech { background: linear-gradient(135deg, #f12711 0%, #f5af19 100%); color: white; box-shadow: 0 4px 10px rgba(241, 39, 17, 0.3); }
        .btn-view { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; font-weight: 600; border: none; padding: 6px 16px; border-radius: 50px; transition: 0.3s; box-shadow: 0 4px 10px rgba(118, 75, 162, 0.3); } .btn-view:hover { transform: translateY(-2px); box-shadow: 0 6px 15px rgba(118, 75, 162, 0.5); color: white; }
        .modal-content { border-radius: 25px; border: none; overflow: hidden; box-shadow: 0 25px 50px rgba(0,0,0,0.3); } .modal-header { background: linear-gradient(135deg, #4158D0 0%, #C850C0 100%); color: white; border-bottom: none; padding: 20px 25px; }
        .premium-alert { border-radius: 15px; border-left: 5px solid #28a745; background: rgba(255,255,255,0.95); font-weight: 500;}
        .badge-hidden { display: none !important; }
        .dataTables_scrollBody { scrollbar-width: thin; scrollbar-color: #c1c1c1 #f1f1f1; }
        .dataTables_scrollBody::-webkit-scrollbar { width: 8px; }
        .dataTables_scrollBody::-webkit-scrollbar-track { background: #f1f1f1; border-radius: 10px; }
        .dataTables_scrollBody::-webkit-scrollbar-thumb { background: #c1c1c1; border-radius: 10px; }
        #ddBody { max-height: 60vh; overflow-y: auto; scrollbar-width: thin; scrollbar-color: #c1c1c1 #f1f1f1; }
        #ddBody::-webkit-scrollbar { width: 8px; }
        #ddBody::-webkit-scrollbar-track { background: #f1f1f1; border-radius: 10px; }
        #ddBody::-webkit-scrollbar-thumb { background: #c1c1c1; border-radius: 10px; }
        .btn { transition: transform 0.25s cubic-bezier(0.175, 0.885, 0.32, 1.275), box-shadow 0.25s ease, filter 0.25s ease; }
        .btn:hover { transform: translateY(-3px); filter: brightness(1.05); }
        .btn:active { transform: translateY(-1px) scale(0.97); }
        .btn:focus { box-shadow: 0 0 0 4px rgba(142, 84, 233, 0.2) !important; }
        .col-xl-3:nth-child(1) .event-card { animation-delay: 0.1s; } .col-xl-3:nth-child(2) .event-card { animation-delay: 0.2s; } .col-xl-3:nth-child(3) .event-card { animation-delay: 0.3s; } .col-xl-3:nth-child(4) .event-card { animation-delay: 0.4s; }
        .badge-event, .badge { transition: transform 0.2s ease; }
        .badge-event:hover { transform: scale(1.08); }
        .count-up { display: inline-block; }
        h5.fw-bold.mb-3.section-heading { animation: sectionSlideIn 0.5s ease forwards; opacity: 0; color: #333; }
        @keyframes sectionSlideIn { from { opacity: 0; transform: translateX(-15px); } to { opacity: 1; transform: translateX(0); } }
        .form-control[type="file"] { cursor: pointer; }
        .premium-alert { border: none; border-radius: 14px; border-left: 5px solid currentColor; box-shadow: 0 15px 35px rgba(0,0,0,0.15), 0 5px 15px rgba(0,0,0,0.1) !important; animation: toastSlideIn 0.45s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards; backdrop-filter: blur(10px); }
        @keyframes toastSlideIn { from { opacity: 0; transform: translateX(60px) scale(0.95); } to { opacity: 1; transform: translateX(0) scale(1); } }
        .app-shell { display: flex; align-items: flex-start; gap: 0; max-width: 100%; }
        .app-sidebar { width: 230px; flex-shrink: 0; margin: 0 20px 24px 0; position: sticky; top: 90px; background: #ffffff; border: 1px solid #e9ecef; box-shadow: 0 5px 20px rgba(0,0,0,0.05); border-radius: 22px; padding: 22px 14px; }
        .app-sidebar .side-link { display: flex; align-items: center; gap: 12px; color: #495057; text-decoration: none; padding: 11px 14px; border-radius: 14px; font-weight: 600; font-size: 14px; margin-bottom: 6px; transition: all .2s ease; }
        .app-sidebar .side-link i { width: 18px; text-align: center; }
        .app-sidebar .side-link:hover { background: #f1f3f9; color: #4158D0; transform: translateX(3px); }
        .app-sidebar .side-heading { color: #adb5bd; font-size: 11px; text-transform: uppercase; letter-spacing: 1.5px; font-weight: 700; padding: 0 14px; margin: 14px 0 8px; }
        .app-main { flex: 1; min-width: 0; }
        .app-right-panel { width: 290px; flex-shrink: 0; margin-left: 20px; position: sticky; top: 90px; }
        .summary-card { background: #ffffff; border: 1px solid #e9ecef; box-shadow: 0 5px 20px rgba(0,0,0,0.05); border-radius: 22px; padding: 22px; color: #212529; margin-bottom: 18px; }
        .summary-card h6.sc-label { font-size: 11px; text-transform: uppercase; opacity: .65; letter-spacing: 1.5px; font-weight: 700; margin-bottom: 8px; }
        .summary-activity-item { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #f1f3f5; font-size: 13px; }
        .summary-activity-item:last-child { border-bottom: none; }
        @media (max-width: 1300px) { .app-shell { flex-direction: column; } .app-sidebar, .app-right-panel { width: 100%; position: static; margin: 0 0 20px 0; } .app-sidebar { display: flex; flex-wrap: wrap; gap: 6px; } .app-sidebar .side-heading { display: none; } }

        body.dark-mode { background: linear-gradient(-45deg, #121212, #2d3436, #121212, #000000); }
        body.dark-mode .main-card, body.dark-mode .summary-card, body.dark-mode .app-sidebar, body.dark-mode .glass-navbar { background: rgba(20, 20, 20, 0.85); color: #f8f9fa; border-color: rgba(255,255,255,0.1); }
        body.dark-mode .text-dark { color: #f8f9fa !important; }
        body.dark-mode .table tbody tr { background: #1e1e1e; color: #fff; }
        body.dark-mode .table tbody tr:hover { background: #2a2a2a; }
        body.dark-mode .table tbody td { color: #ddd; }
        body.dark-mode .modal-content { background: #1a1a1a; color: white; border-color: #333; }
        body.dark-mode .bg-light { background-color: #2a2a2a !important; color: white !important; }
        body.dark-mode .form-control, body.dark-mode .form-select { background: #333; color: white; border-color: #555; }
        body.dark-mode .text-muted { color: #aaa !important; }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg glass-navbar d-flex justify-content-between align-items-center">
    <a class="navbar-brand fs-4" href="#">
        <i class="fas <?= $is_admin ? 'fa-crown text-warning' : 'fa-building text-info' ?> me-2"></i>
        <?= $is_admin ? h((isset($site_title) ? $site_title : "Igorionz'2K25")." Admin") : h($logged_dept . " Department") ?>
    </a>
    <div class="d-flex align-items-center flex-wrap gap-2">
        <span class="text-dark fw-semibold d-none d-md-inline-block"><i class="fas fa-user-tie me-1"></i> Welcome, <?= h($welcome_name) ?></span>
        <button id="themeToggle" class="btn btn-light btn-sm rounded-pill px-3 shadow-lg ms-3 fw-bold">
            <i class="fas fa-moon me-1"></i> Dark
        </button>
    </div>
</nav>

<div id="toastMsgContainer" style="position: fixed; top: 90px; right: 25px; z-index: 2050; max-width: 420px; width: calc(100% - 50px);">
    <?= $update_msg; ?>
</div>

<div class="app-shell px-4 mt-2">
    <aside class="app-sidebar">
        <div class="side-heading">Menu</div>
        <?php if(!$is_admin): ?>
        <a href="#portalControlSection" class="side-link"><i class="fas fa-power-off"></i> Portal Control</a>
        <?php endif; ?>
        <a href="#overviewSection" class="side-link"><i class="fas fa-building"></i> Overview</a>
        <a href="#analyticsSection" class="side-link"><i class="fas fa-chart-line"></i> Analytics</a>
        <a href="#eventsSection" class="side-link"><i class="fas fa-chart-pie"></i> Events</a>
        <a href="#studentsSection" class="side-link"><i class="fas fa-users"></i> Students</a>
        <a href="#attendanceSection" class="side-link"><i class="fas fa-user-check"></i> Attendance</a>
        <div class="side-heading">Settings</div>
        <?php if($is_admin): ?>
        <a href="#" class="side-link" data-bs-toggle="modal" data-bs-target="#titleModal"><i class="fas fa-edit"></i> Title</a>
        <a href="#" class="side-link" data-bs-toggle="modal" data-bs-target="#rulesModal"><i class="fas fa-list-ol"></i> Rules</a>
        <a href="#" class="side-link" data-bs-toggle="modal" data-bs-target="#emailModal"><i class="fas fa-envelope-open-text"></i> Alerts</a>
        <a href="admin_events.php" class="side-link"><i class="fas fa-cogs"></i> Manage Events</a>
        <a href="#" class="side-link" data-bs-toggle="modal" data-bs-target="#adminCertModal"><i class="fas fa-certificate"></i> Certificates Status</a>
        <a href="cert_designer.php" class="side-link"><i class="fas fa-palette"></i> Certificate Designer</a>
        <a href="lunch_counter.php?role=admin" class="side-link"><i class="fas fa-utensils"></i> Lunch Counter</a>
        <a href="#validationSection" class="side-link"><i class="fas fa-clipboard-check"></i> Validation Tracking</a>
        <a href="students_manager.php?role=admin" class="side-link"><i class="fas fa-user-pen"></i> Students Manager</a>
        <a href="departments_manager.php" class="side-link"><i class="fas fa-building-columns"></i> Departments</a>
        <a href="db_manager.php" class="side-link"><i class="fas fa-database"></i> Database Manager</a>
        <a href="cert_designer.php?new=1" class="side-link"><i class="fas fa-plus-circle text-success"></i> + New Cert Design</a>
        <?php else: ?>
        <a href="#" class="side-link" data-bs-toggle="modal" data-bs-target="#deptTitleModal"><i class="fas fa-heading"></i> Edit Title</a>
        <a href="#" class="side-link" data-bs-toggle="modal" data-bs-target="#deptRulesModal"><i class="fas fa-list-ol"></i> Update Rules</a>
        <a href="dept_events.php" class="side-link"><i class="fas fa-cogs"></i> Manage Events</a>
        <a href="#" class="side-link" data-bs-toggle="modal" data-bs-target="#hodSignatureModal"><i class="fas fa-signature"></i> HOD Signature</a>
        <a href="cert_designer.php" class="side-link"><i class="fas fa-palette"></i> Certificate Designer</a>
        <a href="lunch_counter.php?role=dept" class="side-link"><i class="fas fa-utensils"></i> Lunch Counter</a>
        <a href="#validationSection" class="side-link"><i class="fas fa-clipboard-check"></i> Validation Tracking</a>
        <a href="students_manager.php?role=dept" class="side-link"><i class="fas fa-user-pen"></i> Students Manager</a>
        <a href="cert_designer.php?new=1" class="side-link"><i class="fas fa-plus-circle text-success"></i> + New Cert Design</a>
        <?php endif; ?>
        <a href="logout.php?role=<?= $is_admin ? 'admin' : 'dept' ?>" class="side-link"><i class="fas fa-sign-out-alt"></i> Logout</a>
    </aside>

    <div class="app-main">
    <div class="container-fluid px-0 mt-0">

    <?php if(!$is_admin): ?>
    <h5 class="fw-bold mb-3 section-heading" id="portalControlSection"><i class="fas fa-power-off me-2"></i>Portal Control</h5>
    <div class="card main-card p-4 mb-4 shadow-lg border-0" style="border-left: 6px solid <?= ($is_active_val == 1 && $act_dept_val == $logged_dept) ? '#28a745' : '#6c757d' ?> !important;">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
            <div>
                <?php if($is_active_val == 1 && $act_dept_val == $logged_dept): ?>
                    <h4 class="text-success fw-bold mb-1"><i class="fas fa-satellite-dish fa-fade me-2"></i>Registration is LIVE for <?= h($logged_dept) ?></h4>
                    <p class="text-muted mb-0 small fw-medium">Students can now visit the main page and register for your events.</p>
                    <p class="text-muted mb-0 small fw-medium mt-1"><i class="fas fa-clock me-1 text-success"></i>Sending update mails every <b><?= $report_interval_val ?></b> minute(s).</p>
                <?php else: ?>
                    <h4 class="text-secondary fw-bold mb-1"><i class="fas fa-lock me-2"></i>Registration is Offline</h4>
                    <p class="text-muted mb-0 small fw-medium">Activate to allow students to register for your events on the main page.</p>
                <?php endif; ?>
            </div>
            <div>
                <?php if($is_active_val == 1 && $act_dept_val == $logged_dept): ?>
                    <form method="POST" class="m-0">
                        <input type="hidden" name="deactivate_registration" value="1">
                        <button type="submit" class="btn btn-danger rounded-pill px-4 py-2 fw-bold shadow"><i class="fas fa-stop-circle me-2"></i>Turn Off Registration</button>
                    </form>
                <?php else: ?>
                    <button class="btn btn-success rounded-pill px-4 py-2 fw-bold shadow" data-bs-toggle="modal" data-bs-target="#activateModal"><i class="fas fa-play-circle me-2"></i>Activate Registration</button>
                <?php endif; ?>
            </div>
        </div>

        <hr class="my-3" style="border-color: rgba(0,0,0,0.08);">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
            <div class="d-flex align-items-center gap-3">
                <?php if(!empty($current_poster_image)): ?>
                    <img src="uploads/<?= htmlspecialchars($current_poster_image) ?>" alt="Event Poster" style="width: 60px; height: 60px; object-fit: cover; border-radius: 10px; border: 2px solid #eee;">
                    <div>
                        <p class="mb-0 fw-bold small">Event Poster Uploaded</p>
                        <p class="mb-0 text-muted" style="font-size: 12px;">Shown to students on the registration page</p>
                    </div>
                <?php else: ?>
                    <div style="width: 60px; height: 60px; border-radius: 10px; border: 2px dashed #ccc; display:flex; align-items:center; justify-content:center; color:#bbb;"><i class="fas fa-image fa-lg"></i></div>
                    <div>
                        <p class="mb-0 fw-bold small text-muted">No Poster Uploaded</p>
                        <p class="mb-0 text-muted" style="font-size: 12px;">Upload one so students can see it on the registration page</p>
                    </div>
                <?php endif; ?>
            </div>
            <div class="d-flex align-items-center gap-2">
                <form method="POST" enctype="multipart/form-data" class="d-flex align-items-center gap-2 m-0">
                    <input type="hidden" name="update_poster_only" value="1">
                    <label class="btn btn-outline-primary btn-sm rounded-pill px-3 fw-bold mb-0" style="cursor:pointer;">
                        <i class="fas fa-upload me-1"></i> <?= !empty($current_poster_image) ? 'Change Poster' : 'Upload Poster' ?>
                        <input type="file" name="poster_image_live" accept="image/*" style="display:none;" onchange="this.form.submit()">
                    </label>
                </form>
                <?php if(!empty($current_poster_image)): ?>
                <form method="POST" class="m-0" onsubmit="return confirm('Delete the event poster? This cannot be undone.');">
                    <input type="hidden" name="delete_poster" value="1">
                    <button type="submit" class="btn btn-outline-danger btn-sm rounded-pill px-3 fw-bold"><i class="fas fa-trash-alt me-1"></i> Delete Poster</button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <?php if($is_active_val == 1 && $act_dept_val == $logged_dept): ?>
        <hr class="my-3" style="border-color: rgba(0,0,0,0.08);">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
            <div class="d-flex align-items-center gap-3">
                <div id="deptQrBox" style="background:#fff; padding:10px; border-radius:12px; border:2px solid #eee; line-height:0;"></div>
                <div>
                    <p class="mb-0 fw-bold"><i class="fas fa-qrcode me-1 text-primary"></i> Offline Registration QR</p>
                    <p class="mb-1 text-muted small">Students scan this to open the <?= htmlspecialchars($logged_dept) ?> registration page directly.</p>
                    <p class="mb-0 small text-muted" id="deptQrLink" style="word-break: break-all;"></p>
                </div>
            </div>
            <button type="button" id="deptQrDownload" class="btn btn-outline-primary btn-sm rounded-pill px-3 fw-bold"><i class="fas fa-download me-1"></i> Download QR</button>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <h5 class="fw-bold mb-3 section-heading" id="overviewSection"><i class="fas fa-building me-2"></i>Institutions Overview</h5>
    <div class="row g-4 mb-4">
        <div class="col-xl-3 col-lg-4 col-md-6">
            <div class="event-card" data-bs-toggle="modal" data-bs-target="#collegeModal" style="background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); border: 2px solid transparent;">
                <i class="fas fa-university bg-icon"></i>
                <h6 class="fw-bold text-uppercase" style="font-size: 13px;">Participating Colleges</h6>
                <h2 class="fw-bold mb-0 mt-2" style="font-size: 2.5rem;"><span class="count-up" data-target="<?= (int)$total_colleges; ?>">0</span> <span style="font-size: 14px; font-weight:normal; opacity:0.8;">Unique</span></h2>
            </div>
        </div>
        <div class="col-xl-3 col-lg-4 col-md-6">
            <div class="event-card" onclick="showDrillDownColleges()" style="background: linear-gradient(135deg, #8E2DE2 0%, #4A00E0 100%); border: 2px solid transparent;">
                <i class="fas fa-sitemap bg-icon"></i>
                <h6 class="fw-bold text-uppercase" style="font-size: 13px;">College + Event</h6>
                <h2 class="fw-bold mb-0 mt-2" style="font-size: 1.7rem; white-space: nowrap;">Analytics</h2>
            </div>
        </div>
        <div class="col-xl-3 col-lg-4 col-md-6">
            <div class="event-card" data-bs-toggle="modal" data-bs-target="#serialModal" style="background: linear-gradient(135deg, #FF416C 0%, #FF4B2B 100%); border: 2px solid transparent;">
                <i class="fas fa-id-badge bg-icon"></i>
                <h6 class="fw-bold text-uppercase" style="font-size: 13px;">Serial Number Data</h6>
                <h2 class="fw-bold mb-0 mt-2" style="font-size: 1.7rem; white-space: nowrap;">Directory</h2>
            </div>
        </div>
        <?php if($is_admin): ?>
        <div class="col-xl-3 col-lg-4 col-md-6">
            <div class="event-card" data-bs-toggle="modal" data-bs-target="#adminCertModal" style="background: linear-gradient(135deg, #f12711 0%, #f5af19 100%); border: 2px solid transparent;">
                <i class="fas fa-certificate bg-icon"></i>
                <h6 class="fw-bold text-uppercase" style="font-size: 13px;">All Dept Certificates</h6>
                <h2 class="fw-bold mb-0 mt-2" style="font-size: 1.7rem; white-space: nowrap;">View &amp; Edit</h2>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <h5 class="fw-bold mb-3 section-heading" id="analyticsSection"><i class="fas fa-chart-line me-2"></i>Graphical Analytics</h5>
    <div class="row g-4 mb-4">
        <div class="col-md-6">
            <div class="card main-card p-4">
                <h6 class="fw-bold text-dark text-center mb-4 border-bottom pb-2">Top Participating Colleges</h6>
                <div style="position: relative; height: 300px; width: 100%;">
                    <canvas id="collegeChart"></canvas>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card main-card p-4">
                <h6 class="fw-bold text-dark text-center mb-4 border-bottom pb-2">Tech vs Non-Tech Events</h6>
                <div style="position: relative; height: 300px; width: 100%;">
                    <canvas id="categoryChart"></canvas>
                </div>
            </div>
        </div>
    </div>

    <h5 class="fw-bold mb-3 section-heading" id="eventsSection"><i class="fas fa-chart-pie me-2"></i>Events Overview</h5>
    <div class="row g-4 mb-4">
        <?php 
        $color_idx = 1;
        foreach($events_count as $event_name => $count): 
            $grad_class = "card-grad-" . ((($color_idx - 1) % 6) + 1); 
            $icon = isset($icons[$event_name]) ? $icons[$event_name] : 'fas fa-star';
        ?>
        <div class="col-xl-3 col-lg-4 col-md-6">
            <div class="event-card filter-card <?= $grad_class; ?>" data-event="<?= h(trim($event_name)); ?>">
                <i class="<?= $icon; ?> bg-icon"></i>
                <h6 class="fw-bold text-uppercase" style="font-size: 13px; word-wrap: break-word; overflow-wrap: break-word; line-height: 1.3;"><?= h($event_name); ?></h6>
                <h2 class="fw-bold mb-0 mt-2" style="font-size: 2.5rem;"><span class="count-up" data-target="<?= (int)$count; ?>">0</span> <span style="font-size: 14px; font-weight:normal; opacity:0.8;">Students</span></h2>
            </div>
        </div>
        <?php $color_idx++; endforeach; ?>
    </div>
    
    <div class="row mb-5" id="dynamicEventInfoRow" style="display: none;">
        <div class="col-12">
            <div class="card main-card admin-info-card p-4">
                <h5 class="fw-bold text-dark mb-4"><i class="fas fa-info-circle text-primary me-2"></i><span id="dyn_event_name_display" class="text-primary"></span> - Event Details</h5>
                <div class="row g-4">
                    <div class="col-md-4 col-lg-2 border-end border-light-subtle"><label class="text-muted fw-bold small mb-1">Venue</label><div class="fs-6 fw-bold text-dark text-capitalize" id="dyn_venue"></div></div>
                    <div class="col-md-4 col-lg-2 border-end border-light-subtle"><label class="text-muted fw-bold small mb-1">Time</label><div class="fs-6 fw-bold text-dark text-uppercase" id="dyn_time"></div></div>
                    <div class="col-md-4 col-lg-3 border-end border-light-subtle"><label class="text-muted fw-bold small mb-1">Organizer</label><div class="fs-6 fw-bold text-dark text-capitalize" id="dyn_org"></div></div>
                    <div class="col-md-6 col-lg-3 border-end border-light-subtle"><label class="text-muted fw-bold small mb-1">Co-ordinator</label><div class="fs-6 fw-bold text-dark text-capitalize" id="dyn_coord"></div></div>
                    <div class="col-md-6 col-lg-2"><label class="text-muted fw-bold small mb-1">Mobile</label><div class="fs-6 fw-bold text-dark" id="dyn_phone"></div></div>
                </div>
            </div>
        </div>
    </div>
    
    <?php if(!$is_admin && count($dept_events) > 0): ?>
    <div class="row mb-5 mt-4">
        <div class="col-12">
            <div class="card main-card update-card p-4">
                <h5 class="fw-bold text-primary mb-4"><i class="fas fa-edit me-2"></i>Quick Update Event Time & Venue</h5>
                <form action="" method="POST">
                    <input type="hidden" name="update_event_info" value="1">
                    <div class="row g-4 align-items-center">
                        <div class="col-md-4">
                            <label class="text-muted fw-bold small mb-1">Select Event</label>
                            <select name="event_to_update" class="form-select fw-medium" required>
                                <option value="" disabled selected>-- Select an Event --</option>
                                <?php foreach($dept_events as $de): ?>
                                    <option value="<?= h($de) ?>"><?= h($de) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="text-muted fw-bold small mb-1">New Venue</label>
                            <input type="text" name="venue" class="form-control fw-medium" placeholder="Venue" required>
                        </div>
                        <div class="col-md-3">
                            <label class="text-muted fw-bold small mb-1">New Event Time</label>
                            <input type="text" name="event_time" class="form-control fw-medium" placeholder="e.g. 10:00 AM" required>
                        </div>
                        <div class="col-md-2 text-end mt-auto">
                            <button type="submit" class="btn w-100 py-2 rounded-3 text-white fw-bold shadow-sm" style="background: linear-gradient(135deg, #4776E6 0%, #8E54E9 100%); border:none;"><i class="fas fa-save me-1"></i> Update</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="row mb-5" id="studentsSection">
        <div class="col-12">
            <div class="card main-card">
                <div class="card-header bg-transparent py-4 d-flex align-items-center justify-content-between border-0">
                    <h5 class="mb-0 fw-bold text-dark"><i class="fas fa-users me-2 text-primary"></i><?= $is_admin ? "Registered Students Database" : "Students Registered for " . h($logged_dept) . " Dept" ?></h5>
                    <div class="d-flex align-items-center">
                        <?php if($is_admin): ?><button id="clearFilter" class="btn btn-sm btn-outline-danger rounded-pill px-4 fw-bold me-2" style="display: none; border-width: 2px;"><i class="fas fa-times me-1"></i> Clear Filter</button><?php endif; ?>
                        <div id="exportBtnContainer"></div> 
                        <?php if($is_admin): ?><button class="btn btn-danger btn-sm fw-bold rounded-pill px-4 ms-3 shadow-sm" data-bs-toggle="modal" data-bs-target="#deleteAllModal"><i class="fas fa-trash-alt me-1"></i> Delete All</button><?php else: ?><button class="btn btn-danger btn-sm fw-bold rounded-pill px-4 ms-3 shadow-sm" data-bs-toggle="modal" data-bs-target="#deleteAllDeptModal"><i class="fas fa-trash-alt me-1"></i> Delete All</button><?php endif; ?>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div style="padding: 25px;">
                        <table id="registrationsTable" class="table table-hover align-middle w-100">
                            <thead><tr><th>Serial No</th><th>Student Name</th><th>College Name</th><th>Course</th><th>Mobile</th><th>Events</th><th>Date</th><th class="text-center">Action</th></tr></thead>
                            <tbody>
                                <?php
                                if (count($display_students) > 0) {
                                    foreach($display_students as $row) {
                                        $reg_date = date('d M Y', strtotime($row["reg_date"]));
                                        $display_sn = !empty($row["serial_number"]) ? $row["serial_number"] : "IGO-00".$row["id"];
                                        $row["serial_number"] = $display_sn;
                                        
                                        $json_data = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
                                        
                                        $tech_badges = '';
                                        if ($row['tech_events'] != 'None' && !empty($row['tech_events'])) {
                                            $t_events = array_map('trim', explode(",", $row['tech_events']));
                                            foreach($t_events as $te) { if(!empty($te)) $tech_badges .= "<span class='badge-event badge-tech'>" . h($te) . "</span>"; }
                                        }
                                        
                                        $non_tech_badges = '';
                                        if ($row['non_tech_events'] != 'None' && !empty($row['non_tech_events'])) {
                                            $nt_events = array_map('trim', explode(",", $row['non_tech_events']));
                                            foreach($nt_events as $nte) { if(!empty($nte)) $non_tech_badges .= "<span class='badge-event badge-non-tech'>" . h($nte) . "</span>"; }
                                        }
                                        
                                        $all_events_html = $tech_badges . $non_tech_badges;
                                        if($all_events_html == '') $all_events_html = '<span class="text-muted fst-italic">None</span>';
                                        
                                        echo "<tr>";
                                        echo "<td><button class='btn btn-outline-primary fw-bold btn-sm view-btn' data-info='$json_data' data-bs-toggle='modal' data-bs-target='#viewModal' style='border-radius: 8px;'><i class='fas fa-hashtag me-1'></i>" . h($display_sn) . "</button></td>";
                                        echo "<td class='fw-bold text-dark'>" . h($row["student_name"]) . " <br><span class='badge bg-light text-secondary border mt-1'>".h($row["gender"])."</span></td>";
                                        echo "<td><span class='fw-semibold text-dark'>" . h($row["college"]) . "</span><br><small class='text-muted'><i class='fas fa-map-marker-alt text-danger me-1'></i> " . h($row["city"]) . "</small></td>";
                                        echo "<td>" . h($row["course"]) . " <span class='text-primary fw-bold'>(" . h($row["year"]) . ")</span></td>";
                                        echo "<td><i class='fab fa-whatsapp text-success fs-5 align-middle me-1'></i> " . h($row["whatsapp"]) . "</td>";
                                        echo "<td class='events-td'>" . $all_events_html . "</td>";
                                        echo "<td><small class='text-muted fw-medium'>" . $reg_date . "</small></td>";
                                        echo "<td class='text-center'>";
                                        if($is_admin) {
                                            $safe_name = h(json_encode((string)$row['student_name'], JSON_UNESCAPED_UNICODE));
                                            $safe_wa = h(json_encode((string)$row['whatsapp']));
                                            echo "<button class='btn btn-danger btn-sm rounded-pill px-3 shadow-sm' onclick='deleteStudent({$safe_wa}, {$safe_name})' data-bs-toggle='modal' data-bs-target='#deleteStudentModal'><i class='fas fa-trash-alt'></i></button>";
                                        } else {
                                            $safe_name_dept = h(json_encode((string)$row['student_name'], JSON_UNESCAPED_UNICODE));
                                            $safe_wa_dept = h(json_encode((string)$row['whatsapp']));
                                            echo "<button class='btn btn-view btn-sm view-btn shadow-sm' data-info='$json_data' data-bs-toggle='modal' data-bs-target='#viewModal'><i class='fas fa-eye'></i> View</button> ";
                                            echo "<button class='btn btn-danger btn-sm rounded-pill px-3 shadow-sm' onclick='deleteDeptStudent({$safe_wa_dept}, {$safe_name_dept})' data-bs-toggle='modal' data-bs-target='#deleteDeptStudentModal'><i class='fas fa-trash-alt'></i></button>";
                                        }
                                        echo "</td></tr>";
                                    }
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-5" id="attendanceSection">
        <div class="col-12">
            <div class="card main-card">
                <div class="card-header bg-transparent py-4 d-flex align-items-center justify-content-between border-0">
                    <h5 class="mb-0 fw-bold text-dark"><i class="fas fa-user-check me-2 text-success"></i>Attendance List<?= $is_admin ? '' : ' - ' . htmlspecialchars($logged_dept) ?></h5>
                    <div id="attendanceExportBtnContainer"></div>
                </div>
                <div class="card-body p-0">
                    <div style="padding: 25px;">
                        <table id="attendanceTable" class="table table-hover align-middle w-100">
                            <thead><tr><th>Serial No</th><th>Student Name</th><th>College Name</th><th>Course</th><th>Mobile</th><th>Events Attended</th></tr></thead>
                            <tbody>
                                <?php
                                if (count($attendance_students) > 0) {
                                    foreach($attendance_students as $a_row) {
                                        $a_sn = !empty($a_row["serial_number"]) ? $a_row["serial_number"] : "IGO-00".$a_row["id"];
                                        $a_badges = '';
                                        foreach($a_row['relevant_attended'] as $a_ev) { $a_badges .= "<span class='badge-event badge-tech'>" . htmlspecialchars($a_ev) . "</span>"; }
                                        echo "<tr>";
                                        echo "<td class='fw-bold text-success'><i class='fas fa-hashtag me-1'></i>" . htmlspecialchars($a_sn) . "</td>";
                                        echo "<td class='fw-bold text-dark'>" . htmlspecialchars($a_row["student_name"]) . "</td>";
                                        echo "<td>" . htmlspecialchars($a_row["college"]) . "</td>";
                                        echo "<td>" . htmlspecialchars($a_row["course"]) . "</td>";
                                        echo "<td><i class='fab fa-whatsapp text-success me-1'></i>" . htmlspecialchars($a_row["whatsapp"]) . "</td>";
                                        echo "<td>" . $a_badges . "</td>";
                                        echo "</tr>";
                                    }
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php
    // ---------- Validation & lunch tracking (1st = check-in, 2nd = completion) ----------
    $vl_scope = $is_admin ? null : $dept_events;
    $vl = vl_report($conn, $vl_scope);
    $vl_gap = vl_min_gap($conn);
    $vl_ls = $conn->query("SELECT lunch_enabled FROM site_settings ORDER BY id DESC LIMIT 1");
    $vl_lunch_on = ($vl_ls && $vl_ls->num_rows > 0) ? ((int)$vl_ls->fetch_assoc()['lunch_enabled'] === 1) : false;
    // timing panel data (admin: every department, department: its own)
    $tm_now = vl_now($conn);
    $tm_depts = [];
    if ($is_admin) { $tdr = $conn->query("SELECT DISTINCT department_name FROM dept_users ORDER BY department_name"); if ($tdr) { while ($tdx = $tdr->fetch_assoc()) { $tm_depts[] = trim($tdx['department_name']); } } }
    else { $tm_depts[] = trim($logged_dept); }
    $tm_data = [];
    foreach ($tm_depts as $tmd) {
        $tt = vl_timing_get($conn, $tmd); $row_t = [];
        foreach (['v1_start', 'v1_end', 'v2_start', 'v2_end', 'lunch_start', 'lunch_end'] as $k) { $row_t[$k] = $tt[$k] ? str_replace(' ', 'T', substr($tt[$k], 0, 16)) : ''; }
        $row_t['gap'] = $tt['gap'] === null ? '' : (string)$tt['gap'];
        $tm_data[$tmd] = $row_t;
    }
    $tm_pick = isset($_GET['tdept']) ? trim((string)$_GET['tdept']) : '';
    if (!in_array($tm_pick, $tm_depts, true)) { $tm_pick = $tm_depts[0] ?? ''; }
    $tm_flash = ['saved' => ['success', 'Timing saved.'], 'cleared' => ['success', 'Timing cleared - there are no time limits now.'], 'invalid' => ['danger', 'Please check the times: every "closes" time must be after its "opens" time.'], 'error' => ['danger', 'Department not found.']];
    $tm_f = (isset($_GET['timing']) && is_string($_GET['timing']) && isset($tm_flash[$_GET['timing']])) ? $tm_flash[$_GET['timing']] : null;
    ?>
    <div class="row mb-5" id="validationSection">
        <div class="col-12">
            <div class="card main-card">
                <div class="card-header bg-transparent py-4 d-flex align-items-center justify-content-between flex-wrap gap-2 border-0">
                    <h5 class="mb-0 fw-bold text-dark"><i class="fas fa-clipboard-check me-2 text-primary"></i>Validation &amp; Lunch Tracking<?= $is_admin ? '' : ' - ' . htmlspecialchars($logged_dept) ?></h5>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <div id="validationExportBtnContainer"></div>
                        <a href="lunch_counter.php?role=<?= $is_admin ? 'admin' : 'dept' ?>" class="btn btn-success fw-bold rounded-pill px-4 shadow-sm"><i class="fas fa-utensils me-1"></i> Open Lunch Counter</a>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div style="padding: 25px;">
                        <div class="p-3 mb-4 rounded-4" style="background:#f8fafc;border:1px solid #e2e8f0;" id="timingPanel">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                <h6 class="fw-bold mb-0"><i class="fas fa-hourglass-half text-primary me-2"></i>Validation &amp; Lunch Timing<?= $is_admin ? '' : ' - ' . h($logged_dept) ?></h6>
                                <span class="small text-muted"><i class="fas fa-clock me-1"></i>Server clock now: <b><?= h(vl_fmt($tm_now)) ?></b> (the times below use this clock)</span>
                            </div>
                            <?php if ($tm_f): ?><div class="alert alert-<?= $tm_f[0] ?> py-2 small fw-semibold mb-3"><?= h($tm_f[1]) ?></div><?php endif; ?>
                            <form method="POST" action="dashboard.php?role=<?= $is_admin ? 'admin' : 'dept' ?>" id="timingForm" autocomplete="off">
                                <?php if ($is_admin): ?>
                                <div class="mb-3 d-flex align-items-center gap-2 flex-wrap"><label class="small fw-bold mb-0" for="tmDept">Department</label>
                                    <select name="timing_dept" id="tmDept" class="form-select form-select-sm" style="max-width: 260px;"><?php foreach ($tm_depts as $tmd): ?><option value="<?= h($tmd) ?>"<?= $tmd === $tm_pick ? ' selected' : '' ?>><?= h($tmd) ?></option><?php endforeach; ?></select></div>
                                <?php endif; ?>
                                <div class="row g-3">
                                    <?php foreach ([['v1', '1st validation (check-in)', 'fa-right-to-bracket'], ['v2', '2nd validation (completion)', 'fa-flag-checkered'], ['lunch', 'Lunch token', 'fa-utensils']] as $tw): ?>
                                    <div class="col-md-4"><div class="p-3 rounded-3 bg-white h-100" style="border:1px solid #e2e8f0;">
                                        <div class="d-flex justify-content-between align-items-center mb-2"><b class="small"><i class="fas <?= $tw[2] ?> me-1 text-primary"></i><?= $tw[1] ?></b><span class="badge bg-secondary" id="tmS_<?= $tw[0] ?>">No limit</span></div>
                                        <label class="small text-muted mb-0">Opens</label><input type="datetime-local" class="form-control form-control-sm mb-2" name="<?= $tw[0] ?>_start" id="tm_<?= $tw[0] ?>_start">
                                        <label class="small text-muted mb-0">Closes</label><input type="datetime-local" class="form-control form-control-sm" name="<?= $tw[0] ?>_end" id="tm_<?= $tw[0] ?>_end">
                                    </div></div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="d-flex align-items-center gap-2 flex-wrap mt-3">
                                    <label class="small fw-bold mb-0" for="tm_gap"><i class="fas fa-hourglass-half text-success me-1"></i>Minimum wait between 1st and 2nd validation</label>
                                    <input type="number" min="0" max="600" class="form-control form-control-sm" style="width: 90px;" name="gap" id="tm_gap" placeholder="<?= (int)$vl_gap ?>">
                                    <span class="small text-muted">minutes (empty = the site default of <?= (int)$vl_gap ?>)</span>
                                </div>
                                <div class="small text-muted mt-2">Leave a time empty for <b>no limit</b>. Outside a window the scanner refuses the validation and the student sees when it opens.</div>
                                <div class="d-flex gap-2 flex-wrap mt-3">
                                    <button type="submit" name="save_timing" value="1" class="btn btn-primary fw-bold rounded-pill px-4 shadow-sm"><i class="fas fa-floppy-disk me-1"></i> Save timing</button>
                                    <button type="submit" name="clear_timing" value="1" class="btn btn-outline-secondary fw-bold rounded-pill px-4" onclick="return confirm('Remove every time limit for this department?');"><i class="fas fa-eraser me-1"></i> Clear all</button>
                                </div>
                            </form>
                        </div>
                        <script>
                        (function () {
                            var TM = <?= json_encode($tm_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT) ?>;
                            var NOW = <?= json_encode(str_replace(' ', 'T', substr($tm_now, 0, 16))) ?>;
                            var KEYS = ['v1', 'v2', 'lunch'];
                            function nice(v) { var d = new Date(v); return isNaN(d) ? v : d.toLocaleString([], { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }); }
                            function status(s, e) {
                                if (!s && !e) return ['No limit', 'secondary'];
                                if (s && NOW < s) return ['Opens ' + nice(s), 'warning'];
                                if (e && NOW > e) return ['Closed ' + nice(e), 'dark'];
                                return [e ? 'Open until ' + nice(e) : 'Open now', 'success'];
                            }
                            function fill(dept) {
                                var t = TM[dept] || {};
                                KEYS.forEach(function (k) {
                                    document.getElementById('tm_' + k + '_start').value = t[k + '_start'] || '';
                                    document.getElementById('tm_' + k + '_end').value = t[k + '_end'] || '';
                                });
                                document.getElementById('tm_gap').value = t.gap || '';
                                refresh();
                            }
                            function refresh() {
                                KEYS.forEach(function (k) {
                                    var st = status(document.getElementById('tm_' + k + '_start').value, document.getElementById('tm_' + k + '_end').value), b = document.getElementById('tmS_' + k);
                                    b.textContent = st[0]; b.className = 'badge bg-' + st[1] + (st[1] === 'warning' ? ' text-dark' : '');
                                });
                            }
                            document.querySelectorAll('#timingForm input[type=datetime-local]').forEach(function (i) { i.addEventListener('input', refresh); });
                            var sel = document.getElementById('tmDept');
                            if (sel) { sel.addEventListener('change', function () { fill(sel.value); }); fill(sel.value); }
                            else { fill(<?= json_encode($tm_pick, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>); }
                            document.getElementById('timingForm').addEventListener('submit', function (ev) {
                                if (ev.submitter && ev.submitter.name === 'clear_timing') return;
                                for (var i = 0; i < KEYS.length; i++) {
                                    var a = document.getElementById('tm_' + KEYS[i] + '_start').value, b = document.getElementById('tm_' + KEYS[i] + '_end').value;
                                    if (a && b && a >= b) { ev.preventDefault(); alert('Every "closes" time must be after its "opens" time.'); return; }
                                }
                            });
                        })();
                        </script>
                        <div class="row g-3 mb-3">
                            <div class="col-6 col-md-3"><div class="p-3 rounded-4 text-center" style="background:#f6f9ff;border:1px solid #e6ecfa;"><div class="fw-bold fs-2 text-primary"><?= (int)$vl['sum']['registered'] ?></div><div class="small text-muted fw-semibold">Registered students</div></div></div>
                            <div class="col-6 col-md-3"><div class="p-3 rounded-4 text-center" style="background:#f0fbff;border:1px solid #d6f1fa;"><div class="fw-bold fs-2 text-info"><?= (int)$vl['sum']['checkedin'] ?></div><div class="small text-muted fw-semibold">1st validation (check-in)</div></div></div>
                            <div class="col-6 col-md-3"><div class="p-3 rounded-4 text-center" style="background:#f2fbf5;border:1px solid #d3f0dc;"><div class="fw-bold fs-2 text-success"><?= (int)$vl['sum']['completed'] ?></div><div class="small text-muted fw-semibold">2nd validation (completed)</div></div></div>
                            <div class="col-6 col-md-3"><div class="p-3 rounded-4 text-center" style="background:#fffaf0;border:1px solid #f7e6bd;"><div class="fw-bold fs-2 text-warning"><?= (int)$vl['sum']['lunch'] ?></div><div class="small text-muted fw-semibold">Lunch given</div></div></div>
                        </div>
                        <div class="small text-muted mb-3"><i class="fas fa-info-circle me-1"></i> Every student is validated <b>twice</b> per event. The certificate and the lunch token unlock only after the <b>2nd validation</b>. Minimum wait between the two: <b><?= (int)$vl_gap ?> min</b>. Lunch tokens: <b><?= $vl_lunch_on ? 'ON' : 'OFF' ?></b><?= $is_admin ? ' (change both in the Lunch Counter).' : '.' ?></div>
                        <table id="validationTable" class="table table-hover align-middle w-100">
                            <thead><tr><th>Serial No</th><th>Student Name</th><th>College</th><th>Mobile</th><th>Event</th><th>1st Validation</th><th>2nd Validation</th><th>Status</th><th>Lunch</th></tr></thead>
                            <tbody>
                                <?php foreach ($vl['rows'] as $vr): ?>
                                    <tr>
                                        <td class="fw-bold text-success"><i class="fas fa-hashtag me-1"></i><?= htmlspecialchars($vr['serial']) ?></td>
                                        <td class="fw-bold text-dark"><?= htmlspecialchars($vr['name']) ?></td>
                                        <td><?= htmlspecialchars($vr['college']) ?></td>
                                        <td><i class="fab fa-whatsapp text-success me-1"></i><?= htmlspecialchars($vr['whatsapp']) ?></td>
                                        <td><?= htmlspecialchars($vr['event']) ?></td>
                                        <td title="<?= htmlspecialchars($vr['by1']) ?>"><?= htmlspecialchars(vl_fmt($vr['v1'])) ?></td>
                                        <td title="<?= htmlspecialchars($vr['by2']) ?>"><?= htmlspecialchars(vl_fmt($vr['v2'])) ?></td>
                                        <td><?= $vr['status'] === 'completed' ? '<span class="badge bg-success rounded-pill px-3">Completed</span>' : '<span class="badge bg-info text-dark rounded-pill px-3">1st done</span>' ?></td>
                                        <td><?php
                                            if (!empty($vr['lunch_at'])) { echo 'Given ' . htmlspecialchars(vl_fmt($vr['lunch_at'])); }
                                            elseif ($vr['status'] === 'completed') { echo $vl_lunch_on ? 'Eligible' : '-'; }
                                            else { echo '-'; }
                                        ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    </div>
    </div>

    <aside class="app-right-panel">
        <div class="summary-card">
            <h6 class="sc-label">Total Registered</h6>
            <h2 class="fw-bold mb-0"><?= count($display_students) ?></h2>
        </div>
        
        <div class="summary-card">
            <h6 class="sc-label">Registration Status</h6>
            <?php if($is_admin): ?>
                <h5 class="fw-bold mb-0"><i class="fas fa-circle <?= $is_active_val == 1 ? 'text-success' : 'text-secondary' ?> me-2" style="font-size:10px;"></i><?= $is_active_val == 1 ? h($act_dept_val) . ' is LIVE' : 'All Offline' ?></h5>
                <?php if($is_active_val == 1): ?>
                    <form method="POST" class="mt-3 mb-1" onsubmit="return confirm(<?= h(json_encode('Are you sure you want to FORCE STOP registration for ' . $act_dept_val . ' department?', JSON_UNESCAPED_UNICODE)) ?>);">
                        <input type="hidden" name="admin_force_deactivate" value="1">
                        <button type="submit" class="btn btn-danger btn-sm w-100 rounded-pill fw-bold shadow"><i class="fas fa-power-off me-1"></i> Force Turn OFF</button>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <h5 class="fw-bold mb-0"><i class="fas fa-circle <?= ($is_active_val == 1 && $act_dept_val === $logged_dept) ? 'text-success' : 'text-secondary' ?> me-2" style="font-size:10px;"></i><?= ($is_active_val == 1 && $act_dept_val === $logged_dept) ? 'LIVE' : 'Offline' ?></h5>
            <?php endif; ?>
        </div>

        <?php if($is_admin): ?>
        <div class="summary-card" id="adminCertTplCard">
            <h6 class="sc-label d-flex justify-content-between align-items-center">
                <span>Dept Certificates</span>
                <a href="#" data-bs-toggle="modal" data-bs-target="#adminCertModal" class="text-primary text-decoration-none small">View All</a>
            </h6>
            <?php if(count($admin_dept_certs) > 0): ?>
                <?php foreach($admin_dept_certs as $adc): ?>
                <div class="summary-activity-item" style="gap: 8px;">
                    <div style="min-width: 0; flex: 1;">
                        <div class="fw-bold text-dark" style="font-size: 13px;"><?= htmlspecialchars($adc['dept']) ?></div>
                        <div class="small text-truncate <?= $adc['is_custom_live'] ? 'text-success fw-semibold' : 'text-muted' ?>" title="<?= htmlspecialchars($adc['active_name']) ?>">
                            <i class="fas <?= $adc['is_custom_live'] ? 'fa-check-circle' : 'fa-certificate' ?> me-1"></i><?= htmlspecialchars($adc['active_name']) ?>
                        </div>
                    </div>
                    <div class="d-flex gap-1">
                        <a href="cert_designer.php?dept=<?= urlencode($adc['dept']) ?>" class="btn btn-sm btn-outline-primary rounded-pill px-2 py-1 fw-bold" style="font-size: 11px; white-space: nowrap;" title="Edit templates">
                            <i class="fas fa-edit"></i>
                        </a>
                        <a href="cert_designer.php?dept=<?= urlencode($adc['dept']) ?>&new=1" class="btn btn-sm btn-outline-success rounded-pill px-2 py-1 fw-bold" style="font-size: 11px; white-space: nowrap;" title="Create new template or choose new design">
                            <i class="fas fa-plus"></i>
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="small text-muted mb-2">No departments found yet.</p>
            <?php endif; ?>
            <div class="mt-3 d-grid gap-2">
                <a href="cert_designer.php?new=1" class="btn btn-sm btn-success rounded-pill fw-bold">
                    <i class="fas fa-plus-circle me-1"></i> + New Template / Design
                </a>
                <button type="button" class="btn btn-sm btn-primary rounded-pill fw-bold" data-bs-toggle="modal" data-bs-target="#adminCertModal">
                    <i class="fas fa-eye me-1"></i> View &amp; Manage All
                </button>
            </div>
        </div>
        <?php else: ?>
        <div class="summary-card" id="certTplCard">
            <h6 class="sc-label">Certificate Template</h6>
            <h5 class="fw-bold mb-1" style="font-size: 1rem;"><i class="fas fa-certificate text-warning me-2"></i><?= htmlspecialchars($cert_live_name) ?></h5>
            <p class="small text-muted mb-3"><?= $cert_live_custom ? 'Live now: your students download this design.' : 'Built-in default is live. Make your own in the designer.' ?></p>
            <div class="d-grid gap-2">
                <a href="cert_designer.php?new=1" class="btn btn-sm btn-success rounded-pill fw-bold">
                    <i class="fas fa-plus-circle me-1"></i> + New Template / Design
                </a>
                <a href="cert_designer.php" class="btn btn-sm btn-outline-primary rounded-pill fw-bold">
                    <i class="fas fa-palette me-1"></i> Open Certificate Designer
                </a>
            </div>
        </div>
        <?php endif; ?>

        <div class="summary-card">
            <h6 class="sc-label d-flex justify-content-between align-items-center">Recent Registrations <a href="#studentsSection" class="text-primary text-decoration-none small">See All</a></h6>
            <?php $recent_students = array_slice($display_students, 0, 3); ?>
            <?php if(count($recent_students) > 0): ?>
                <?php foreach($recent_students as $rs): ?>
                <div class="summary-activity-item">
                    <span><i class="fas fa-user-graduate me-2 opacity-75"></i><?= htmlspecialchars($rs['student_name']) ?></span>
                    <span class="opacity-75"><?= isset($rs['reg_date']) ? date('d M', strtotime($rs['reg_date'])) : '' ?></span>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="mb-0 small opacity-75">No registrations yet.</p>
            <?php endif; ?>
        </div>
    </aside>
</div>

<div class="modal fade" id="serialModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content shadow-lg">
            <div class="modal-header" style="background: linear-gradient(135deg, #FF416C 0%, #FF4B2B 100%);">
                <h5 class="modal-title fw-bold text-white"><i class="fas fa-id-card me-2"></i> Student Details Directory</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4 bg-light">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold text-dark mb-0">Overall Student Data with Serial Number</h6>
                    <div id="serialExportBtnContainer"></div>
                </div>
                <div class="table-responsive">
                    <table id="serialTable" class="table table-hover align-middle w-100">
                        <thead><tr><th>Serial No</th><th>Student Name</th><th>College</th><th>Department</th><th>Email</th><th>Mobile</th><th>Events Registered</th></tr></thead>
                        <tbody>
                            <?php 
                            if (count($display_students) > 0) {
                                foreach($display_students as $row) {
                                    $display_sn = !empty($row["serial_number"]) ? $row["serial_number"] : "IGO-00".$row["id"];
                                    $t_events = trim($row['tech_events']) !== 'None' ? trim($row['tech_events']) : '';
                                    $nt_events = trim($row['non_tech_events']) !== 'None' ? trim($row['non_tech_events']) : '';
                                    $all_ev = array_filter(array_merge(explode(',', $t_events), explode(',', $nt_events)));
                                    $all_ev_str = implode(', ', array_map('trim', $all_ev));
                                    if (empty(trim($all_ev_str))) $all_ev_str = 'None';

                                    echo "<tr><td class='fw-bold text-danger'>" . h($display_sn) . "</td><td class='fw-bold text-dark'>" . h($row['student_name']) . "</td><td>" . h($row['college']) . "</td><td>" . h($row['course']) . "</td><td>" . h($row['email']) . "</td><td>" . h($row['whatsapp']) . "</td><td><span class='text-primary fw-semibold'>" . h($all_ev_str) . "</span></td></tr>";
                                }
                            }
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-white border-0"><button type="button" class="btn btn-secondary rounded-pill px-4 fw-bold" data-bs-dismiss="modal">Close</button></div>
        </div>
    </div>
</div>

<div class="modal fade" id="viewModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content shadow-lg"><div class="modal-header"><h5 class="modal-title fw-bold text-white"><i class="fas fa-id-card me-2 text-warning"></i>Profile - <span id="m_serial" class="text-warning"></span></h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div><div class="modal-body p-4 bg-light"><div class="row border-bottom pb-3 mb-3"><div class="col-7"><p class="mb-1 text-muted small fw-bold">Name</p><strong class="fs-5 text-dark" id="m_name"></strong></div><div class="col-5 text-end"><p class="mb-1 text-muted small fw-bold">Gender</p><strong class="text-primary" id="m_gender"></strong></div></div><div class="row border-bottom pb-3 mb-3"><div class="col-12"><p class="mb-1 text-muted small fw-bold">College Details</p><strong class="text-dark" id="m_college"></strong>, <span class="text-secondary" id="m_city"></span><br><span class="text-primary fw-bold" id="m_course"></span> - <span class="text-danger fw-bold" id="m_year"></span></div></div><div class="row border-bottom pb-3 mb-3"><div class="col-6"><p class="mb-1 text-muted small fw-bold">WhatsApp</p><strong class="text-success fs-6" id="m_whatsapp"></strong></div><div class="col-6 text-end"><p class="mb-1 text-muted small fw-bold">Email ID</p><strong class="text-dark" id="m_email"></strong></div></div><div class="row"><div class="col-12"><p class="mb-2 text-muted small fw-bold">Participating Events</p><div class="p-3 border rounded bg-white shadow-sm"><strong class="text-primary"><i class="fas fa-laptop-code me-1"></i> Technical:</strong> <span id="m_tech" class="ms-2"></span><br><div class="mt-3"></div><strong class="text-danger"><i class="fas fa-theater-masks me-1"></i> Non-Tech:</strong> <span id="m_nontech" class="ms-2"></span></div></div></div></div><div class="modal-footer bg-white border-0"><button type="button" class="btn btn-secondary rounded-pill px-4 fw-bold" data-bs-dismiss="modal">Close</button></div></div></div></div>
<div class="modal fade" id="collegeModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content shadow-lg"><div class="modal-header" style="background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);"><h5 class="modal-title fw-bold text-white"><i class="fas fa-university me-2"></i> Colleges List</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div><div class="modal-body p-4 bg-light"><div class="d-flex justify-content-between align-items-center mb-3"><h6 class="fw-bold text-dark mb-0">Institutions & Student Counts</h6><div id="collegeExportBtnContainer"></div></div><div><table id="collegeTable" class="table table-hover align-middle w-100"><thead><tr><th>S.No</th><th>College Name</th><th class="text-center">Total Students</th></tr></thead><tbody><?php $c_sno = 1; foreach($college_counts as $cname => $ccount) { echo "<tr><td class='fw-bold text-muted'>#{$c_sno}</td><td class='fw-bold text-dark'>" . h($cname) . "</td><td class='text-center'><span class='badge bg-primary rounded-pill px-3 py-2'>{$ccount} Students</span></td></tr>"; $c_sno++; } ?></tbody></table></div></div><div class="modal-footer bg-white border-0"><button type="button" class="btn btn-secondary rounded-pill px-4 fw-bold" data-bs-dismiss="modal">Close</button></div></div></div></div>
<div class="modal fade" id="drillDownModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content shadow-lg"><div class="modal-header" style="background: linear-gradient(135deg, #8E2DE2 0%, #4A00E0 100%);"><h5 class="modal-title fw-bold text-white d-flex align-items-center"><button id="ddBackButton" class="btn btn-sm btn-light rounded-circle me-3 d-none" onclick="goBackDrillDown()" style="width: 32px; height: 32px;"><i class="fas fa-arrow-left"></i></button><div><i class="fas fa-sitemap me-2" id="ddTitleIcon"></i> <span id="ddTitleText">Participating Colleges</span></div></h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div><div class="modal-body p-4 bg-light" id="ddBody"></div><div class="modal-footer bg-white border-0"><button type="button" class="btn btn-secondary rounded-pill px-4 fw-bold" data-bs-dismiss="modal">Close</button></div></div></div></div>

<?php if(!$is_admin): ?>
<div class="modal fade" id="activateModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content p-4">
            <div class="modal-header border-0 pb-0">
                <h5 class="fw-bold text-dark"><i class="fas fa-rocket text-success me-2"></i> Activate Portal</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" class="mt-3" enctype="multipart/form-data">
                <input type="hidden" name="activate_registration" value="1">
                <div class="modal-body pt-0">
                    <p class="small text-muted mb-4">Enter the Event Handler's Email ID. If another department requests activation while yours is active, they will email this address.</p>
                    <div class="form-floating mb-3">
                        <input type="email" name="handler_email" class="form-control fw-medium" placeholder="Handler Email" required>
                        <label>Event Handler Email ID</label>
                    </div>
                    <div class="form-floating mb-3">
                        <input type="number" name="report_interval_minutes" class="form-control fw-medium" placeholder="15" value="15" min="1" required>
                        <label>Update Report Every (minutes)</label>
                    </div>
                    <p class="small text-muted mt-n2 mb-3 ps-1"><i class="fas fa-info-circle me-1"></i>You'll get a "Registration Started" email now, then a registration-count update at this interval while it's live.</p>
                    <div class="form-floating mb-3">
                        <textarea name="invitation_text" class="form-control fw-medium" style="height: 100px;" placeholder="Welcome text"></textarea>
                        <label>Invitation Text / Welcome Msg</label>
                    </div>
                    <div class="mb-3 text-start">
                        <label class="form-label small fw-bold text-muted ps-1">Upload Event Poster (Optional)</label>
                        <input class="form-control" type="file" name="poster_image" accept="image/*" style="padding: 10px; height: auto;">
                    </div>
                </div>
                <div class="modal-footer border-0 d-flex justify-content-center gap-2">
                    <button type="button" class="btn btn-light rounded-pill px-4 border" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success rounded-pill px-5 fw-bold shadow-sm">Turn On Registration</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="deptTitleModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content p-4">
            <div class="modal-header border-0 pb-0">
                <h5 class="fw-bold text-dark"><i class="fas fa-heading text-info me-2"></i> Update Event Titles</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" class="mt-3">
                <input type="hidden" name="update_dept_title" value="1">
                <div class="modal-body pt-0">
                    <div class="form-floating mb-3">
                        <input type="text" name="dept_main_title" class="form-control fw-bold text-primary" value="<?= htmlspecialchars($current_dept_main_title) ?>" placeholder="Main Heading (Replaces Igorionz'2K25)">
                        <label>Main Heading (Replaces Igorionz'2K25)</label>
                    </div>
                    <div class="form-floating mb-3">
                        <input type="text" name="dept_event_title" class="form-control fw-medium" value="<?= htmlspecialchars($current_dept_title) ?>" placeholder="Sub Heading (e.g., TechX 2K25)">
                        <label>Sub Heading (e.g., TechX 2K25)</label>
                    </div>
                </div>
                <div class="modal-footer border-0 d-flex justify-content-center gap-2">
                    <button type="button" class="btn btn-light rounded-pill px-4 border" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-info text-white rounded-pill px-5 fw-bold shadow-sm">Save Titles</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="deptRulesModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content p-4">
            <div class="modal-header border-0 pb-0">
                <h5 class="fw-bold text-dark"><i class="fas fa-list-ol text-primary me-2"></i> Update <?= h($logged_dept) ?> Rules</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" class="mt-3">
                <input type="hidden" name="update_dept_rules" value="1">
                <div class="modal-body pt-0">
                    <textarea name="dept_rules" class="form-control" rows="8" placeholder="Enter specific rules for your department events here..."><?= htmlspecialchars($current_dept_rules) ?></textarea>
                    <small class="text-muted mt-2 d-block">These rules will be shown to students on the registration page ONLY when your department is active.</small>
                </div>
                <div class="modal-footer border-0 d-flex justify-content-center gap-2">
                    <button type="button" class="btn btn-light rounded-pill px-4 border" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-5 fw-bold shadow-sm">Save Rules</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="hodSignatureModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content p-4">
            <div class="modal-header border-0 pb-0">
                <h5 class="fw-bold text-dark"><i class="fas fa-signature text-primary me-2"></i> HOD Name & Signature</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" class="mt-3" enctype="multipart/form-data">
                <input type="hidden" name="update_hod_signature" value="1">
                <div class="modal-body pt-0">
                    <p class="small text-muted mb-3">This name and signature are printed on student certificates for your department's events.</p>
                    <div class="form-floating mb-3">
                        <input type="text" name="hod_name" class="form-control fw-medium" value="<?= htmlspecialchars($current_hod_name) ?>" placeholder="HOD Name" required>
                        <label><i class="fas fa-user-tie text-dark me-2"></i>HOD Name</label>
                    </div>
                    <?php if(!empty($current_hod_signature)): ?>
                        <div class="text-center mb-3 p-3 bg-light rounded-3 border">
                            <p class="small text-muted mb-2 fw-bold">Current Signature</p>
                            <img src="uploads/<?= htmlspecialchars($current_hod_signature) ?>" alt="HOD Signature" style="max-height: 70px; max-width: 100%;">
                        </div>
                    <?php endif; ?>
                    <div class="mb-2 text-start">
                        <label class="form-label small fw-bold text-muted ps-1"><?= !empty($current_hod_signature) ? 'Change Signature (PNG, optional)' : 'Upload Signature (PNG)' ?></label>
                        <input class="form-control" type="file" name="hod_signature" accept=".png,image/png" onchange="pngPrep(this, 1200)" style="padding: 10px; height: auto;">
                        <small class="text-muted d-block mt-1"><b>PNG only.</b> Use a PNG with a transparent background for best results.</small>
                    </div>
                </div>
                <div class="modal-footer border-0 d-flex justify-content-center gap-2">
                    <button type="button" class="btn btn-light rounded-pill px-4 border" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-5 fw-bold shadow-sm">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if($is_admin): ?>
<div class="modal fade" id="adminCertModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content shadow-lg">
            <div class="modal-header" style="background: linear-gradient(135deg, #f12711 0%, #f5af19 100%);">
                <h5 class="modal-title fw-bold text-white"><i class="fas fa-certificate me-2"></i> All Departments Certificates - Active Status &amp; Editor</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4 bg-light">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h6 class="fw-bold text-dark mb-0">View Active Certificate Templates &amp; Add / Edit Any Department's Certificates</h6>
                        <small class="text-muted">Click "+ New Template" to pick from 13+ designs or click any saved template below to open it in the Certificate Designer.</small>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="cert_designer.php?new=1" class="btn btn-success btn-sm rounded-pill px-4 fw-bold shadow-sm">
                            <i class="fas fa-plus-circle me-1"></i> + New Template / Design
                        </a>
                        <a href="cert_designer.php" class="btn btn-primary btn-sm rounded-pill px-4 fw-bold shadow-sm">
                            <i class="fas fa-palette me-1"></i> Open Certificate Designer
                        </a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle w-100">
                        <thead>
                            <tr>
                                <th>Department</th>
                                <th>Currently Active Certificate</th>
                                <th>Saved Templates (Click to View/Edit)</th>
                                <th>HOD Details</th>
                                <th class="text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if(count($admin_dept_certs) > 0): ?>
                                <?php foreach($admin_dept_certs as $adc): ?>
                                <tr>
                                    <td class="fw-bold text-dark fs-6">
                                        <span class="badge bg-primary rounded-pill px-3 py-2"><?= htmlspecialchars($adc['dept']) ?></span>
                                    </td>
                                    <td>
                                        <?php if($adc['is_custom_live']): ?>
                                            <span class="badge bg-success rounded-pill px-3 py-2"><i class="fas fa-check-circle me-1"></i> LIVE: <?= htmlspecialchars($adc['active_name']) ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary rounded-pill px-3 py-2"><i class="fas fa-certificate me-1"></i> <?= htmlspecialchars($adc['active_name']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if(count($adc['templates']) > 0): ?>
                                            <div class="d-flex flex-wrap gap-1">
                                                <?php foreach($adc['templates'] as $tpl_item): ?>
                                                    <?php $is_this_live = ((int)$tpl_item['id'] === (int)$adc['active_id'] && $adc['active_id'] > 0); ?>
                                                    <a href="cert_designer.php?dept=<?= urlencode($adc['dept']) ?>&tpl_id=<?= (int)$tpl_item['id'] ?>" class="btn btn-sm <?= $is_this_live ? 'btn-success' : 'btn-outline-secondary' ?> rounded-pill px-3 py-1 fw-semibold" style="font-size: 12px;" title="Click to View / Edit this template">
                                                        <i class="fas <?= $is_this_live ? 'fa-star' : 'fa-file-alt' ?> me-1"></i><?= htmlspecialchars($tpl_item['name']) ?>
                                                    </a>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-muted small fst-italic">No custom templates saved yet (Using Classic Gold)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if(!empty($adc['hod_name'])): ?>
                                            <div class="fw-bold text-dark small"><?= htmlspecialchars($adc['hod_name']) ?></div>
                                        <?php else: ?>
                                            <div class="text-muted small">HOD Name not set</div>
                                        <?php endif; ?>
                                        <?php if(!empty($adc['hod_signature'])): ?>
                                            <span class="badge bg-info text-dark mt-1" style="font-size:10px;"><i class="fas fa-signature me-1"></i>Signature Uploaded</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex justify-content-center gap-1 flex-wrap">
                                            <a href="cert_designer.php?dept=<?= urlencode($adc['dept']) ?>" class="btn btn-view btn-sm rounded-pill px-3 shadow-sm">
                                                <i class="fas fa-edit me-1"></i> View / Edit
                                            </a>
                                            <a href="cert_designer.php?dept=<?= urlencode($adc['dept']) ?>&new=1" class="btn btn-success btn-sm rounded-pill px-3 shadow-sm fw-bold">
                                                <i class="fas fa-plus me-1"></i> New Template
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">No departments added yet. Add events &amp; departments in Manage Events first.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-white border-0">
                <button type="button" class="btn btn-secondary rounded-pill px-4 fw-bold" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="titleModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content text-center p-4"><i class="fas fa-heading text-primary mb-3" style="font-size: 3rem;"></i><h5 class="fw-bold text-dark">Change Site Title</h5><form method="POST" class="mt-3"><input type="hidden" name="update_title" value="1"><input type="text" name="new_site_title" class="form-control mb-4 text-center fw-bold fs-5" value="<?= isset($site_title) ? $site_title : "Igorionz'2K25" ?>" required><div class="d-flex justify-content-center gap-2"><button type="button" class="btn btn-light rounded-pill px-3 border" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm">Save Title</button></div></form></div></div></div>
<div class="modal fade" id="rulesModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content p-4"><div class="modal-header border-0 pb-0"><h5 class="fw-bold text-dark"><i class="fas fa-list-ol text-primary me-2"></i> Update Event Rules</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><form method="POST" class="mt-3"><input type="hidden" name="update_rules" value="1"><div class="modal-body pt-0"><textarea name="site_rules" class="form-control" rows="8"><?= htmlspecialchars($current_rules) ?></textarea></div><div class="modal-footer border-0 d-flex justify-content-center gap-2"><button type="button" class="btn btn-light rounded-pill px-4 border" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary rounded-pill px-5 fw-bold shadow-sm">Save Rules</button></div></form></div></div></div>
<div class="modal fade" id="emailModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content p-4"><div class="modal-header border-0 pb-0"><h5 class="fw-bold text-dark"><i class="fas fa-envelope-open-text text-primary me-2"></i> Mail Notification Settings</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><form method="POST" class="mt-3"><input type="hidden" name="update_email_settings" value="1"><input type="hidden" name="prev_notify_status" value="<?= $notify_status_val ?>"><div class="modal-body pt-0"><div class="form-floating mb-3"><input type="email" name="admin_email" class="form-control" value="<?= htmlspecialchars($admin_email_val) ?>" required><label>Admin Email</label></div><div class="form-floating mb-3"><input type="number" name="admin_alert_interval_minutes" class="form-control" value="<?= $admin_alert_interval_val ?>" min="1" required><label>Alert Every (minutes)</label></div><div class="form-check form-switch mt-2 bg-light p-3 rounded-3 border"><input class="form-check-input me-3" type="checkbox" name="notify_status" id="notifySwitch" <?= $notify_status_val == 1 ? 'checked' : '' ?> style="transform: scale(1.5);"><label class="form-check-label fw-bold" for="notifySwitch">Enable Registration Alert</label></div></div><div class="modal-footer border-0 d-flex justify-content-center gap-2"><button type="button" class="btn btn-light rounded-pill px-4 border" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary rounded-pill px-5 fw-bold shadow-sm">Save Settings</button></div></form></div></div></div>
<div class="modal fade" id="deleteStudentModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content text-center p-4"><i class="fas fa-exclamation-circle text-danger mb-3" style="font-size: 3rem;"></i><h5 class="fw-bold">Delete Entry?</h5><p class="text-muted small">Delete <b id="del_stu_name" class="text-danger"></b>?</p><form method="POST"><input type="hidden" name="delete_single_student" value="1"><input type="hidden" name="del_whatsapp" id="del_stu_wp"><button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold">Delete</button></form></div></div></div>
<div class="modal fade" id="deleteAllModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content text-center p-4"><i class="fas fa-biohazard text-danger mb-3" style="font-size: 3.5rem;"></i><h4 class="fw-bold text-dark">WIPE DATABASE?</h4><form method="POST"><input type="hidden" name="delete_all_students" value="1"><div class="d-flex justify-content-center gap-2"><button type="button" class="btn btn-light rounded-pill px-4 fw-bold border" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold shadow-sm">WIPE ALL</button></div></form></div></div></div>

<div class="modal fade" id="deleteDeptStudentModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content text-center p-4"><i class="fas fa-exclamation-circle text-danger mb-3" style="font-size: 3rem;"></i><h5 class="fw-bold">Delete Entry?</h5><p class="text-muted small">Delete <b id="del_dept_stu_name" class="text-danger"></b>? Only your department's event(s) for this student will be removed.</p><form method="POST"><input type="hidden" name="delete_single_dept_student" value="1"><input type="hidden" name="del_whatsapp" id="del_dept_stu_wp"><button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold">Delete</button></form></div></div></div>
<div class="modal fade" id="deleteAllDeptModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content text-center p-4"><i class="fas fa-biohazard text-danger mb-3" style="font-size: 3.5rem;"></i><h4 class="fw-bold text-dark">Delete ALL your department's registrations?</h4><p class="text-muted small">Other departments' data will not be affected.</p><form method="POST"><input type="hidden" name="delete_all_dept_students" value="1"><div class="d-flex justify-content-center gap-2"><button type="button" class="btn btn-light rounded-pill px-4 fw-bold border" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold shadow-sm">DELETE ALL</button></div></form></div></div></div>
<?php endif; ?>

<script src="assets/js/jquery-3.7.1.min.js"></script>
<script src="assets/js/jquery.dataTables.min.js"></script>
<script src="assets/js/dataTables.bootstrap5.min.js"></script>
<script src="assets/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/dataTables.buttons.min.js"></script>
<script src="assets/js/buttons.bootstrap5.min.js"></script>
<script src="assets/js/jszip.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/pdfmake@0.1.53/build/pdfmake.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/pdfmake@0.1.53/build/vfs_fonts.js"></script>
<script src="assets/js/buttons.html5.min.js"></script>
<script>
    var adminEventData = <?= json_encode($admin_event_details, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    var drillDownData = <?= json_encode($drill_down_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    $(document).ready(function() {
        const toggleBtn = document.getElementById('themeToggle');
        const body = document.body;
        if(localStorage.getItem('theme') === 'dark') {
            body.classList.add('dark-mode');
            toggleBtn.innerHTML = '<i class="fas fa-sun me-1 text-warning"></i> Light';
        }
        toggleBtn.addEventListener('click', () => {
            body.classList.toggle('dark-mode');
            if(body.classList.contains('dark-mode')) {
                localStorage.setItem('theme', 'dark');
                toggleBtn.innerHTML = '<i class="fas fa-sun me-1 text-warning"></i> Light';
            } else {
                localStorage.setItem('theme', 'light');
                toggleBtn.innerHTML = '<i class="fas fa-moon me-1"></i> Dark';
            }
        });

        const chartCollegesLabels = <?= $chart_colleges_labels ?>;
        const chartCollegesData = <?= $chart_colleges_data ?>;
        const ctxCollege = document.getElementById('collegeChart');
        if(ctxCollege && chartCollegesLabels.length > 0) {
            new Chart(ctxCollege, {
                type: 'bar',
                data: {
                    labels: chartCollegesLabels,
                    datasets: [{
                        label: 'Students Registered',
                        data: chartCollegesData,
                        backgroundColor: 'rgba(71, 118, 230, 0.6)',
                        borderColor: 'rgba(71, 118, 230, 1)',
                        borderWidth: 1,
                        borderRadius: 5
                    }]
                },
                options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } } }
            });
        }

        const techCount = <?= $chart_tech_count ?>;
        const nonTechCount = <?= $chart_nontech_count ?>;
        const ctxCategory = document.getElementById('categoryChart');
        if(ctxCategory && (techCount > 0 || nonTechCount > 0)) {
            new Chart(ctxCategory, {
                type: 'doughnut',
                data: {
                    labels: ['Technical Events', 'Non-Technical Events'],
                    datasets: [{
                        data: [techCount, nonTechCount],
                        backgroundColor: ['#00c6ff', '#f12711'],
                        hoverOffset: 4
                    }]
                },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
            });
        }

        var $toast = $('#toastMsgContainer .alert');
        if ($toast.length) { setTimeout(function() { $toast.alert('close'); }, 5000); }

        $('.count-up').each(function() {
            var $el = $(this); var target = parseInt($el.data('target'), 10) || 0; var duration = 900; var startTime = null;
            function step(ts) {
                if (!startTime) startTime = ts; var progress = Math.min((ts - startTime) / duration, 1);
                var eased = 1 - Math.pow(1 - progress, 3); $el.text(Math.floor(eased * target));
                if (progress < 1) { requestAnimationFrame(step); } else { $el.text(target); }
            }
            requestAnimationFrame(step);
        });

        var isAdmin = <?= $is_admin ? 'true' : 'false' ?>;
        var loggedDept = "<?= $logged_dept ?>";
        var exportTitleName = isAdmin ? 'Overall_Registration_Data' : loggedDept.replace(/\s+/g, '_') + '_Dept_Data';
        if ($.fn.dataTable) { $.fn.dataTable.ext.errMode = 'throw'; }
        var currentAdminFilter = ""; 

        var table;
        try {
            table = $('#registrationsTable').DataTable({
                "order": [[ 0, "desc" ]], "paging": false, "scrollY": "500px", "scrollCollapse": true,
                "drawCallback": function( settings ) {
                    if (currentAdminFilter !== "") {
                        $('.badge-event').each(function() {
                            if ($(this).text().trim() !== currentAdminFilter) { $(this).addClass('badge-hidden'); } 
                            else { $(this).removeClass('badge-hidden'); }
                        });
                    } else { $('.badge-event').removeClass('badge-hidden'); }
                }
            });
        } catch (e) { table = $.fn.DataTable.isDataTable('#registrationsTable') ? $('#registrationsTable').DataTable() : $('#registrationsTable').DataTable({ "order": [[ 0, "desc" ]], "paging": false, "scrollY": "500px", "scrollCollapse": true }); }

        var regExportFmt = {
            columns: [ 0, 1, 2, 3, 4, 5, 6 ],
            format: { body: function ( data, row, column, node ) {
                if (column === 5) { 
                    var visibleBadges = $(node).find('.badge-event').not('.badge-hidden');
                    if(visibleBadges.length > 0) return visibleBadges.map(function(){ return $(this).text().trim(); }).get().join(', ');
                }
                return new DOMParser().parseFromString(String(data), 'text/html').body.textContent.trim(); 
            }}
        };
        try {
            new $.fn.dataTable.Buttons(table, { buttons: [{
                extend: 'excelHtml5', text: '<i class="fas fa-file-excel me-1"></i> Export to Excel', className: 'btn btn-success fw-bold rounded-pill px-4 shadow-sm', title: function() { return exportTitleName; }, filename: function() { return exportTitleName; },
                exportOptions: regExportFmt
            }] }).container().appendTo('#exportBtnContainer');
        } catch (e) { console.error('Excel button failed to init', e); }
        try {
            new $.fn.dataTable.Buttons(table, { buttons: [{
                extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf me-1"></i> Export to PDF', className: 'btn btn-danger fw-bold rounded-pill px-4 shadow-sm ms-2', title: function() { return exportTitleName; }, filename: function() { return exportTitleName; },
                orientation: 'landscape', pageSize: 'A4', exportOptions: regExportFmt
            }] }).container().appendTo('#exportBtnContainer');
        } catch (e) { console.error('PDF button failed to init', e); }

        try {
            var collegeTable = $('#collegeTable').DataTable({ "order": [[ 2, "desc" ]], "paging": false, "scrollY": "400px", "scrollCollapse": true });
        } catch (e) { collegeTable = $.fn.DataTable.isDataTable('#collegeTable') ? $('#collegeTable').DataTable() : $('#collegeTable').DataTable({ "order": [[ 2, "desc" ]], "paging": false, "scrollY": "400px", "scrollCollapse": true }); }
        try {
            new $.fn.dataTable.Buttons(collegeTable, { buttons: [{ extend: 'excelHtml5', text: '<i class="fas fa-file-excel me-1"></i> Export Colleges', className: 'btn btn-success fw-bold rounded-pill px-4 shadow-sm btn-sm', title: 'Participating_Colleges_Data', filename: 'Participating_Colleges_Data' }] }).container().appendTo('#collegeExportBtnContainer');
        } catch (e) { console.error('College Excel button failed', e); }
        try {
            new $.fn.dataTable.Buttons(collegeTable, { buttons: [{ extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf me-1"></i> Export PDF', className: 'btn btn-danger fw-bold rounded-pill px-4 shadow-sm btn-sm ms-2', title: 'Participating_Colleges_Data', filename: 'Participating_Colleges_Data', orientation: 'portrait', pageSize: 'A4' }] }).container().appendTo('#collegeExportBtnContainer');
        } catch (e) { console.error('College PDF button failed', e); }

        try {
            var serialTable = $('#serialTable').DataTable({ "order": [[ 0, "desc" ]], "paging": false, "scrollY": "400px", "scrollCollapse": true });
        } catch (e) { serialTable = $.fn.DataTable.isDataTable('#serialTable') ? $('#serialTable').DataTable() : $('#serialTable').DataTable({ "order": [[ 0, "desc" ]], "paging": false, "scrollY": "400px", "scrollCollapse": true }); }
        try {
            new $.fn.dataTable.Buttons(serialTable, { buttons: [{ extend: 'excelHtml5', text: '<i class="fas fa-file-excel me-1"></i> Export to Excel', className: 'btn btn-success fw-bold rounded-pill px-4 shadow-sm btn-sm', title: 'Student_Directory_Data', filename: 'Student_Directory_Data' }] }).container().appendTo('#serialExportBtnContainer');
        } catch (e) { console.error('Serial Excel button failed', e); }
        try {
            new $.fn.dataTable.Buttons(serialTable, { buttons: [{ extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf me-1"></i> Export PDF', className: 'btn btn-danger fw-bold rounded-pill px-4 shadow-sm btn-sm ms-2', title: 'Student_Directory_Data', filename: 'Student_Directory_Data', orientation: 'landscape', pageSize: 'A4' }] }).container().appendTo('#serialExportBtnContainer');
        } catch (e) { console.error('Serial PDF button failed', e); }

        var attendanceExportTitle = (isAdmin ? 'Overall' : loggedDept.replace(/\s+/g, '_')) + '_Attendance_List';
        var attExportFmt = { format: { body: function(data, row, column, node) { return new DOMParser().parseFromString(String(data), 'text/html').body.textContent.trim(); } } };
        try {
            var attendanceTable = $('#attendanceTable').DataTable({ "order": [[ 0, "desc" ]], "paging": false, "scrollY": "500px", "scrollCollapse": true });
        } catch (e) { attendanceTable = $.fn.DataTable.isDataTable('#attendanceTable') ? $('#attendanceTable').DataTable() : $('#attendanceTable').DataTable({ "order": [[ 0, "desc" ]], "paging": false, "scrollY": "500px", "scrollCollapse": true }); }
        try {
            new $.fn.dataTable.Buttons(attendanceTable, { buttons: [{ extend: 'excelHtml5', text: '<i class="fas fa-file-excel me-1"></i> Export to Excel', className: 'btn btn-success fw-bold rounded-pill px-4 shadow-sm', title: function() { return attendanceExportTitle; }, filename: function() { return attendanceExportTitle; }, exportOptions: attExportFmt }] }).container().appendTo('#attendanceExportBtnContainer');
        } catch (e) { console.error('Attendance Excel button failed', e); }
        try {
            new $.fn.dataTable.Buttons(attendanceTable, { buttons: [{ extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf me-1"></i> Export to PDF', className: 'btn btn-danger fw-bold rounded-pill px-4 shadow-sm ms-2', title: function() { return attendanceExportTitle; }, filename: function() { return attendanceExportTitle; }, orientation: 'landscape', pageSize: 'A4', exportOptions: attExportFmt }] }).container().appendTo('#attendanceExportBtnContainer');
        } catch (e) { console.error('Attendance PDF button failed', e); }

        var validationExportTitle = (isAdmin ? 'Overall' : loggedDept.replace(/\s+/g, '_')) + '_Validation_Tracking';
        var validationTable = null;
        try {
            validationTable = $('#validationTable').DataTable({ "order": [], "paging": false, "scrollY": "500px", "scrollCollapse": true });
        } catch (e) { validationTable = $.fn.DataTable.isDataTable('#validationTable') ? $('#validationTable').DataTable() : null; }
        if (validationTable) {
            try {
                new $.fn.dataTable.Buttons(validationTable, { buttons: [{ extend: 'excelHtml5', text: '<i class="fas fa-file-excel me-1"></i> Export to Excel', className: 'btn btn-success fw-bold rounded-pill px-4 shadow-sm', title: function() { return validationExportTitle; }, filename: function() { return validationExportTitle; }, exportOptions: attExportFmt }] }).container().appendTo('#validationExportBtnContainer');
            } catch (e) { console.error('Validation Excel button failed', e); }
            try {
                new $.fn.dataTable.Buttons(validationTable, { buttons: [{ extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf me-1"></i> Export to PDF', className: 'btn btn-danger fw-bold rounded-pill px-4 shadow-sm ms-2', title: function() { return validationExportTitle; }, filename: function() { return validationExportTitle; }, orientation: 'landscape', pageSize: 'A4', exportOptions: attExportFmt }] }).container().appendTo('#validationExportBtnContainer');
            } catch (e) { console.error('Validation PDF button failed', e); }
        }

        $('.filter-card').on('click', function() {
            var eventName = $(this).data('event').trim(); exportTitleName = eventName.replace(/\s+/g, '_') + '_Data'; currentAdminFilter = eventName; 
            $('.filter-card').removeClass('active-filter'); $(this).addClass('active-filter');
            table.search(eventName).draw(); $('#clearFilter').fadeIn();
            if(adminEventData[eventName]) {
                $('#dyn_event_name_display').text(eventName); $('#dyn_venue').text(adminEventData[eventName].venue !== '' ? adminEventData[eventName].venue : 'Not Set');
                $('#dyn_time').text(adminEventData[eventName].time !== '' ? adminEventData[eventName].time : 'Not Set'); 
                $('#dyn_org').text(adminEventData[eventName].organizer !== '' ? adminEventData[eventName].organizer : 'Not Set');
                $('#dyn_coord').text(adminEventData[eventName].coordinator !== '' ? adminEventData[eventName].coordinator : 'Not Set');
                $('#dyn_phone').text(adminEventData[eventName].phone !== '' ? adminEventData[eventName].phone : 'Not Set');
                $('#dynamicEventInfoRow').slideDown(); 
            }
        });
        $('#clearFilter').on('click', function() { exportTitleName = isAdmin ? 'Overall_Registration_Data' : loggedDept + '_Dept_Data'; currentAdminFilter = ""; table.search('').draw(); $('.filter-card').removeClass('active-filter'); $(this).fadeOut(); $('#dynamicEventInfoRow').slideUp(); });

        $(document).on('click', '.view-btn', function() {
            var d = $(this).data('info'); 
            $('#m_serial').text(d.serial_number); $('#m_name').text(d.student_name); $('#m_gender').text(d.gender); $('#m_college').text(d.college); $('#m_city').text(d.city); $('#m_course').text(d.course); $('#m_year').text(d.year); $('#m_whatsapp').text(d.whatsapp); $('#m_email').text(d.email);
            const buildBadges = (str, cls) => {
                if(!str || str === 'None') return '<span class="text-muted">None</span>';
                return str.split(',').map(e => {
                    let et = e.trim(); if(!et) return '';
                    if (typeof currentAdminFilter !== 'undefined' && currentAdminFilter !== "" && et !== currentAdminFilter) return '';
                    let time = (typeof adminEventData !== 'undefined' && adminEventData[et] && adminEventData[et].time) ? `<span class='time-label'><i class='fas fa-clock'></i> ${esc(adminEventData[et].time)}</span>` : '';
                    return `<span class='badge-event ${cls}'>${esc(et)} ${time}</span>`;
                }).join(' ');
            };
            $('#m_tech').html(buildBadges(d.tech_events, 'badge-tech')); $('#m_nontech').html(buildBadges(d.non_tech_events, 'badge-non-tech'));
        });
    });

    <?php if($is_admin): ?>function deleteStudent(wp, name) { document.getElementById('del_stu_wp').value = wp; document.getElementById('del_stu_name').innerText = name; }<?php else: ?>function deleteDeptStudent(wp, name) { document.getElementById('del_dept_stu_wp').value = wp; document.getElementById('del_dept_stu_name').innerText = name; }<?php endif; ?>

    function esc(v) { return String(v === null || v === undefined ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
    var currentDDLevel = 0; var selectedDDCollege = "";
    function showDrillDownColleges() {
        currentDDLevel = 0; $('#ddBackButton').addClass('d-none'); $('#ddTitleText').text("Participating Colleges");
        var html = '<div class="table-responsive"><table class="table table-hover align-middle w-100"><thead><tr><th>S.No</th><th>College Name</th><th class="text-center">Total Students</th><th class="text-center">Action</th></tr></thead><tbody>';
        var sno = 1;
        for (var cname in drillDownData) {
            var totalStudents = 0; for(var dept in drillDownData[cname]) { totalStudents += drillDownData[cname][dept].length; }
            html += '<tr class="dd-row" style="cursor:pointer;" data-college="' + esc(cname) + '"><td class="fw-bold text-muted">#' + sno + '</td><td class="fw-bold text-dark">' + esc(cname) + '</td><td class="text-center"><span class="badge bg-primary rounded-pill px-3 py-2">' + totalStudents + ' Students</span></td><td class="text-center"><button class="btn btn-sm btn-outline-primary rounded-pill fw-bold"><i class="fas fa-chevron-right me-1"></i> Depts</button></td></tr>'; sno++;
        }
        html += '</tbody></table></div>'; $('#ddBody').html(html); $('#ddBody').off('click.dd').on('click.dd', '.dd-row', function () { showDrillDownDepts($(this).attr('data-college')); }); bootstrap.Modal.getOrCreateInstance(document.getElementById('drillDownModal')).show();
    }
    function showDrillDownDepts(college) {
        currentDDLevel = 1; selectedDDCollege = college; $('#ddBackButton').removeClass('d-none'); $('#ddTitleText').text("Departments in " + college);
        var depts = drillDownData[college]; var html = '<div class="table-responsive"><table class="table table-hover align-middle w-100"><thead><tr><th>S.No</th><th>Course / Department</th><th class="text-center">Students</th><th class="text-center">Action</th></tr></thead><tbody>';
        var sno = 1;
        for (var dname in depts) {
            var count = depts[dname].length;
            html += '<tr class="dd-row" style="cursor:pointer;" data-college="' + esc(college) + '" data-dept="' + esc(dname) + '"><td class="fw-bold text-muted">#' + sno + '</td><td class="fw-bold text-dark">' + esc(dname) + '</td><td class="text-center"><span class="badge bg-success rounded-pill px-3 py-2">' + count + ' Students</span></td><td class="text-center"><button class="btn btn-sm btn-outline-success rounded-pill fw-bold"><i class="fas fa-chevron-right me-1"></i> Students</button></td></tr>'; sno++;
        }
        html += '</tbody></table></div>'; $('#ddBody').html(html); $('#ddBody').off('click.dd').on('click.dd', '.dd-row', function () { showDrillDownStudents($(this).attr('data-college'), $(this).attr('data-dept')); });
    }
    function showDrillDownStudents(college, dept) {
        currentDDLevel = 2; $('#ddBackButton').removeClass('d-none'); $('#ddTitleText').text("Students in " + dept + " (" + college + ")");
        var students = drillDownData[college][dept]; var html = '<div class="table-responsive"><table class="table table-hover align-middle w-100"><thead><tr><th>Serial No</th><th>Student Name</th><th>Gender</th><th>Mobile</th></tr></thead><tbody>';
        for (var i = 0; i < students.length; i++) {
            var s = students[i]; var s_sn = s.serial_number ? s.serial_number : 'IGO-00' + s.id; s.serial_number = s_sn; 
            var safeJson = esc(JSON.stringify(s));
            html += '<tr><td><button class="btn btn-outline-primary fw-bold btn-sm view-btn" data-info="' + safeJson + '" onclick="openStudentProfileFromDD(this)" style="border-radius: 8px;"><i class="fas fa-hashtag me-1"></i>' + esc(s_sn) + '</button></td><td class="fw-bold text-dark">' + esc(s.student_name) + '</td><td><span class="badge bg-light text-secondary border">' + esc(s.gender) + '</span></td><td><i class="fab fa-whatsapp text-success"></i> ' + esc(s.whatsapp) + '</td></tr>';
        }
        html += '</tbody></table></div>'; $('#ddBody').html(html); $('#ddBody').off('click.dd');
    }
    function goBackDrillDown() { if (currentDDLevel === 2) { showDrillDownDepts(selectedDDCollege); } else if (currentDDLevel === 1) { showDrillDownColleges(); } }
    function openStudentProfileFromDD(btn) {
        var d = JSON.parse($(btn).attr('data-info'));$('#m_serial').text(d.serial_number); $('#m_name').text(d.student_name); $('#m_gender').text(d.gender); $('#m_college').text(d.college); $('#m_city').text(d.city); $('#m_course').text(d.course); $('#m_year').text(d.year); $('#m_whatsapp').text(d.whatsapp); $('#m_email').text(d.email);
        const buildBadges = (str, cls) => { if(!str || str === 'None') return '<span class="text-muted">None</span>'; return str.split(',').map(e => { let et = e.trim(); if(!et) return ''; let time = (typeof adminEventData !== 'undefined' && adminEventData[et] && adminEventData[et].time) ? `<span class='time-label'><i class='fas fa-clock'></i> ${esc(adminEventData[et].time)}</span>` : ''; return `<span class='badge-event ${cls}'>${esc(et)} ${time}</span>`; }).join(' '); };
        $('#m_tech').html(buildBadges(d.tech_events, 'badge-tech')); $('#m_nontech').html(buildBadges(d.non_tech_events, 'badge-non-tech'));
        bootstrap.Modal.getOrCreateInstance(document.getElementById('drillDownModal')).hide(); setTimeout(() => { bootstrap.Modal.getOrCreateInstance(document.getElementById('viewModal')).show(); }, 400);
        $('#viewModal').one('hidden.bs.modal', function () { bootstrap.Modal.getOrCreateInstance(document.getElementById('drillDownModal')).show(); });
    }

    (function() {
        var renderedActive = <?= (int)$is_active_val ?>;
        var renderedDept = <?= json_encode($act_dept_val, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        function checkStatus() {
            if (document.querySelector('.modal.show')) return;
            fetch(window.location.pathname + '?ajax_status=1&role=<?= $is_admin ? 'admin' : 'dept' ?>&_=' + Date.now(), { cache: 'no-store' })
                .then(function(r) { return r.json(); })
                .then(function(d) {
                    if (d.active !== renderedActive || d.dept !== renderedDept) { window.location.href = window.location.pathname + window.location.search; }
                }).catch(function() {});
        }
        setInterval(checkStatus, 10000);
        document.addEventListener('visibilitychange', function() { if (!document.hidden) checkStatus(); });
        window.addEventListener('focus', checkStatus);
    })();

    <?php if($is_admin && $notify_status_val == 1): ?>
    (function() {
        var refreshDueAt = Date.now() + <?= $admin_alert_interval_val * 60000 ?>;
        var refreshChecker = setInterval(function() {
            if (Date.now() >= refreshDueAt) { clearInterval(refreshChecker); window.location.href = window.location.pathname + window.location.search; }
        }, 15000);
    })();
    <?php elseif(!$is_admin &&$is_active_val == 1 && $act_dept_val ===$logged_dept): ?>
    (function() {
        var refreshDueAt = Date.now() + <?= $report_interval_val * 60000 ?>;
        var refreshChecker = setInterval(function() {
            if (Date.now() >= refreshDueAt) { clearInterval(refreshChecker); window.location.href = window.location.pathname + window.location.search; }
        }, 15000);
    })();
    <?php endif; ?>
</script>
<?php if(!$is_admin && $is_active_val == 1 && $act_dept_val === $logged_dept): ?>
<script>
(function() {
    var box = document.getElementById('deptQrBox');
    if (!box || typeof QRCode === 'undefined') return;
    var dept = <?= json_encode($logged_dept, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
    var qrUrl = window.location.origin + window.location.pathname.replace(/[^\/]*$/, '') + 'index.php';
    new QRCode(box, { text: qrUrl, width: 150, height: 150, correctLevel: QRCode.CorrectLevel.M });
    document.getElementById('deptQrLink').textContent = qrUrl;
    document.getElementById('deptQrDownload').addEventListener('click', function() {
        var c = box.querySelector('canvas');
        if (!c) return;
        var pad = 24, out = document.createElement('canvas');
        out.width = c.width + pad * 2; out.height = c.height + pad * 2;
        var ctx = out.getContext('2d');
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, out.width, out.height);
        ctx.drawImage(c, pad, pad);
        var a = document.createElement('a');
        a.download = dept.replace(/\s+/g, '_') + '_Registration_QR.png';
        a.href = out.toDataURL('image/png');
        a.click();
    });
})();
</script>
<?php endif; ?>
<script>
// Signature / logo helper (PNG only): checks the choice and silently shrinks + re-encodes big PNGs in the browser
var UPLOAD_LIMIT = <?= (int)upload_limit_bytes() ?>;
function fmtMB(n) { return (n / 1048576).toFixed(1) + ' MB'; }
function pngPrep(input, maxDim) {
    var f = input.files && input.files[0];
    var note = (input.nextElementSibling && input.nextElementSibling.className.indexOf('png-note') > -1) ? input.nextElementSibling : null;
    if (!note) { note = document.createElement('div'); note.className = 'png-note small text-success fw-semibold mt-1'; input.parentNode.insertBefore(note, input.nextSibling); }
    note.textContent = '';
    if (!f) return;
    if (f.type !== 'image/png' && !/\.png$/i.test(f.name)) { alert('Only PNG images are allowed for signatures.'); input.value = ''; return; }
    var url = URL.createObjectURL(f), img = new Image();
    img.onerror = function () { URL.revokeObjectURL(url); alert('This file could not be opened as an image. Open it in any image editor, export it again as PNG and retry.'); input.value = ''; };
    img.onload = function () {
        URL.revokeObjectURL(url);
        var w = img.naturalWidth, h = img.naturalHeight, s = Math.min(1, maxDim / Math.max(w, h));
        var finish = function (file) {
            if (UPLOAD_LIMIT && file.size > UPLOAD_LIMIT) { alert('This image is ' + fmtMB(file.size) + ', but this server accepts at most ' + fmtMB(UPLOAD_LIMIT) + '. Please use a smaller PNG.'); input.value = ''; note.textContent = ''; return; }
            note.textContent = (file !== f) ? 'Image optimised automatically: ' + fmtMB(f.size) + ' \u2192 ' + Math.max(1, Math.round(file.size / 1024)) + ' KB' : '';
        };
        if ((f.size <= 900 * 1024 && s === 1) || !window.DataTransfer || !HTMLCanvasElement.prototype.toBlob) { finish(f); return; }
        var c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(w * s)); c.height = Math.max(1, Math.round(h * s));
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        c.toBlob(function (b) {
            if (!b || (b.size >= f.size && s === 1)) { finish(f); return; }
            try {
                var nf = new File([b], f.name.replace(/\.[^.]+$/, '') + '.png', { type: 'image/png' });
                var dt = new DataTransfer(); dt.items.add(nf); input.files = dt.files;
                finish(nf);
            } catch (e) { finish(f); }
        }, 'image/png');
    };
    img.src = url;
}
</script>
</body>
</html>