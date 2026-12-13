<?php
// Include Database Connection File first
include 'db_connect.php';
require 'mail_helper.php';

// AUTOMATIC DB UPDATE
$check_poster = $conn->query("SHOW COLUMNS FROM dept_users LIKE 'poster_image'");
if($check_poster && $check_poster->num_rows == 0) {
    $conn->query("ALTER TABLE dept_users ADD COLUMN poster_image VARCHAR(255) DEFAULT ''");
    $conn->query("ALTER TABLE dept_users ADD COLUMN invitation_text TEXT");
}

$success_msg = ""; $error_msg = "";
$is_registration_active = 0; $active_department = 'None'; $active_dept_email = ''; $site_title = "Igorionz'2K25";

$settings_q = $conn->query("SELECT * FROM site_settings LIMIT 1");
if ($settings_q && $settings_q->num_rows > 0) {
    $set = $settings_q->fetch_assoc();
    $site_title = !empty($set['site_title']) ? htmlspecialchars($set['site_title']) : "Igorionz'2K25";
    $is_registration_active = isset($set['is_registration_active']) ? (int)$set['is_registration_active'] : 0;
    $active_department = isset($set['active_department']) ? trim($set['active_department']) : 'None';
    $active_dept_email = isset($set['active_dept_email']) ? trim($set['active_dept_email']) : '';
}
$active_department_display = htmlspecialchars($active_department);

checkAndSendPeriodicReport($conn);
checkAndSendAdminPeriodicAlert($conn);

$tech_html = ""; $nontech_html = ""; $event_timings = []; $dept_rules_text = ""; $poster_image = "";
$invitation_text = "You are cordially invited to participate in our department's events. Showcase your talents and win exciting prizes!"; 

