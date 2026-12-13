<?php
// TEMPORARY DIAGNOSTIC FILE — delete after use.
error_reporting(E_ALL);
ini_set('display_errors', 1);

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e !== null) {
        echo "<pre style='white-space:pre-wrap;background:#111;color:#0f0;padding:15px;'>";
        echo "FATAL ERROR CAUGHT:\n";
        echo "Message: " . $e['message'] . "\n";
        echo "File: " . $e['file'] . "\n";
        echo "Line: " . $e['line'] . "\n";
        echo "</pre>";
    }
});

echo "Step 1: including db_connect.php...<br>";
include 'db_connect.php';
echo "Step 1 OK.<br>";

echo "Step 2: requiring mail_helper.php...<br>";
require 'mail_helper.php';
echo "Step 2 OK.<br>";

echo "Step 3: calling checkAndSendPeriodicReport()...<br>";
checkAndSendPeriodicReport($conn);
echo "Step 3 OK.<br>";

echo "Step 4: calling checkAndSendAdminPeriodicAlert()...<br>";
checkAndSendAdminPeriodicAlert($conn);
echo "Step 4 OK.<br>";

echo "<h3 style='color:green;'>ALL STEPS PASSED — no fatal error found here.</h3>";
