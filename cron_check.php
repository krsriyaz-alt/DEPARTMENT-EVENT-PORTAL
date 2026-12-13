<?php
include 'db_connect.php';
require 'mail_helper.php';

header('Cache-Control: no-store, no-cache, must-revalidate');

checkAndSendPeriodicReport($conn);
checkAndSendAdminPeriodicAlert($conn);

echo "Cron check completed";
?>
