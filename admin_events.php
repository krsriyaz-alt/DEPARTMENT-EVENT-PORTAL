<?php
session_set_cookie_params(0);
session_start();

if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > 1800) {
    session_unset();
    session_destroy();
    header("Location: login.php");
    exit;
}
$_SESSION['last_activity'] = time();

if(!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true){
    header("Location: login.php");
    exit;
}

include 'db_connect.php';

$check_col = $conn->query("SHOW COLUMNS FROM event_details LIKE 'event_date'");
if($check_col->num_rows == 0) {
    $conn->query("ALTER TABLE event_details ADD COLUMN event_date VARCHAR(50) DEFAULT '-' AFTER event_time");
}

// Ensure handler columns exist to prevent crash
$check_h = $conn->query("SHOW COLUMNS FROM event_details LIKE 'handler_username'");
if($check_h && $check_h->num_rows == 0) {
    $conn->query("ALTER TABLE event_details ADD COLUMN handler_username VARCHAR(100) DEFAULT '' AFTER phone");
    $conn->query("ALTER TABLE event_details ADD COLUMN handler_password VARCHAR(100) DEFAULT '' AFTER handler_username");
}
$check_hsig = $conn->query("SHOW COLUMNS FROM event_details LIKE 'handler_name'");
if($check_hsig && $check_hsig->num_rows == 0) {
    $conn->query("ALTER TABLE event_details ADD COLUMN handler_name VARCHAR(255) DEFAULT '' AFTER handler_password");
    $conn->query("ALTER TABLE event_details ADD COLUMN handler_signature VARCHAR(255) DEFAULT '' AFTER handler_name");
}

$message = "";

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
    $message = "<div class='alert alert-danger alert-dismissible fade show shadow-lg' role='alert' style='border-radius: 15px;'><i class='fas fa-exclamation-circle me-2'></i> <strong>Nothing was saved.</strong> The file you chose is too big for this server (limit " . ini_get('post_max_size') . "). Please choose a smaller PNG.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
}

// ==========================================
// ADD NEW EVENT LOGIC (UPDATED WITH HANDLER CREDENTIALS)
// ==========================================
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_event'])) {
    $name = trim($_POST['new_event_name']);
    $cat = trim($_POST['new_category']);
    $dept = strtoupper(trim($_POST['new_department'])); 
    $h_user = trim($_POST['handler_username']);
    $h_pass = trim($_POST['handler_password']);
    $h_name = isset($_POST['handler_name']) ? trim($_POST['handler_name']) : '';

    list($h_sig, $sig_err) = save_png_upload('handler_signature', 'handler_' . $name);
    if ($h_sig === null) { $h_sig = ''; }

    $stmt = $conn->prepare("INSERT INTO event_details (event_name, category, department, venue, event_time, event_date, organizer_name, coordinator_name, phone, handler_username, handler_password, handler_name, handler_signature) VALUES (?, ?, ?, '-', '-', '-', '-', '-', '-', ?, ?, ?, ?)");
    $stmt->bind_param("sssssss", $name, $cat, $dept, $h_user, $h_pass, $h_name, $h_sig);
    
    if($stmt->execute()) {
        $safe_dept_chk = $conn->real_escape_string($dept);
        $dept_check = $conn->query("SELECT * FROM dept_users WHERE LOWER(TRIM(department_name))=LOWER(TRIM('$safe_dept_chk'))");
        if($dept_check && $dept_check->num_rows == 0 && !empty($dept)) {
            $uname = strtolower(str_replace(' ', '', $dept));
            $pwd = $uname . '123';
            $stmt2 = $conn->prepare("INSERT INTO dept_users (department_name, username, password, dept_rules) VALUES (?, ?, ?, '')");
            $stmt2->bind_param("sss", $dept, $uname, $pwd);
            $stmt2->execute();
            $stmt2->close();
        }

        $message = "
        <div class='alert alert-success alert-dismissible fade show shadow-lg' role='alert' style='border-radius: 15px; border-left: 5px solid #28a745; background: white;'>
            <i class='fas fa-plus-circle me-2 text-success fs-5'></i> <strong class='text-dark'>Success!</strong> Event Added under <b>" . htmlspecialchars($dept) . "</b> department!
            <button type='button' class='btn-close' data-bs-dismiss='alert' aria-label='Close'></button>
        </div>";
    }
    $stmt->close();
    if (!empty($sig_err)) {
        $message .= "
        <div class='alert alert-warning alert-dismissible fade show shadow-lg' role='alert' style='border-radius: 15px; border-left: 5px solid #ffc107; background: white;'>
            <i class='fas fa-exclamation-triangle me-2 text-warning fs-5'></i> <strong class='text-dark'>Coordinator signature was NOT saved.</strong> " . $sig_err . "
            <button type='button' class='btn-close' data-bs-dismiss='alert' aria-label='Close'></button>
        </div>";
    }
}

