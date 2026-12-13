<?php
include 'db_connect.php';

$search_result = null;
$error_msg = "";

$site_title = "Igorionz'2K25";
$settings_q = $conn->query("SELECT site_title FROM site_settings LIMIT 1");
if ($settings_q && $settings_q->num_rows > 0) {
    $site_title = htmlspecialchars($settings_q->fetch_assoc()['site_title']);
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['track_status'])) {
    $serial = $conn->real_escape_string(trim($_POST['serial_number']));
    $whatsapp = $conn->real_escape_string(trim($_POST['whatsapp']));

    $stmt = $conn->prepare("SELECT * FROM registrations WHERE serial_number=? AND whatsapp=?");
    $stmt->bind_param("ss", $serial, $whatsapp);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $search_result = $result->fetch_assoc();
    } else {
        $error_msg = "No registration found for the given details. Please check your Serial Number and WhatsApp number.";
    }
}

// ---------- two-step validation (check-in + completion) ----------
if (!file_exists(__DIR__ . '/validation_lib.php')) { die('validation_lib.php is missing. Upload it next to track.php.'); }
require_once __DIR__ . '/validation_lib.php';
$vmap = [];
if ($search_result) {
    vl_boot($conn);
    $vmap = vl_map($search_result, vl_log_one($conn, $search_result['serial_number']));
}

