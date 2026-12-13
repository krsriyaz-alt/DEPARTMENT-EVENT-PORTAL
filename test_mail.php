<?php
// ==========================================================
// STANDALONE MAIL TEST SCRIPT
// Upload this file into the SAME folder as index.php / dashboard.php
// (so it can find the "phpmailer" folder next to it), then open it
// directly in your browser, e.g.:
//   http://localhost/IGNORIZ/test_mail.php
// It will show you the EXACT error if mail sending fails.
// DELETE this file once mail is working (don't leave test scripts live).
// ==========================================================

require 'phpmailer/Exception.php';
require 'phpmailer/PHPMailer.php';
require 'phpmailer/SMTP.php';
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

// !!! Make sure these match exactly what you put in mail_helper.php !!!
$SMTP_USERNAME = '';
$SMTP_PASSWORD = ''; // <-- paste your 16-char App Password here too, just for this test

// Change this to whichever Gmail (or any) address you want to test sending TO
$TEST_TO_EMAIL = 'krsriyaz@gmail.com';

echo "<pre style='font-family: monospace; font-size: 13px; background:#111; color:#0f0; padding:20px; white-space: pre-wrap;'>";
echo "===== MAIL TEST STARTING =====\n";
echo "Sending FROM: $SMTP_USERNAME\n";
echo "Sending TO:   $TEST_TO_EMAIL\n\n";

$mail = new PHPMailer(true);
try {
    // Verbose debug output - this is what reveals the REAL problem
    $mail->SMTPDebug = SMTP::DEBUG_SERVER;
    $mail->Debugoutput = function($str, $level) {
        echo htmlspecialchars($str) . "\n";
    };

    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;
    $mail->Username = $SMTP_USERNAME;
    $mail->Password = $SMTP_PASSWORD;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;

    $mail->setFrom($SMTP_USERNAME, 'Mail Test');
    $mail->addAddress($TEST_TO_EMAIL);

    $mail->isHTML(true);
    $mail->Subject = 'Test Mail - ' . date('H:i:s');
    $mail->Body = '<h2>This is a test email.</h2><p>If you received this, SMTP sending is working correctly.</p>';

    $mail->send();

    echo "\n\n===== SUCCESS! =====\n";
    echo "Mail was accepted by Gmail's SMTP server.\n";
    echo "Check the inbox (and Spam folder, just in case) of: $TEST_TO_EMAIL\n";
} catch (PHPMailerException $e) {
    echo "\n\n===== FAILED! =====\n";
    echo "PHPMailer Error: " . $mail->ErrorInfo . "\n\n";
    echo "----- Common causes & fixes -----\n";
    echo "1. 'Username and Password not accepted' / 'Invalid login'\n";
    echo "   -> You are using your NORMAL Gmail password instead of an App Password,\n";
    echo "      OR 2-Step Verification is not turned on for this Google account,\n";
    echo "      OR you copied the App Password with extra spaces/typo.\n";
    echo "      Fix: Google Account -> Security -> 2-Step Verification (turn ON) ->\n";
    echo "      App Passwords -> generate one -> paste the 16 characters with NO spaces.\n\n";
    echo "2. 'Could not connect to SMTP host' / connection timeout\n";
    echo "   -> Your hosting/network is blocking outgoing port 587 (common on some\n";
    echo "      free hosts, school/office networks, or strict firewalls/antivirus).\n";
    echo "      Fix: Ask your host to allow outbound SMTP on port 587, or try port 465\n";
    echo "      with SMTPSecure = ENCRYPTION_SMTPS instead of STARTTLS.\n\n";
    echo "3. 'SMTP Error: Could not authenticate'\n";
    echo "   -> Same as #1 - check the App Password again.\n";
}
echo "</pre>";