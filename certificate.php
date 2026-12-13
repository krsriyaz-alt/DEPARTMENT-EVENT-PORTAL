<?php
include 'db_connect.php';
include 'cert_lib.php';

$serial = isset($_GET['serial']) ? trim($_GET['serial']) : '';
$whatsapp = isset($_GET['whatsapp']) ? trim($_GET['whatsapp']) : '';
$event_name = isset($_GET['event']) ? trim($_GET['event']) : '';

$error = '';
$student = null;
$event_row = null;
$dept_row = null;

// ---------- 1. verify the student + that attendance was marked for this event ----------
if ($serial === '' || $whatsapp === '' || $event_name === '') {
    $error = "Missing details. Please open this page from your Track Status link.";
} else {
    $stmt = $conn->prepare("SELECT * FROM registrations WHERE serial_number=? AND whatsapp=?");
    $stmt->bind_param("ss", $serial, $whatsapp);
    $stmt->execute();
    $res = $stmt->get_result();

    if (!$res || $res->num_rows == 0) {
        $error = "Registration not found.";
    } else {
        $student = $res->fetch_assoc();
        $attended_arr = array_filter(array_map('trim', explode(',', $student['attended_events'] ?? '')));
        $all_ev = array_filter(array_merge(explode(',', $student['tech_events']), explode(',', $student['non_tech_events'])));
        $all_ev = array_map('trim', $all_ev);

        if (!in_array($event_name, $all_ev)) {
            $error = "You are not registered for this event.";
        } else {
            // two-step validation: the certificate unlocks only after the 2nd validation (completion)
            if (!file_exists(__DIR__ . '/validation_lib.php')) { die('validation_lib.php is missing. Upload it next to certificate.php.'); }
            require_once __DIR__ . '/validation_lib.php';
            vl_boot($conn);
            $vmap = vl_map($student, vl_log_one($conn, $student['serial_number']));
            $vi = $vmap[$event_name] ?? null;
            if ($vi === null || $vi['v1'] === null) {
                $error = "Attendance has not been marked for this event yet. The certificate unlocks after both validations (check-in and completion).";
            } elseif ($vi['v2'] === null) {
                $error = "Your check-in is recorded. The certificate unlocks after the 2nd validation (completion) at the end of the event.";
            }
        }
    }
}

// ---------- 2. event + department details ----------
if ($error === '') {
    $safe_event = $conn->real_escape_string($event_name);
    $ev_res = $conn->query("SELECT * FROM event_details WHERE event_name='$safe_event' LIMIT 1");
    if ($ev_res && $ev_res->num_rows > 0) {
        $event_row = $ev_res->fetch_assoc();
        $safe_dept = $conn->real_escape_string(trim($event_row['department']));
        $dept_res = $conn->query("SELECT * FROM dept_users WHERE LOWER(TRIM(department_name))=LOWER(TRIM('$safe_dept'))");
        if ($dept_res && $dept_res->num_rows > 0) {
            $dept_row = $dept_res->fetch_assoc();
        }
    } else {
        $error = "Event details not found.";
    }
}

// ---------- 3. which template? (department's active template, else built-in Classic) ----------
$tpl_config = null;
if ($error === '' && $dept_row) {
    $tid = (int)($dept_row['cert_template_id'] ?? 0);
    if ($tid > 0) {
        $dn = trim($dept_row['department_name']);
        $tq = $conn->prepare("SELECT config FROM certificate_templates WHERE id=? AND LOWER(TRIM(department))=LOWER(TRIM(?))");
        if ($tq) {
            $tq->bind_param("is", $tid, $dn);
            $tq->execute();
            $tr = $tq->get_result();
            if ($tr && $tr->num_rows > 0) {
                $decoded = json_decode($tr->fetch_assoc()['config'], true);
                if (is_array($decoded) && isset($decoded['elements']) && is_array($decoded['elements'])) $tpl_config = $decoded;
            }
        }
    }
}
if (!$tpl_config) { $p = cert_presets(); $tpl_config = $p['classic']['config']; }

// ---------- 3b. the department's uploaded fonts (safe even if the table does not exist yet) ----------
$custom_fonts = [];
if ($error === '' && $dept_row) {
    try {
        $dn2 = trim($dept_row['department_name']);
        $fq = $conn->prepare("SELECT name, file, format FROM certificate_fonts WHERE LOWER(TRIM(department))=LOWER(TRIM(?))");
        if ($fq) {
            $fq->bind_param("s", $dn2);
            $fq->execute();
            $fr = $fq->get_result();
            while ($fr && ($frow = $fr->fetch_assoc())) { $custom_fonts[] = $frow; }
        }
    } catch (Throwable $e) { $custom_fonts = []; }
}

// ---------- 4. data merged into the template ----------
$site_title_raw = "Igorionz'2K25";
$settings_q = $conn->query("SELECT site_title FROM site_settings LIMIT 1");
if ($settings_q && $settings_q->num_rows > 0) { $site_title_raw = $settings_q->fetch_assoc()['site_title']; }

