<?php
session_set_cookie_params(0);
session_start();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && !empty($_SERVER['CONTENT_LENGTH'])) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'The file is too big for this server (limit ' . ini_get('post_max_size') . '). Please use a smaller file.']);
    exit;
}
$is_ajax = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']));
$is_admin = !empty($_SESSION['admin_logged_in']);
$is_dept = !empty($_SESSION['dept_logged_in']);

if (!$is_admin && !$is_dept) {
    if ($is_ajax) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => 'Session expired. Please login again.']); exit; }
    header("Location: event_login.php");
    exit;
}

include 'db_connect.php';
include 'cert_lib.php';

// ---------- schema ----------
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
$conn->query("CREATE TABLE IF NOT EXISTS certificate_fonts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    department VARCHAR(100) NOT NULL,
    name VARCHAR(60) NOT NULL,
    file VARCHAR(190) NOT NULL,
    format VARCHAR(12) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)");
$c1 = $conn->query("SHOW COLUMNS FROM dept_users LIKE 'cert_template_id'");
if ($c1 && $c1->num_rows == 0) { $conn->query("ALTER TABLE dept_users ADD COLUMN cert_template_id INT DEFAULT 0"); }
$c2 = $conn->query("SHOW COLUMNS FROM dept_users LIKE 'hod_name'");
if ($c2 && $c2->num_rows == 0) {
    $conn->query("ALTER TABLE dept_users ADD COLUMN hod_name VARCHAR(255) DEFAULT ''");
    $conn->query("ALTER TABLE dept_users ADD COLUMN hod_signature VARCHAR(255) DEFAULT ''");
}

// ---------- resolve department (Admin can switch across all departments) ----------
$admin_depts = [];
if ($is_admin) {
    $d_map = [];
    $q1 = $conn->query("SELECT department_name FROM dept_users WHERE department_name IS NOT NULL AND TRIM(department_name) != '' ORDER BY department_name ASC");
    if ($q1) { while ($r = $q1->fetch_assoc()) { $dn = trim($r['department_name']); $d_map[strtoupper($dn)] = $dn; } }
    $q2 = $conn->query("SELECT DISTINCT department FROM event_details WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC");
    if ($q2) { while ($r = $q2->fetch_assoc()) { $dn = trim($r['department']); if (!isset($d_map[strtoupper($dn)])) $d_map[strtoupper($dn)] = $dn; } }
    $q3 = $conn->query("SELECT DISTINCT department FROM certificate_templates WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC");
    if ($q3) { while ($r = $q3->fetch_assoc()) { $dn = trim($r['department']); if (!isset($d_map[strtoupper($dn)])) $d_map[strtoupper($dn)] = $dn; } }
    $admin_depts = array_values($d_map);

    $req_dept = '';
    if (isset($_POST['dept']) && trim($_POST['dept']) !== '') {
        $req_dept = trim($_POST['dept']);
    } elseif (isset($_GET['dept']) && trim($_GET['dept']) !== '') {
        $req_dept = trim($_GET['dept']);
    } elseif (!empty($_SESSION['admin_cert_dept'])) {
        $req_dept = trim($_SESSION['admin_cert_dept']);
    } elseif (!empty($admin_depts)) {
        $req_dept = $admin_depts[0];
    } else {
        $req_dept = 'General';
    }
    $_SESSION['admin_cert_dept'] = $req_dept;
    $logged_dept = $req_dept;
    if (!in_array($logged_dept, $admin_depts)) {
        $admin_depts[] = $logged_dept;
    }
} else {
    $logged_dept = trim($_SESSION['logged_department']);
}
$safe_dept = $conn->real_escape_string($logged_dept);