if ($is_registration_active === 1 && $active_department !== 'None' && !empty($active_department)) {
    $safe_active_dept = $conn->real_escape_string($active_department);
    $dept_r_query = $conn->query("SELECT dept_rules, poster_image, invitation_text, dept_main_title, dept_event_title FROM dept_users WHERE LOWER(TRIM(department_name)) = LOWER(TRIM('$safe_active_dept')) LIMIT 1");
    if($dept_r_query && $dept_r_query->num_rows > 0) {
        $dept_data = $dept_r_query->fetch_assoc();
        $dept_rules_text = trim($dept_data['dept_rules']);
        if(!empty($dept_data['poster_image'])) $poster_image = $dept_data['poster_image'];
        if(!empty($dept_data['invitation_text'])) $invitation_text = trim($dept_data['invitation_text']);
        if(!empty(trim($dept_data['dept_main_title']))) $site_title = htmlspecialchars(trim($dept_data['dept_main_title']));
        if(!empty(trim($dept_data['dept_event_title']))) $active_department_display = htmlspecialchars(trim($dept_data['dept_event_title']));
    }

    $query = $conn->query("SELECT * FROM event_details WHERE LOWER(TRIM(department)) = LOWER(TRIM('$safe_active_dept')) ORDER BY id ASC");
    if($query && $query->num_rows > 0) {
        while($row = $query->fetch_assoc()) {
            $name = trim($row['event_name']); $cat = trim($row['category']);
            $time = (isset($row['event_time']) && trim($row['event_time']) != '-' && strtolower(trim($row['event_time'])) != 'not set') ? trim($row['event_time']) : '';
            $event_timings[$name] = $time; 
            $badge = $time ? "<span class='time-badge'><i class='fas fa-clock'></i> $time</span>" : "";
            $input_name = ($cat == 'Technical') ? 'tech_events[]' : 'non_tech_events[]';
            $id = str_replace(' ', '_', $name); 
            $html = "<div class='event-box form-check'><input class='form-check-input event-checkbox' type='checkbox' name='$input_name' value='$name' id='evt_$id' data-time='$time'><label class='form-check-label d-flex align-items-center' for='evt_$id'>$name $badge</label></div>";
            if($cat == 'Technical') { $tech_html .= $html; } else { $nontech_html .= $html; }
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && $is_registration_active === 1) {
    
    // Google reCAPTCHA Verification 
    $recaptcha_secret = "6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe"; // Default test secret key
    $recaptcha_response = isset($_POST['g-recaptcha-response']) ? $_POST['g-recaptcha-response'] : '';
    $verify_url = "https://www.google.com/recaptcha/api/siteverify?secret={$recaptcha_secret}&response={$recaptcha_response}";
    
    $captcha_success = true; 
    if (!empty($recaptcha_response)) {
        $response = @file_get_contents($verify_url);
        if ($response) {
            $responseData = json_decode($response);
            if (!$responseData->success) { $captcha_success = false; }
        }
    } else { $captcha_success = false; }

    if (!$captcha_success) {
        $error_msg = "<div class='alert alert-danger shadow-sm'><i class='fas fa-robot me-2'></i> CAPTCHA Verification Failed. Please check the 'I am not a robot' box.</div>";
    } else {
        // text fields are cleaned of any HTML so a name can never run as a script on the dashboards
        foreach (['student_name', 'gender', 'whatsapp', 'email', 'college', 'city', 'course', 'year'] as $clean_key) {
            if (isset($_POST[$clean_key]) && is_string($_POST[$clean_key])) { $_POST[$clean_key] = trim(strip_tags($_POST[$clean_key])); }
        }
        $student_name = $conn->real_escape_string($_POST['student_name']);
        $gender = $conn->real_escape_string($_POST['gender']);
        $whatsapp = $conn->real_escape_string($_POST['whatsapp']);
        $email = strtolower($conn->real_escape_string($_POST['email']));
        $college = $conn->real_escape_string($_POST['college']);
        $city = $conn->real_escape_string($_POST['city']);
        $course = $conn->real_escape_string($_POST['course']);
        $year = $conn->real_escape_string($_POST['year']);
        
        $submitted_tech = isset($_POST['tech_events']) ? $_POST['tech_events'] : [];
        $submitted_non_tech = isset($_POST['non_tech_events']) ? $_POST['non_tech_events'] : [];
        
        $tech_events = !empty($submitted_tech) ? $conn->real_escape_string(implode(", ", $submitted_tech)) : "None";
        $non_tech_events = !empty($submitted_non_tech) ? $conn->real_escape_string(implode(", ", $submitted_non_tech)) : "None";

        $all_submitted_events = array_merge($submitted_tech, $submitted_non_tech);

        if(strlen($whatsapp) !== 10 || !is_numeric($whatsapp)) {
            $error_msg = "<div class='alert alert-danger shadow-sm'><i class='fas fa-exclamation-triangle me-2'></i> Mobile Number must be 10 digits.</div>";
        } elseif(substr($email, -10) !== "@gmail.com") {
            $error_msg = "<div class='alert alert-danger shadow-sm'><i class='fas fa-envelope me-2'></i> Invalid Email. Only <b>@gmail.com</b> is allowed.</div>";
        } else {
            $clash_found = false; $clash_time = ""; $selected_times = [];
            foreach($all_submitted_events as $ev) {
                $ev_trim = trim($ev);
                if(isset($event_timings[$ev_trim]) && $event_timings[$ev_trim] !== '') {
                    $time = $event_timings[$ev_trim];
                    if(in_array($time, $selected_times)) { $clash_found = true; $clash_time = $time; break; }
                    $selected_times[] = $time;
                }
            }

            if($clash_found) {
                $error_msg = "<div class='alert alert-danger shadow-lg premium-alert'><i class='fas fa-clock me-2 fa-spin'></i> <strong>Time Clash!</strong> You selected multiple events starting at <b>$clash_time</b>.</div>";
            } else {
                $past_events = [];
                $check_past = $conn->query("SELECT tech_events, non_tech_events FROM registrations WHERE whatsapp='$whatsapp'");
                
                if($check_past->num_rows > 0) {
                    while($row = $check_past->fetch_assoc()) {
                        $past_events = array_merge($past_events, explode(",", $row['tech_events']), explode(",", $row['non_tech_events']));
                    }
                }
                $past_events = array_map('trim', $past_events);

                $duplicate_found = false; $duplicate_event_name = "";
                foreach($all_submitted_events as $event) {
                    if(in_array(trim($event), $past_events) && trim($event) !== "None" && trim($event) !== "") {
                        $duplicate_found = true; $duplicate_event_name = $event; break; 
                    }
                }

                if($duplicate_found) {
                    $error_msg = "<div class='alert alert-warning shadow-lg premium-alert'><i class='fas fa-user-times me-2'></i> <strong>Duplicate!</strong> You have already registered for <b>$duplicate_event_name</b>.</div>";
                } else {
                    $past_time_clash = false; $clash_past_event = ""; $clash_new_event = ""; $clash_time_val = "";
                    foreach($all_submitted_events as $new_ev) {
                        $new_ev_trim = trim($new_ev);
                        if(isset($event_timings[$new_ev_trim]) && $event_timings[$new_ev_trim] !== '') {
                            $new_time = $event_timings[$new_ev_trim];
                            foreach($past_events as $p_ev) {
                                if($p_ev !== 'None' && $p_ev !== '') {
                                    if(isset($event_timings[$p_ev]) && $event_timings[$p_ev] !== '') {
                                        if($new_time === $event_timings[$p_ev]) {
                                            $past_time_clash = true; $clash_past_event = $p_ev; $clash_new_event = $new_ev_trim; $clash_time_val = $new_time; break 2;
                                        }
                                    }
                                }
                            }
                        }
                    }

                    if($past_time_clash) {
                        $error_msg = "<div class='alert alert-danger shadow-lg premium-alert'><i class='fas fa-exclamation-triangle me-2'></i> <strong>Time Clash Alert!</strong> You have already registered for <b>$clash_past_event</b> which also starts at <b>$clash_time_val</b>. You cannot register for <b>$clash_new_event</b>.</div>";
                    } elseif (empty($all_submitted_events)) {
                        $error_msg = "<div class='alert alert-danger shadow-lg premium-alert'><i class='fas fa-exclamation-circle me-2'></i> Please select at least one event.</div>";
                    } else {
                        
                        $serial_number = "IGO-" . strtoupper(substr(uniqid(), -6));
                        $sql = "INSERT INTO registrations (serial_number, student_name, gender, whatsapp, email, college, city, course, year, tech_events, non_tech_events) 
                                VALUES ('$serial_number', '$student_name', '$gender', '$whatsapp', '$email', '$college', '$city', '$course', '$year', '$tech_events', '$non_tech_events')";

                        if ($conn->query($sql) === TRUE) {
                            
                            // ===============================================
                            // 1. QR CODE GENERATION & EMAIL SENDING
                            // ===============================================
                            $to = $email;
                            $display_title = isset($site_title) ? $site_title : "Igorionz'2K25";
                            $subject = "Registration Confirmed - $display_title";
                            
                            // Dynamically generate QR code using QuickChart API
                            $qr_url = "https://quickchart.io/qr?text=" . urlencode($serial_number) . "&size=250";
                            
                            $mail_html = "
                            <html><head><style>body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #333; background-color: #f4f7f6; padding: 20px; }</style></head>
                            <body>
                                <div style='max-width: 600px; margin: 0 auto; background: white; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.1);'>
                                    <div style='background: linear-gradient(135deg, #FF416C 0%, #FF4B2B 100%); padding: 20px; text-align: center;'>
                                        <h1 style='color: white; margin: 0; font-size: 24px;'>$display_title</h1>
                                        <p style='color: rgba(255,255,255,0.8); margin: 5px 0 0 0;'>$active_department Department Event</p>
                                    </div>
                                    <div style='padding: 30px;'>
                                        <h3 style='margin-top: 0; color: #4a00e0;'>Hello $student_name,</h3>
                                        
                                        <div style='background: #ffe5ea; border: 2px dashed #FF416C; padding: 20px; text-align: center; border-radius: 8px; margin-bottom: 20px;'>
                                            <p style='margin: 0 0 10px 0; font-size: 14px; color: #333;'>Show this QR Code at the registration desk</p>
                                            <img src='$qr_url' alt='QR Code' style='border-radius: 10px; box-shadow: 0 4px 10px rgba(0,0,0,0.1);'>
                                            <h2 style='margin: 15px 0 0 0; color: #FF416C; font-size: 24px; letter-spacing: 2px;'>$serial_number</h2>
                                        </div>
                                        
                                        <p style='font-size: 15px; line-height: 1.5;'>Congratulations! Your registration is successful. Here are your events:</p>
                                        <hr style='border: none; border-top: 1px solid #eee; margin: 20px 0;'>";
                            
                            $event_cards_html = "";
                            foreach($all_submitted_events as $ev) {
                                $raw_ev = trim($ev);
                                if($raw_ev !== "None" && $raw_ev !== "") {
                                    $ev_trim = $conn->real_escape_string($raw_ev);
                                    $v_venue = 'TBD'; $v_date = 'TBD'; $v_time = 'TBD'; $v_org = 'TBD'; $v_coord = 'TBD'; $v_phone = 'TBD';
                                    $ev_qry = $conn->query("SELECT * FROM event_details WHERE event_name='$ev_trim'");
                                    if($ev_qry && $ev_qry->num_rows > 0) {
                                        $ev_data = $ev_qry->fetch_assoc();
                                        $v_venue = ($ev_data['venue'] && $ev_data['venue'] != '-') ? $ev_data['venue'] : 'TBD';
                                        $v_date = (isset($ev_data['event_date']) && $ev_data['event_date'] != '-') ? date('d M Y', strtotime($ev_data['event_date'])) : 'TBD';
                                        $v_time = ($ev_data['event_time'] && $ev_data['event_time'] != '-') ? $ev_data['event_time'] : 'TBD';
                                    }

                                    $card_html = "
                                    <div style='background: #f8faff; border-left: 4px solid #8E54E9; padding: 15px; margin-bottom: 15px; border-radius: 5px;'>
                                        <h4 style='margin: 0 0 5px 0; color: #8E54E9; font-size: 16px;'>$raw_ev</h4>
                                        <p style='margin: 2px 0; font-size: 13px;'><b>📍 Venue:</b> $v_venue | <b>⏰ Time:</b> $v_time</p>
                                    </div>";
                                    $mail_html .= $card_html;
                                    $event_cards_html .= $card_html;
                                }
                            }

                            $mail_html .= "
                                    </div>
                                    <div style='background: #f1f1f1; text-align: center; padding: 15px; font-size: 12px; color: #888;'>This is an automated email. Please do not reply.</div>
                                </div>
                            </body></html>";

                            sendAppMail($to, $student_name, $subject, $mail_html, $display_title);

                            // ===============================================
                            // 2. WHATSAPP API INTEGRATION (UltraMsg)
                            // ===============================================
                            // UltraMsg.com la signup panni unga Instance ID & Token itha replace pannunga:
                            $ultramsg_token = "YOUR_ULTRAMSG_TOKEN"; 
                            $ultramsg_instance = "YOUR_ULTRAMSG_INSTANCE"; 
                            
                            if($ultramsg_token !== "YOUR_ULTRAMSG_TOKEN") {
                                $wa_number = "+91" . $whatsapp; // Indian code assumed
                                $wa_msg = "🎉 *Registration Confirmed!*\n\nHello $student_name,\nYour registration for *$display_title* ($active_department Dept) is successful.\n\nYour Serial No: *$serial_number*\n\nPlease show this serial number or the QR code sent to your email at the event venue.\n\nRegards,\n*$display_title Team*";
                                
                                $curl = curl_init();
                                curl_setopt_array($curl, array(
                                  CURLOPT_URL => "https://api.ultramsg.com/$ultramsg_instance/messages/chat",
                                  CURLOPT_RETURNTRANSFER => true,
                                  CURLOPT_ENCODING => "",
                                  CURLOPT_MAXREDIRS => 10,
                                  CURLOPT_TIMEOUT => 30,
                                  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                                  CURLOPT_CUSTOMREQUEST => "POST",
                                  CURLOPT_POSTFIELDS => http_build_query([
                                      'token' => $ultramsg_token,
                                      'to' => $wa_number,
                                      'body' => $wa_msg
                                  ]),
                                ));
                                curl_exec($curl);
                                curl_close($curl);
                            }

                            // Notify Coordinator
                            if(!empty($active_dept_email)) {
                                $handler_subject = "New Registration: $student_name - $active_department Dept";
                                $handler_html = "<html><body><h3>New Registration: $student_name</h3><p>Serial: $serial_number</p></body></html>";
                                sendAppMail($active_dept_email, $active_department, $handler_subject, $handler_html, $display_title);
                            }

                            $success_msg = "<div class='alert alert-success shadow-lg premium-alert'><i class='fas fa-check-circle me-2 fs-5'></i> <strong>Success!</strong> Welcome <b>$student_name</b>! Your Serial Number is <b>$serial_number</b>. QR Code and confirmation sent to email & WhatsApp.</div>";
                        } else {
                            $error_msg = "<div class='alert alert-danger shadow-lg premium-alert'><i class='fas fa-times-circle me-2'></i> Error: " . $conn->error . "</div>";
                        }
                    }
                }
            }
        }
    }
}
$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $site_title ?> - Ultimate Registration</title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css">
    <link href="assets/css/poppins.css" rel="stylesheet">
    
    <script src="https://www.google.com/recaptcha/api.js" async defer></script>

    <style>
        * { font-family: 'Poppins', sans-serif; box-sizing: border-box; }
        html { scrollbar-width: thin; scrollbar-color: rgba(255,255,255,0.5) transparent; }
        ::-webkit-scrollbar { width: 8px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.5); border-radius: 10px; }
        body { margin: 0; padding: 20px 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #1f1c2c 0%, #928DAB 100%); overflow-x: hidden; position: relative; }
        .bg-orb { position: absolute; border-radius: 50%; filter: blur(60px); z-index: -1; animation: floatOrb 20s infinite alternate cubic-bezier(0.45, 0.05, 0.55, 0.95); }
        .orb-1 { top: -10%; left: -10%; width: 50vw; height: 50vw; background: #FF416C; }
        .orb-2 { bottom: -10%; right: -10%; width: 60vw; height: 60vw; background: #8E54E9; animation-delay: -5s; }
        .orb-3 { top: 30%; left: 60%; width: 40vw; height: 40vw; background: #00c6ff; animation-delay: -10s; }
        @keyframes floatOrb { 0% { transform: translate(0, 0) scale(1) rotate(0deg); } 50% { transform: translate(100px, 50px) scale(1.2) rotate(180deg); } 100% { transform: translate(-50px, 150px) scale(0.9) rotate(360deg); } }
        .form-card { background: rgba(255, 255, 255, 0.85); backdrop-filter: blur(25px); border-radius: 25px; box-shadow: 0 25px 50px rgba(0,0,0,0.3); border: 1px solid rgba(255, 255, 255, 0.4); animation: popCard 1s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards; overflow: hidden; }
        @keyframes popCard { 0% { opacity: 0; transform: scale(0.9) translateY(40px); } 100% { opacity: 1; transform: scale(1) translateY(0); } }
        .form-header { background: linear-gradient(135deg, #FF416C 0%, #FF4B2B 100%); color: white; padding: 35px 20px; text-align: center; position: relative; overflow: hidden; }
        .category-title { color: #4a00e0; font-weight: 700; font-size: 1.2rem; border-bottom: 2px dashed rgba(74, 0, 224, 0.3); padding-bottom: 10px; margin: 35px 0 25px; display: inline-block; width: 100%; }
        .anim-row { opacity: 0; transform: translateY(20px); animation: fadeUp 0.6s ease forwards; }
        .delay-1 { animation-delay: 0.2s; } .delay-2 { animation-delay: 0.4s; } .delay-3 { animation-delay: 0.6s; }
        @keyframes fadeUp { to { opacity: 1; transform: translateY(0); } }
        .form-control, .form-select { border-radius: 15px; border: 2px solid #e0e0e0; padding: 15px; background: rgba(255, 255, 255, 0.9); font-weight: 500; transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1); height: calc(3.5rem + 10px); }
        .form-control:focus, .form-select:focus { border-color: #8E54E9; box-shadow: 0 10px 20px rgba(142, 84, 233, 0.15); transform: translateY(-3px); background: #ffffff; }
        .event-box { background: white; padding: 15px 20px; border-radius: 15px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); margin-bottom: 15px; border: 2px solid transparent; transition: all 0.4s ease; display: flex; align-items: center; cursor: pointer; }
        .event-box:hover { transform: translateY(-5px) scale(1.02); box-shadow: 0 10px 25px rgba(0,0,0,0.1); }
        .form-check-input { width: 1.5em; height: 1.5em; cursor: pointer; margin-top: 0; margin-right: 15px; transition: 0.3s; }
        .form-check-input:checked { background-color: #FF416C; border-color: #FF416C; transform: scale(1.2); }
        .form-check-label { cursor: pointer; font-weight: 600; width: 100%; display: flex; align-items: center; justify-content: space-between; margin:0;}
        .event-box.selected-event { border-color: #FF416C; background: linear-gradient(to right, #fff5f7, #ffffff); box-shadow: 0 10px 25px rgba(255, 65, 108, 0.2); }
        .event-box.selected-event .form-check-label { color: #FF416C; }
        .time-badge { background: linear-gradient(135deg, #f5af19 0%, #f12711 100%); color: white; padding: 5px 12px; border-radius: 20px; font-size: 0.75rem; font-weight: 800; letter-spacing: 0.5px; box-shadow: 0 0 10px rgba(241, 39, 17, 0.5); animation: neonPulse 1.5s infinite alternate; }
        @keyframes neonPulse { 0% { transform: scale(1); box-shadow: 0 0 10px rgba(241, 39, 17, 0.4); } 100% { transform: scale(1.1); box-shadow: 0 0 20px rgba(241, 39, 17, 0.8); } }
        .btn-submit { background: linear-gradient(135deg, #8E54E9 0%, #4776E6 100%); border: none; color: white; padding: 15px 40px; font-size: 1.1rem; font-weight: 700; border-radius: 50px; transition: all 0.4s ease; box-shadow: 0 10px 30px rgba(71, 118, 230, 0.4); text-transform: uppercase; letter-spacing: 1px; position: relative; overflow: hidden; }
        .btn-submit:hover { transform: translateY(-5px) scale(1.05); box-shadow: 0 15px 40px rgba(71, 118, 230, 0.6); color: white; }
    </style>
</head>
<body>

<div class="bg-orb orb-1"></div>
<div class="bg-orb orb-2"></div>
<div class="bg-orb orb-3"></div>

<div class="container">
    <div class="row justify-content-center">
        <div class="col-lg-9 col-md-11 col-sm-12">
            
            <?= $success_msg; ?>
            <?= $error_msg; ?>

            <?php if($is_registration_active === 0 || $active_department === 'None' || empty($active_department)): ?>
                <div class="card border-0 form-card text-center p-5">
                    <div class="my-5">
                        <i class="fas fa-lock text-danger mb-4" style="font-size: 5rem; filter: drop-shadow(0 10px 15px rgba(220,53,69,0.3));"></i>
                        <h2 class="fw-bold text-dark" style="font-size: 2.5rem;">Registration is Offline</h2>
                        <p class="text-muted fs-5 mt-3">The registration portal is currently closed. Please wait for the department to activate it.</p>
                        <div class="mt-4">
                            <a href="track.php" class="btn btn-outline-primary rounded-pill px-4 fw-bold"><i class="fas fa-search me-2"></i>Track Registration Status</a>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="card border-0 form-card">
                    <div class="form-header">
                        <h1 class="fw-bold mb-1" style="text-shadow: 2px 2px 4px rgba(0,0,0,0.3); font-size: 2.5rem;"><?= $site_title ?></h1>
                        <p class="mb-0 fs-5"><i class="fas fa-rocket me-2"></i><b><?= $active_department_display ?></b> Department Event</p>
                    </div>
                    
                    <div id="landingPageSection" class="card-body p-4 p-md-5 bg-white bg-opacity-75 text-center">
                        <h4 class="fw-bold text-primary mb-3"><i class="fas fa-envelope-open-text me-2"></i>Invitation</h4>
                        <p class="text-muted fs-5 mb-4" style="line-height: 1.6;"><?= nl2br(htmlspecialchars($invitation_text)) ?></p>

                        <?php if(!empty($poster_image)): ?>
                        <div class="mb-5"><img src="uploads/<?= $poster_image ?>" class="img-fluid rounded-4 shadow-lg" alt="Event Poster" style="max-height: 600px; width: 100%; object-fit: contain; background: #000; border: 3px solid #8E54E9;"></div>
                        <?php else: ?>
                        <div class="p-5 bg-light rounded-4 shadow-sm mb-5 border border-dashed border-2"><i class="fas fa-image fa-3x text-muted mb-3"></i><h5 class="text-muted fw-bold">Event Poster</h5><p class="text-muted small">No poster uploaded.</p></div>
                        <?php endif; ?>

                        <?php if(!empty(trim($dept_rules_text))): ?>
                        <div class="text-start p-4 border rounded-4 shadow-sm mb-4 mx-auto" style="background: #fff8f8; border-left: 5px solid #FF416C !important; max-width: 800px;">
                            <h5 class="fw-bold text-danger mb-3"><i class="fas fa-exclamation-circle me-2"></i>Rules & Regulations</h5>
                            <div class="text-dark fw-medium" style="font-size: 0.95rem; line-height: 1.8;"><?= nl2br(htmlspecialchars($dept_rules_text)) ?></div>
                        </div>
                        <?php endif; ?>

                        <div class="d-flex justify-content-center align-items-center mt-4 mb-4">
                            <div class="form-check text-start">
                                <input class="form-check-input" type="checkbox" id="agreeRulesCheckbox" style="width: 22px; height: 22px; cursor: pointer; margin-top: 2px;">
                                <label class="form-check-label fw-bold text-dark fs-6 ms-2" for="agreeRulesCheckbox" style="cursor: pointer; user-select: none;">
                                    I have read and agree to all the rules and regulations.
                                </label>
                            </div>
                        </div>

                        <div><button type="button" id="proceedToRegBtn" class="btn btn-submit mb-3" style="opacity: 0.6; pointer-events: none;">Proceed to Registration <i class="fas fa-arrow-right ms-2"></i></button></div>
                        
                        <div class="mt-2 border-top pt-3"><a href="track.php" class="text-decoration-none text-primary fw-bold"><i class="fas fa-search me-1"></i> Already registered? Track Status here</a></div>
                    </div>

                    <div id="registrationFormSection" class="card-body p-4 p-md-5 bg-white bg-opacity-75" style="display: none;">
                        <button type="button" id="backToRulesBtn" class="btn btn-sm btn-light rounded-pill mb-4 shadow-sm border fw-bold text-muted"><i class="fas fa-arrow-left me-1"></i> Back to Rules</button>

                        <form action="" method="POST" class="needs-validation" id="registrationForm" novalidate>
                            <div class="anim-row delay-1">
                                <h5 class="category-title"><i class="fas fa-user-astronaut me-2"></i>Personal Details</h5>
                                <div class="row g-4">
                                    <div class="col-md-6"><div class="form-floating"><input type="text" class="form-control" name="student_name" id="studentName" placeholder="Name" required><label><i class="fas fa-user text-primary me-2"></i>Student Name</label></div></div>
                                    <div class="col-md-6"><div class="form-floating"><select class="form-select" name="gender" id="gender" required><option value="" disabled selected>Select Gender</option><option value="Male">Male</option><option value="Female">Female</option><option value="Other">Other</option></select><label><i class="fas fa-venus-mars text-danger me-2"></i>Gender</label></div></div>
                                    <div class="col-md-6"><div class="form-floating"><input type="tel" class="form-control" name="whatsapp" placeholder="WhatsApp Number" pattern="[0-9]{10}" maxlength="10" required><label><i class="fab fa-whatsapp text-success me-2"></i>WhatsApp Number</label></div></div>
                                    <div class="col-md-6"><div class="form-floating"><input type="email" class="form-control" name="email" placeholder="Email-id" pattern="^[a-zA-Z0-9._%+\-]+@gmail\.com$" required><label><i class="fas fa-envelope text-warning me-2"></i>Email-id (@gmail.com only)</label></div></div>
                                </div>
                            </div>

                            <div class="anim-row delay-2">
                                <h5 class="category-title"><i class="fas fa-university me-2"></i>Academic Details</h5>
                                <div class="row g-4">
                                    <div class="col-md-6"><div class="form-floating"><input type="text" class="form-control" name="college" placeholder="College Name" required><label><i class="fas fa-school text-info me-2"></i>College Name</label></div></div>
                                    <div class="col-md-6"><div class="form-floating"><input type="text" class="form-control" name="city" placeholder="City/Town" required><label><i class="fas fa-map-marker-alt text-danger me-2"></i>City / Town</label></div></div>
                                    <div class="col-md-6"><div class="form-floating"><input type="text" class="form-control" name="course" placeholder="Course" required><label><i class="fas fa-book-open text-primary me-2"></i>Course / Department</label></div></div>
                                    <div class="col-md-6"><div class="form-floating"><select class="form-select" name="year" required><option value="" disabled selected>Select Year</option><option value="1st Year">1st Year</option><option value="2nd Year">2nd Year</option><option value="3rd Year">3rd Year</option></select><label><i class="fas fa-calendar-alt text-success me-2"></i>Year of Study</label></div></div>
                                </div>
                            </div>

                            <div class="anim-row delay-3">
                                <h5 class="category-title"><i class="fas fa-trophy me-2"></i>Select <?= $active_department ?> Events</h5>
                                <div class="row g-4 mb-4">
                                    <div class="col-md-6"><div class="p-4 border rounded-4 bg-light shadow-sm h-100"><h5 class="fw-bold mb-4" style="color: #4776E6;"><i class="fas fa-laptop-code me-2"></i>Technical</h5><?= !empty($tech_html) ? $tech_html : "<p class='text-muted small'>No technical events added yet.</p>" ?></div></div>
                                    <div class="col-md-6"><div class="p-4 border rounded-4 bg-light shadow-sm h-100"><h5 class="fw-bold mb-4" style="color: #11998e;"><i class="fas fa-camera-retro me-2"></i>Non-Technical</h5><?= !empty($nontech_html) ? $nontech_html : "<p class='text-muted small'>No non-technical events added yet.</p>" ?></div></div>
                                </div>
                                
                                <!-- Google reCAPTCHA widget -->
                                <div class="d-flex justify-content-center mt-4 mb-4">
                                    <div class="g-recaptcha" data-sitekey="6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI"></div>
                                </div>

                                <div class="text-center mt-2"><button type="submit" class="btn btn-submit"><i class="fas fa-paper-plane me-2 fs-5"></i> Confirm Registration</button></div>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Claim certificate + lunch token (always available, even when registration is closed) -->
            <div class="card border-0 form-card mt-4 mb-4" id="claimSection">
                <div class="card-body p-4 text-center">
                    <h5 class="fw-bold mb-1"><i class="fas fa-award text-warning me-2"></i>Claim your Certificate &amp; Lunch Token</h5>
                    <p class="small text-muted mb-3">Unlocked after both validations (check-in and completion) are done at an event. Your check-in and completion times are shown after you sign in below.</p>
                    <form method="POST" action="track.php" class="row g-2 justify-content-center text-start">
                        <input type="hidden" name="track_status" value="1">
                        <div class="col-md-5"><input type="text" name="serial_number" class="form-control rounded-pill px-3" placeholder="Serial number (IGO-XXXXXX)" required></div>
                        <div class="col-md-4"><input type="tel" name="whatsapp" class="form-control rounded-pill px-3" placeholder="WhatsApp number" pattern="[0-9]{10}" maxlength="10" required></div>
                        <div class="col-md-3 d-grid"><button type="submit" class="btn btn-submit py-2 px-3" style="font-size: 1rem;"><i class="fas fa-unlock-alt me-1"></i> Claim</button></div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<?php if($is_registration_active === 1): ?>
<script>
    document.addEventListener("DOMContentLoaded", function() {
        const forms = document.querySelectorAll('.needs-validation')
        Array.from(forms).forEach(form => {
            form.addEventListener('submit', event => {
                var response = grecaptcha.getResponse();
                if(response.length == 0) { 
                    alert("Please verify that you are not a robot."); 
                    event.preventDefault(); event.stopPropagation(); return false;
                }
                if (!form.checkValidity()) { event.preventDefault(); event.stopPropagation(); }
                form.classList.add('was-validated');
            }, false)
        });

        const agreeCheckbox = document.getElementById('agreeRulesCheckbox');
        const proceedBtn = document.getElementById('proceedToRegBtn');
        const landingSection = document.getElementById('landingPageSection');
        const regSection = document.getElementById('registrationFormSection');
        const backBtn = document.getElementById('backToRulesBtn');

        if(agreeCheckbox && proceedBtn) {
            agreeCheckbox.addEventListener('change', function() {
                if(this.checked) { proceedBtn.style.opacity = '1'; proceedBtn.style.pointerEvents = 'auto'; } 
                else { proceedBtn.style.opacity = '0.6'; proceedBtn.style.pointerEvents = 'none'; }
            });
            proceedBtn.addEventListener('click', function() {
                landingSection.style.display = 'none'; regSection.style.display = 'block'; window.scrollTo(0, 0);
            });
        }

        if(backBtn) {
            backBtn.addEventListener('click', function() {
                regSection.style.display = 'none'; landingSection.style.display = 'block'; window.scrollTo(0, 0);
            });
        }

        const eventCheckboxes = document.querySelectorAll('.event-checkbox');
        eventCheckboxes.forEach(box => {
            box.addEventListener('change', function() {
                let parentBox = this.closest('.event-box');
                if(this.checked) { parentBox.classList.add('selected-event'); } else { parentBox.classList.remove('selected-event'); }
                if(this.checked) {
                    let selectedTime = this.getAttribute('data-time');
                    if(!selectedTime || selectedTime.trim() === "") return;
                    let conflictFound = false; let conflictingEventName = "";

                    eventCheckboxes.forEach(otherBox => {
                        if(otherBox !== this && otherBox.checked) {
                            if(otherBox.getAttribute('data-time') === selectedTime) { conflictFound = true; conflictingEventName = otherBox.value; }
                        }
                    });

                    if(conflictFound) {
                        alert("⚠️ Time Clash Alert!\n\nBoth '" + this.value + "' and '" + conflictingEventName + "' start at exactly the same time (" + selectedTime + ").\n\nYou can only register for one of these events.");
                        this.checked = false; parentBox.classList.remove('selected-event'); 
                    }
                }
            });
        });
    });
</script>
<?php endif; ?>
</body>
</html>