$cert_data = [];
$file_name = 'Certificate';
if ($error === '') {
    $hod_sig = ($dept_row && !empty($dept_row['hod_signature'])) ? 'uploads/' . $dept_row['hod_signature'] : '';
    $handler_sig = (!empty($event_row['handler_signature'])) ? 'uploads/' . $event_row['handler_signature'] : '';
    $cert_data = [
        'student_name' => $student['student_name'],
        'college' => $student['college'],
        'course' => $student['course'],
        'event_name' => $event_name,
        'department' => trim($event_row['department']),
        'date' => !empty($student['reg_date']) ? date('d F Y', strtotime($student['reg_date'])) : date('d F Y'),
        'serial' => $student['serial_number'],
        'site_title' => $site_title_raw,
        'hod_name' => ($dept_row && !empty($dept_row['hod_name'])) ? $dept_row['hod_name'] : '',
        'coordinator_name' => !empty($event_row['handler_name']) ? $event_row['handler_name'] : '',
        'hod_signature_url' => $hod_sig,
        'handler_signature_url' => $handler_sig,
    ];
    $file_name = 'Certificate_' . preg_replace('/[^A-Za-z0-9_]/', '_', $student['student_name']);
}
$J = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Certificate - <?= htmlspecialchars($site_title_raw) ?></title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link href="<?= htmlspecialchars(cert_fonts_url()) ?>" rel="stylesheet">
    <style><?= cert_fontface_css($custom_fonts) ?></style>
    <script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js"></script>
    <style>
        body { font-family: 'Poppins', sans-serif; background: #eef1f5; min-height: 100vh; margin: 0; padding: 30px 15px; display: flex; flex-direction: column; align-items: center; }
        .error-box { max-width: 500px; background: white; border-radius: 20px; padding: 40px 30px; text-align: center; box-shadow: 0 15px 35px rgba(0,0,0,0.1); margin-top: 60px; }
        .error-box i { font-size: 3rem; color: #dc3545; margin-bottom: 15px; }
        #certWrap { width: 100%; max-width: 960px; position: relative; box-shadow: 0 20px 50px rgba(0,0,0,0.18); background: #fff; overflow: hidden; }
        #certificateCard { transform-origin: top left; }
        .actions { margin-top: 25px; display: flex; gap: 12px; flex-wrap: wrap; justify-content: center; }
        .btn-dl { background: linear-gradient(135deg, #4776E6 0%, #8E54E9 100%); color: white; border: none; padding: 12px 28px; border-radius: 50px; font-weight: 600; box-shadow: 0 8px 20px rgba(71,118,230,0.3); transition: 0.25s; }
        .btn-dl:hover { transform: translateY(-3px); color: white; }
        .btn-dl:disabled { opacity: .7; transform: none; }
        .btn-back { background: white; border: 2px solid #e2e8f0; padding: 12px 28px; border-radius: 50px; font-weight: 600; color: #555; text-decoration: none; transition: 0.25s; }
        .btn-back:hover { transform: translateY(-3px); color: #333; }
    </style>
</head>
<body>

<?php if ($error !== ''): ?>
    <div class="error-box">
        <i class="fas fa-exclamation-circle"></i>
        <h5 class="fw-bold text-dark">Certificate Not Available</h5>
        <p class="text-muted mb-4"><?= htmlspecialchars($error) ?></p>
        <a href="track.php" class="btn btn-primary rounded-pill px-4 fw-bold">Back to Track Status</a>
    </div>
<?php else: ?>

    <div id="certWrap"><div id="certificateCard"></div></div>

    <div class="actions">
        <button class="btn-dl" id="dlBtn" onclick="downloadCertificate()"><i class="fas fa-download me-2"></i>Download as PDF</button>
        <a href="track.php" class="btn-back"><i class="fas fa-arrow-left me-2"></i>Back</a>
    </div>

    <script><?= cert_renderer_js(array_column($custom_fonts, 'name')) ?></script>
    <script>
        var CONFIG = <?= json_encode($tpl_config, $J) ?>;
        var DATA = <?= json_encode($cert_data, $J) ?>;
        var FILE_NAME = <?= json_encode($file_name, $J) ?>;
        var card = document.getElementById('certificateCard'), wrap = document.getElementById('certWrap');

        // design is fixed at 960x680; scale it down to fit small screens
        function fit() {
            var s = Math.min(1, wrap.clientWidth / CERT_W);
            card.style.transform = 'scale(' + s + ')';
            wrap.style.height = (CERT_H * s) + 'px';
        }
        function draw() { renderCertificate(card, CONFIG, DATA, {}); fit(); }

        draw();
        certLoadFonts(CONFIG).then(draw);          // redraw once web fonts are ready (auto-shrink needs real metrics)
        window.addEventListener('resize', fit);

        function downloadCertificate() {
            var btn = document.getElementById('dlBtn');
            btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Preparing...';
            var reset = function () { btn.disabled = false; btn.innerHTML = '<i class="fas fa-download me-2"></i>Download as PDF'; };
            card.style.transform = 'none';               // capture at full 960x680 regardless of screen size
            certLoadFonts(CONFIG).then(function () {
                return html2canvas(card, { scale: 2, useCORS: true, backgroundColor: '#ffffff', width: CERT_W, height: CERT_H });
            }).then(function (canvas) {
                var pdf = new window.jspdf.jsPDF('l', 'mm', 'a4');
                pdf.addImage(canvas.toDataURL('image/png'), 'PNG', 0, 0, 297, 210);
                pdf.save(FILE_NAME + '.pdf');
                fit(); reset();
            }).catch(function (err) {
                console.error(err); fit(); reset();
                alert('Could not generate the PDF. Please try again.');
            });
        }
    </script>
<?php endif; ?>

</body>
</html>
