<?php
$servername = ""; 
$username = "";                 
$password = "";               
$dbname = "";       
$conn = new mysqli($servername, $username, $password, $dbname);

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// System Tables...
$conn->query("CREATE TABLE IF NOT EXISTS site_settings (id INT PRIMARY KEY, site_title VARCHAR(255))");
$conn->query("CREATE TABLE IF NOT EXISTS dept_users (id INT AUTO_INCREMENT PRIMARY KEY, department_name VARCHAR(100), username VARCHAR(100), password VARCHAR(100), dept_rules TEXT)");

// Registrations tracking
$check_sn = $conn->query("SHOW COLUMNS FROM registrations LIKE 'serial_number'");
if($check_sn && $check_sn->num_rows == 0) $conn->query("ALTER TABLE registrations ADD COLUMN serial_number VARCHAR(50) DEFAULT '' AFTER id");
$check_att = $conn->query("SHOW COLUMNS FROM registrations LIKE 'attendance_status'");
if($check_att && $check_att->num_rows == 0) $conn->query("ALTER TABLE registrations ADD COLUMN attendance_status TINYINT(1) DEFAULT 0");
$check_att_ev = $conn->query("SHOW COLUMNS FROM registrations LIKE 'attended_events'");
if($check_att_ev && $check_att_ev->num_rows == 0) $conn->query("ALTER TABLE registrations ADD COLUMN attended_events TEXT DEFAULT ''");

// EVENT DETAILS - NEW COLUMNS FOR HANDLER LOGIN
$check_dept = $conn->query("SHOW COLUMNS FROM event_details LIKE 'department'");
if($check_dept && $check_dept->num_rows == 0) $conn->query("ALTER TABLE event_details ADD COLUMN department VARCHAR(100) DEFAULT 'General' AFTER category");

$check_h_user = $conn->query("SHOW COLUMNS FROM event_details LIKE 'handler_username'");
if($check_h_user && $check_h_user->num_rows == 0) {
    $conn->query("ALTER TABLE event_details ADD COLUMN handler_username VARCHAR(100) DEFAULT ''");
    $conn->query("ALTER TABLE event_details ADD COLUMN handler_password VARCHAR(100) DEFAULT ''");
}

// Site Settings columns
$check_active = $conn->query("SHOW COLUMNS FROM site_settings LIKE 'active_department'");
if($check_active && $check_active->num_rows == 0) {
    $conn->query("ALTER TABLE site_settings ADD COLUMN active_department VARCHAR(100) DEFAULT 'None', ADD COLUMN active_dept_email VARCHAR(255) DEFAULT '', ADD COLUMN is_registration_active TINYINT(1) DEFAULT 0");
}
$check_report = $conn->query("SHOW COLUMNS FROM site_settings LIKE 'report_interval_minutes'");
if($check_report && $check_report->num_rows == 0) {
    $conn->query("ALTER TABLE site_settings ADD COLUMN report_interval_minutes INT DEFAULT 15, ADD COLUMN last_report_sent_at DATETIME NULL, ADD COLUMN activation_started_at DATETIME NULL, ADD COLUMN admin_email VARCHAR(255) DEFAULT '', ADD COLUMN email_notify_status TINYINT(1) DEFAULT 0, ADD COLUMN last_notified_count INT DEFAULT 0, ADD COLUMN admin_alert_interval_minutes INT DEFAULT 30, ADD COLUMN last_admin_alert_sent_at DATETIME NULL");
}

$title_res = $conn->query("SELECT site_title FROM site_settings WHERE id=1");
if($title_res && $title_res->num_rows > 0) {
    $site_title = htmlspecialchars($title_res->fetch_assoc()['site_title']);
} else {
    $conn->query("INSERT INTO site_settings (id, site_title) VALUES (1, 'Igorionz\'2K25')");
    $site_title = "Igorionz'2K25";
}
?>