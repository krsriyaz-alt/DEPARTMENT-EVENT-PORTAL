<?php
// ==========================================
// PHPMAILER SETUP (replaces unreliable PHP mail() to avoid Spam folder)
// ==========================================
require 'phpmailer/Exception.php';
require 'phpmailer/PHPMailer.php';
require 'phpmailer/SMTP.php';
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

// !!! IMPORTANT: Replace SMTP_PASSWORD below with a Gmail "App Password" !!!
// (Google Account -> Security -> 2-Step Verification -> App Passwords)
// Do NOT use your normal Gmail login password here, it will not work.
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_USERNAME', 'ignorizbcanandha@gmail.com');
define('SMTP_PASSWORD', 'gfvb ivve wugc ngkc');
define('SMTP_PORT', 587);

function sendAppMail($to, $toName, $subject, $htmlBody, $fromDisplayName) {
    $mail = new PHPMailer(true);
    try {
        // TEMPORARY DEBUG: writes the full SMTP conversation to mail_debug.log
        // next to this file, so we can see exactly what happens on automated sends.
        // Safe to remove this SMTPDebug/Debugoutput block once mail is confirmed working.
        $mail->SMTPDebug = 2;
        $mail->Debugoutput = function($str, $level) use ($to) {
            file_put_contents(__DIR__ . '/mail_debug.log', date('Y-m-d H:i:s') . " [to: $to] $str\n", FILE_APPEND);
        };

        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USERNAME;
        $mail->Password = SMTP_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;

        $mail->setFrom(SMTP_USERNAME, $fromDisplayName);
        $mail->addAddress($to, $toName);
        $mail->addReplyTo(SMTP_USERNAME, $fromDisplayName);

        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;

        $mail->send();
        file_put_contents(__DIR__ . '/mail_debug.log', date('Y-m-d H:i:s') . " [to: $to] ===== send() returned successfully =====\n", FILE_APPEND);
        return true;
    } catch (PHPMailerException $e) {
        error_log('Mail send failed: ' . $mail->ErrorInfo);
        file_put_contents(__DIR__ . '/mail_debug.log', date('Y-m-d H:i:s') . " [to: $to] ===== FAILED: " . $mail->ErrorInfo . " =====\n", FILE_APPEND);
        return false;
    }
}

// ==========================================
// ADMIN "MAIL NOTIFICATION SETTINGS" REPORT (relocated here so it can be
// triggered from dashboard.php, index.php, AND cron_check.php)
// ==========================================
function sendAdminReportMail($conn, $to_email, $is_immediate, $interval_minutes = 30) {
    $settings_res = $conn->query("SELECT last_notified_count, site_title FROM site_settings LIMIT 1");
    $settings = $settings_res ? $settings_res->fetch_assoc() : ['last_notified_count' => 0, 'site_title' => "Igorionz'2K25"];
    $last_count = $settings['last_notified_count'];
    $site_title = $settings['site_title'];

    $new_regs = $conn->query("SELECT * FROM registrations WHERE id > $last_count ORDER BY id ASC");
    $total_new = $new_regs ? $new_regs->num_rows : 0;
    $total_qry = $conn->query("SELECT COUNT(*) as tot FROM registrations");
    $total_all = $total_qry ? (int)$total_qry->fetch_assoc()['tot'] : 0;

    // Always send: on the periodic interval, mail should go out whether or not
    // there were new registrations since the last check.
    $subject = $is_immediate ? "Alert: Registration Monitoring ON - $site_title" : "Update: $total_new New Registrations - $site_title";

    $html = "<div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #ddd; padding: 20px; border-radius: 10px; background: #fff;'>";
    $html .= "<h2 style='color: #4a00e0; margin-top: 0;'>Registration Report</h2>";
    $html .= "<p style='font-size: 16px; margin-bottom: 5px;'>Total Registrations so far: <b style='font-size: 18px;'>$total_all</b></p>";

    if ($is_immediate) {
        $html .= "<p style='color: #28a745;'><b>Monitoring has been activated successfully!</b> You will receive updates every $interval_minutes minutes, whether or not there are new registrations.</p>";
    } elseif ($total_new > 0) {
        $html .= "<p style='color: #ff416c; font-size: 16px;'>New Registrations in the last $interval_minutes minutes: <b>$total_new</b></p>";
    } else {
        $html .= "<p style='color: #888; font-size: 16px;'>No new registrations in the last $interval_minutes minutes.</p>";
    }

    if ($total_new > 0) {
        $html .= "<table border='1' cellspacing='0' cellpadding='8' style='border-collapse:collapse; width:100%; text-align:left; margin-top: 20px;'>";
        $html .= "<tr style='background:#4a00e0; color:#fff;'><th>Student Name</th><th>College</th><th>Technical</th><th>Non-Tech</th></tr>";
        while($r = $new_regs->fetch_assoc()) {
            $html .= "<tr>";
            $html .= "<td style='font-weight:bold;'>" . $r['student_name'] . "</td>";
            $html .= "<td>" . $r['college'] . "</td>";
            $html .= "<td>" . $r['tech_events'] . "</td>";
            $html .= "<td>" . $r['non_tech_events'] . "</td>";
            $html .= "</tr>";
        }
        $html .= "</table>";
    }

    $html .= "<p style='margin-top: 30px; font-size: 12px; color: #888; text-align: center;'>This is an automated notification from your Admin Dashboard.</p>";
    $html .= "</div>";

    sendAppMail($to_email, "Admin", $subject, $html, "$site_title Admin Alert");
    $conn->query("UPDATE site_settings SET last_notified_count = $total_all WHERE id=1");
}

