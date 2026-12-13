<?php
session_start();
include 'db_connect.php';

$error_msg = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $h_user = trim($_POST['h_user']);
    $h_pass = trim($_POST['h_pass']);

    $stmt = $conn->prepare("SELECT * FROM event_details WHERE handler_username=? AND handler_password=?");
    $stmt->bind_param("ss", $h_user, $h_pass);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $event = $result->fetch_assoc();
        $_SESSION['handler_logged_in'] = true;
        $_SESSION['handler_event'] = $event['event_name']; // Logged in event name
        header("Location: scanner.php");
        exit;
    } else {
        $error_msg = "Invalid Handler Username or Password.";
    }
    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Event Handler Login</title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f4f7f6; display: flex; justify-content: center; align-items: center; height: 100vh; font-family: 'Poppins', sans-serif;}
        .card { padding: 30px; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); width: 100%; max-width: 400px; border: none; }
        .btn-custom { background: #8E54E9; color: white; border-radius: 50px; padding: 12px; font-weight: bold; width: 100%; border: none;}
    </style>
</head>
<body>
    <div class="card text-center">
        <h4 class="fw-bold mb-1" style="color: #8E54E9;">Event Handler Login</h4>
        <p class="text-muted small mb-4">Login to access the Event Scanner</p>
        <?php if($error_msg): ?> <div class="alert alert-danger small"><?= $error_msg ?></div> <?php endif; ?>
        
        <form method="POST">
            <input type="text" name="h_user" class="form-control mb-3 py-2" placeholder="Handler Username" required>
            <input type="password" name="h_pass" class="form-control mb-4 py-2" placeholder="Password" required>
            <button type="submit" class="btn-custom">Login & Open Scanner</button>
        </form>
    </div>
</body>
</html>