// ---------- Lunch token: unlocked after the 2nd validation of any event (if the admin switched lunch tokens ON) ----------
$lunch = null;
if ($search_result) {
    try {
        foreach (['lunch_redeemed_at' => 'DATETIME NULL', 'lunch_redeemed_by' => "VARCHAR(100) DEFAULT ''"] as $col => $def) {
            $c = $conn->query("SHOW COLUMNS FROM registrations LIKE '$col'");
            if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE registrations ADD COLUMN $col $def"); }
        }
        foreach (['lunch_enabled' => 'TINYINT(1) DEFAULT 0', 'lunch_info' => 'TEXT NULL'] as $col => $def) {
            $c = $conn->query("SHOW COLUMNS FROM site_settings LIKE '$col'");
            if ($c && $c->num_rows == 0) { $conn->query("ALTER TABLE site_settings ADD COLUMN $col $def"); }
        }
        $ls = $conn->query("SELECT lunch_enabled, lunch_info FROM site_settings ORDER BY id DESC LIMIT 1");
        $lrow = ($ls && $ls->num_rows > 0) ? $ls->fetch_assoc() : null;
        if ($lrow && (int)$lrow['lunch_enabled'] === 1) {
            $used_at = null; $used_by = '';
            $uq = $conn->prepare("SELECT lunch_redeemed_at, lunch_redeemed_by FROM registrations WHERE whatsapp=? AND lunch_redeemed_at IS NOT NULL ORDER BY lunch_redeemed_at ASC LIMIT 1");
            $wa = $search_result['whatsapp'];
            $uq->bind_param("s", $wa);
            $uq->execute();
            $ur = $uq->get_result();
            if ($ur && $ur->num_rows > 0) { $u = $ur->fetch_assoc(); $used_at = $u['lunch_redeemed_at']; }
            $lunch = [
                'eligible' => count(vl_completed($vmap)) > 0,
                'window'   => vl_lunch_window_for($conn, array_map(function ($ev) use ($conn) { return vl_event_dept($conn, $ev); }, vl_completed($vmap))),
                'used_at'  => $used_at,
                'info'     => trim((string)($lrow['lunch_info'] ?? '')),
                'token'    => 'LT-' . preg_replace('/^IGO-/', '', (string)$search_result['serial_number']),
            ];
        }
    } catch (Throwable $e) { $lunch = null; }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Track Registration - <?= $site_title ?></title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link href="assets/css/poppins.css" rel="stylesheet">
    <style>
        * { font-family: 'Poppins', sans-serif; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #1f1c2c 0%, #928DAB 100%); padding: 20px; }
        .track-card { background: rgba(255, 255, 255, 0.95); backdrop-filter: blur(25px); border-radius: 25px; box-shadow: 0 25px 50px rgba(0,0,0,0.3); padding: 40px; max-width: 600px; width: 100%; border: 1px solid rgba(255, 255, 255, 0.4); animation: popIn 0.8s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        @keyframes popIn { from { opacity: 0; transform: translateY(30px) scale(0.95); } to { opacity: 1; transform: translateY(0) scale(1); } }
        .form-control { border-radius: 12px; padding: 15px; background: #f8f9fa; border: 2px solid #e9ecef; }
        .form-control:focus { border-color: #8E54E9; box-shadow: none; background: white; }
        .btn-track { background: linear-gradient(135deg, #8E54E9 0%, #4776E6 100%); color: white; padding: 12px 30px; border-radius: 50px; font-weight: bold; border: none; width: 100%; transition: 0.3s; }
        .btn-track:hover { transform: translateY(-3px); box-shadow: 0 10px 20px rgba(71, 118, 230, 0.4); color: white; }
        .status-box { background: #f8faff; border-left: 5px solid #4776E6; padding: 20px; border-radius: 10px; margin-top: 25px; }
    </style>
</head>
<body>

<div class="track-card">
    <div class="text-center mb-4">
        <h2 class="fw-bold text-dark"><i class="fas fa-search-location text-primary me-2"></i>Track Registration</h2>
        <p class="text-muted">Enter your details to view your QR Code & Status</p>
    </div>

    <?php if(!empty($error_msg)): ?>
        <div class="alert alert-danger rounded-4"><i class="fas fa-exclamation-circle me-2"></i><?= $error_msg ?></div>
    <?php endif; ?>

    <?php if(!$search_result): ?>
        <form method="POST">
            <div class="mb-3">
                <label class="form-label fw-bold text-muted small">Serial Number (e.g., IGO-XXXXXX)</label>
                <input type="text" name="serial_number" class="form-control" placeholder="Enter Serial Number" required>
            </div>
            <div class="mb-4">
                <label class="form-label fw-bold text-muted small">Registered WhatsApp Number</label>
                <input type="text" name="whatsapp" class="form-control" placeholder="10-digit mobile number" pattern="[0-9]{10}" required>
            </div>
            <button type="submit" name="track_status" class="btn btn-track"><i class="fas fa-satellite-dish me-2"></i>Check Status</button>
            <div class="text-center mt-3"><a href="index.php" class="text-decoration-none text-muted small"><i class="fas fa-arrow-left me-1"></i> Back to Home</a></div>
        </form>
    <?php else: ?>
        <div class="status-box text-center">
            
            <!-- Dynamic QR Code -->
            <p class="small text-muted fw-bold text-uppercase mb-1">Your Attendance QR Code</p>
            <img src="https://quickchart.io/qr?text=<?= urlencode($search_result['serial_number']) ?>&size=180" alt="QR Code" class="img-fluid border border-3 rounded-4 p-2 bg-white shadow-sm mb-3">
            <h4 class="fw-bold text-danger letter-spacing-1 mb-4"><?= htmlspecialchars($search_result['serial_number']) ?></h4>
            
            <div class="row text-start mb-3 border-top pt-3">
                <div class="col-6"><small class="text-muted fw-bold">Name</small><div class="fw-bold fs-6"><?= htmlspecialchars($search_result['student_name']) ?></div></div>
                <div class="col-6 text-end"><small class="text-muted fw-bold">College</small><div class="fw-bold fs-6"><?= htmlspecialchars($search_result['college']) ?></div></div>
            </div>

            <div class="text-start border-top pt-3">
                <small class="text-muted fw-bold d-block mb-2">Event Attendance Status <span class="fw-normal">(2 validations: check-in + completion)</span></small>
                <?php
                if (empty($vmap)) {
                    echo "<span class='text-muted small'>No events registered.</span>";
                } else {
                    foreach ($vmap as $ev => $i) {
                        $st = vl_status($i);
                        $evh = htmlspecialchars($ev);
                        $t1 = htmlspecialchars(vl_fmt($i['v1'], 'Earlier'));
                        $t2 = htmlspecialchars(vl_fmt($i['v2']));
                        $e_dept = vl_event_dept($conn, $ev);
                        if ($st === 'completed') {
                            $cert_link = "certificate.php?serial=" . urlencode($search_result['serial_number']) . "&whatsapp=" . urlencode($search_result['whatsapp']) . "&event=" . urlencode($ev);
                            echo "<div class='bg-white border border-success rounded-3 p-2 mb-2'>
                                    <div class='d-flex justify-content-between align-items-center'>
                                        <span class='fw-bold text-success small'>$evh</span>
                                        <span class='d-flex align-items-center gap-2'>
                                            <span class='badge bg-success'><i class='fas fa-check-double me-1'></i> Completed</span>
                                            <a href='$cert_link' target='_blank' class='btn btn-sm btn-outline-primary rounded-pill px-2 py-0' style='font-size:11px;'><i class='fas fa-certificate me-1'></i>Certificate</a>
                                        </span>
                                    </div>
                                    <div class='small text-muted mt-1'><i class='fas fa-sign-in-alt me-1'></i>1st validation: <b>$t1</b> &nbsp;&nbsp; <i class='fas fa-flag-checkered me-1'></i>2nd validation: <b>$t2</b></div>
                                  </div>";
                        } elseif ($st === 'checkedin') {
                            echo "<div class='bg-white border border-info rounded-3 p-2 mb-2'>
                                    <div class='d-flex justify-content-between align-items-center'>
                                        <span class='fw-bold text-dark small'>$evh</span>
                                        <span class='badge bg-info text-dark'><i class='fas fa-check me-1'></i> Checked-in</span>
                                    </div>
                                    <div class='small text-muted mt-1'><i class='fas fa-sign-in-alt me-1'></i>1st validation: <b>$t1</b></div>
                                    <div class='small mt-1' style='color:#8a6d1f;'><i class='fas fa-hourglass-half me-1'></i>Certificate and lunch token unlock after the 2nd validation at the end of the event.</div>" . ((($w2 = vl_stage_window($conn, $e_dept, 2)) && $w2['state'] !== 'none') ? "<div class='small mt-1 fw-semibold' style='color:#8a6d1f;'><i class='fas fa-clock me-1'></i>" . htmlspecialchars(vl_window_text($w2, '2nd validation')) . "</div>" : '') . "
                                  </div>";
                        } else {
                            $w1 = vl_stage_window($conn, $e_dept, 1);
                            echo "<div class='bg-white border border-warning rounded-3 p-2 mb-2'>
                                    <div class='d-flex justify-content-between align-items-center'>
                                        <span class='fw-bold text-dark small'>$evh</span>
                                        <span class='badge bg-warning text-dark'><i class='fas fa-clock me-1'></i> Pending</span>
                                    </div>" . ($w1['state'] !== 'none' ? "<div class='small mt-1 fw-semibold' style='color:#8a6d1f;'><i class='fas fa-clock me-1'></i>" . htmlspecialchars(vl_window_text($w1, '1st validation')) . "</div>" : '') . "
                                  </div>";
                        }
                    }
                }
                ?>
            </div>
        </div>
        <?php if ($lunch !== null): ?>
            <?php if ($lunch['eligible'] && $lunch['used_at'] === null && !vl_window_ok($lunch['window'])): ?>
            <div class="mt-4 p-4 text-center shadow-sm" style="border-radius: 20px; background: <?= $lunch['window']['state'] === 'early' ? '#fffaf0' : '#eceff1' ?>; border: 3px dashed <?= $lunch['window']['state'] === 'early' ? '#f5af19' : '#b0bec5' ?>; color: <?= $lunch['window']['state'] === 'early' ? '#8a6d1f' : '#607d8b' ?>;">
                <div class="small fw-bold text-uppercase" style="letter-spacing: 2px;"><i class="fas fa-utensils me-1"></i> Lunch Token</div>
                <div class="fw-bold my-2" style="font-size: 1.15rem;"><i class="fas fa-<?= $lunch['window']['state'] === 'early' ? 'hourglass-half' : 'ban' ?> me-1"></i><?= htmlspecialchars(vl_window_text($lunch['window'], 'lunch token')) ?></div>
                <?php if ($lunch['window']['state'] === 'early'): ?><div class="small">Your token will appear here automatically at that time.</div><?php else: ?><div class="small">The lunch time is over.</div><?php endif; ?>
            </div>
            <?php elseif ($lunch['eligible'] && $lunch['used_at'] === null): ?>
            <div class="mt-4 p-4 text-center text-white shadow" style="border-radius: 20px; background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); border: 3px dashed rgba(255,255,255,0.7);">
                <div class="small fw-bold text-uppercase" style="letter-spacing: 2px; opacity: .9;"><i class="fas fa-utensils me-1"></i> Lunch Token</div>
                <div class="fw-bold my-2" style="font-size: 2rem; letter-spacing: 3px;"><?= htmlspecialchars($lunch['token']) ?></div>
                <div class="fw-semibold"><?= htmlspecialchars($search_result['student_name']) ?></div>
                <div class="bg-white d-inline-block rounded-3 p-2 my-3"><img src="https://quickchart.io/qr?text=<?= urlencode($search_result['serial_number']) ?>&size=170&margin=1" alt="Lunch QR" width="170" height="170"></div>
                <div><span class="badge bg-light text-success px-3 py-2"><i class="fas fa-check-circle me-1"></i> VALID - 1 meal</span></div>
                <?php if (!empty($lunch['window']['end'])): ?><div class="small mt-1">Valid until <?= htmlspecialchars(vl_fmt($lunch['window']['end'])) ?></div><?php endif; ?>
                <div class="small mt-2" style="opacity: .95;">Show this at the lunch counter.</div>
                <?php if ($lunch['info'] !== ''): ?><div class="small fw-semibold mt-1"><i class="fas fa-info-circle me-1"></i><?= nl2br(htmlspecialchars($lunch['info'])) ?></div><?php endif; ?>
            </div>
            <?php elseif ($lunch['eligible']): ?>
            <div class="mt-4 p-4 text-center shadow-sm" style="border-radius: 20px; background: #eceff1; border: 3px dashed #b0bec5; color: #607d8b;">
                <div class="small fw-bold text-uppercase" style="letter-spacing: 2px;"><i class="fas fa-utensils me-1"></i> Lunch Token</div>
                <div class="fw-bold my-2" style="font-size: 1.6rem; letter-spacing: 3px; text-decoration: line-through;"><?= htmlspecialchars($lunch['token']) ?></div>
                <span class="badge bg-secondary px-3 py-2">USED</span>
                <div class="small mt-2">Collected on <?= htmlspecialchars(date('d M Y, h:i A', strtotime($lunch['used_at']))) ?></div>
            </div>
            <?php else: ?>
            <div class="mt-4 p-3 text-center small" style="border-radius: 16px; background: #fffaf0; border: 2px dashed #f5af19; color: #8a6d1f;">
                <i class="fas fa-lock me-1"></i> <b>Lunch token</b> unlocks once both validations (check-in and completion) are done at an event.
            </div>
            <?php endif; ?>
        <?php endif; ?>

        <div class="text-center mt-4">
            <a href="track.php" class="btn btn-light border rounded-pill px-4 fw-bold shadow-sm">Track Another</a>
            <a href="index.php" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm ms-2">Go to Home</a>
        </div>
    <?php endif; ?>
</div>

</body>
</html>