// ==========================================
// DELETE EVENT LOGIC
// ==========================================
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_event'])) {
    $del_id = (int)$_POST['delete_id'];
    $del_name = $_POST['delete_name'];
    $conn->query("DELETE FROM event_details WHERE id=$del_id");
    
    $message = "
    <div class='alert alert-danger alert-dismissible fade show shadow-lg' role='alert' style='border-radius: 15px; border-left: 5px solid #dc3545; background: white;'>
        <i class='fas fa-trash-alt me-2 text-danger fs-5'></i> <strong class='text-dark'>Deleted!</strong> Event <b>" . htmlspecialchars($del_name) . "</b> deleted!
        <button type='button' class='btn-close' data-bs-dismiss='alert' aria-label='Close'></button>
    </div>";
}

// ==========================================
// UPDATE EVENT LOGIC (UPDATED WITH HANDLER CREDENTIALS)
// ==========================================
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_event'])) {
    $event_id = (int)$_POST['event_id'];
    $department = strtoupper(trim($_POST['department']));
    $venue = isset($_POST['venue']) ? trim($_POST['venue']) : '';
    $event_date = isset($_POST['event_date']) ? trim($_POST['event_date']) : '-';
    
    $raw_time = isset($_POST['event_time']) ? trim($_POST['event_time']) : '';
    $event_time = '-';
    if ($raw_time != '') {
        $event_time = date("h:i A", strtotime($raw_time));
    }
    
    $organizer = isset($_POST['organizer']) ? trim($_POST['organizer']) : '';
    $coordinator = isset($_POST['coordinator']) ? trim($_POST['coordinator']) : '';
    $phone = isset($_POST['phone']) ? trim($_POST['phone']) : '';
    $h_user = isset($_POST['handler_username']) ? trim($_POST['handler_username']) : '';
    $h_pass = isset($_POST['handler_password']) ? trim($_POST['handler_password']) : '';
    $h_name = isset($_POST['handler_name']) ? trim($_POST['handler_name']) : '';

    $sig_sql_extra = ""; $sig_bind_type = ""; $sig_bind_val = null;
    list($h_sig, $sig_err) = save_png_upload('handler_signature', 'handler_evt' . $event_id);
    if ($h_sig !== null) { $sig_sql_extra = ", handler_signature=?"; $sig_bind_type = "s"; $sig_bind_val = $h_sig; }

    $sql = "UPDATE event_details SET department=?, venue=?, event_time=?, event_date=?, organizer_name=?, coordinator_name=?, phone=?, handler_username=?, handler_password=?, handler_name=?" . $sig_sql_extra . " WHERE id=?";
    $stmt = $conn->prepare($sql);
    if ($sig_bind_val !== null) {
        $stmt->bind_param("ssssssssss" . $sig_bind_type . "i", $department, $venue, $event_time, $event_date, $organizer, $coordinator, $phone, $h_user, $h_pass, $h_name, $sig_bind_val, $event_id);
    } else {
        $stmt->bind_param("ssssssssssi", $department, $venue, $event_time, $event_date, $organizer, $coordinator, $phone, $h_user, $h_pass, $h_name, $event_id);
    }

    if ($stmt->execute()) {
        $safe_dept_chk = $conn->real_escape_string($department);
        $dept_check = $conn->query("SELECT * FROM dept_users WHERE LOWER(TRIM(department_name))=LOWER(TRIM('$safe_dept_chk'))");
        if($dept_check && $dept_check->num_rows == 0 && !empty($department)) {
            $uname = strtolower(str_replace(' ', '', $department));
            $pwd = $uname . '123';
            $stmt2 = $conn->prepare("INSERT INTO dept_users (department_name, username, password, dept_rules) VALUES (?, ?, ?, '')");
            $stmt2->bind_param("sss", $department, $uname, $pwd);
            $stmt2->execute();
            $stmt2->close();
        }

        $message = "
        <div class='alert alert-success alert-dismissible fade show shadow-lg' role='alert' style='border-radius: 15px; border-left: 5px solid #28a745; background: white;'>
            <i class='fas fa-check-circle me-2 text-success fs-5'></i> <strong class='text-dark'>Super!</strong> Event updated to <b>" . htmlspecialchars($department) . "</b> department!
            <button type='button' class='btn-close' data-bs-dismiss='alert' aria-label='Close'></button>
        </div>";
    }
    $stmt->close();
    if (!empty($sig_err)) {
        $message .= "
        <div class='alert alert-warning alert-dismissible fade show shadow-lg' role='alert' style='border-radius: 15px; border-left: 5px solid #ffc107; background: white;'>
            <i class='fas fa-exclamation-triangle me-2 text-warning fs-5'></i> <strong class='text-dark'>Coordinator signature was NOT saved.</strong> " . $sig_err . "
            <button type='button' class='btn-close' data-bs-dismiss='alert' aria-label='Close'></button>
        </div>";
    }
}