// ---------- AJAX endpoints ----------
if ($is_ajax) {
    header('Content-Type: application/json');
    $a = $_POST['action'];

    if ($a === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        if ($name === '') $name = 'Untitled Template';
        $name = mb_substr($name, 0, 100);
        $cfg = $_POST['config'] ?? '';
        if (strlen($cfg) > 700000) { echo json_encode(['ok' => false, 'error' => 'Template is too large.']); exit; }
        $decoded = json_decode($cfg, true);
        if (!is_array($decoded) || !isset($decoded['elements']) || !is_array($decoded['elements'])) {
            echo json_encode(['ok' => false, 'error' => 'Invalid template data.']); exit;
        }
        $clean = json_encode($decoded, JSON_UNESCAPED_UNICODE);

        if ($id > 0) {
            $chk = $conn->prepare("SELECT id FROM certificate_templates WHERE id=? AND LOWER(TRIM(department))=LOWER(TRIM(?))");
            $chk->bind_param("is", $id, $logged_dept);
            $chk->execute();
            $r = $chk->get_result();
            if (!$r || $r->num_rows == 0) { echo json_encode(['ok' => false, 'error' => 'Template not found.']); exit; }
            $up = $conn->prepare("UPDATE certificate_templates SET name=?, config=? WHERE id=?");
            $up->bind_param("ssi", $name, $clean, $id);
            $up->execute();
        } else {
            $ins = $conn->prepare("INSERT INTO certificate_templates (department, name, config) VALUES (?, ?, ?)");
            $ins->bind_param("sss", $logged_dept, $name, $clean);
            $ins->execute();
            $id = $conn->insert_id;
        }
        echo json_encode(['ok' => true, 'id' => $id]);
        exit;
    }

    if ($a === 'save_design') {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') $name = 'Custom Design';
        $name = mb_substr($name, 0, 100);
        $cfg = $_POST['config'] ?? '';
        if (strlen($cfg) > 700000) { echo json_encode(['ok' => false, 'error' => 'Design is too large.']); exit; }
        $decoded = json_decode($cfg, true);
        if (!is_array($decoded) || !isset($decoded['elements']) || !is_array($decoded['elements'])) {
            echo json_encode(['ok' => false, 'error' => 'Invalid design data.']); exit;
        }
        $clean = json_encode($decoded, JSON_UNESCAPED_UNICODE);
        $scope_dept = $is_admin ? 'GLOBAL' : $logged_dept;
        $ins = $conn->prepare("INSERT INTO certificate_design_presets (department, name, config) VALUES (?, ?, ?)");
        $ins->bind_param("sss", $scope_dept, $name, $clean);
        $ins->execute();
        echo json_encode(['ok' => true, 'design' => ['id' => (int)$conn->insert_id, 'department' => $scope_dept, 'name' => $name, 'config' => $decoded]]);
        exit;
    }

    if ($a === 'delete_design') {
        $id = (int)($_POST['id'] ?? 0);
        if ($is_admin) {
            $del = $conn->prepare("DELETE FROM certificate_design_presets WHERE id=?");
            $del->bind_param("i", $id);
        } else {
            $del = $conn->prepare("DELETE FROM certificate_design_presets WHERE id=? AND LOWER(TRIM(department))=LOWER(TRIM(?))");
            $del->bind_param("is", $id, $logged_dept);
        }
        $del->execute();
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($a === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $del = $conn->prepare("DELETE FROM certificate_templates WHERE id=? AND LOWER(TRIM(department))=LOWER(TRIM(?))");
        $del->bind_param("is", $id, $logged_dept);
        $del->execute();
        $conn->query("UPDATE dept_users SET cert_template_id=0 WHERE cert_template_id=$id AND LOWER(TRIM(department_name))=LOWER(TRIM('$safe_dept'))");
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($a === 'activate') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $chk = $conn->prepare("SELECT id FROM certificate_templates WHERE id=? AND LOWER(TRIM(department))=LOWER(TRIM(?))");
            $chk->bind_param("is", $id, $logged_dept);
            $chk->execute();
            $r = $chk->get_result();
            if (!$r || $r->num_rows == 0) { echo json_encode(['ok' => false, 'error' => 'Template not found.']); exit; }
        }
        $du_chk = $conn->query("SELECT id FROM dept_users WHERE LOWER(TRIM(department_name))=LOWER(TRIM('$safe_dept')) LIMIT 1");
        if (!$du_chk || $du_chk->num_rows == 0) {
            $uname = strtolower(preg_replace('/\s+/', '', $logged_dept));
            $pwd = $uname . '123';
            $ins_du = $conn->prepare("INSERT INTO dept_users (department_name, username, password, dept_rules, cert_template_id) VALUES (?, ?, ?, '', ?)");
            $ins_du->bind_param("sssi", $logged_dept, $uname, $pwd, $id);
            $ins_du->execute();
        } else {
            $conn->query("UPDATE dept_users SET cert_template_id=$id WHERE LOWER(TRIM(department_name))=LOWER(TRIM('$safe_dept'))");
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($a === 'upload') {
        // PNG ONLY: checked from the file contents (not the name); anything after the PNG end marker is discarded
        if (!isset($_FILES['file'])) { echo json_encode(['ok' => false, 'error' => 'No file received.']); exit; }
        if ($_FILES['file']['error'] != UPLOAD_ERR_OK) { echo json_encode(['ok' => false, 'error' => upload_err_text($_FILES['file']['error'])]); exit; }
        list($ok, $endpos, $why) = png_inspect($_FILES['file']['tmp_name']);
        if (!$ok) { echo json_encode(['ok' => false, 'error' => 'Only PNG images are allowed - this file is not a usable PNG: ' . $why . '.']); exit; }
        $dir = "uploads/";
        uploads_dir_ready($dir);
        $fname = 'cert_' . preg_replace('/[^a-z0-9]/', '', strtolower($logged_dept)) . '_' . time() . '_' . mt_rand(100, 999) . '.png';
        $bytes = @file_get_contents($_FILES['file']['tmp_name']);
        if ($bytes === false || @file_put_contents($dir . $fname, substr($bytes, 0, $endpos)) === false) { echo json_encode(['ok' => false, 'error' => 'Could not save the file (is the uploads folder writable?).']); exit; }
        echo json_encode(['ok' => true, 'url' => $dir . $fname]);
        exit;
    }

    if ($a === 'upload_font') {
        if (!isset($_FILES['file'])) { echo json_encode(['ok' => false, 'error' => 'No file received.']); exit; }
        if ($_FILES['file']['error'] != UPLOAD_ERR_OK) { echo json_encode(['ok' => false, 'error' => upload_err_text($_FILES['file']['error'])]); exit; }
        $det = cert_font_detect($_FILES['file']['tmp_name']);
        if (!$det) { echo json_encode(['ok' => false, 'error' => 'This is not a valid font file. Use TTF, OTF, WOFF or WOFF2 (max 3 MB).']); exit; }
        $name = trim(preg_replace('/[^A-Za-z0-9 _\-]/', '', (string)($_POST['name'] ?? '')));
        $name = trim(preg_replace('/\s+/', ' ', $name));
        $name = substr($name, 0, 40);
        if ($name === '') { echo json_encode(['ok' => false, 'error' => 'Please give the font a name (letters, numbers, spaces).']); exit; }
        if (isset(cert_fonts()[$name])) { echo json_encode(['ok' => false, 'error' => '"' . $name . '" is already a built-in font. Choose a different name.']); exit; }
        $dup = $conn->prepare("SELECT id FROM certificate_fonts WHERE LOWER(TRIM(department))=LOWER(TRIM(?)) AND LOWER(name)=LOWER(?)");
        $dup->bind_param("ss", $logged_dept, $name);
        $dup->execute();
        $dr = $dup->get_result();
        if ($dr && $dr->num_rows > 0) { echo json_encode(['ok' => false, 'error' => 'You already uploaded a font named "' . $name . '". Choose a different name.']); exit; }
        $count = $conn->query("SELECT COUNT(*) c FROM certificate_fonts WHERE LOWER(TRIM(department))=LOWER(TRIM('$safe_dept'))");
        if ($count && (int)$count->fetch_assoc()['c'] >= 30) { echo json_encode(['ok' => false, 'error' => 'Font limit reached (30). Delete one first.']); exit; }
        $dir = "uploads/fonts/";
        if (!is_dir($dir)) { mkdir($dir, 0777, true); }
        $fname = 'font_' . preg_replace('/[^a-z0-9]/', '', strtolower($logged_dept)) . '_' . time() . '_' . mt_rand(1000, 9999) . '.' . $det[0];
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . $fname)) { echo json_encode(['ok' => false, 'error' => 'Could not save the font file.']); exit; }
        $path = $dir . $fname;
        $ins = $conn->prepare("INSERT INTO certificate_fonts (department, name, file, format) VALUES (?, ?, ?, ?)");
        $ins->bind_param("ssss", $logged_dept, $name, $path, $det[1]);
        $ins->execute();
        echo json_encode(['ok' => true, 'font' => ['id' => $conn->insert_id, 'name' => $name, 'file' => $path, 'format' => $det[1]]]);
        exit;
    }

    if ($a === 'delete_font') {
        $id = (int)($_POST['id'] ?? 0);
        $q = $conn->prepare("SELECT file FROM certificate_fonts WHERE id=? AND LOWER(TRIM(department))=LOWER(TRIM(?))");
        $q->bind_param("is", $id, $logged_dept);
        $q->execute();
        $r = $q->get_result();
        if (!$r || $r->num_rows == 0) { echo json_encode(['ok' => false, 'error' => 'Font not found.']); exit; }
        $file = $r->fetch_assoc()['file'];
        $del = $conn->prepare("DELETE FROM certificate_fonts WHERE id=? AND LOWER(TRIM(department))=LOWER(TRIM(?))");
        $del->bind_param("is", $id, $logged_dept);
        $del->execute();
        if (preg_match('#^uploads/fonts/[A-Za-z0-9_.\-]+$#', $file) && is_file($file)) { @unlink($file); }
        echo json_encode(['ok' => true]);
        exit;
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit;
}

// ---------- page data ----------
$templates = [];
$tres = $conn->query("SELECT id, name, config FROM certificate_templates WHERE LOWER(TRIM(department))=LOWER(TRIM('$safe_dept')) ORDER BY id ASC");
if ($tres) {
    while ($t = $tres->fetch_assoc()) {
        $cfg = json_decode($t['config'], true);
        if (is_array($cfg)) $templates[] = ['id' => (int)$t['id'], 'name' => $t['name'], 'config' => $cfg];
    }
}

$custom_designs = [];
$dpres = $conn->query("SELECT id, department, name, config FROM certificate_design_presets WHERE LOWER(TRIM(department))=LOWER(TRIM('$safe_dept')) OR department='GLOBAL' ORDER BY id DESC");
if ($dpres) {
    while ($dp = $dpres->fetch_assoc()) {
        $dcfg = json_decode($dp['config'], true);
        if (is_array($dcfg)) $custom_designs[] = ['id' => (int)$dp['id'], 'department' => $dp['department'], 'name' => $dp['name'], 'config' => $dcfg];
    }
}

$dept_row = null;
$dres = $conn->query("SELECT * FROM dept_users WHERE LOWER(TRIM(department_name))=LOWER(TRIM('$safe_dept')) LIMIT 1");
if ($dres && $dres->num_rows > 0) $dept_row = $dres->fetch_assoc();
$active_id = $dept_row ? (int)($dept_row['cert_template_id'] ?? 0) : 0;
$requested_tpl_id = isset($_GET['tpl_id']) ? (int)$_GET['tpl_id'] : 0;
$start_new = isset($_GET['new']) && $_GET['new'] == '1';

$custom_fonts = [];
$fres = $conn->query("SELECT id, name, file, format FROM certificate_fonts WHERE LOWER(TRIM(department))=LOWER(TRIM('$safe_dept')) ORDER BY name ASC");
if ($fres) { while ($f = $fres->fetch_assoc()) { $custom_fonts[] = ['id' => (int)$f['id'], 'name' => $f['name'], 'file' => $f['file'], 'format' => $f['format']]; } }

$site_title = "Igorionz'2K25";
$sq = $conn->query("SELECT site_title FROM site_settings LIMIT 1");
if ($sq && $sq->num_rows > 0) { $site_title = $sq->fetch_assoc()['site_title']; }

$sample = [
    'student_name' => 'Student Name',
    'college' => 'Your College Name',
    'course' => 'B.Sc (Final Year)',
    'event_name' => 'Sample Event',
    'department' => $logged_dept,
    'date' => date('d F Y'),
    'serial' => 'IGO-XXXXXX',
    'site_title' => $site_title,
    'hod_name' => ($dept_row && !empty($dept_row['hod_name'])) ? $dept_row['hod_name'] : 'HOD Name',
    'coordinator_name' => 'Event Coordinator',
    'hod_signature_url' => ($dept_row && !empty($dept_row['hod_signature'])) ? 'uploads/' . $dept_row['hod_signature'] : '',
    'handler_signature_url' => '',
];

$all_presets = cert_presets();
if (!isset($all_presets['emerald'])) {
    $all_presets['emerald'] = ['name' => 'Emerald Prestige', 'config' => [
        'canvas' => ['bg' => '#f8faf8', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(12, 12, 936, 656, ['borderWidth' => 14, 'borderColor' => '#0d3b2e']),
            cert_r(32, 32, 896, 616, ['borderWidth' => 2, 'borderColor' => '#d4af37']),
            cert_t('⚜', 380, 46, 200, 42, 'Cinzel', 32, '#d4af37'),
            cert_t('{{site_title}}', 80, 88, 800, 48, 'Cinzel', 34, '#0d3b2e', ['weight' => '700', 'letterSpacing' => 3, 'autoFit' => true]),
            cert_t('Certificate of Excellence', 80, 140, 800, 28, 'Montserrat', 15, '#b8860b', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 5]),
            cert_t('This certificate is proudly awarded to', 80, 192, 800, 24, 'Lora', 15, '#3b4d47', ['italic' => true]),
            cert_t('{{student_name}}', 80, 220, 800, 74, 'Great Vibes', 56, '#0d3b2e', ['autoFit' => true]),
            cert_t('from {{college}} ({{course}}) in recognition of active participation in', 80, 300, 800, 26, 'Poppins', 14, '#3b4d47', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 336, 800, 54, 'Cinzel', 28, '#b8860b', ['weight' => '700', 'autoFit' => true]),
            cert_t('conducted by the Department of {{department}}', 80, 398, 800, 26, 'Poppins', 14, '#3b4d47', ['autoFit' => true]),
            cert_t('Date: {{date}}  |  Certificate ID: {{serial}}', 80, 436, 800, 22, 'Poppins', 12, '#6c7d77'),
        ], cert_sign_block(200, 'hod', 'hod_name', 'Head of Department', '#0d3b2e', 'Cinzel', '#6c7d77', 8),
           cert_sign_block(760, 'handler', 'coordinator_name', 'Event Coordinator', '#0d3b2e', 'Cinzel', '#6c7d77', 8)),
    ]];
    $all_presets['cyber'] = ['name' => 'Cyber Tech Dark', 'config' => [
        'canvas' => ['bg' => '#0b1120', 'bg2' => '#1e293b', 'gradAngle' => 135, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(20, 20, 920, 640, ['borderWidth' => 2, 'borderColor' => '#00f2fe']),
            cert_r(30, 30, 900, 620, ['borderWidth' => 1, 'borderColor' => '#38bdf8', 'borderStyle' => 'dashed']),
            cert_r(20, 20, 140, 8, ['fill' => '#00f2fe']), cert_r(800, 20, 140, 8, ['fill' => '#00f2fe']),
            cert_r(20, 652, 140, 8, ['fill' => '#00f2fe']), cert_r(800, 652, 140, 8, ['fill' => '#00f2fe']),
            cert_t('{{site_title}}', 80, 68, 800, 50, 'Oswald', 36, '#ffffff', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 4, 'autoFit' => true]),
            cert_t('TECHNICAL SYMPOSIUM CERTIFICATE', 80, 124, 800, 28, 'Montserrat', 15, '#00f2fe', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 6]),
            cert_t('PROUDLY PRESENTED TO', 80, 186, 800, 22, 'Montserrat', 12, '#94a3b8', ['letterSpacing' => 3]),
            cert_t('{{student_name}}', 80, 214, 800, 72, 'Montserrat', 44, '#38bdf8', ['weight' => '700', 'autoFit' => true]),
            cert_t('of {{college}}, {{course}} for demonstrating excellence in', 80, 296, 800, 26, 'Poppins', 14, '#cbd5e1', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 332, 800, 56, 'Oswald', 30, '#facc15', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 2, 'autoFit' => true]),
            cert_t('Hosted by the {{department}} Department', 80, 396, 800, 26, 'Poppins', 14, '#cbd5e1', ['autoFit' => true]),
            cert_t('Issued: {{date}}  •  ID: {{serial}}', 80, 434, 800, 22, 'Poppins', 12, '#64748b'),
        ], cert_sign_block(200, 'hod', 'hod_name', 'Head of Department', '#e2e8f0', 'Montserrat', '#94a3b8', 10),
           cert_sign_block(760, 'handler', 'coordinator_name', 'Event Coordinator', '#e2e8f0', 'Montserrat', '#94a3b8', 10)),
    ]];
    $all_presets['sunset'] = ['name' => 'Sunset Coral', 'config' => [
        'canvas' => ['bg' => '#fffaf7', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(0, 0, 960, 22, ['fill' => '#ff512f', 'fill2' => '#dd2476', 'gradAngle' => 90]),
            cert_r(0, 658, 960, 22, ['fill' => '#dd2476', 'fill2' => '#ff512f', 'gradAngle' => 90]),
            cert_r(24, 38, 912, 604, ['borderWidth' => 2, 'borderColor' => '#f43f5e']),
            cert_t('✪', 380, 52, 200, 38, 'Playfair Display', 28, '#dd2476'),
            cert_t('{{site_title}}', 80, 92, 800, 48, 'Libre Baskerville', 32, '#881337', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 2, 'autoFit' => true]),
            cert_t('Certificate of Participation', 80, 144, 800, 26, 'Montserrat', 15, '#e11d48', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 4]),
            cert_t('This is presented with pride to', 80, 194, 800, 24, 'Poppins', 14, '#57534e'),
            cert_t('{{student_name}}', 80, 220, 800, 74, 'Dancing Script', 54, '#be123c', ['weight' => '700', 'autoFit' => true]),
            cert_t('of {{college}}, {{course}} for enthusiastic participation in', 80, 300, 800, 26, 'Poppins', 14, '#57534e', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 336, 800, 54, 'Libre Baskerville', 26, '#9f1239', ['weight' => '700', 'autoFit' => true]),
            cert_t('organized by the {{department}} Department', 80, 398, 800, 26, 'Poppins', 14, '#57534e', ['autoFit' => true]),
            cert_t('Dated: {{date}}  •  Serial: {{serial}}', 80, 434, 800, 22, 'Poppins', 12, '#78716c'),
        ], cert_sign_block(200, 'hod', 'hod_name', 'Head of Department', '#881337', 'Libre Baskerville', '#78716c', 12),
           cert_sign_block(760, 'handler', 'coordinator_name', 'Event Coordinator', '#881337', 'Libre Baskerville', '#78716c', 12)),
    ]];
    $all_presets['vintage'] = ['name' => 'Vintage Parchment', 'config' => [
        'canvas' => ['bg' => '#fdf6e4', 'bg2' => '#f3e3c3', 'gradAngle' => 135, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(18, 18, 924, 644, ['borderWidth' => 4, 'borderColor' => '#5c3a21', 'borderStyle' => 'double']),
            cert_r(30, 30, 900, 620, ['borderWidth' => 1, 'borderColor' => '#8b5a2b']),
            cert_t('❦', 380, 44, 200, 40, 'Cormorant Garamond', 32, '#8b5a2b'),
            cert_t('{{site_title}}', 80, 84, 800, 50, 'Cormorant Garamond', 38, '#3e2723', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 3, 'autoFit' => true]),
            cert_t('Certificate of Honor', 80, 136, 800, 28, 'Cormorant Garamond', 20, '#8b5a2b', ['italic' => true, 'letterSpacing' => 3]),
            cert_t('Be it known that', 80, 188, 800, 24, 'Cormorant Garamond', 18, '#4e342e', ['italic' => true]),
            cert_t('{{student_name}}', 80, 214, 800, 76, 'Allura', 60, '#3e2723', ['autoFit' => true]),
            cert_t('representing {{college}} ({{course}}) has participated in', 80, 296, 800, 26, 'Cormorant Garamond', 18, '#4e342e', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 332, 800, 56, 'Cormorant Garamond', 32, '#5c3a21', ['weight' => '700', 'autoFit' => true]),
            cert_t('hosted by the Department of {{department}}', 80, 394, 800, 26, 'Cormorant Garamond', 18, '#4e342e', ['autoFit' => true]),
            cert_t('Given on {{date}}  •  Ref: {{serial}}', 80, 434, 800, 22, 'Poppins', 11, '#6d4c41'),
        ], cert_sign_block(200, 'hod', 'hod_name', 'Head of Department', '#3e2723', 'Cormorant Garamond', '#6d4c41', 10),
           cert_sign_block(760, 'handler', 'coordinator_name', 'Event Coordinator', '#3e2723', 'Cormorant Garamond', '#6d4c41', 10)),
    ]];
    $all_presets['imperial'] = ['name' => 'Imperial Purple', 'config' => [
        'canvas' => ['bg' => '#ffffff', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(0, 0, 960, 145, ['fill' => '#2e1065', 'fill2' => '#4c1d95', 'gradAngle' => 90]),
            cert_r(0, 145, 960, 6, ['fill' => '#eab308']),
            cert_r(16, 16, 928, 648, ['borderWidth' => 2, 'borderColor' => '#eab308']),
            cert_t('♛', 380, 22, 200, 34, 'Cinzel', 26, '#facc15'),
            cert_t('{{site_title}}', 80, 56, 800, 46, 'Cinzel', 34, '#ffffff', ['weight' => '700', 'letterSpacing' => 3, 'autoFit' => true]),
            cert_t('CERTIFICATE OF MERIT & PARTICIPATION', 80, 104, 800, 26, 'Montserrat', 13, '#fde047', ['weight' => '700', 'letterSpacing' => 5]),
            cert_t('This certificate is proudly conferred upon', 80, 184, 800, 24, 'Poppins', 15, '#4b5563'),
            cert_t('{{student_name}}', 80, 212, 800, 76, 'Parisienne', 56, '#4c1d95', ['autoFit' => true]),
            cert_t('of {{college}}, {{course}} for active participation in the event', 80, 296, 800, 26, 'Poppins', 15, '#4b5563', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 334, 800, 54, 'Cinzel', 28, '#b45309', ['weight' => '700', 'autoFit' => true]),
            cert_t('Organized by the {{department}} Department', 80, 396, 800, 26, 'Poppins', 15, '#4b5563', ['autoFit' => true]),
            cert_t('Date: {{date}}  •  Serial No: {{serial}}', 80, 434, 800, 22, 'Poppins', 12, '#6b7280'),
        ], cert_sign_block(195, 'hod', 'hod_name', 'Head of Department', '#2e1065', 'Cinzel', '#6b7280', 8),
           cert_sign_block(765, 'handler', 'coordinator_name', 'Event Coordinator', '#2e1065', 'Cinzel', '#6b7280', 8)),
    ]];
    $all_presets['rosegold'] = ['name' => 'Rose Gold Elegance', 'config' => [
        'canvas' => ['bg' => '#fff9fa', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(-60, -60, 200, 200, ['shape' => 'ellipse', 'fill' => '#f4dada', 'opacity' => 0.45]),
            cert_r(820, 540, 200, 200, ['shape' => 'ellipse', 'fill' => '#f4dada', 'opacity' => 0.45]),
            cert_r(18, 18, 924, 644, ['borderWidth' => 3, 'borderColor' => '#b76e79']),
            cert_r(28, 28, 904, 624, ['borderWidth' => 1, 'borderColor' => '#d8a7b1']),
            cert_t('❀', 380, 42, 200, 40, 'Playfair Display', 28, '#b76e79'),
            cert_t('{{site_title}}', 80, 84, 800, 48, 'Playfair Display', 34, '#5c2c35', ['weight' => '700', 'letterSpacing' => 2, 'autoFit' => true]),
            cert_t('Certificate of Participation', 80, 136, 800, 26, 'Josefin Sans', 16, '#b76e79', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 5]),
            cert_t('Warmly presented to', 80, 190, 800, 24, 'Poppins', 14, '#6d595c'),
            cert_t('{{student_name}}', 80, 216, 800, 74, 'Satisfy', 52, '#8c3b4a', ['autoFit' => true]),
            cert_t('of {{college}}, {{course}} for participating in', 80, 298, 800, 26, 'Poppins', 14, '#6d595c', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 334, 800, 54, 'Playfair Display', 28, '#5c2c35', ['weight' => '700', 'autoFit' => true]),
            cert_t('organized by the {{department}} Department', 80, 396, 800, 26, 'Poppins', 14, '#6d595c', ['autoFit' => true]),
            cert_t('Dated: {{date}}  •  Serial: {{serial}}', 80, 434, 800, 22, 'Poppins', 12, '#9e8589'),
        ], cert_sign_block(195, 'hod', 'hod_name', 'Head of Department', '#5c2c35', 'Playfair Display', '#9e8589', 8),
           cert_sign_block(765, 'handler', 'coordinator_name', 'Event Coordinator', '#5c2c35', 'Playfair Display', '#9e8589', 8)),
    ]];
    $all_presets['blank'] = ['name' => 'Blank Canvas (Start Fresh)', 'config' => [
        'canvas' => ['bg' => '#ffffff', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(20, 20, 920, 640, ['borderWidth' => 2, 'borderColor' => '#222222']),
            cert_t('{{site_title}}', 80, 80, 800, 50, 'Poppins', 34, '#111111', ['weight' => '700', 'autoFit' => true]),
            cert_t('CERTIFICATE OF PARTICIPATION', 80, 140, 800, 28, 'Poppins', 16, '#555555', ['letterSpacing' => 4]),
            cert_t('{{student_name}}', 80, 220, 800, 70, 'Great Vibes', 54, '#111111', ['autoFit' => true]),
            cert_t('of {{college}}, {{course}}', 80, 300, 800, 26, 'Poppins', 15, '#444444', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 345, 800, 50, 'Poppins', 26, '#111111', ['weight' => '700', 'autoFit' => true]),
            cert_t('{{department}} Department  •  {{date}}  •  {{serial}}', 80, 415, 800, 24, 'Poppins', 13, '#666666', ['autoFit' => true]),
        ], cert_sign_block(200, 'hod', 'hod_name', 'Head of Department', '#222222', 'Poppins', '#666666', 8),
           cert_sign_block(760, 'handler', 'coordinator_name', 'Event Coordinator', '#222222', 'Poppins', '#666666', 8)),
    ]];
}