function checkAndSendAdminPeriodicAlert($conn) {
    $set_res = $conn->query("SELECT admin_email, email_notify_status, admin_alert_interval_minutes, last_admin_alert_sent_at FROM site_settings LIMIT 1");
    $set = $set_res ? $set_res->fetch_assoc() : null;
    if (!$set || (int)$set['email_notify_status'] !== 1 || empty($set['admin_email'])) return;

    $interval = (!empty($set['admin_alert_interval_minutes']) && (int)$set['admin_alert_interval_minutes'] > 0) ? (int)$set['admin_alert_interval_minutes'] : 30;
    $last_sent = !empty($set['last_admin_alert_sent_at']) ? strtotime($set['last_admin_alert_sent_at']) : 0;
    $now = time();

    if ($last_sent > 0 && ($now - $last_sent) < ($interval * 60)) return;

    sendAdminReportMail($conn, $set['admin_email'], false, $interval);
    $conn->query("UPDATE site_settings SET last_admin_alert_sent_at = NOW() WHERE id=1");
}

// ==========================================
// PERIODIC REGISTRATION REPORT (department flow - runs opportunistically on
// page visits, since free hosting usually has no reliable cron job support)
// ==========================================
function checkAndSendPeriodicReport($conn) {
    $set_res = $conn->query("SELECT * FROM site_settings LIMIT 1");
    if (!$set_res || $set_res->num_rows == 0) return;
    $set = $set_res->fetch_assoc();

    if ((int)($set['is_registration_active'] ?? 0) !== 1) return;
    if (empty($set['active_dept_email'])) return;
    if (empty($set['activation_started_at'])) return;

    $interval = (!empty($set['report_interval_minutes']) && (int)$set['report_interval_minutes'] > 0) ? (int)$set['report_interval_minutes'] : 15;
    $last_sent = !empty($set['last_report_sent_at']) ? strtotime($set['last_report_sent_at']) : strtotime($set['activation_started_at']);
    $now = time();

    // Not due yet
    if (($now - $last_sent) < ($interval * 60)) return;

    $dept = $set['active_department'];
    $display_title = !empty($set['site_title']) ? $set['site_title'] : "Igorionz";
    $safe_start = $conn->real_escape_string($set['activation_started_at']);
    $safe_last = $conn->real_escape_string(date('Y-m-d H:i:s', $last_sent));

    $total_res = $conn->query("SELECT COUNT(*) as c FROM registrations WHERE reg_date >= '$safe_start'");
    $total = $total_res ? (int)$total_res->fetch_assoc()['c'] : 0;

    $new_res = $conn->query("SELECT COUNT(*) as c FROM registrations WHERE reg_date >= '$safe_last'");
    $new_count = $new_res ? (int)$new_res->fetch_assoc()['c'] : 0;

    $subject = "Registration Update: $dept Department ($total total)";
    $html = "
    <html><head><style>body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #333; background-color: #f4f7f6; padding: 20px; }</style></head>
    <body>
        <div style='max-width: 600px; margin: 0 auto; background: white; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.1);'>
            <div style='background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); padding: 20px; text-align: center;'>
                <h1 style='color: white; margin: 0; font-size: 22px;'>Registration Update</h1>
                <p style='color: rgba(255,255,255,0.85); margin: 5px 0 0 0;'>$dept Department</p>
            </div>
            <div style='padding: 30px; text-align: center;'>
                <div style='display: inline-block; background: #f0fdf4; border: 2px dashed #38ef7d; border-radius: 10px; padding: 15px 25px; margin-bottom: 15px;'>
                    <p style='margin: 0; font-size: 13px; color: #555;'>Total Registered So Far</p>
                    <h2 style='margin: 5px 0 0 0; color: #11998e; font-size: 30px;'>$total</h2>
                </div>
                <p style='font-size: 15px; color: #333;'><b>+$new_count</b> new registration(s) in the last <b>$interval minute(s)</b>.</p>
            </div>
            <div style='background: #f1f1f1; text-align: center; padding: 15px; font-size: 12px; color: #888;'>This is an automated update from $display_title. Reports are sent every $interval minute(s) while registration is live.</div>
        </div>
    </body></html>";

    if (sendAppMail($set['active_dept_email'], $dept, $subject, $html, $display_title)) {
        $conn->query("UPDATE site_settings SET last_report_sent_at = NOW() WHERE id=1");
    }
}