$events_result = $conn->query("SELECT * FROM event_details ORDER BY department ASC, id ASC");
$total_events = $events_result->num_rows;
$dept_count_res = $conn->query("SELECT COUNT(DISTINCT department) as c FROM event_details WHERE department IS NOT NULL AND department != ''");
$total_depts = $dept_count_res ? (int)$dept_count_res->fetch_assoc()['c'] : 0;
$recent_events_res = $conn->query("SELECT event_name, department FROM event_details ORDER BY id DESC LIMIT 3");
$site_title = "Igorionz'2K25";
$title_check = $conn->query("SELECT site_title FROM site_settings WHERE id=1");
if($title_check && $title_check->num_rows > 0) {
    $site_title = htmlspecialchars($title_check->fetch_assoc()['site_title']);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Manage Events - <?= $site_title ?></title>
    
    <script>sessionStorage.setItem('admin_tab_active', 'yes');</script>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link href="assets/css/poppins.css" rel="stylesheet">
    
    <style>
        * { font-family: 'Poppins', sans-serif; }
        body { background: #ffffff; min-height: 100vh; padding: 40px 0; }
        .admin-header { background: #ffffff; border: 1px solid #e9ecef; color: #333; padding: 20px 30px; border-radius: 25px; margin-bottom: 35px; box-shadow: 0 10px 25px rgba(0,0,0,0.07); }
        .table-card { background: #ffffff; border-radius: 25px; box-shadow: 0 10px 30px rgba(0,0,0,0.08); padding: 35px; border: 1px solid #e9ecef; }
        .table { border-collapse: separate; border-spacing: 0 12px; }
        .table thead th { border: none; color: #555; text-transform: uppercase; font-size: 0.85rem; font-weight: 700; }
        .table tbody tr { background: #ffffff; box-shadow: 0 5px 15px rgba(0,0,0,0.04); border-radius: 15px; }
        .table tbody td { border: none; padding: 18px 15px; vertical-align: middle; color: #333; font-weight: 500;}
        .table tbody tr td:first-child { border-top-left-radius: 15px; border-bottom-left-radius: 15px; }
        .table tbody tr td:last-child { border-top-right-radius: 15px; border-bottom-right-radius: 15px; }
        .badge { padding: 8px 16px; border-radius: 30px; font-weight: 600; font-size: 0.8rem; }
        .badge-tech { background: linear-gradient(135deg, #00c6ff 0%, #0072ff 100%); color: white; }
        .badge-nontech { background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); color: white; }
        .badge-dept { background: linear-gradient(135deg, #8E2DE2 0%, #4A00E0 100%); color: white; font-size: 0.85rem; }
        .btn-edit { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; border: none; padding: 8px 22px; border-radius: 50px; font-weight: 600; font-size: 0.9rem; }
        .btn-add { background: linear-gradient(135deg, #f5af19 0%, #f12711 100%); color: white; border: none; padding: 10px 25px; border-radius: 50px; font-weight: 700; }
        .btn-delete { background: linear-gradient(135deg, #ff416c 0%, #ff4b2b 100%); color: white; border: none; padding: 8px 15px; border-radius: 50px; font-weight: 600; margin-left: 5px;}
        .form-control, .form-select { border-radius: 15px; border: 2px solid #e2e8f0; padding: 15px; height: calc(3.5rem + 10px); font-weight: 500;}
        .btn-save { background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); border: none; padding: 12px 30px; font-weight: 600; border-radius: 50px; color: white; }

        .app-shell { display: flex; align-items: flex-start; gap: 0; max-width: 100%; }
        .app-sidebar {
            width: 220px; flex-shrink: 0; margin: 0 20px 0 0; position: sticky; top: 40px;
            background: #ffffff; border: 1px solid #e9ecef; box-shadow: 0 5px 20px rgba(0,0,0,0.05); border-radius: 22px; padding: 22px 14px;
        }
        .app-sidebar .side-link {
            display: flex; align-items: center; gap: 12px; color: #495057; text-decoration: none;
            padding: 11px 14px; border-radius: 14px; font-weight: 600; font-size: 14px; margin-bottom: 6px; transition: all .2s ease;
        }
        .app-sidebar .side-link i { width: 18px; text-align: center; }
        .app-sidebar .side-link:hover { background: #f1f3f9; color: #4e4376; transform: translateX(3px); }
        .app-main { flex: 1; min-width: 0; }
        .app-right-panel { width: 280px; flex-shrink: 0; margin-left: 20px; position: sticky; top: 40px; }
        .summary-card {
            background: #ffffff; border: 1px solid #e9ecef; box-shadow: 0 5px 20px rgba(0,0,0,0.05); border-radius: 22px; padding: 20px; color: #212529; margin-bottom: 18px;
        }
        .summary-card h6.sc-label { font-size: 11px; text-transform: uppercase; opacity: .65; letter-spacing: 1.5px; font-weight: 700; margin-bottom: 8px; }
        .summary-activity-item { display: flex; justify-content: space-between; align-items: center; padding: 9px 0; border-bottom: 1px solid #f1f3f5; font-size: 13px; }
        .summary-activity-item:last-child { border-bottom: none; }
        @media (max-width: 1200px) {
            .app-shell { flex-direction: column; }
            .app-sidebar, .app-right-panel { width: 100%; position: static; margin: 0 0 20px 0; }
        }
    </style>
</head>
<body>

<div class="app-shell px-4 mt-4">
    <aside class="app-sidebar">
        <a href="dashboard.php?role=admin" class="side-link"><i class="fas fa-home"></i> Dashboard</a>
        <a href="#" class="side-link" data-bs-toggle="modal" data-bs-target="#addModal"><i class="fas fa-plus-circle"></i> Add New Event</a>
        <a href="logout.php?role=admin" class="side-link"><i class="fas fa-power-off"></i> Logout</a>
    </aside>

    <div class="app-main">
    <div class="container-fluid px-0">
    <div class="admin-header d-flex justify-content-between align-items-center flex-wrap gap-3">
        <h2 class="mb-0 fw-bold"><i class="fas fa-chess-knight me-3"></i><?= $site_title ?> Admin Panel</h2>
    </div>

    <?= $message; ?>

    <div class="table-card">
        <h4 class="mb-4 text-dark fw-bold"><i class="fas fa-users-cog me-2 text-primary"></i> Live Event Organizers & Department Assignment</h4>
        
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr>
                        <th>S.No</th>
                        <th>Event Name</th>
                        <th>Category</th>
                        <th>Department</th>
                        <th>Venue</th>
                        <th>Timing</th>
                        <th>Organizer</th>
                        <th class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    $sno = 1;
                    if ($events_result->num_rows > 0) {
                        while($row = $events_result->fetch_assoc()) {
                            $badge = ($row['category'] == 'Technical') ? 'badge-tech' : 'badge-nontech';
                            $v_dept = !empty($row['department']) ? $row['department'] : 'General';
                            $v_venue = (!empty($row['venue']) && $row['venue'] != '-') ? $row['venue'] : 'Not Set';
                            $v_date = (!empty($row['event_date']) && $row['event_date'] != '-') ? $row['event_date'] : '';
                            $v_time = (!empty($row['event_time']) && $row['event_time'] != '-') ? $row['event_time'] : 'Not Set';
                            $v_org = (!empty($row['organizer_name']) && $row['organizer_name'] != '-') ? $row['organizer_name'] : 'Not Set';
                            $v_coord = (!empty($row['coordinator_name']) && $row['coordinator_name'] != '-') ? $row['coordinator_name'] : '';
                            $v_phone = (!empty($row['phone']) && $row['phone'] != '-') ? $row['phone'] : '';
                            
                            $v_huser = isset($row['handler_username']) ? $row['handler_username'] : '';
                            $v_hpass = isset($row['handler_password']) ? $row['handler_password'] : '';
                            $v_hname = isset($row['handler_name']) ? $row['handler_name'] : '';
                            $v_hsig = isset($row['handler_signature']) ? $row['handler_signature'] : '';

                            $edit_func = sprintf(
                                "editEvent('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s')",
                                $row['id'], addslashes($row['event_name']), addslashes($v_dept), addslashes($row['venue']), addslashes($v_date), addslashes($row['event_time']), addslashes($row['organizer_name']), addslashes($v_coord), addslashes($v_phone), addslashes($v_huser), addslashes($v_hpass), addslashes($v_hname), addslashes($v_hsig)
                            );
                            
                            $del_func = sprintf("deleteEvent('%s', '%s')", $row['id'], addslashes($row['event_name']));

                            echo "<tr>";
                            echo "<td class='fw-bold text-muted ps-3'>#{$sno}</td>";
                            echo "<td class='fw-bold text-dark fs-6'>" . htmlspecialchars($row['event_name']) . "</td>";
                            echo "<td><span class='badge {$badge}'>" . htmlspecialchars($row['category']) . "</span></td>";
                            echo "<td><span class='badge badge-dept'>" . htmlspecialchars($v_dept) . "</span></td>";
                            echo "<td>" . htmlspecialchars($v_venue) . "</td>";
                            echo "<td><span class='badge bg-warning text-dark'>" . htmlspecialchars($v_time) . "</span></td>";
                            echo "<td>" . htmlspecialchars($v_org) . "</td>";
                            echo "<td class='text-center'>
                                    <button class='btn-edit' onclick=\"{$edit_func}\" data-bs-toggle='modal' data-bs-target='#editModal'><i class='fas fa-edit me-1'></i> Edit Dept</button>
                                    <button class='btn-delete' onclick=\"{$del_func}\" data-bs-toggle='modal' data-bs-target='#deleteModal'><i class='fas fa-trash-alt'></i></button>
                                  </td>";
                            echo "</tr>";
                            $sno++;
                        }
                    }
                    ?>
                </tbody>
            </table>
        </div>
    </div>
    </div> <!-- /container-fluid -->
    </div> <!-- /app-main -->

    <aside class="app-right-panel">
        <div class="summary-card">
            <h6 class="sc-label">Total Events</h6>
            <h2 class="fw-bold mb-0"><?= $total_events ?></h2>
        </div>
        <div class="summary-card">
            <h6 class="sc-label">Departments</h6>
            <h2 class="fw-bold mb-0"><?= $total_depts ?></h2>
        </div>
        <div class="summary-card">
            <h6 class="sc-label">Recently Added</h6>
            <?php if($recent_events_res && $recent_events_res->num_rows > 0): ?>
                <?php while($re = $recent_events_res->fetch_assoc()): ?>
                <div class="summary-activity-item">
                    <span><i class="fas fa-calendar-star me-2 opacity-75"></i><?= htmlspecialchars($re['event_name']) ?></span>
                    <span class="opacity-75"><?= htmlspecialchars($re['department'] ?: 'General') ?></span>
                </div>
                <?php endwhile; ?>
            <?php else: ?>
                <p class="mb-0 small opacity-75">No events yet.</p>
            <?php endif; ?>
        </div>
    </aside>
</div> <!-- /app-shell -->

<!-- ADD NEW EVENT MODAL -->
<div class="modal fade" id="addModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background: linear-gradient(135deg, #f5af19 0%, #f12711 100%);">
                <h4 class="modal-title mb-0 text-white"><i class="fas fa-plus-circle me-2"></i> Add New Event</h4>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form action="" method="POST" enctype="multipart/form-data">
                <div class="modal-body p-4 bg-light">
                    <input type="hidden" name="add_event" value="1">
                    <div class="form-floating mb-3">
                        <input type="text" class="form-control" name="new_event_name" id="new_event_name" placeholder="Event Name" required>
                        <label for="new_event_name"><i class="fas fa-trophy text-primary me-2"></i>Event Name (e.g. Debugging)</label>
                    </div>
                    <div class="form-floating mb-3">
                        <input type="text" class="form-control text-uppercase fw-bold" name="new_department" id="new_department" placeholder="Department" required>
                        <label for="new_department"><i class="fas fa-building text-success me-2"></i>Department (e.g. BCA, CSE, IT)</label>
                    </div>
                    <div class="form-floating mb-3">
                        <select class="form-select" name="new_category" id="new_category" required>
                            <option value="Technical">Technical</option>
                            <option value="Non-Technical">Non-Technical</option>
                        </select>
                        <label for="new_category"><i class="fas fa-layer-group text-info me-2"></i>Category</label>
                    </div>
                    
                    <hr class="mt-4 mb-3 border-secondary">
                    <h6 class="fw-bold text-dark mb-3"><i class="fas fa-qrcode text-danger me-2"></i> Scanner Credentials</h6>
                    
                    <div class="form-floating mb-3">
                        <input type="text" class="form-control" name="handler_username" id="add_handler_username" placeholder="Handler Username" required>
                        <label for="add_handler_username"><i class="fas fa-user-shield text-dark me-2"></i>Scanner Username</label>
                    </div>
                    <div class="form-floating mb-2">
                        <input type="text" class="form-control" name="handler_password" id="add_handler_password" placeholder="Handler Password" required>
                        <label for="add_handler_password"><i class="fas fa-key text-dark me-2"></i>Scanner Password</label>
                    </div>

                    <hr class="mt-4 mb-3 border-secondary">
                    <h6 class="fw-bold text-dark mb-3"><i class="fas fa-certificate text-warning me-2"></i> Certificate Details</h6>
                    <div class="form-floating mb-3">
                        <input type="text" class="form-control" name="handler_name" id="add_handler_name" placeholder="Event Coordinator Name">
                        <label for="add_handler_name"><i class="fas fa-user text-dark me-2"></i>Event Coordinator Name</label>
                    </div>
                    <div class="mb-2 text-start">
                        <label class="form-label small fw-bold text-muted ps-1">Coordinator Signature (PNG only, shown on certificates)</label>
                        <input class="form-control" type="file" name="handler_signature" accept=".png,image/png" onchange="pngPrep(this, 1200)" style="padding: 10px; height: auto;">
                    </div>
                </div>
                <div class="modal-footer bg-white border-top-0 p-4">
                    <button type="button" class="btn btn-light rounded-pill px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-save"><i class="fas fa-check-circle me-2"></i>Create Event</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- EDIT MODAL -->
<div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background: linear-gradient(135deg, #2b5876 0%, #4e4376 100%); color:white;">
                <h4 class="modal-title mb-0"><i class="fas fa-edit me-2 text-warning"></i> Update Event: <span id="modal_event_name" class="text-warning fw-bold"></span></h4>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form action="" method="POST" enctype="multipart/form-data">
                <div class="modal-body p-4 p-md-5 bg-light">
                    <input type="hidden" name="event_id" id="event_id">
                    
                    <div class="row g-4">
                        <div class="col-md-6">
                            <div class="form-floating">
                                <input type="text" class="form-control text-uppercase fw-bold" name="department" id="edit_department" placeholder="Department" required>
                                <label for="edit_department"><i class="fas fa-building text-primary me-2"></i>Department (e.g. BCA, CSE, IT)</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-floating">
                                <input type="text" class="form-control" name="venue" id="venue" placeholder="Venue">
                                <label for="venue"><i class="fas fa-map-marker-alt text-danger me-2"></i>Venue</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-floating">
                                <input type="date" class="form-control" name="event_date" id="event_date">
                                <label for="event_date"><i class="fas fa-calendar-alt text-info me-2"></i>Event Date</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-floating">
                                <input type="time" class="form-control" name="event_time" id="event_time">
                                <label for="event_time"><i class="fas fa-clock text-warning me-2"></i>Event Timing</label>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-floating">
                                <input type="text" class="form-control" name="organizer" id="organizer" placeholder="Organizer">
                                <label for="organizer"><i class="fas fa-user-tie text-primary me-2"></i>Organizer</label>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-floating">
                                <input type="text" class="form-control" name="coordinator" id="coordinator" placeholder="Coordinator">
                                <label for="coordinator"><i class="fas fa-users text-info me-2"></i>Coordinator</label>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-floating">
                                <input type="tel" class="form-control" name="phone" id="phone" placeholder="Phone" minlength="10" maxlength="10" pattern="[0-9]{10}" oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);">
                                <label for="phone"><i class="fas fa-phone-alt text-success me-2"></i>Mobile Number</label>
                            </div>
                        </div>
                        
                        <div class="col-12 mt-4 mb-2"><h6 class="fw-bold border-bottom pb-2 text-dark"><i class="fas fa-qrcode text-danger me-2"></i> Scanner Credentials</h6></div>
                        <div class="col-md-6 mt-2">
                            <div class="form-floating">
                                <input type="text" class="form-control" name="handler_username" id="edit_handler_username" placeholder="Scanner Username" required>
                                <label for="edit_handler_username"><i class="fas fa-user-shield text-dark me-2"></i>Scanner Username</label>
                            </div>
                        </div>
                        <div class="col-md-6 mt-2">
                            <div class="form-floating">
                                <input type="text" class="form-control" name="handler_password" id="edit_handler_password" placeholder="Scanner Password" required>
                                <label for="edit_handler_password"><i class="fas fa-key text-dark me-2"></i>Scanner Password</label>
                            </div>
                        </div>

                        <div class="col-12 mt-4 mb-2"><h6 class="fw-bold border-bottom pb-2 text-dark"><i class="fas fa-certificate text-warning me-2"></i> Certificate Details</h6></div>
                        <div class="col-md-6 mt-2">
                            <div class="form-floating">
                                <input type="text" class="form-control" name="handler_name" id="edit_handler_name" placeholder="Event Coordinator Name">
                                <label for="edit_handler_name"><i class="fas fa-user text-dark me-2"></i>Event Coordinator Name</label>
                            </div>
                        </div>
                        <div class="col-md-6 mt-2">
                            <div id="edit_handler_sig_preview" class="mb-2"></div>
                            <label class="form-label small fw-bold text-muted">Coordinator Signature <span id="edit_sig_hint" class="fw-normal">(PNG only)</span></label>
                            <input class="form-control" type="file" name="handler_signature" accept=".png,image/png" onchange="pngPrep(this, 1200)">
                        </div>
                        
                    </div>
                </div>
                <div class="modal-footer bg-white border-top-0 p-4">
                    <button type="button" class="btn btn-light rounded-pill px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="update_event" class="btn btn-save"><i class="fas fa-cloud-upload-alt me-2"></i>Save Department Updates</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- DELETE MODAL -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content text-center p-4">
            <i class="fas fa-exclamation-circle text-danger mb-3" style="font-size: 4rem;"></i>
            <h4 class="fw-bold text-dark">Are you sure?</h4>
            <p class="text-muted small mb-4">This will delete <br><b id="del_event_name_text" class="text-danger fs-5"></b> permanently.</p>
            <form method="POST">
                <input type="hidden" name="delete_event" value="1">
                <input type="hidden" name="delete_id" id="delete_id">
                <input type="hidden" name="delete_name" id="delete_name">
                <div class="d-flex justify-content-center gap-2">
                    <button type="button" class="btn btn-light rounded-pill px-4 fw-bold border" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold shadow-sm">Yes, Delete</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script>
    function editEvent(id, name, dept, venue, date, time, organizer, coordinator, phone, h_user, h_pass, h_name, h_sig) {
        document.getElementById('event_id').value = id;
        document.getElementById('modal_event_name').innerText = name;
        document.getElementById('edit_department').value = (dept && dept !== '-' && dept !== 'General') ? dept : '';
        document.getElementById('venue').value = (venue && venue !== '-') ? venue : '';
        document.getElementById('event_date').value = (date && date !== '-') ? date : '';
        
        let timeVal = "";
        if(time && time !== "-" && time.includes(":")) {
            let parts = time.match(/(\d+):(\d+)\s*(AM|PM)/i);
            if(parts) {
                let h = parseInt(parts[1], 10);
                let m = parts[2];
                let ampm = parts[3].toUpperCase();
                if(ampm === "PM" && h < 12) h += 12;
                if(ampm === "AM" && h === 12) h = 0;
                timeVal = (h < 10 ? "0" + h : h) + ":" + m;
            } else {
                timeVal = time; 
            }
        }
        document.getElementById('event_time').value = timeVal;
        document.getElementById('organizer').value = (organizer && organizer !== '-') ? organizer : '';
        document.getElementById('coordinator').value = (coordinator && coordinator !== '-') ? coordinator : '';
        document.getElementById('phone').value = (phone && phone !== '-') ? phone : '';
        
        document.getElementById('edit_handler_username').value = h_user;
        document.getElementById('edit_handler_password').value = h_pass;
        document.getElementById('edit_handler_name').value = h_name;

        var sigBox = document.getElementById('edit_handler_sig_preview');
        var sigHint = document.getElementById('edit_sig_hint');
        if (h_sig) {
            sigBox.innerHTML = '<img src="uploads/' + h_sig + '" alt="Current signature" style="max-height:50px; background:#fff; border:1px solid #eee; border-radius:8px; padding:4px;">';
            sigHint.textContent = '(PNG only - upload to change)';
        } else {
            sigBox.innerHTML = '<span class="text-muted small">No signature uploaded yet</span>';
            sigHint.textContent = '(PNG only - upload to add)';
        }
    }

    function deleteEvent(id, name) {
        document.getElementById('delete_id').value = id;
        document.getElementById('delete_name').value = name;
        document.getElementById('del_event_name_text').innerText = name;
    }
</script>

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