$boot = [
    'templates' => $templates,
    'presets' => $all_presets,
    'customDesigns' => $custom_designs,
    'fonts' => $custom_fonts,
    'activeId' => $active_id,
    'limit' => upload_limit_bytes(),
    'requestedTplId' => $requested_tpl_id,
    'startNew' => $start_new,
    'sample' => $sample,
    'dept' => $logged_dept,
    'isAdmin' => $is_admin,
];
$boot_json = json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Certificate Designer - <?= htmlspecialchars($logged_dept) ?></title>
<link href="assets/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="assets/css/fontawesome.min.css">
<link href="<?= htmlspecialchars(cert_fonts_url()) ?>" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
<style id="customFontStyle"><?= cert_fontface_css($custom_fonts) ?></style>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; font-family: 'Poppins', sans-serif; background: #f1f3f9; height: 100vh; display: flex; flex-direction: column; overflow: hidden; color: #222; font-size: 13px; }
    #topbar { display: flex; align-items: center; gap: 6px; padding: 8px 12px; background: #fff; border-bottom: 1px solid #e3e6ee; flex-wrap: wrap; }
    #topbar .sep { width: 1px; height: 24px; background: #e3e6ee; margin: 0 3px; }
    #topbar select, #topbar input[type=text] { height: 32px; border: 1px solid #d5d9e4; border-radius: 8px; padding: 0 8px; font-size: 13px; }
    #tplName { width: 170px; }
    #tplSelect { max-width: 190px; }
    #adminDeptSelect { font-weight: 700; color: #4776E6; border-color: #4776E6 !important; background: #eef2ff; }
    .tbtn { height: 32px; padding: 0 10px; border: 1px solid #d5d9e4; background: #fff; border-radius: 8px; font-weight: 600; font-size: 12px; cursor: pointer; transition: transform .2s, box-shadow .2s; }
    .tbtn:hover { transform: translateY(-2px); box-shadow: 0 4px 10px rgba(0,0,0,.1); }
    .tbtn.primary { background: linear-gradient(135deg, #4776E6, #8E54E9); color: #fff; border: none; }
    .tbtn.success { background: linear-gradient(135deg, #11998e, #38ef7d); color: #fff; border: none; }
    .tbtn.warning { background: linear-gradient(135deg, #f5af19, #f12711); color: #fff; border: none; }
    .tbtn.info { background: linear-gradient(135deg, #00c6ff, #0072ff); color: #fff; border: none; }
    .tbtn.danger { color: #dc3545; }
    .tbtn.on { background: #eef2ff; border-color: #4776E6; color: #4776E6; }
    #activeBadge { display: none; background: #28a745; color: #fff; font-size: 10px; font-weight: 700; padding: 3px 9px; border-radius: 20px; letter-spacing: .5px; }
    #status { font-size: 11px; color: #888; margin-left: auto; }
    #main { flex: 1; display: grid; grid-template-columns: 225px 1fr 310px; min-height: 0; }
    .panel { background: #fff; overflow-y: auto; padding: 12px; }
    #left { border-right: 1px solid #e3e6ee; }
    #right { border-left: 1px solid #e3e6ee; }
    .sec-title { font-size: 11px; text-transform: uppercase; letter-spacing: 1.2px; font-weight: 700; color: #8a93a6; margin: 12px 0 8px; }
    .sec-title:first-child { margin-top: 0; }
    .addbtn { display: flex; align-items: center; gap: 8px; width: 100%; text-align: left; border: 1px solid #e3e6ee; background: #fafbff; border-radius: 8px; padding: 7px 10px; margin-bottom: 5px; font-size: 12px; font-weight: 500; cursor: pointer; transition: all .15s; }
    .addbtn:hover { background: #eef2ff; border-color: #4776E6; transform: translateX(3px); }
    .addbtn i { width: 16px; text-align: center; color: #4776E6; }
    .sym-grid { display: grid; grid-template-columns: repeat(6, 1fr); gap: 4px; margin-bottom: 6px; }
    .symbtn { height: 30px; border: 1px solid #e3e6ee; background: #fafbff; border-radius: 6px; font-size: 15px; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: all .15s; padding: 0; color: #222; }
    .symbtn:hover { background: #eef2ff; border-color: #4776E6; transform: scale(1.1); color: #4776E6; }
    .sym-custom-row { display: flex; gap: 4px; margin-bottom: 6px; }
    .sym-custom-row input { flex: 1; min-width: 0; height: 30px; border: 1px solid #d5d9e4; border-radius: 6px; padding: 0 7px; font-size: 12px; }
    #liveBox { border: 1px solid #cfe9d6; background: #f3fbf5; border-radius: 10px; padding: 8px; margin-bottom: 4px; }
    #liveThumb { width: 200px; height: 142px; overflow: hidden; position: relative; border: 1px solid #dfe3ec; border-radius: 6px; background: #fff; margin: 0 auto 6px; }
    #liveName { font-weight: 700; font-size: 12px; color: #1d6b34; text-align: center; word-break: break-word; }
    #liveName i { color: #28a745; margin-right: 4px; }
    .privacy { background: #f7f8fc; border-radius: 8px; padding: 7px 9px; margin-top: 6px; }
    #fontList .frow { display: flex; align-items: center; gap: 6px; padding: 4px 7px; font-size: 12px; border-radius: 7px; }
    #fontList .frow:hover { background: #f4f6fb; }
    #fontList .frow span { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    #fontList .frow button { border: none; background: none; color: #dc3545; font-size: 11px; cursor: pointer; }
    #layers .layer { display: flex; align-items: center; gap: 6px; padding: 5px 7px; border-radius: 7px; border: 1px solid transparent; cursor: pointer; font-size: 12px; }
    #layers .layer:hover { background: #f4f6fb; }
    #layers .layer.sel { background: #eef2ff; border-color: #4776E6; }
    #layers .layer.off { opacity: .45; }
    #layers .layer .lbl { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    #layers .layer button { border: none; background: none; padding: 1px 3px; color: #8a93a6; font-size: 11px; cursor: pointer; }
    #layers .layer button:hover { color: #4776E6; }
    #stageWrap { overflow: auto; background: #e6e9f2; position: relative; }
    #canvasBox { position: relative; margin: 24px auto; box-shadow: 0 8px 30px rgba(0,0,0,.22); background: #fff; }
    #scaler { position: absolute; left: 0; top: 0; width: 960px; height: 680px; transform-origin: 0 0; }
    #stage { position: absolute; left: 0; top: 0; width: 960px; height: 680px; user-select: none; }
    #gridLayer, #overlay { position: absolute; left: 0; top: 0; width: 960px; height: 680px; pointer-events: none; }
    #stage.designing .cert-el { cursor: move; }
    .selbox { position: absolute; border: 1px solid #4776E6; pointer-events: none; box-sizing: border-box; }
    .groupbox { position: absolute; border: 1px dashed #8E54E9; pointer-events: none; }
    .hnd { position: absolute; background: #fff; border: 1px solid #4776E6; pointer-events: auto; box-sizing: border-box; }
    .guide { position: absolute; background: #ff416c; pointer-events: none; }
    .fl { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 6px; font-size: 12px; }
    .fl > span { color: #666; flex: 0 0 auto; }
    .fl input[type=number], .fl select, .fl input[type=text] { width: 120px; height: 28px; border: 1px solid #d5d9e4; border-radius: 6px; padding: 0 6px; font-size: 12px; }
    .fl input[type=color] { width: 120px; height: 28px; padding: 2px; border: 1px solid #d5d9e4; border-radius: 6px; background: #fff; }
    .fl input[type=range] { width: 120px; }
    .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 0 10px; }
    .grid2 .fl { flex-direction: column; align-items: stretch; gap: 2px; }
    .grid2 .fl input { width: 100%; }
    textarea.ptxt { width: 100%; border: 1px solid #d5d9e4; border-radius: 8px; padding: 6px 8px; font-size: 13px; resize: vertical; margin-bottom: 6px; }
    .btnrow { display: flex; gap: 4px; margin-bottom: 8px; flex-wrap: wrap; }
    .sbtn { flex: 1; min-width: 30px; height: 28px; border: 1px solid #d5d9e4; background: #fff; border-radius: 6px; font-size: 12px; cursor: pointer; transition: all .15s; }
    .sbtn:hover { background: #eef2ff; border-color: #4776E6; }
    .sbtn.on { background: #4776E6; color: #fff; border-color: #4776E6; }
    .sbtn.red { color: #dc3545; }
    .hint { font-size: 11px; color: #9aa3b2; line-height: 1.5; }
    #toast { position: fixed; bottom: 22px; left: 50%; transform: translateX(-50%) translateY(20px); background: #222; color: #fff; padding: 9px 20px; border-radius: 30px; font-size: 12px; opacity: 0; transition: all .3s; pointer-events: none; z-index: 9999; }
    #toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }

    /* Modals (Designs Gallery & Import/Export/Code Editor) */
    .cmodal-backdrop { position: fixed; inset: 0; background: rgba(15, 23, 42, 0.65); backdrop-filter: blur(4px); z-index: 9000; display: none; align-items: center; justify-content: center; padding: 20px; }
    .cmodal-backdrop.open { display: flex; }
    .dmodal-card { background: #fff; border-radius: 18px; max-width: 1020px; width: 100%; max-height: 88vh; display: flex; flex-direction: column; box-shadow: 0 25px 60px rgba(0,0,0,0.35); overflow: hidden; }
    .dmodal-header { padding: 16px 22px; background: linear-gradient(135deg, #4776E6, #8E54E9); color: #fff; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
    .dmodal-body { padding: 20px 22px; overflow-y: auto; background: #f8f9fc; }
    .dgrid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 16px; margin-bottom: 18px; }
    .dcard { background: #fff; border: 2px solid #e3e6ee; border-radius: 12px; padding: 10px; transition: all .2s; display: flex; flex-direction: column; align-items: center; position: relative; }
    .dcard:hover { border-color: #4776E6; transform: translateY(-4px); box-shadow: 0 10px 24px rgba(71,118,230,0.18); }
    .dcard-thumb { width: 200px; height: 142px; overflow: hidden; position: relative; border-radius: 6px; border: 1px solid #e5e7eb; background: #fff; margin-bottom: 8px; pointer-events: none; }
    .dcard-title { font-weight: 700; font-size: 13px; color: #1e293b; margin-bottom: 6px; text-align: center; }
    .dcard-actions { display: flex; gap: 6px; width: 100%; }
    .dcard-actions button { flex: 1; font-size: 11px; padding: 5px 8px; border-radius: 6px; font-weight: 600; cursor: pointer; border: 1px solid #d5d9e4; background: #fff; }
    .dcard-actions button.use-new { background: #4776E6; color: #fff; border-color: #4776E6; }
    .dcard-actions button.use-new:hover { background: #365ec9; }
    .dcard-del { position: absolute; top: 6px; right: 6px; background: rgba(220,53,69,0.9); color: #fff; border: none; width: 24px; height: 24px; border-radius: 50%; font-size: 11px; cursor: pointer; display: flex; align-items: center; justify-content: center; z-index: 2; }
    .io-box { background: #fff; border: 1px solid #e3e6ee; border-radius: 12px; padding: 16px; margin-bottom: 16px; }
    #ioJsonText { width: 100%; height: 250px; font-family: Consolas, Monaco, monospace; font-size: 12px; border: 1px solid #cbd5e1; border-radius: 8px; padding: 10px; background: #0f172a; color: #e2e8f0; resize: vertical; }

    @media (max-width: 1100px) { #main { grid-template-columns: 180px 1fr 260px; } }
</style>
</head>
<body>

<div id="topbar">
    <a href="dashboard.php?role=<?= $is_admin ? 'admin' : 'dept' ?>" class="tbtn" style="display:inline-flex;align-items:center;text-decoration:none;color:#222;"><i class="fas fa-arrow-left me-1"></i> Dashboard</a>
    <?php if ($is_admin): ?>
    <div class="sep"></div>
    <span class="fw-bold small text-muted"><i class="fas fa-building text-primary me-1"></i>Dept:</span>
    <select id="adminDeptSelect" title="Switch department to view/edit certificates">
        <?php foreach ($admin_depts as $ad): ?>
            <option value="<?= htmlspecialchars($ad) ?>" <?= strcasecmp($ad, $logged_dept) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($ad) ?></option>
        <?php endforeach; ?>
        <option value="__new__">+ Other Dept...</option>
    </select>
    <?php endif; ?>
    <div class="sep"></div>
    <button class="tbtn warning" id="btnNewTpl" title="Create a brand new certificate template"><i class="fas fa-plus-circle me-1"></i> + New</button>
    <button class="tbtn" id="btnOpenDesigns" title="Browse all certificate designs or add your own design"><i class="fas fa-palette text-primary me-1"></i> Designs</button>
    <button class="tbtn info" id="btnOpenIO" title="Import template, Export template (.json / .png), or Edit template code"><i class="fas fa-file-import me-1"></i> Import / Export</button>
    <select id="tplSelect" title="Switch template"></select>
    <input type="text" id="tplName" placeholder="Template name">
    <span id="activeBadge" title="Students get this design right now">LIVE</span>
    <button class="tbtn primary" id="btnSave" title="Ctrl+S"><i class="fas fa-save me-1"></i> Save</button>
    <button class="tbtn" id="btnSaveCopy"><i class="far fa-copy me-1"></i> Copy</button>
    <button class="tbtn success" id="btnActivate" title="Use this template for student certificates"><i class="fas fa-check-circle me-1"></i> Use for certificates</button>
    <button class="tbtn danger" id="btnDelete" title="Delete template"><i class="fas fa-trash-alt"></i></button>
    <div class="sep"></div>
    <button class="tbtn" id="btnUndo" title="Ctrl+Z"><i class="fas fa-undo"></i></button>
    <button class="tbtn" id="btnRedo" title="Ctrl+Y"><i class="fas fa-redo"></i></button>
    <div class="sep"></div>
    <button class="tbtn" id="zOut">−</button>
    <button class="tbtn" id="zFit"><span id="zoomLbl">Fit</span></button>
    <button class="tbtn" id="zIn">+</button>
    <div class="sep"></div>
    <button class="tbtn on" id="btnSnap" title="Snap to center/edges of page and other items"><i class="fas fa-magnet me-1"></i> Snap</button>
    <button class="tbtn" id="btnGrid" title="Show grid and snap to it"><i class="fas fa-border-all me-1"></i> Grid</button>
    <button class="tbtn" id="btnPreview"><i class="fas fa-eye me-1"></i> Preview</button>
    <span id="status"></span>
</div>

<div id="main">
    <div id="left" class="panel">
        <div class="sec-title">Live for <?= htmlspecialchars($logged_dept) ?> students</div>
        <div id="liveBox">
            <div id="liveThumb"></div>
            <div id="liveName"></div>
            <div class="hint" id="liveNote" style="text-align:center;margin-top:3px;"></div>
            <div class="btnrow" style="margin:6px 0 0;"><button class="sbtn" id="liveOpen" style="display:none;">Open this template</button></div>
        </div>
        <div class="hint privacy"><i class="fas <?= $is_admin ? 'fa-user-shield text-primary' : 'fa-lock' ?>"></i> <?= $is_admin ? '<b>Admin Mode:</b> Editing templates &amp; designs for <b>' . htmlspecialchars($logged_dept) . '</b>.' : 'Templates, fonts and images you save here are <b>private to ' . htmlspecialchars($logged_dept) . '</b>.' ?></div>

        <div class="sec-title">Templates, Import &amp; Export</div>
        <button class="addbtn" id="leftBtnNewTpl"><i class="fas fa-file-medical"></i> + New Blank Template</button>
        <button class="addbtn" id="leftBtnDesigns"><i class="fas fa-palette"></i> Choose from Designs (13+)</button>
        <button class="addbtn" id="leftBtnSaveDesign"><i class="fas fa-star"></i> + Save as New Design</button>
        <button class="addbtn" id="leftBtnImportTpl"><i class="fas fa-file-upload"></i> Import Template (.json / PNG)</button>
        <button class="addbtn" id="leftBtnExportJson"><i class="fas fa-file-download"></i> Export Template (.json File)</button>
        <button class="addbtn" id="leftBtnExportPng"><i class="fas fa-image"></i> Export Template (.png Image)</button>
        <button class="addbtn" id="leftBtnCodeEditor"><i class="fas fa-code"></i> Edit Template Code (JSON)</button>

        <div class="sec-title">Add Text</div>
        <button class="addbtn" data-add="text"><i class="fas fa-font"></i> Custom text</button>
        <button class="addbtn" data-add="ph:student_name"><i class="fas fa-user-graduate"></i> Student name</button>
        <button class="addbtn" data-add="ph:event_name"><i class="fas fa-trophy"></i> Event name</button>
        <button class="addbtn" data-add="ph:department"><i class="fas fa-building"></i> Department</button>
        <button class="addbtn" data-add="ph:college"><i class="fas fa-university"></i> College</button>
        <button class="addbtn" data-add="ph:course"><i class="fas fa-book"></i> Course / Year</button>
        <button class="addbtn" data-add="ph:date"><i class="far fa-calendar-alt"></i> Date</button>
        <button class="addbtn" data-add="ph:serial"><i class="fas fa-hashtag"></i> Serial number</button>
        <div class="sec-title">Add Shapes &amp; Media</div>
        <button class="addbtn" data-add="rect"><i class="far fa-square"></i> Rectangle / box</button>
        <button class="addbtn" data-add="ellipse"><i class="far fa-circle"></i> Circle / ellipse</button>
        <button class="addbtn" data-add="line"><i class="fas fa-minus"></i> Line</button>
        <button class="addbtn" data-add="image"><i class="far fa-image"></i> Image / logo (PNG)</button>
        <button class="addbtn" data-add="sign:hod"><i class="fas fa-signature"></i> HOD signature</button>
        <button class="addbtn" data-add="sign:handler"><i class="fas fa-pen-nib"></i> Coordinator signature</button>
        <div class="sec-title">Add Symbols &amp; Icons</div>
        <div class="sym-grid" id="builtinSymGrid"></div>
        <div class="hint" style="margin-bottom:4px;">Add your own symbol or Unicode (e.g. ₹, Ω, ♛ or U+2605):</div>
        <div class="sym-custom-row">
            <input type="text" id="customSymIn" placeholder="Symbol or U+XXXX">
            <button class="tbtn primary" id="btnAddCustomSym" title="Add symbol to certificate" style="height:30px;padding:0 9px;">+ Add</button>
            <button class="tbtn" id="btnSaveCustomSym" title="Save to My Symbols list" style="height:30px;padding:0 8px;"><i class="fas fa-bookmark"></i></button>
        </div>
        <div class="sym-grid" id="customSymGrid"></div>
        <div class="sec-title">My Fonts</div>
        <button class="addbtn" data-act-left="uploadFont"><i class="fas fa-upload"></i> Upload font</button>
        <div id="fontList"></div>
        <div class="sec-title">Layers (top first)</div>
        <div id="layers"></div>
        <div class="hint mt-3">
            <b>Shortcuts</b><br>
            Drag = move • Shift+click = multi-select<br>
            Arrows = nudge (Shift = 10px)<br>
            Ctrl+D duplicate • Del delete<br>
            Ctrl+Z / Ctrl+Y undo / redo • Ctrl+S save<br>
            Double-click text = edit<br>
            Images: PNG only • Fonts: TTF / OTF / WOFF / WOFF2
        </div>
    </div>

    <div id="stageWrap">
        <div id="canvasBox">
            <div id="scaler">
                <div id="stage" class="designing"></div>
                <div id="gridLayer"></div>
                <div id="overlay"></div>
            </div>
        </div>
    </div>

    <div id="right" class="panel"><div id="props"></div></div>
</div>

<!-- DESIGNS GALLERY MODAL -->
<div id="designsModalBackdrop" class="cmodal-backdrop">
    <div class="dmodal-card">
        <div class="dmodal-header">
            <div>
                <h5 class="mb-0 fw-bold"><i class="fas fa-palette me-2"></i>Certificate Designs &amp; Templates Gallery</h5>
                <small style="opacity:0.9;">Click "+ New Template" on any design to start a new template, or save your current canvas as a reusable design</small>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="tbtn warning" id="modalBtnSaveCurrentDesign"><i class="fas fa-plus me-1"></i> Save Current Canvas as New Design</button>
                <button type="button" class="tbtn" id="closeDesignsModal" style="background:rgba(255,255,255,0.2);color:#fff;border:none;">✕ Close</button>
            </div>
        </div>
        <div class="dmodal-body">
            <div id="customDesignsSection" style="display:none;">
                <div class="sec-title" style="margin-top:0;"><i class="fas fa-star text-warning me-1"></i> Saved Custom Designs</div>
                <div class="dgrid" id="customDesignsGrid"></div>
            </div>
            <div class="sec-title" style="margin-top:0;"><i class="fas fa-magic text-primary me-1"></i> Built-in Certificate Designs (13 Designs)</div>
            <div class="dgrid" id="builtinDesignsGrid"></div>
        </div>
    </div>
</div>

<!-- IMPORT / EXPORT & LIVE CODE EDITOR MODAL -->
<div id="ioModalBackdrop" class="cmodal-backdrop">
    <div class="dmodal-card" style="max-width: 860px;">
        <div class="dmodal-header" style="background: linear-gradient(135deg, #0072ff, #00c6ff);">
            <div>
                <h5 class="mb-0 fw-bold"><i class="fas fa-exchange-alt me-2"></i>Import, Export &amp; Edit Template</h5>
                <small style="opacity:0.9;">Export template to edit externally, import another template (.json or PNG design), or edit template JSON code directly</small>
            </div>
            <button type="button" class="tbtn" id="closeIOModal" style="background:rgba(255,255,255,0.2);color:#fff;border:none;">✕ Close</button>
        </div>
        <div class="dmodal-body">
            <div class="row g-3 mb-2">
                <div class="col-md-6">
                    <div class="io-box h-100">
                        <div class="sec-title" style="margin-top:0;"><i class="fas fa-download text-primary me-1"></i> 1. Export Current Template</div>
                        <p class="hint mb-3">Download this template as a <b>.json</b> file to edit in any code/text editor or share with other departments, or download as a <b>.png</b> image.</p>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="tbtn primary" id="ioBtnExportJson"><i class="fas fa-file-code me-1"></i> Export .json File</button>
                            <button type="button" class="tbtn success" id="ioBtnExportPng"><i class="fas fa-file-image me-1"></i> Export .png Image</button>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="io-box h-100">
                        <div class="sec-title" style="margin-top:0;"><i class="fas fa-upload text-success me-1"></i> 2. Import Another Template</div>
                        <p class="hint mb-3">Import an exported <b>.json</b> template file (opens as a new template or replaces current), or import a full <b>.png</b> certificate background.</p>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="tbtn warning" id="ioBtnImportJsonNew"><i class="fas fa-plus-circle me-1"></i> Import .json as New</button>
                            <button type="button" class="tbtn" id="ioBtnImportJsonReplace"><i class="fas fa-sync-alt me-1"></i> Import .json Here</button>
                            <button type="button" class="tbtn" id="ioBtnImportPngBg"><i class="fas fa-image me-1"></i> Import PNG as Template</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="io-box mb-0">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                    <div class="sec-title mb-0"><i class="fas fa-code text-warning me-1"></i> 3. Direct Template JSON Code Editor (Edit / Copy / Paste)</div>
                    <div class="d-flex gap-2">
                        <button type="button" class="tbtn" id="ioBtnCopyJson"><i class="far fa-copy me-1"></i> Copy Code</button>
                        <button type="button" class="tbtn" id="ioBtnFormatJson"><i class="fas fa-indent me-1"></i> Format</button>
                    </div>
                </div>
                <textarea id="ioJsonText" spellcheck="false" placeholder="Paste or edit template JSON config here..."></textarea>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2">
                    <span class="hint">Edit any text, coordinates, colors, or elements above and click Apply, or paste another template's JSON code.</span>
                    <div class="d-flex gap-2">
                        <button type="button" class="tbtn primary" id="ioBtnApplyCodeCurrent"><i class="fas fa-check me-1"></i> Apply to Current Template</button>
                        <button type="button" class="tbtn success" id="ioBtnApplyCodeNew"><i class="fas fa-plus me-1"></i> Open Code as New Template</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<input type="file" id="fileIn" accept=".png,image/png" style="display:none">
<input type="file" id="jsonIn" accept=".json,application/json" style="display:none">
<input type="file" id="fontIn" accept=".ttf,.otf,.woff,.woff2" style="display:none">
<div id="toast"></div>

<script><?= cert_renderer_js(array_column($custom_fonts, 'name')) ?></script>
<script>var BOOT = <?= $boot_json ?>;</script>
<script>
(function () {
    var CW = CERT_W, CH = CERT_H;
    var SAMPLE = BOOT.sample;
    var TPLS = BOOT.templates.slice();
    var CUSTOM_DESIGNS = (BOOT.customDesigns || []).slice();
    var FONTS = (BOOT.fonts || []).slice();
    var BUILTIN_SYMS = ['★','☆','✦','✧','✪','✫','♛','♕','⚜','❖','❀','❁','❃','❧','❦','🎖','🏆','🥇','🥈','🥉','📜','🎓','✔','✓','•','◆','◇','➔','➤','∞','§','©','®','™','₹','Ω'];
    var CUSTOM_SYMS_KEY = 'cert_custom_syms_' + (BOOT.dept || 'default');
    var CUSTOM_SYMS = [];
    try { CUSTOM_SYMS = JSON.parse(localStorage.getItem(CUSTOM_SYMS_KEY) || '[]'); if (!Array.isArray(CUSTOM_SYMS)) CUSTOM_SYMS = []; } catch (e) { CUSTOM_SYMS = []; }
    var S = { cfg: null, sel: [], tplId: 0, tplName: '', zoom: 1, fit: true, grid: false, gridSize: 10, snap: true, preview: false, dirty: false, activeId: BOOT.activeId };
    var hist = [], hp = -1, uidc = 0, commitTimer = null, drag = null, fileCb = null, jsonImportMode = 'new';

    function $(id) { return document.getElementById(id); }
    function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
    function uid() { return 'e' + Date.now().toString(36) + (uidc++); }
    function clone(o) { return JSON.parse(JSON.stringify(o)); }
    function getEl(id) { for (var i = 0; i < S.cfg.elements.length; i++) if (S.cfg.elements[i].id === id) return S.cfg.elements[i]; return null; }
    function selEls() { return S.sel.map(getEl).filter(Boolean); }
    function nodeOf(id) { return $('stage').querySelector('[data-eid="' + id + '"]'); }
    function toast(msg) { var t = $('toast'); t.textContent = msg; t.classList.add('show'); setTimeout(function () { t.classList.remove('show'); }, 1800); }
    function post(data) {
        var fd = new FormData();
        fd.append('dept', BOOT.dept);
        for (var k in data) fd.append(k, data[k]);
        return fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (t) {
                try { return JSON.parse(t); }
                catch (e) { return { ok: false, error: 'The server sent an unexpected reply. The file may be too large for this server' + (BOOT.limit ? ' (limit about ' + fmtMB(BOOT.limit) + ')' : '') + '.' }; }
            });
    }
    function fmtMB(n) { return (n / 1048576).toFixed(1) + ' MB'; }
    // decode + (if big) shrink and re-encode a PNG in the browser so it uploads cleanly
    function prepImage(f, maxDim) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(f), img = new Image();
            img.onerror = function () { URL.revokeObjectURL(url); reject('This file could not be opened as an image. Open it in any image editor, export it again as PNG and retry.'); };
            img.onload = function () {
                URL.revokeObjectURL(url);
                var w = img.naturalWidth, h = img.naturalHeight, sc = Math.min(1, maxDim / Math.max(w, h));
                if (f.size <= 900 * 1024 && sc === 1) { resolve(f); return; }
                var c = document.createElement('canvas');
                c.width = Math.max(1, Math.round(w * sc)); c.height = Math.max(1, Math.round(h * sc));
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                c.toBlob(function (b) {
                    if (!b || (b.size >= f.size && sc === 1)) { resolve(f); return; }
                    resolve(new File([b], f.name.replace(/\.[^.]+$/, '') + '.png', { type: 'image/png' }));
                }, 'image/png');
            };
            img.src = url;
        });
    }

    /* ---------------- admin department switcher ---------------- */
    var adminDeptSel = $('adminDeptSelect');
    if (adminDeptSel) {
        adminDeptSel.addEventListener('change', function () {
            var v = this.value;
            if (v === '__new__') {
                var customDept = prompt('Enter Department Name (e.g. BCA, CSE, IT, AIDS):');
                if (!customDept || !customDept.trim()) { this.value = BOOT.dept; return; }
                v = customDept.trim().toUpperCase();
            }
            if (S.dirty && !confirm('You have unsaved changes. Discard them and switch department?')) {
                this.value = BOOT.dept;
                return;
            }
            S.dirty = false;
            window.location.href = location.pathname + '?dept=' + encodeURIComponent(v);
        });
    }

    /* ---------------- symbols helper ---------------- */
    function parseSymInput(raw) {
        var s = String(raw || '').trim();
        if (!s) return '';
        var m = s.match(/^(?:U\+|\\u|0x)([0-9A-Fa-f]{1,6})$/i);
        if (m) {
            try { return String.fromCodePoint(parseInt(m[1], 16)); } catch (e) { return ''; }
        }
        return s;
    }
    function saveCustomSyms() {
        try { localStorage.setItem(CUSTOM_SYMS_KEY, JSON.stringify(CUSTOM_SYMS)); } catch (e) {}
    }
    function renderSymGrids() {
        $('builtinSymGrid').innerHTML = BUILTIN_SYMS.map(function (sym) {
            return '<button type="button" class="symbtn" data-sym="' + esc(sym) + '" title="Click to add ' + esc(sym) + ' to certificate">' + esc(sym) + '</button>';
        }).join('');
        $('customSymGrid').innerHTML = CUSTOM_SYMS.map(function (sym, idx) {
            return '<button type="button" class="symbtn" data-sym="' + esc(sym) + '" data-cidx="' + idx + '" title="Click to add • Right-click to remove">' + esc(sym) + '</button>';
        }).join('');
    }
    function addSymbolToCanvas(sym) {
        if (!sym) return;
        addEl(newText(sym, { w: 90, h: 90, size: 46, font: 'Playfair Display', color: '#c9a24b', autoFit: false }));
        toast('Symbol added: ' + sym);
    }

    /* ---------------- state / history ---------------- */
    function ensureIds(cfg) {
        cfg.canvas = cfg.canvas || {};
        cfg.elements = cfg.elements || [];
        cfg.elements.forEach(function (e) { if (!e.id) e.id = uid(); });
    }
    function commit(initial) {
        hist = hist.slice(0, hp + 1);
        hist.push(JSON.stringify(S.cfg));
        if (hist.length > 80) hist.shift();
        hp = hist.length - 1;
        if (!initial) { S.dirty = true; updateStatus(); }
    }
    function commitSoon() { clearTimeout(commitTimer); commitTimer = setTimeout(function () { commit(); }, 400); }
    function undo() { if (hp > 0) { hp--; S.cfg = JSON.parse(hist[hp]); fixSel(); S.dirty = true; refreshAll(); updateStatus(); } }
    function redo() { if (hp < hist.length - 1) { hp++; S.cfg = JSON.parse(hist[hp]); fixSel(); S.dirty = true; refreshAll(); updateStatus(); } }
    function fixSel() { S.sel = S.sel.filter(function (id) { return getEl(id); }); }

    function loadConfig(cfg, id, name) {
        S.cfg = clone(cfg);
        ensureIds(S.cfg);
        S.tplId = id; S.tplName = name; S.sel = [];
        hist = []; hp = -1; commit(true);
        S.dirty = (id === 0);
        $('tplName').value = name;
        refreshAll(); updateStatus();
    }

    function updateStatus() {
        $('status').textContent = S.dirty ? 'Unsaved changes' : (S.tplId ? 'All changes saved' : 'New unsaved template');
        $('status').style.color = S.dirty ? '#d98200' : '#888';
        $('activeBadge').style.display = (S.tplId > 0 && S.tplId === S.activeId) ? 'inline-block' : 'none';
    }

    function rebuildSelect(selected) {
        var sel = $('tplSelect'), h = '';
        if (TPLS.length) {
            h += '<optgroup label="' + esc(BOOT.dept) + ' Saved Templates">';
            TPLS.forEach(function (t) { h += '<option value="' + t.id + '">' + esc(t.name) + (t.id === S.activeId ? '  ● LIVE' : '') + '</option>'; });
            h += '</optgroup>';
        }
        if (CUSTOM_DESIGNS.length) {
            h += '<optgroup label="Saved Custom Designs">';
            CUSTOM_DESIGNS.forEach(function (d) { h += '<option value="cdesign:' + d.id + '">★ ' + esc(d.name) + '</option>'; });
            h += '</optgroup>';
        }
        h += '<optgroup label="Built-in Designs (13 Presets)">';
        for (var k in BOOT.presets) h += '<option value="preset:' + k + '">' + esc(BOOT.presets[k].name) + '</option>';
        h += '</optgroup>';
        sel.innerHTML = h;
        if (selected !== undefined) sel.value = selected;
    }

    /* ---------------- Import / Export & Live JSON Code Editor ---------------- */
    function buildExportPayload() {
        return {
            name: ($('tplName').value || S.tplName || 'Certificate Template').trim(),
            department: BOOT.dept,
            exported_at: new Date().toISOString(),
            canvas: S.cfg.canvas,
            elements: S.cfg.elements
        };
    }
    function openIOModal() {
        $('ioJsonText').value = JSON.stringify(buildExportPayload(), null, 2);
        $('ioModalBackdrop').classList.add('open');
    }
    function closeIOModal() {
        $('ioModalBackdrop').classList.remove('open');
    }
    function exportTemplateJson() {
        var payload = buildExportPayload();
        var blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
        var a = document.createElement('a');
        var safeName = (payload.name || 'Certificate_Template').replace(/[^A-Za-z0-9_\-]/g, '_');
        a.href = URL.createObjectURL(blob);
        a.download = safeName + '.cert.json';
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 200);
        toast('Template exported as ' + safeName + '.cert.json');
    }
    function exportTemplatePng() {
        if (typeof html2canvas === 'undefined') { alert('PNG exporter is loading. Please try again in a second.'); return; }
        toast('Generating PNG image…');
        var holder = document.createElement('div');
        holder.style.cssText = 'position:fixed;left:-9999px;top:0;width:' + CW + 'px;height:' + CH + 'px;background:#fff;';
        document.body.appendChild(holder);
        var card = document.createElement('div');
        holder.appendChild(card);
        renderCertificate(card, S.cfg, SAMPLE, { designer: false });
        certLoadFonts(S.cfg).then(function () {
            return html2canvas(card, { scale: 2, useCORS: true, backgroundColor: '#ffffff', width: CW, height: CH });
        }).then(function (canvas) {
            var a = document.createElement('a');
            var safeName = (($('tplName').value || S.tplName || 'Certificate').replace(/[^A-Za-z0-9_\-]/g, '_'));
            a.download = safeName + '.png';
            a.href = canvas.toDataURL('image/png');
            a.click();
            holder.remove();
            toast('PNG exported!');
        }).catch(function () {
            holder.remove();
            alert('Could not export PNG.');
        });
    }
    function parseImportedJson(rawText) {
        var data = JSON.parse(rawText);
        var cfg = (data && data.config && Array.isArray(data.config.elements)) ? data.config : data;
        if (!cfg || !Array.isArray(cfg.elements)) throw new Error('Invalid template JSON: missing "elements" array.');
        cfg.canvas = cfg.canvas || { bg: '#ffffff', bg2: '', gradAngle: 90, bgImage: '', bgImageOpacity: 1 };
        var name = (data && typeof data.name === 'string' && data.name.trim()) ? data.name.trim() : '';
        return { cfg: cfg, name: name };
    }
    function triggerJsonFileImport(mode) {
        jsonImportMode = mode;
        $('jsonIn').value = '';
        $('jsonIn').click();
    }
    $('jsonIn').addEventListener('change', function () {
        var f = this.files[0];
        if (!f) return;
        var reader = new FileReader();
        reader.onload = function (e) {
            try {
                var parsed = parseImportedJson(e.target.result);
                var baseName = parsed.name || f.name.replace(/(\.cert)?\.json$/i, '');
                if (jsonImportMode === 'replace') {
                    var keepId = S.tplId;
                    var keepName = $('tplName').value || S.tplName || baseName;
                    S.cfg = clone(parsed.cfg);
                    ensureIds(S.cfg);
                    S.tplId = keepId; S.tplName = keepName; S.sel = [];
                    commit(); refreshAll(); closeIOModal();
                    toast('Imported JSON applied to current template!');
                } else {
                    loadConfig(parsed.cfg, 0, baseName + ' (Imported)');
                    closeIOModal();
                    toast('Imported as a new template — click Save to store it!');
                }
            } catch (err) {
                alert('Could not import JSON file: ' + (err.message || 'Invalid JSON format'));
            }
        };
        reader.readAsText(f);
    });

    function importPngAsTemplateBg() {
        pickImage(function (url) {
            var base = clone((BOOT.presets.blank || BOOT.presets.classic).config);
            base.canvas.bgImage = url;
            base.canvas.bgImageOpacity = 1;
            base.elements = base.elements.filter(function (el) { return el.type !== 'shape'; });
            loadConfig(base, 0, 'Custom Image Template (' + BOOT.dept + ')');
            closeIOModal();
            toast('PNG imported as full certificate background!');
        });
    }

    $('btnOpenIO').onclick = openIOModal;
    $('leftBtnImportTpl').onclick = openIOModal;
    $('leftBtnCodeEditor').onclick = openIOModal;
    $('leftBtnExportJson').onclick = exportTemplateJson;
    $('leftBtnExportPng').onclick = exportTemplatePng;
    $('closeIOModal').onclick = closeIOModal;
    $('ioModalBackdrop').addEventListener('click', function (e) { if (e.target === this) closeIOModal(); });
    $('ioBtnExportJson').onclick = exportTemplateJson;
    $('ioBtnExportPng').onclick = exportTemplatePng;
    $('ioBtnImportJsonNew').onclick = function () { triggerJsonFileImport('new'); };
    $('ioBtnImportJsonReplace').onclick = function () { triggerJsonFileImport('replace'); };
    $('ioBtnImportPngBg').onclick = importPngAsTemplateBg;
    $('ioBtnCopyJson').onclick = function () {
        $('ioJsonText').select();
        if (navigator.clipboard) navigator.clipboard.writeText($('ioJsonText').value);
        else document.execCommand('copy');
        toast('Template JSON copied to clipboard!');
    };
    $('ioBtnFormatJson').onclick = function () {
        try {
            var obj = JSON.parse($('ioJsonText').value);
            $('ioJsonText').value = JSON.stringify(obj, null, 2);
            toast('JSON formatted');
        } catch (err) {
            alert('Invalid JSON syntax: ' + err.message);
        }
    };
    $('ioBtnApplyCodeCurrent').onclick = function () {
        try {
            var parsed = parseImportedJson($('ioJsonText').value);
            var keepId = S.tplId;
            var keepName = parsed.name || $('tplName').value || S.tplName || 'Edited Template';
            S.cfg = clone(parsed.cfg);
            ensureIds(S.cfg);
            S.tplId = keepId; S.tplName = keepName;
            $('tplName').value = keepName;
            S.sel = [];
            commit(); refreshAll(); closeIOModal();
            toast('Edited JSON applied to canvas!');
        } catch (err) {
            alert('Invalid JSON code: ' + err.message);
        }
    };
    $('ioBtnApplyCodeNew').onclick = function () {
        try {
            var parsed = parseImportedJson($('ioJsonText').value);
            var newName = (parsed.name || 'Custom Code Template') + ' (New)';
            loadConfig(parsed.cfg, 0, newName);
            closeIOModal();
            toast('Opened as a new template — click Save to store it!');
        } catch (err) {
            alert('Invalid JSON code: ' + err.message);
        }
    };

    /* ---------------- New Template & Designs Gallery Modal ---------------- */
    function buildDesignCard(title, cfg, onNewTpl, onApplyCurrent, onDelete) {
        var card = document.createElement('div');
        card.className = 'dcard';
        if (onDelete) {
            var delBtn = document.createElement('button');
            delBtn.className = 'dcard-del';
            delBtn.title = 'Delete this saved design';
            delBtn.innerHTML = '<i class="fas fa-trash-alt"></i>';
            delBtn.onclick = function (e) { e.stopPropagation(); onDelete(); };
            card.appendChild(delBtn);
        }
        var thumb = document.createElement('div');
        thumb.className = 'dcard-thumb';
        var inner = document.createElement('div');
        thumb.appendChild(inner);
        renderCertificate(inner, cfg, SAMPLE, {});
        inner.style.transformOrigin = '0 0';
        inner.style.transform = 'scale(' + (200 / CW) + ')';
        card.appendChild(thumb);

        var lbl = document.createElement('div');
        lbl.className = 'dcard-title';
        lbl.textContent = title;
        card.appendChild(lbl);

        var actions = document.createElement('div');
        actions.className = 'dcard-actions';
        var bNew = document.createElement('button');
        bNew.className = 'use-new';
        bNew.innerHTML = '<i class="fas fa-plus me-1"></i>New Template';
        bNew.onclick = onNewTpl;
        var bApp = document.createElement('button');
        bApp.textContent = 'Apply Here';
        bApp.title = 'Apply this design to the currently open template';
        bApp.onclick = onApplyCurrent;
        actions.appendChild(bNew);
        actions.appendChild(bApp);
        card.appendChild(actions);
        return card;
    }

    function renderDesignsGallery() {
        var cSec = $('customDesignsSection'), cGrid = $('customDesignsGrid'), bGrid = $('builtinDesignsGrid');
        cGrid.innerHTML = ''; bGrid.innerHTML = '';
        if (CUSTOM_DESIGNS.length) {
            cSec.style.display = 'block';
            CUSTOM_DESIGNS.forEach(function (d) {
                cGrid.appendChild(buildDesignCard(
                    d.name,
                    d.config,
                    function () { startNewFromDesign(d.config, d.name, 'cdesign:' + d.id); closeDesignsGallery(); },
                    function () { applyDesignToCurrent(d.config, d.name); closeDesignsGallery(); },
                    function () {
                        if (!confirm('Delete custom design "' + d.name + '"?')) return;
                        post({ action: 'delete_design', id: d.id }).then(function (r) {
                            if (r.ok) {
                                CUSTOM_DESIGNS = CUSTOM_DESIGNS.filter(function (x) { return x.id !== d.id; });
                                rebuildSelect(); renderDesignsGallery(); toast('Custom design deleted');
                            } else alert(r.error || 'Delete failed');
                        });
                    }
                ));
            });
        } else {
            cSec.style.display = 'none';
        }
        Object.keys(BOOT.presets).forEach(function (k) {
            var p = BOOT.presets[k];
            bGrid.appendChild(buildDesignCard(
                p.name,
                p.config,
                function () { startNewFromDesign(p.config, p.name, 'preset:' + k); closeDesignsGallery(); },
                function () { applyDesignToCurrent(p.config, p.name); closeDesignsGallery(); },
                null
            ));
        });
    }

    function openDesignsGallery() {
        renderDesignsGallery();
        $('designsModalBackdrop').classList.add('open');
    }
    function closeDesignsGallery() {
        $('designsModalBackdrop').classList.remove('open');
    }
    function startNewFromDesign(cfg, baseName, selectVal) {
        if (S.dirty && !confirm('You have unsaved changes. Start a new template anyway?')) return;
        var defName = baseName + ' (' + BOOT.dept + ')';
        var customName = prompt('Enter a name for the new template:', defName);
        if (customName === null) return;
        customName = customName.trim() || defName;
        loadConfig(cfg, 0, customName);
        rebuildSelect(selectVal || 'preset:classic');
        toast('New template ready — click Save to store it!');
    }
    function applyDesignToCurrent(cfg, designName) {
        if (!confirm('Replace the current canvas elements with the "' + designName + '" design?')) return;
        var keepId = S.tplId, keepName = ($('tplName').value || S.tplName || designName);
        S.cfg = clone(cfg);
        ensureIds(S.cfg);
        S.tplId = keepId; S.tplName = keepName; S.sel = [];
        commit(); refreshAll();
        toast('Design "' + designName + '" applied');
    }
    function saveCurrentAsNewDesign() {
        var def = ($('tplName').value || 'My Custom Design').replace(/\s*\(my copy\)\s*/i, '').trim();
        var name = prompt('Enter a name to save this canvas in the Designs Gallery:', def);
        if (name === null) return;
        name = name.trim() || 'Custom Design';
        post({ action: 'save_design', name: name, config: JSON.stringify(S.cfg) }).then(function (r) {
            if (!r.ok) { alert(r.error || 'Could not save design'); return; }
            CUSTOM_DESIGNS.unshift(r.design);
            rebuildSelect();
            if ($('designsModalBackdrop').classList.contains('open')) renderDesignsGallery();
            toast('Saved "' + name + '" to Designs Gallery!');
        });
    }

    $('btnOpenDesigns').onclick = openDesignsGallery;
    $('leftBtnDesigns').onclick = openDesignsGallery;
    $('closeDesignsModal').onclick = closeDesignsGallery;
    $('designsModalBackdrop').addEventListener('click', function (e) { if (e.target === this) closeDesignsGallery(); });
    $('btnNewTpl').onclick = function () { openDesignsGallery(); };
    $('leftBtnNewTpl').onclick = function () {
        var p = BOOT.presets.blank || BOOT.presets.classic;
        startNewFromDesign(p.config, 'New Template', 'preset:blank');
    };
    $('leftBtnSaveDesign').onclick = saveCurrentAsNewDesign;
    $('modalBtnSaveCurrentDesign').onclick = saveCurrentAsNewDesign;

    /* ---------------- "live for students" panel ---------------- */
    function renderLive() {
        var t = TPLS.filter(function (x) { return x.id === S.activeId; })[0];
        var cfg = t ? t.config : BOOT.presets.classic.config;
        var name = t ? t.name : BOOT.presets.classic.name + ' (built-in default)';
        var holder = $('liveThumb');
        holder.innerHTML = '';
        var inner = document.createElement('div');
        holder.appendChild(inner);
        renderCertificate(inner, cfg, SAMPLE, {});
        inner.style.transformOrigin = '0 0';
        inner.style.transform = 'scale(' + (200 / CW) + ')';
        $('liveName').innerHTML = '<i class="fas fa-check-circle"></i>' + esc(name);
        $('liveNote').textContent = t
            ? 'This is what ' + BOOT.dept + ' students download right now.'
            : 'No custom template is live for ' + BOOT.dept + ' yet, so students get the built-in Classic design. Press "Use for certificates" to make one live.';
        var btn = $('liveOpen');
        btn.style.display = (t && S.tplId !== t.id) ? 'block' : 'none';
        btn.onclick = function () { if (!t) return; $('tplSelect').value = String(t.id); $('tplSelect').dispatchEvent(new Event('change')); };
    }

    /* ---------------- zoom ---------------- */
    function applyZoom() {
        var wrap = $('stageWrap');
        if (S.fit) S.zoom = Math.max(0.2, Math.min(2, Math.min((wrap.clientWidth - 48) / CW, (wrap.clientHeight - 48) / CH)));
        $('canvasBox').style.width = (CW * S.zoom) + 'px';
        $('canvasBox').style.height = (CH * S.zoom) + 'px';
        $('scaler').style.transform = 'scale(' + S.zoom + ')';
        $('zoomLbl').textContent = S.fit ? 'Fit ' + Math.round(S.zoom * 100) + '%' : Math.round(S.zoom * 100) + '%';
        renderOverlay();
    }

    /* ---------------- rendering ---------------- */
    function renderStage() {
        var st = $('stage');
        renderCertificate(st, S.cfg, SAMPLE, { designer: !S.preview });
        st.className = S.preview ? '' : 'designing';
        S.cfg.elements.forEach(function (e) {
            if (e.locked) { var n = nodeOf(e.id); if (n) n.style.pointerEvents = 'none'; }
        });
        var g = $('gridLayer');
        if (S.grid && !S.preview) {
            g.style.backgroundImage = 'linear-gradient(rgba(0,0,0,.09) 1px, transparent 1px), linear-gradient(90deg, rgba(0,0,0,.09) 1px, transparent 1px)';
            g.style.backgroundSize = S.gridSize + 'px ' + S.gridSize + 'px';
        } else g.style.backgroundImage = 'none';
    }
    function setBox(b, e) {
        b.style.left = e.x + 'px'; b.style.top = e.y + 'px'; b.style.width = e.w + 'px'; b.style.height = e.h + 'px';
        if (e.rotate) b.style.transform = 'rotate(' + e.rotate + 'deg)';
    }
    function bounds(els) {
        var x1 = Math.min.apply(null, els.map(function (e) { return e.x; }));
        var y1 = Math.min.apply(null, els.map(function (e) { return e.y; }));
        var x2 = Math.max.apply(null, els.map(function (e) { return e.x + e.w; }));
        var y2 = Math.max.apply(null, els.map(function (e) { return e.y + e.h; }));
        return { x: x1, y: y1, w: x2 - x1, h: y2 - y1 };
    }
    function renderOverlay() {
        var ov = $('overlay');
        ov.innerHTML = '';
        if (S.preview) return;
        var els = selEls();
        if (!els.length) return;
        var hs = Math.max(7, 10 / S.zoom);
        els.forEach(function (e) {
            var b = document.createElement('div');
            b.className = 'selbox';
            setBox(b, e);
            if (els.length === 1 && !e.locked) {
                var dirs = { nw: [0, 0], n: [50, 0], ne: [100, 0], e: [100, 50], se: [100, 100], s: [50, 100], sw: [0, 100], w: [0, 50] };
                var cur = { nw: 'nwse', se: 'nwse', ne: 'nesw', sw: 'nesw', n: 'ns', s: 'ns', e: 'ew', w: 'ew' };
                Object.keys(dirs).forEach(function (d) {
                    var h = document.createElement('div');
                    h.className = 'hnd';
                    h.style.width = hs + 'px'; h.style.height = hs + 'px';
                    h.style.left = 'calc(' + dirs[d][0] + '% - ' + (hs / 2) + 'px)';
                    h.style.top = 'calc(' + dirs[d][1] + '% - ' + (hs / 2) + 'px)';
                    h.style.cursor = cur[d] + '-resize';
                    h.addEventListener('mousedown', function (ev) { startResize(ev, d); });
                    b.appendChild(h);
                });
            }
            ov.appendChild(b);
        });
        if (els.length > 1) {
            var bb = bounds(els), g = document.createElement('div');
            g.className = 'groupbox';
            g.style.left = bb.x + 'px'; g.style.top = bb.y + 'px'; g.style.width = bb.w + 'px'; g.style.height = bb.h + 'px';
            ov.appendChild(g);
        }
    }
    function drawGuides(v, h) {
        clearGuides();
        var ov = $('overlay'), th = 1 / S.zoom;
        v.forEach(function (x) { var d = document.createElement('div'); d.className = 'guide'; d.style.left = x + 'px'; d.style.top = '0'; d.style.width = Math.max(1, th) + 'px'; d.style.height = CH + 'px'; ov.appendChild(d); });
        h.forEach(function (y) { var d = document.createElement('div'); d.className = 'guide'; d.style.top = y + 'px'; d.style.left = '0'; d.style.height = Math.max(1, th) + 'px'; d.style.width = CW + 'px'; ov.appendChild(d); });
    }
    function clearGuides() { var g = $('overlay').querySelectorAll('.guide'); for (var i = 0; i < g.length; i++) g[i].parentNode.removeChild(g[i]); }

    function typeIcon(e) { return e.type === 'text' ? 'fa-font' : e.type === 'shape' ? (e.shape === 'ellipse' ? 'fa-circle' : 'fa-square') : e.type === 'image' ? 'fa-image' : 'fa-signature'; }
    function layerLabel(e) {
        if (e.type === 'text') { var t = (e.text || '').replace(/\s+/g, ' ').trim(); return t ? (t.length > 24 ? t.slice(0, 24) + '…' : t) : '(empty text)'; }
        if (e.type === 'shape') return e.shape === 'ellipse' ? 'Circle / ellipse' : (e.h <= 6 || e.w <= 6 ? 'Line' : 'Rectangle');
        if (e.type === 'image') return 'Image';
        return e.source === 'hod' ? 'HOD signature' : 'Coordinator signature';
    }
    function renderLayers() {
        var h = '';
        for (var i = S.cfg.elements.length - 1; i >= 0; i--) {
            var e = S.cfg.elements[i];
            h += '<div class="layer' + (S.sel.indexOf(e.id) > -1 ? ' sel' : '') + (e.hidden ? ' off' : '') + '" data-id="' + e.id + '">' +
                '<i class="fas ' + typeIcon(e) + '" style="color:#8a93a6;width:14px;"></i><span class="lbl">' + esc(layerLabel(e)) + '</span>' +
                '<button data-lact="hide" title="Show / hide"><i class="fas ' + (e.hidden ? 'fa-eye-slash' : 'fa-eye') + '"></i></button>' +
                '<button data-lact="lock" title="Lock / unlock"><i class="fas ' + (e.locked ? 'fa-lock' : 'fa-lock-open') + '"></i></button>' +
                '<button data-lact="up" title="Bring forward"><i class="fas fa-chevron-up"></i></button>' +
                '<button data-lact="down" title="Send backward"><i class="fas fa-chevron-down"></i></button></div>';
        }
        $('layers').innerHTML = h || '<div class="hint">No elements yet.</div>';
    }

    /* ---------------- custom fonts ---------------- */
    function injectFontFaces() {
        var css = '';
        FONTS.forEach(function (f) { css += '@font-face{font-family:"' + f.name + '";src:url("' + f.file + '") format("' + f.format + '");font-display:swap;}\n'; });
        $('customFontStyle').textContent = css;
        CERT_CUSTOM.length = 0;
        FONTS.forEach(function (f) { CERT_CUSTOM.push(f.name); });
    }
    function renderFontList() {
        var h = '';
        FONTS.forEach(function (f) {
            h += '<div class="frow"><i class="fas fa-font" style="color:#8a93a6"></i><span style="font-family:\'' + esc(f.name) + '\',serif">' + esc(f.name) + '</span>' +
                 '<button data-fdel="' + f.id + '" title="Delete font"><i class="fas fa-trash-alt"></i></button></div>';
        });
        $('fontList').innerHTML = h || '<div class="hint" style="margin-bottom:6px">No custom fonts yet. Upload a TTF / OTF / WOFF / WOFF2 file and it appears in the Font list.</div>';
    }
    function fontSelect(val) {
        var inCustom = FONTS.some(function (f) { return f.name === val; }), inBuiltin = CERT_FONTS.indexOf(val) > -1, o = '';
        if (val && !inCustom && !inBuiltin) o += '<option value="' + esc(val) + '" selected>' + esc(val) + ' (missing)</option>';
        if (FONTS.length) o += '<optgroup label="My fonts">' + FONTS.map(function (f) { return '<option value="' + esc(f.name) + '"' + (f.name === val ? ' selected' : '') + '>' + esc(f.name) + '</option>'; }).join('') + '</optgroup>';
        o += '<optgroup label="Google fonts">' + CERT_FONTS.map(function (f) { return '<option value="' + esc(f) + '"' + (f === val ? ' selected' : '') + '>' + esc(f) + '</option>'; }).join('') + '</optgroup>';
        return '<label class="fl"><span>Font</span><select data-p="font" data-k="s">' + o + '</select></label>';
    }
    function pickFont() { $('fontIn').value = ''; $('fontIn').click(); }
    $('fontIn').addEventListener('change', function () {
        var f = this.files[0];
        if (!f) return;
        var ext = f.name.split('.').pop().toLowerCase();
        if (['ttf', 'otf', 'woff', 'woff2'].indexOf(ext) < 0) { alert('Only TTF, OTF, WOFF or WOFF2 font files are allowed.'); return; }
        var def = f.name.replace(/\.[^.]+$/, '').replace(/[^A-Za-z0-9 _-]/g, ' ').replace(/\s+/g, ' ').trim();
        var name = prompt('Name for this font (it will appear in the Font list):', def);
        if (name === null) return;
        toast('Uploading font…');
        post({ action: 'upload_font', name: name, file: f }).then(function (r) {
            if (!r.ok) { alert(r.error || 'Font upload failed'); return; }
            FONTS.push(r.font);
            FONTS.sort(function (a, b) { return a.name.localeCompare(b.name); });
            injectFontFaces(); renderFontList(); renderProps();
            certLoadFonts({ elements: [{ type: 'text', font: r.font.name, weight: '400' }] }).then(function () { renderStage(); renderOverlay(); });
            toast('Font added: ' + r.font.name);
        }).catch(function () { alert('Font upload failed'); });
    });
    function deleteFont(id) {
        var f = FONTS.filter(function (x) { return x.id === id; })[0];
        if (!f) return;
        var used = S.cfg.elements.filter(function (e) { return e.type === 'text' && e.font === f.name; }).length;
        var msg = 'Delete font "' + f.name + '"?' + (used ? '\n\n' + used + ' text item(s) in this template use it.' : '') + '\nAny saved template using it will show a default font until you choose another.';
        if (!confirm(msg)) return;
        post({ action: 'delete_font', id: id }).then(function (r) {
            if (!r.ok) { alert(r.error || 'Delete failed'); return; }
            FONTS = FONTS.filter(function (x) { return x.id !== id; });
            injectFontFaces(); renderFontList(); renderStage(); renderOverlay(); renderProps();
            toast('Font deleted');
        });
    }
    $('fontList').addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-fdel]');
        if (b) deleteFont(parseInt(b.getAttribute('data-fdel'), 10));
    });
    document.querySelector('[data-act-left="uploadFont"]').addEventListener('click', pickFont);

    /* ---------------- properties panel ---------------- */
    function fNum(label, p, val, step, min, max) { return '<label class="fl"><span>' + label + '</span><input type="number" data-p="' + p + '" data-k="n" value="' + (val === undefined || val === null ? '' : esc(val)) + '" step="' + (step || 1) + '"' + (min !== undefined ? ' min="' + min + '"' : '') + (max !== undefined ? ' max="' + max + '"' : '') + '></label>'; }
    function fColor(label, p, val) { return '<label class="fl"><span>' + label + '</span><input type="color" data-p="' + p + '" data-k="s" value="' + esc(/^#[0-9a-f]{6}$/i.test(val || '') ? val : '#000000') + '"></label>'; }
    function fSel(label, p, val, opts) { var o = ''; opts.forEach(function (x) { o += '<option value="' + esc(x[0]) + '"' + (String(val) === String(x[0]) ? ' selected' : '') + '>' + esc(x[1]) + '</option>'; }); return '<label class="fl"><span>' + label + '</span><select data-p="' + p + '" data-k="s">' + o + '</select></label>'; }
    function fChk(label, p, val) { return '<label class="fl"><span>' + label + '</span><input type="checkbox" data-p="' + p + '" data-k="b"' + (val ? ' checked' : '') + '></label>'; }
    function fRange(label, p, val, min, max, step) { return '<label class="fl"><span>' + label + '</span><input type="range" data-p="' + p + '" data-k="n" min="' + min + '" max="' + max + '" step="' + step + '" value="' + val + '"></label>'; }
    function btn(act, label, on, title, red) { return '<button class="sbtn' + (on ? ' on' : '') + (red ? ' red' : '') + '" data-act="' + act + '" title="' + esc(title || '') + '">' + label + '</button>'; }

    function alignTools(multi) {
        return '<div class="sec-title">Align ' + (multi ? 'to selection' : 'to page') + '</div>' +
            '<div class="btnrow">' + btn('al-left', '<i class="fas fa-align-left"></i>', 0, 'Align left') + btn('al-hc', '<i class="fas fa-align-center"></i>', 0, 'Center horizontally') + btn('al-right', '<i class="fas fa-align-right"></i>', 0, 'Align right') + '</div>' +
            '<div class="btnrow">' + btn('al-top', '<i class="fas fa-arrow-up"></i>', 0, 'Align top') + btn('al-vm', '<i class="fas fa-arrows-alt-v"></i>', 0, 'Center vertically') + btn('al-bottom', '<i class="fas fa-arrow-down"></i>', 0, 'Align bottom') + '</div>' +
            (multi ? '<div class="btnrow">' + btn('dist-h', 'Space ↔', 0, 'Distribute horizontally (3+)') + btn('dist-v', 'Space ↕', 0, 'Distribute vertically (3+)') + btn('same-w', 'Same W', 0, 'Same width as first') + btn('same-h', 'Same H', 0, 'Same height as first') + '</div>' : '');
    }

    function renderProps() {
        var box = $('props'), els = selEls();
        if (!els.length) { box.innerHTML = canvasPanel(); return; }
        var e = els[0], multi = els.length > 1;
        var sameType = els.every(function (x) { return x.type === e.type; });
        var title = e.type === 'text' ? 'Text' : e.type === 'shape' ? 'Shape' : e.type === 'image' ? 'Image' : 'Signature';
        var h = '<div class="sec-title">' + (multi ? els.length + ' items selected' : title) + '</div>';
        h += alignTools(multi);
        h += '<div class="sec-title">Position &amp; size</div><div class="grid2">' + fNum('X', 'x', Math.round(e.x)) + fNum('Y', 'y', Math.round(e.y)) + fNum('Width', 'w', Math.round(e.w), 1, 4) + fNum('Height', 'h', Math.round(e.h), 1, 1) + '</div>';
        h += fNum('Rotate °', 'rotate', e.rotate || 0, 1, -360, 360) + fRange('Opacity', 'opacity', e.opacity === undefined ? 1 : e.opacity, 0, 1, 0.05);

        if (sameType && e.type === 'text') {
            var ph = [['', 'Insert field…'], ['student_name', 'Student name'], ['event_name', 'Event name'], ['department', 'Department'], ['college', 'College'], ['course', 'Course / Year'], ['date', 'Date'], ['serial', 'Serial no.'], ['site_title', 'Event / site title'], ['hod_name', 'HOD name'], ['coordinator_name', 'Coordinator name']];
            var allSyms = [['', 'Insert symbol…'], ['__custom__', '✚ Type / paste custom symbol…']];
            CUSTOM_SYMS.forEach(function (s) { allSyms.push([s, s + ' (saved)']); });
            BUILTIN_SYMS.forEach(function (s) { allSyms.push([s, s]); });
            h += '<div class="sec-title">Text</div><textarea class="ptxt" id="p_text" rows="3" data-p="text" data-k="s">' + esc(e.text) + '</textarea>';
            h += fSel('Insert', '_ph', '', ph);
            h += fSel('Symbol', '_sym', '', allSyms);
            h += fontSelect(e.font) + '<div class="btnrow">' + btn('uploadFont', '<i class="fas fa-upload"></i> Upload your own font') + '</div>';
            h += fNum('Size (px)', 'size', e.size, 1, 6, 300) + fSel('Weight', 'weight', e.weight || '400', [['400', 'Normal'], ['700', 'Bold']]);
            h += fColor('Color', 'color', e.color) + fNum('Letter spacing', 'letterSpacing', e.letterSpacing || 0, 0.5, -5, 40) + fNum('Line height', 'lineHeight', e.lineHeight || 1.2, 0.05, 0.6, 4);
            h += '<div class="btnrow">' + btn('ta-left', '<i class="fas fa-align-left"></i>', e.align === 'left', 'Text left') + btn('ta-center', '<i class="fas fa-align-center"></i>', (e.align || 'center') === 'center', 'Text center') + btn('ta-right', '<i class="fas fa-align-right"></i>', e.align === 'right', 'Text right') + '</div>';
            h += '<div class="btnrow">' + btn('va-top', 'Top', e.valign === 'top', 'Vertical top') + btn('va-middle', 'Middle', (e.valign || 'middle') === 'middle', 'Vertical middle') + btn('va-bottom', 'Bottom', e.valign === 'bottom', 'Vertical bottom') + '</div>';
            h += fChk('Italic', 'italic', e.italic) + fChk('UPPERCASE', 'uppercase', e.uppercase) + fChk('Auto-shrink to fit box', 'autoFit', e.autoFit);
        }
        if (sameType && e.type === 'shape') {
            h += '<div class="sec-title">Shape</div>';
            h += fSel('Type', 'shape', e.shape || 'rect', [['rect', 'Rectangle'], ['ellipse', 'Circle / ellipse']]);
            h += fChk('Fill', 'fillOn', !!e.fill) + (e.fill ? fColor('Fill color', 'fill', e.fill) : '');
            if (e.fill) {
                h += fChk('Gradient', 'gradOn', !!e.fill2) + (e.fill2 ? fColor('Gradient to', 'fill2', e.fill2) + fNum('Angle °', 'gradAngle', e.gradAngle === undefined ? 90 : e.gradAngle, 5, 0, 360) : '');
            }
            h += fNum('Border width', 'borderWidth', e.borderWidth || 0, 1, 0, 60) + fColor('Border color', 'borderColor', e.borderColor) + fSel('Border style', 'borderStyle', e.borderStyle || 'solid', [['solid', 'Solid'], ['dashed', 'Dashed'], ['dotted', 'Dotted'], ['double', 'Double']]);
            if ((e.shape || 'rect') === 'rect') h += fNum('Corner radius', 'radius', e.radius || 0, 1, 0, 500);
        }
        if (sameType && (e.type === 'image' || e.type === 'sign')) {
            h += '<div class="sec-title">' + (e.type === 'image' ? 'Image' : 'Signature') + '</div>';
            h += fSel('Fit', 'fit', e.fit || 'contain', [['contain', 'Contain'], ['cover', 'Cover'], ['fill', 'Stretch']]);
            if (e.type === 'image') h += fNum('Corner radius', 'radius', e.radius || 0, 1, 0, 500) + '<div class="btnrow">' + btn('replaceImg', 'Replace image') + '</div>';
            else h += '<div class="hint">' + (e.source === 'hod' ? 'Uses the HOD signature saved in Dashboard → HOD Signature.' : 'Uses the coordinator signature uploaded for each event (Manage Events).') + '</div>';
        }
        h += '<div class="sec-title">Actions</div><div class="btnrow">' + btn('dup', '<i class="far fa-copy"></i> Duplicate') + btn('front', 'To front') + btn('back', 'To back') + btn('del', '<i class="fas fa-trash-alt"></i> Delete', 0, '', 1) + '</div>';
        box.innerHTML = h;
    }

    function canvasPanel() {
        var c = S.cfg.canvas, h = '<div class="sec-title">Page background</div>';
        h += fColor('Color', 'c.bg', c.bg || '#ffffff');
        h += fChk('Gradient', 'c.gradOn', !!c.bg2);
        if (c.bg2) h += fColor('Gradient to', 'c.bg2', c.bg2) + fNum('Angle °', 'c.gradAngle', c.gradAngle === undefined ? 90 : c.gradAngle, 5, 0, 360);
        h += '<div class="sec-title">Background image</div>';
        h += '<div class="btnrow">' + btn('bgUpload', c.bgImage ? 'Change image' : 'Upload image') + (c.bgImage ? btn('bgRemove', 'Remove', 0, '', 1) : '') + '</div>';
        if (c.bgImage) h += fRange('Image opacity', 'c.bgImageOpacity', c.bgImageOpacity === undefined || c.bgImageOpacity === '' ? 1 : c.bgImageOpacity, 0, 1, 0.05);
        h += '<div class="sec-title">Template Import / Export &amp; Designs</div>';
        h += '<div class="btnrow">' + btn('openGallery', '<i class="fas fa-palette"></i> Designs Gallery') + btn('saveAsDesign', '<i class="fas fa-star"></i> Save as Design') + '</div>';
        h += '<div class="btnrow">' + btn('openIO', '<i class="fas fa-exchange-alt"></i> Import / Export / Edit JSON') + '</div>';
        h += '<div class="btnrow">' + btn('exportJsonQuick', '<i class="fas fa-download"></i> Export .json') + btn('exportPngQuick', '<i class="fas fa-image"></i> Export .png') + '</div>';
        h += '<div class="hint mt-2">Page size is 960 × 680 px (A4 landscape). Click any item on the page to edit it. Use a transparent PNG for logos and signatures.</div>';
        h += '<div class="sec-title">Fields you can use inside any text</div><div class="hint">{{student_name}} {{college}} {{course}} {{event_name}} {{department}} {{date}} {{serial}} {{site_title}} {{hod_name}} {{coordinator_name}}</div>';
        return h;
    }

    function applyProp(p, v) {
        if (p.indexOf('c.') === 0) {
            var key = p.slice(2), c = S.cfg.canvas;
            if (key === 'gradOn') c.bg2 = v ? (c.bg2 || '#dddddd') : '';
            else c[key] = v;
            return;
        }
        selEls().forEach(function (e) {
            if (p === 'fillOn') e.fill = v ? (e.fill || '#cccccc') : '';
            else if (p === 'gradOn') e.fill2 = v ? (e.fill2 || '#ffffff') : '';
            else e[p] = v;
        });
    }
    var REBUILD = { fillOn: 1, gradOn: 1, 'c.gradOn': 1, shape: 1 };
    $('props').addEventListener('input', function (ev) {
        var t = ev.target, p = t.getAttribute('data-p');
        if (!p || p === '_ph' || p === '_sym') return;
        var k = t.getAttribute('data-k'), v;
        if (k === 'n') { v = parseFloat(t.value); if (isNaN(v)) return; }
        else if (k === 'b') v = t.checked;
        else v = t.value;
        applyProp(p, v);
        renderStage(); renderOverlay(); renderLayers();
    });
    $('props').addEventListener('change', function (ev) {
        var t = ev.target, p = t.getAttribute('data-p');
        if (!p) return;
        if (p === '_ph') {
            if (!t.value) return;
            var ta = $('p_text'), ins = '{{' + t.value + '}}';
            var pos = ta.selectionStart === undefined ? ta.value.length : ta.selectionStart;
            ta.value = ta.value.slice(0, pos) + ins + ta.value.slice(pos);
            t.value = '';
            applyProp('text', ta.value);
            renderStage(); renderOverlay(); renderLayers(); commit();
            return;
        }
        if (p === '_sym') {
            if (!t.value) return;
            var symVal = t.value;
            t.value = '';
            if (symVal === '__custom__') {
                var raw = prompt('Enter or paste any symbol, emoji, or Unicode code (e.g. U+2605):');
                symVal = parseSymInput(raw);
                if (!symVal) return;
            }
            var ta2 = $('p_text');
            var pos2 = ta2.selectionStart === undefined ? ta2.value.length : ta2.selectionStart;
            ta2.value = ta2.value.slice(0, pos2) + symVal + ta2.value.slice(pos2);
            applyProp('text', ta2.value);
            renderStage(); renderOverlay(); renderLayers(); commit();
            return;
        }
        commit();
        if (REBUILD[p]) renderProps();
    });

    /* ---------------- panel buttons ---------------- */
    $('props').addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-act]');
        if (!b) return;
        var a = b.getAttribute('data-act');
        if (a === 'openGallery') return openDesignsGallery();
        if (a === 'saveAsDesign') return saveCurrentAsNewDesign();
        if (a === 'openIO') return openIOModal();
        if (a === 'exportJsonQuick') return exportTemplateJson();
        if (a === 'exportPngQuick') return exportTemplatePng();
        if (a.indexOf('al-') === 0) return alignSel(a.slice(3));
        if (a === 'dist-h') return distribute('h');
        if (a === 'dist-v') return distribute('v');
        if (a === 'same-w' || a === 'same-h') { var els = selEls(); els.forEach(function (e) { if (a === 'same-w') e.w = els[0].w; else e.h = els[0].h; }); commit(); refreshAll(); return; }
        if (a.indexOf('ta-') === 0) { applyProp('align', a.slice(3)); commit(); refreshAll(); return; }
        if (a.indexOf('va-') === 0) { applyProp('valign', a.slice(3)); commit(); refreshAll(); return; }
        if (a === 'uploadFont') return pickFont();
        if (a === 'dup') return dupSel();
        if (a === 'del') return delSel();
        if (a === 'front') return reorderSel('front');
        if (a === 'back') return reorderSel('back');
        if (a === 'replaceImg') return pickImage(function (url) { selEls().forEach(function (e) { e.src = url; }); commit(); refreshAll(); });
        if (a === 'bgUpload') return pickImage(function (url) { S.cfg.canvas.bgImage = url; commit(); refreshAll(); });
        if (a === 'bgRemove') { S.cfg.canvas.bgImage = ''; commit(); refreshAll(); }
    });

    function pickImage(cb) { fileCb = cb; $('fileIn').value = ''; $('fileIn').click(); }
    $('fileIn').addEventListener('change', function () {
        var f = this.files[0];
        if (!f || !fileCb) return;
        if (f.type !== 'image/png' && !/\.png$/i.test(f.name)) { alert('Only PNG images are allowed.'); fileCb = null; return; }
        var cb = fileCb; fileCb = null;
        toast('Preparing image…');
        prepImage(f, 2400).then(function (file) {
            if (BOOT.limit && file.size > BOOT.limit) { alert('This image is ' + fmtMB(file.size) + ' but this server accepts at most ' + fmtMB(BOOT.limit) + '. Please use a smaller PNG.'); return; }
            toast('Uploading…');
            return post({ action: 'upload', file: file }).then(function (r) {
                if (r.ok) { if (file !== f) toast('Image optimised: ' + fmtMB(f.size) + ' \u2192 ' + Math.max(1, Math.round(file.size / 1024)) + ' KB'); cb(r.url); }
                else alert(r.error || 'Upload failed');
            });
        }, function (msg) { alert(msg); }).catch(function () { alert('Upload failed. Check your connection and try again.'); });
    });

    /* ---------------- element operations ---------------- */
    function addEl(el) {
        el.id = uid();
        S.cfg.elements.push(el);
        S.sel = [el.id];
        commit(); refreshAll();
    }
    function newText(text, o) {
        var e = { type: 'text', text: text, x: 0, y: 0, w: 300, h: 50, font: 'Poppins', size: 24, color: '#222222', weight: '400', italic: false, align: 'center', valign: 'middle', letterSpacing: 0, lineHeight: 1.2, uppercase: false, autoFit: false, rotate: 0, opacity: 1 };
        for (var k in (o || {})) e[k] = o[k];
        e.x = Math.round((CW - e.w) / 2); e.y = Math.round((CH - e.h) / 2);
        return e;
    }
    function newShape(shape, w, h, fill) {
        return { type: 'shape', shape: shape, x: Math.round((CW - w) / 2), y: Math.round((CH - h) / 2), w: w, h: h, fill: fill, fill2: '', gradAngle: 90, borderWidth: 0, borderColor: '#000000', borderStyle: 'solid', radius: 0, rotate: 0, opacity: 1 };
    }
    document.querySelectorAll('[data-add]').forEach(function (b) {
        b.addEventListener('click', function () {
            var a = b.getAttribute('data-add');
            if (a === 'text') addEl(newText('Your text here'));
            else if (a.indexOf('ph:') === 0) { var k = a.slice(3); addEl(newText('{{' + k + '}}', { w: 600, h: 60, size: 32, autoFit: true })); }
            else if (a === 'rect') addEl(newShape('rect', 200, 120, '#c9a24b'));
            else if (a === 'ellipse') addEl(newShape('ellipse', 140, 140, '#c9a24b'));
            else if (a === 'line') addEl(newShape('rect', 300, 2, '#222222'));
            else if (a === 'image') pickImage(function (url) { addEl({ type: 'image', src: url, x: 400, y: 240, w: 160, h: 160, fit: 'contain', radius: 0, rotate: 0, opacity: 1 }); });
            else if (a.indexOf('sign:') === 0) addEl({ type: 'sign', source: a.slice(5), x: 380, y: 480, w: 200, h: 55, fit: 'contain', rotate: 0, opacity: 1 });
        });
    });

    /* ---------------- symbol events ---------------- */
    $('builtinSymGrid').addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-sym]');
        if (b) addSymbolToCanvas(b.getAttribute('data-sym'));
    });
    $('customSymGrid').addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-sym]');
        if (b) addSymbolToCanvas(b.getAttribute('data-sym'));
    });
    $('customSymGrid').addEventListener('contextmenu', function (ev) {
        var b = ev.target.closest('[data-cidx]');
        if (!b) return;
        ev.preventDefault();
        var idx = parseInt(b.getAttribute('data-cidx'), 10);
        if (!isNaN(idx) && idx >= 0 && idx < CUSTOM_SYMS.length) {
            var rem = CUSTOM_SYMS.splice(idx, 1)[0];
            saveCustomSyms(); renderSymGrids(); renderProps();
            toast('Removed saved symbol: ' + rem);
        }
    });
    $('btnAddCustomSym').addEventListener('click', function () {
        var sym = parseSymInput($('customSymIn').value);
        if (!sym) { toast('Type or paste a symbol first'); return; }
        addSymbolToCanvas(sym);
        $('customSymIn').value = '';
    });
    $('btnSaveCustomSym').addEventListener('click', function () {
        var sym = parseSymInput($('customSymIn').value);
        if (!sym) { toast('Type or paste a symbol to save'); return; }
        if (CUSTOM_SYMS.indexOf(sym) < 0) {
            CUSTOM_SYMS.push(sym);
            saveCustomSyms(); renderSymGrids(); renderProps();
        }
        $('customSymIn').value = '';
        toast('Saved to My Symbols: ' + sym);
    });
    $('customSymIn').addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); $('btnAddCustomSym').click(); }
    });

    function dupSel() {
        var els = selEls(); if (!els.length) return;
        var ids = [];
        els.forEach(function (e) { var c = clone(e); c.id = uid(); c.x += 20; c.y += 20; S.cfg.elements.push(c); ids.push(c.id); });
        S.sel = ids; commit(); refreshAll();
    }
    function delSel() {
        if (!S.sel.length) return;
        S.cfg.elements = S.cfg.elements.filter(function (e) { return S.sel.indexOf(e.id) < 0; });
        S.sel = []; commit(); refreshAll();
    }
    function reorderSel(where) {
        var els = selEls(), rest = S.cfg.elements.filter(function (e) { return S.sel.indexOf(e.id) < 0; });
        S.cfg.elements = where === 'front' ? rest.concat(els) : els.concat(rest);
        commit(); refreshAll();
    }
    function moveLayer(id, dir) {
        var a = S.cfg.elements, i = a.findIndex(function (e) { return e.id === id; }), j = dir === 'up' ? i + 1 : i - 1;
        if (i < 0 || j < 0 || j >= a.length) return;
        var t = a[i]; a[i] = a[j]; a[j] = t;
        commit(); refreshAll();
    }
    function alignSel(kind) {
        var els = selEls().filter(function (e) { return !e.locked; });
        if (!els.length) return;
        var b = els.length === 1 ? { x: 0, y: 0, w: CW, h: CH } : bounds(els);
        els.forEach(function (e) {
            if (kind === 'left') e.x = b.x; else if (kind === 'hc') e.x = b.x + (b.w - e.w) / 2; else if (kind === 'right') e.x = b.x + b.w - e.w;
            else if (kind === 'top') e.y = b.y; else if (kind === 'vm') e.y = b.y + (b.h - e.h) / 2; else if (kind === 'bottom') e.y = b.y + b.h - e.h;
            e.x = Math.round(e.x); e.y = Math.round(e.y);
        });
        commit(); refreshAll();
    }
    function distribute(axis) {
        var els = selEls().filter(function (e) { return !e.locked; });
        if (els.length < 3) { toast('Select 3 or more items to distribute'); return; }
        if (axis === 'h') {
            els.sort(function (a, b) { return a.x - b.x; });
            var f = els[0], l = els[els.length - 1], total = (l.x + l.w) - f.x, sum = els.reduce(function (s, e) { return s + e.w; }, 0), gap = (total - sum) / (els.length - 1), cx = f.x;
            els.forEach(function (e) { e.x = Math.round(cx); cx += e.w + gap; });
        } else {
            els.sort(function (a, b) { return a.y - b.y; });
            var f2 = els[0], l2 = els[els.length - 1], total2 = (l2.y + l2.h) - f2.y, sum2 = els.reduce(function (s, e) { return s + e.h; }, 0), gap2 = (total2 - sum2) / (els.length - 1), cy = f2.y;
            els.forEach(function (e) { e.y = Math.round(cy); cy += e.h + gap2; });
        }
        commit(); refreshAll();
    }

    /* ---------------- layers panel clicks ---------------- */
    $('layers').addEventListener('click', function (ev) {
        var row = ev.target.closest('.layer');
        if (!row) return;
        var id = row.getAttribute('data-id'), b = ev.target.closest('[data-lact]');
        if (b) {
            var act = b.getAttribute('data-lact'), e = getEl(id);
            if (act === 'hide') { e.hidden = !e.hidden; commit(); refreshAll(); }
            else if (act === 'lock') { e.locked = !e.locked; commit(); refreshAll(); }
            else moveLayer(id, act);
            return;
        }
        if (ev.shiftKey) { var i = S.sel.indexOf(id); if (i > -1) S.sel.splice(i, 1); else S.sel.push(id); } else S.sel = [id];
        renderOverlay(); renderLayers(); renderProps();
    });

    /* ---------------- mouse: select / move / resize ---------------- */
    function toCanvas(e) {
        var r = $('canvasBox').getBoundingClientRect();
        return { x: (e.clientX - r.left) / S.zoom, y: (e.clientY - r.top) / S.zoom };
    }
    $('stage').addEventListener('mousedown', function (e) {
        if (S.preview) return;
        var n = e.target.closest('.cert-el');
        if (document.activeElement && document.activeElement !== document.body) document.activeElement.blur();
        if (!n) {
            if (!e.shiftKey && S.sel.length) { S.sel = []; renderOverlay(); renderLayers(); renderProps(); }
            return;
        }
        var id = n.getAttribute('data-eid');
        if (e.shiftKey) { var i = S.sel.indexOf(id); if (i > -1) S.sel.splice(i, 1); else S.sel.push(id); }
        else if (S.sel.indexOf(id) < 0) S.sel = [id];
        renderOverlay(); renderLayers(); renderProps();
        startDrag(e);
        e.preventDefault();
    });
    $('stage').addEventListener('dblclick', function (e) {
        if (S.preview || !e.target.closest('.cert-el')) return;
        var t = $('p_text');
        if (t) { t.focus(); t.select(); }
    });
    function startDrag(e) {
        var m = toCanvas(e), els = selEls().filter(function (x) { return !x.locked; });
        if (!els.length) return;
        drag = { mode: 'move', sx: m.x, sy: m.y, moved: false, orig: els.map(function (x) { return { id: x.id, x: x.x, y: x.y, w: x.w, h: x.h }; }) };
    }
    function startResize(e, dir) {
        e.stopPropagation(); e.preventDefault();
        var el = selEls()[0], m = toCanvas(e);
        drag = { mode: 'resize', dir: dir, sx: m.x, sy: m.y, moved: false, id: el.id, o: { x: el.x, y: el.y, w: el.w, h: el.h } };
    }
    function snapBox(box, ex) {
        var res = { dx: 0, dy: 0, v: [], h: [] };
        if (!S.snap && !S.grid) return res;
        var th = 6, xs = [0, CW / 2, CW], ys = [0, CH / 2, CH];
        if (S.snap) S.cfg.elements.forEach(function (e) {
            if (ex.indexOf(e.id) > -1 || e.hidden) return;
            xs.push(e.x, e.x + e.w / 2, e.x + e.w); ys.push(e.y, e.y + e.h / 2, e.y + e.h);
        });
        var bx = [box.x, box.x + box.w / 2, box.x + box.w], by = [box.y, box.y + box.h / 2, box.y + box.h], bestx = null, besty = null;
        if (S.snap) {
            bx.forEach(function (b) { xs.forEach(function (t) { var d = t - b; if (Math.abs(d) <= th && (bestx === null || Math.abs(d) < Math.abs(bestx.d))) bestx = { d: d, t: t }; }); });
            by.forEach(function (b) { ys.forEach(function (t) { var d = t - b; if (Math.abs(d) <= th && (besty === null || Math.abs(d) < Math.abs(besty.d))) besty = { d: d, t: t }; }); });
        }
        if (bestx) { res.dx = bestx.d; res.v.push(bestx.t); } else if (S.grid) res.dx = Math.round(box.x / S.gridSize) * S.gridSize - box.x;
        if (besty) { res.dy = besty.d; res.h.push(besty.t); } else if (S.grid) res.dy = Math.round(box.y / S.gridSize) * S.gridSize - box.y;
        return res;
    }
    function doMove(dx, dy) {
        var o = drag.orig;
        var minx = Math.min.apply(null, o.map(function (a) { return a.x; })), miny = Math.min.apply(null, o.map(function (a) { return a.y; }));
        var maxx = Math.max.apply(null, o.map(function (a) { return a.x + a.w; })), maxy = Math.max.apply(null, o.map(function (a) { return a.y + a.h; }));
        var sn = snapBox({ x: minx + dx, y: miny + dy, w: maxx - minx, h: maxy - miny }, o.map(function (a) { return a.id; }));
        dx += sn.dx; dy += sn.dy;
        o.forEach(function (a) {
            var el = getEl(a.id), n = nodeOf(a.id);
            el.x = Math.round(a.x + dx); el.y = Math.round(a.y + dy);
            if (n) { n.style.left = el.x + 'px'; n.style.top = el.y + 'px'; }
        });
        renderOverlay(); drawGuides(sn.v, sn.h);
    }
    function doResize(dx, dy, shift) {
        var o = drag.o, d = drag.dir, x = o.x, y = o.y, w = o.w, h = o.h;
        if (d.indexOf('e') > -1) w = o.w + dx;
        if (d.indexOf('s') > -1) h = o.h + dy;
        if (d.indexOf('w') > -1) { w = o.w - dx; x = o.x + dx; }
        if (d.indexOf('n') > -1) { h = o.h - dy; y = o.y + dy; }
        if (shift && d.length === 2) {
            var r = o.w / o.h, nw = Math.max(w, h * r);
            w = nw; h = nw / r;
            if (d.indexOf('w') > -1) x = o.x + o.w - w;
            if (d.indexOf('n') > -1) y = o.y + o.h - h;
        }
        if (S.grid) {
            var g = S.gridSize;
            if (d.indexOf('e') > -1) w = Math.round((x + w) / g) * g - x;
            if (d.indexOf('s') > -1) h = Math.round((y + h) / g) * g - y;
            if (d.indexOf('w') > -1) { var nx = Math.round(x / g) * g; w += x - nx; x = nx; }
            if (d.indexOf('n') > -1) { var ny = Math.round(y / g) * g; h += y - ny; y = ny; }
        }
        if (w < 8) { if (d.indexOf('w') > -1) x -= (8 - w); w = 8; }
        if (h < 8) { if (d.indexOf('n') > -1) y -= (8 - h); h = 8; }
        var el = getEl(drag.id), n = nodeOf(drag.id);
        el.x = Math.round(x); el.y = Math.round(y); el.w = Math.round(w); el.h = Math.round(h);
        if (n) { n.style.left = el.x + 'px'; n.style.top = el.y + 'px'; n.style.width = el.w + 'px'; n.style.height = el.h + 'px'; }
        renderOverlay();
    }
    document.addEventListener('mousemove', function (e) {
        if (!drag) return;
        var m = toCanvas(e), dx = m.x - drag.sx, dy = m.y - drag.sy;
        if (!drag.moved && Math.abs(dx) + Math.abs(dy) < 3) return;
        drag.moved = true;
        if (drag.mode === 'move') doMove(dx, dy); else doResize(dx, dy, e.shiftKey);
    });
    document.addEventListener('mouseup', function () {
        if (!drag) return;
        var d = drag; drag = null; clearGuides();
        if (d.moved) { commit(); renderStage(); renderOverlay(); renderProps(); }
    });

    /* ---------------- keyboard ---------------- */
    document.addEventListener('keydown', function (e) {
        var tag = (e.target.tagName || '').toLowerCase(), typing = (tag === 'input' || tag === 'textarea' || tag === 'select');
        var ctrl = e.ctrlKey || e.metaKey, key = (e.key || '').toLowerCase();
        if (ctrl && key === 's') { e.preventDefault(); saveTpl(false); return; }
        if (typing) return;
        if (ctrl && key === 'z') { e.preventDefault(); if (e.shiftKey) redo(); else undo(); return; }
        if (ctrl && key === 'y') { e.preventDefault(); redo(); return; }
        if (ctrl && key === 'd') { e.preventDefault(); dupSel(); return; }
        if (ctrl && key === 'a') { e.preventDefault(); S.sel = S.cfg.elements.filter(function (x) { return !x.hidden; }).map(function (x) { return x.id; }); renderOverlay(); renderLayers(); renderProps(); return; }
        if (key === 'delete' || key === 'backspace') { if (S.sel.length) { e.preventDefault(); delSel(); } return; }
        var step = e.shiftKey ? 10 : 1, mv = null;
        if (e.key === 'ArrowLeft') mv = [-step, 0]; else if (e.key === 'ArrowRight') mv = [step, 0];
        else if (e.key === 'ArrowUp') mv = [0, -step]; else if (e.key === 'ArrowDown') mv = [0, step];
        if (mv && S.sel.length) {
            e.preventDefault();
            selEls().forEach(function (el) { if (!el.locked) { el.x += mv[0]; el.y += mv[1]; } });
            renderStage(); renderOverlay(); renderProps(); commitSoon();
        }
    });

    /* ---------------- toolbar ---------------- */
    function refreshAll() { renderStage(); renderOverlay(); renderLayers(); renderProps(); }

    $('btnUndo').onclick = undo;
    $('btnRedo').onclick = redo;
    $('zIn').onclick = function () { S.fit = false; S.zoom = Math.min(2, S.zoom + 0.1); applyZoom(); };
    $('zOut').onclick = function () { S.fit = false; S.zoom = Math.max(0.2, S.zoom - 0.1); applyZoom(); };
    $('zFit').onclick = function () { S.fit = true; applyZoom(); };
    $('btnSnap').onclick = function () { S.snap = !S.snap; this.classList.toggle('on', S.snap); };
    $('btnGrid').onclick = function () { S.grid = !S.grid; this.classList.toggle('on', S.grid); renderStage(); };
    $('btnPreview').onclick = function () {
        S.preview = !S.preview;
        this.classList.toggle('on', S.preview);
        this.innerHTML = S.preview ? '<i class="fas fa-edit me-1"></i> Back to edit' : '<i class="fas fa-eye me-1"></i> Preview';
        renderStage(); renderOverlay();
    };
    $('tplName').addEventListener('input', function () { S.dirty = true; updateStatus(); });

    $('tplSelect').addEventListener('change', function () {
        var v = this.value;
        if (S.dirty && !confirm('You have unsaved changes. Discard them and switch template?')) { this.value = S.tplId > 0 ? String(S.tplId) : this.value; return; }
        if (v.indexOf('preset:') === 0) {
            var p = BOOT.presets[v.slice(7)];
            if (p) { loadConfig(p.config, 0, p.name + ' (' + BOOT.dept + ')'); toast('Design loaded — edit and click Save'); }
        } else if (v.indexOf('cdesign:') === 0) {
            var cid = parseInt(v.slice(8), 10);
            var cd = CUSTOM_DESIGNS.filter(function (x) { return x.id === cid; })[0];
            if (cd) { loadConfig(cd.config, 0, cd.name + ' (' + BOOT.dept + ')'); toast('Custom design loaded — edit and click Save'); }
        } else {
            var t = TPLS.filter(function (x) { return String(x.id) === v; })[0];
            if (t) loadConfig(t.config, t.id, t.name);
        }
        updateStatus(); renderLive();
    });

    function saveTpl(asCopy) {
        var name = ($('tplName').value || '').trim();
        if (!name) { name = 'Untitled Template'; $('tplName').value = name; }
        var id = asCopy ? 0 : S.tplId;
        if (asCopy && name === S.tplName) { name += ' (copy)'; $('tplName').value = name; }
        return post({ action: 'save', id: id, name: name, config: JSON.stringify(S.cfg) }).then(function (r) {
            if (!r.ok) { alert(r.error || 'Save failed'); return r; }
            S.tplId = r.id; S.tplName = name;
            var found = TPLS.filter(function (t) { return t.id === r.id; })[0];
            if (found) { found.name = name; found.config = clone(S.cfg); } else TPLS.push({ id: r.id, name: name, config: clone(S.cfg) });
            S.dirty = false;
            rebuildSelect(String(r.id)); updateStatus(); renderLive(); toast('Saved');
            return r;
        }).catch(function () { alert('Save failed. Check your connection.'); return { ok: false }; });
    }
    $('btnSave').onclick = function () { saveTpl(false); };
    $('btnSaveCopy').onclick = function () { saveTpl(true); };
    $('btnActivate').onclick = function () {
        var go = function () {
            post({ action: 'activate', id: S.tplId }).then(function (r) {
                if (r.ok) { S.activeId = S.tplId; rebuildSelect(String(S.tplId)); updateStatus(); renderLive(); toast(BOOT.dept + ' students will now get this certificate design'); }
                else alert(r.error || 'Could not activate');
            });
        };
        if (S.tplId === 0 || S.dirty) saveTpl(false).then(function (r) { if (r && r.ok) go(); }); else go();
    };
    $('btnDelete').onclick = function () {
        if (S.tplId === 0) { toast('This template is not saved yet'); return; }
        if (!confirm('Delete template "' + S.tplName + '"? This cannot be undone.')) return;
        var id = S.tplId;
        post({ action: 'delete', id: id }).then(function (r) {
            if (!r.ok) { alert(r.error || 'Delete failed'); return; }
            TPLS = TPLS.filter(function (t) { return t.id !== id; });
            if (S.activeId === id) S.activeId = 0;
            if (TPLS.length) { loadConfig(TPLS[0].config, TPLS[0].id, TPLS[0].name); rebuildSelect(String(TPLS[0].id)); }
            else { var p = BOOT.presets.classic; loadConfig(p.config, 0, p.name + ' (my copy)'); rebuildSelect('preset:classic'); }
            updateStatus(); renderLive(); toast('Template deleted');
        });
    };

    window.addEventListener('beforeunload', function (e) { if (S.dirty) { e.preventDefault(); e.returnValue = ''; } });
    window.addEventListener('resize', function () { if (S.fit) applyZoom(); });

    /* ---------------- boot ---------------- */
    var reqTpl = BOOT.requestedTplId ? TPLS.filter(function (t) { return t.id === BOOT.requestedTplId; })[0] : null;
    var startTpl = BOOT.startNew ? null : (reqTpl || TPLS.filter(function (t) { return t.id === S.activeId; })[0] || TPLS[0]);
    renderSymGrids();
    renderFontList();
    certLoadFonts({ elements: [] });
    if (startTpl) { rebuildSelect(String(startTpl.id)); loadConfig(startTpl.config, startTpl.id, startTpl.name); }
    else { var p0 = BOOT.presets.classic; rebuildSelect('preset:classic'); loadConfig(p0.config, 0, 'New Template (' + BOOT.dept + ')'); }
    applyZoom(); renderLive();
    if (BOOT.startNew) { setTimeout(openDesignsGallery, 250); }
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { renderStage(); renderOverlay(); renderLive(); });
    var allFonts = { elements: [] };
    CERT_FONTS.forEach(function (f) { allFonts.elements.push({ type: 'text', font: f, weight: '400' }); });
    FONTS.forEach(function (f) { allFonts.elements.push({ type: 'text', font: f.name, weight: '400' }); });
    certLoadFonts(allFonts).then(function () { renderStage(); renderOverlay(); renderLive(); });
})();
</script>
</body>
</html>