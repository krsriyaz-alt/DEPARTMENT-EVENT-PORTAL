<?php
// ==========================================================
// CERTIFICATE LIBRARY — shared by cert_designer.php and certificate.php
// Canvas is fixed at 960 x 680 px. A template is JSON: {canvas:{...}, elements:[...]}
// ==========================================================

function cert_fonts() {
    return [
        'Playfair Display'   => ':wght@400;700;900',
        'Great Vibes'        => '',
        'Cinzel'             => ':wght@400;700',
        'Montserrat'         => ':wght@400;700',
        'Poppins'            => ':wght@400;600;700',
        'Pacifico'           => '',
        'Dancing Script'     => ':wght@400;700',
        'Lora'               => ':wght@400;700',
        'Merriweather'       => ':wght@400;700',
        'Roboto'             => ':wght@400;700',
        'Oswald'             => ':wght@400;700',
        'Raleway'            => ':wght@400;700',
        'Cormorant Garamond' => ':wght@400;700',
        'Abril Fatface'      => '',
        'Allura'             => '',
        'Parisienne'         => '',
        'Satisfy'            => '',
        'Libre Baskerville'  => ':wght@400;700',
        'Josefin Sans'       => ':wght@400;700',
        'Lobster'            => '',
    ];
}

function cert_fonts_url() {
    $parts = [];
    foreach (cert_fonts() as $name => $spec) {
        $parts[] = 'family=' . str_replace(' ', '+', $name) . $spec;
    }
    return 'https://fonts.googleapis.com/css2?' . implode('&', $parts) . '&display=swap';
}

// ---------- element builders ----------
function cert_t($text, $x, $y, $w, $h, $font, $size, $color, $o = []) {
    return array_merge([
        'type' => 'text', 'text' => $text, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h,
        'font' => $font, 'size' => $size, 'color' => $color, 'weight' => '400', 'italic' => false,
        'align' => 'center', 'valign' => 'middle', 'letterSpacing' => 0, 'lineHeight' => 1.2,
        'uppercase' => false, 'autoFit' => false, 'rotate' => 0, 'opacity' => 1,
    ], $o);
}
function cert_r($x, $y, $w, $h, $o = []) {
    return array_merge([
        'type' => 'shape', 'shape' => 'rect', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h,
        'fill' => '', 'fill2' => '', 'gradAngle' => 90, 'borderWidth' => 0, 'borderColor' => '#000000',
        'borderStyle' => 'solid', 'radius' => 0, 'rotate' => 0, 'opacity' => 1,
    ], $o);
}
function cert_sign($source, $x, $y, $w = 200, $h = 55) {
    return ['type' => 'sign', 'source' => $source, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'fit' => 'contain', 'rotate' => 0, 'opacity' => 1];
}
function cert_sign_block($cx, $source, $nameKey, $role, $color, $font, $roleColor, $dy = 0) {
    return [
        cert_sign($source, $cx - 100, 545 - $dy),
        cert_r($cx - 115, 604 - $dy, 230, 2, ['fill' => $color]),
        cert_t('{{' . $nameKey . '}}', $cx - 115, 610 - $dy, 230, 22, $font, 14, $color, ['weight' => '700', 'autoFit' => true]),
        cert_t($role, $cx - 115, 632 - $dy, 230, 16, 'Poppins', 10, $roleColor, ['uppercase' => true, 'letterSpacing' => 1]),
    ];
}

function cert_presets() {
    $P = [];

    // 1. CLASSIC GOLD
    $P['classic'] = ['name' => 'Classic Gold', 'config' => [
        'canvas' => ['bg' => '#fffdf7', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(14, 14, 932, 652, ['borderWidth' => 3, 'borderColor' => '#c9a24b']),
            cert_r(22, 22, 916, 636, ['borderWidth' => 1, 'borderColor' => '#c9a24b']),
            cert_t('★', 380, 38, 200, 44, 'Playfair Display', 30, '#c9a24b'),
            cert_t('{{site_title}}', 80, 82, 800, 50, 'Playfair Display', 36, '#22314a', ['weight' => '900', 'uppercase' => true, 'letterSpacing' => 2, 'autoFit' => true]),
            cert_t('Certificate of Participation', 80, 134, 800, 28, 'Playfair Display', 17, '#c9a24b', ['uppercase' => true, 'letterSpacing' => 4]),
            cert_t('This is to certify that', 80, 190, 800, 24, 'Poppins', 15, '#555555'),
            cert_t('{{student_name}}', 80, 218, 800, 76, 'Great Vibes', 56, '#22314a', ['autoFit' => true]),
            cert_t('of {{college}}, {{course}} has actively participated in', 80, 300, 800, 26, 'Poppins', 15, '#555555', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 338, 800, 56, 'Playfair Display', 28, '#8a6d1f', ['weight' => '700', 'autoFit' => true]),
            cert_t('organized by the {{department}} Department', 80, 400, 800, 26, 'Poppins', 15, '#555555', ['autoFit' => true]),
            cert_t('Dated: {{date}}  •  Serial: {{serial}}', 80, 438, 800, 22, 'Poppins', 12, '#777777'),
        ], cert_sign_block(185, 'hod', 'hod_name', 'Head of Department', '#22314a', 'Playfair Display', '#888888'),
           cert_sign_block(775, 'handler', 'coordinator_name', 'Event Coordinator', '#22314a', 'Playfair Display', '#888888')),
    ]];

    // 2. ROYAL BLUE
    $P['royal'] = ['name' => 'Royal Blue', 'config' => [
        'canvas' => ['bg' => '#ffffff', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(0, 0, 960, 680, ['borderWidth' => 18, 'borderColor' => '#0b2a5b']),
            cert_r(22, 22, 916, 636, ['borderWidth' => 3, 'borderColor' => '#d4a937']),
            cert_r(0, 0, 40, 40, ['fill' => '#d4a937']), cert_r(920, 0, 40, 40, ['fill' => '#d4a937']),
            cert_r(0, 640, 40, 40, ['fill' => '#d4a937']), cert_r(920, 640, 40, 40, ['fill' => '#d4a937']),
            cert_t('✦', 380, 44, 200, 40, 'Cinzel', 28, '#d4a937'),
            cert_t('{{site_title}}', 80, 84, 800, 50, 'Cinzel', 36, '#0b2a5b', ['weight' => '700', 'letterSpacing' => 3, 'autoFit' => true]),
            cert_t('Certificate of Achievement', 80, 136, 800, 28, 'Cinzel', 16, '#d4a937', ['uppercase' => true, 'letterSpacing' => 5]),
            cert_t('This is proudly presented to', 80, 190, 800, 24, 'Poppins', 15, '#445566'),
            cert_t('{{student_name}}', 80, 218, 800, 76, 'Great Vibes', 58, '#b8892b', ['autoFit' => true]),
            cert_t('of {{college}}, {{course}} for participating in', 80, 300, 800, 26, 'Poppins', 15, '#445566', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 338, 800, 56, 'Cinzel', 28, '#0b2a5b', ['weight' => '700', 'autoFit' => true]),
            cert_t('organized by the {{department}} Department', 80, 400, 800, 26, 'Poppins', 15, '#445566', ['autoFit' => true]),
            cert_t('Dated: {{date}}  •  Serial: {{serial}}', 80, 438, 800, 22, 'Poppins', 12, '#7a8594'),
        ], cert_sign_block(190, 'hod', 'hod_name', 'Head of Department', '#0b2a5b', 'Cinzel', '#7a8594'),
           cert_sign_block(770, 'handler', 'coordinator_name', 'Event Coordinator', '#0b2a5b', 'Cinzel', '#7a8594')),
    ]];

    // 3. MODERN TEAL
    $P['modern'] = ['name' => 'Modern Teal', 'config' => [
        'canvas' => ['bg' => '#ffffff', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(800, -90, 260, 260, ['shape' => 'ellipse', 'fill' => '#13a8a0', 'opacity' => 0.12]),
            cert_r(790, 520, 240, 240, ['shape' => 'ellipse', 'fill' => '#0b6e99', 'opacity' => 0.1]),
            cert_r(0, 0, 120, 680, ['fill' => '#13a8a0', 'fill2' => '#0b6e99', 'gradAngle' => 180]),
            cert_t('{{site_title}}', 170, 60, 720, 50, 'Montserrat', 30, '#12343b', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 3, 'align' => 'left', 'autoFit' => true]),
            cert_t('Certificate of Participation', 170, 112, 720, 26, 'Montserrat', 15, '#13a8a0', ['uppercase' => true, 'letterSpacing' => 4, 'align' => 'left']),
            cert_t('This certificate is awarded to', 170, 185, 720, 24, 'Poppins', 15, '#5a6b73', ['align' => 'left']),
            cert_t('{{student_name}}', 170, 212, 720, 70, 'Montserrat', 42, '#13a8a0', ['weight' => '700', 'align' => 'left', 'autoFit' => true]),
            cert_t('of {{college}}, {{course}}', 170, 290, 720, 26, 'Poppins', 15, '#5a6b73', ['align' => 'left', 'autoFit' => true]),
            cert_t('for actively participating in', 170, 322, 720, 24, 'Poppins', 15, '#5a6b73', ['align' => 'left']),
            cert_t('{{event_name}}', 170, 350, 720, 56, 'Montserrat', 28, '#12343b', ['weight' => '700', 'align' => 'left', 'autoFit' => true]),
            cert_t('Organized by the {{department}} Department', 170, 412, 720, 26, 'Poppins', 14, '#5a6b73', ['align' => 'left', 'autoFit' => true]),
            cert_t('Dated: {{date}}  •  Serial: {{serial}}', 170, 446, 720, 22, 'Poppins', 12, '#8a98a0', ['align' => 'left']),
        ], cert_sign_block(300, 'hod', 'hod_name', 'Head of Department', '#12343b', 'Montserrat', '#8a98a0'),
           cert_sign_block(770, 'handler', 'coordinator_name', 'Event Coordinator', '#12343b', 'Montserrat', '#8a98a0')),
    ]];

    // 4. ELEGANT MAROON
    $P['elegant'] = ['name' => 'Elegant Maroon', 'config' => [
        'canvas' => ['bg' => '#fff9f2', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(16, 16, 928, 648, ['borderWidth' => 2, 'borderColor' => '#6e1a37']),
            cert_r(26, 26, 908, 628, ['borderWidth' => 1, 'borderColor' => '#b8892b', 'borderStyle' => 'dashed']),
            cert_r(5, 5, 24, 24, ['shape' => 'ellipse', 'fill' => '#6e1a37', 'borderWidth' => 3, 'borderColor' => '#b8892b']),
            cert_r(931, 5, 24, 24, ['shape' => 'ellipse', 'fill' => '#6e1a37', 'borderWidth' => 3, 'borderColor' => '#b8892b']),
            cert_r(5, 651, 24, 24, ['shape' => 'ellipse', 'fill' => '#6e1a37', 'borderWidth' => 3, 'borderColor' => '#b8892b']),
            cert_r(931, 651, 24, 24, ['shape' => 'ellipse', 'fill' => '#6e1a37', 'borderWidth' => 3, 'borderColor' => '#b8892b']),
            cert_t('{{site_title}}', 80, 70, 800, 50, 'Cinzel', 34, '#6e1a37', ['weight' => '700', 'letterSpacing' => 3, 'autoFit' => true]),
            cert_t('Certificate of Appreciation', 80, 124, 800, 28, 'Cinzel', 16, '#b8892b', ['uppercase' => true, 'letterSpacing' => 5]),
            cert_t('This certificate is gracefully presented to', 80, 186, 800, 24, 'Lora', 15, '#5b4b4b', ['italic' => true]),
            cert_t('{{student_name}}', 80, 214, 800, 76, 'Great Vibes', 58, '#6e1a37', ['autoFit' => true]),
            cert_t('of {{college}}, {{course}} for taking part in', 80, 298, 800, 26, 'Lora', 15, '#5b4b4b', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 336, 800, 56, 'Cinzel', 28, '#b8892b', ['weight' => '700', 'autoFit' => true]),
            cert_t('organized by the {{department}} Department', 80, 398, 800, 26, 'Lora', 15, '#5b4b4b', ['autoFit' => true]),
            cert_t('Dated: {{date}}  •  Serial: {{serial}}', 80, 436, 800, 22, 'Poppins', 12, '#8a7a7a'),
        ], cert_sign_block(190, 'hod', 'hod_name', 'Head of Department', '#6e1a37', 'Cinzel', '#8a7a7a'),
           cert_sign_block(770, 'handler', 'coordinator_name', 'Event Coordinator', '#6e1a37', 'Cinzel', '#8a7a7a')),
    ]];

    // 5. MINIMAL MONO
    $P['minimal'] = ['name' => 'Minimal Mono', 'config' => [
        'canvas' => ['bg' => '#ffffff', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(24, 24, 912, 632, ['borderWidth' => 1, 'borderColor' => '#111111']),
            cert_t('{{site_title}}', 80, 74, 800, 44, 'Playfair Display', 26, '#111111', ['uppercase' => true, 'letterSpacing' => 6, 'autoFit' => true]),
            cert_t('Certificate of Participation', 80, 122, 800, 24, 'Poppins', 12, '#111111', ['uppercase' => true, 'letterSpacing' => 8]),
            cert_t('This is to certify that', 80, 200, 800, 24, 'Poppins', 13, '#444444'),
            cert_t('{{student_name}}', 80, 226, 800, 66, 'Playfair Display', 44, '#111111', ['italic' => true, 'autoFit' => true]),
            cert_r(280, 296, 400, 1, ['fill' => '#111111']),
            cert_t('of {{college}}, {{course}} has participated in', 80, 312, 800, 26, 'Poppins', 13, '#444444', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 346, 800, 54, 'Playfair Display', 26, '#111111', ['weight' => '700', 'autoFit' => true]),
            cert_t('organized by the {{department}} Department', 80, 404, 800, 26, 'Poppins', 13, '#444444', ['autoFit' => true]),
            cert_t('{{date}}  /  {{serial}}', 80, 442, 800, 22, 'Poppins', 11, '#888888', ['letterSpacing' => 2]),
        ], cert_sign_block(190, 'hod', 'hod_name', 'Head of Department', '#111111', 'Playfair Display', '#888888'),
           cert_sign_block(770, 'handler', 'coordinator_name', 'Event Coordinator', '#111111', 'Playfair Display', '#888888')),
    ]];

    // 6. VIBRANT FESTIVE
    $P['vibrant'] = ['name' => 'Vibrant Festive', 'config' => [
        'canvas' => ['bg' => '#ffffff', 'bg2' => '', 'gradAngle' => 90, 'bgImage' => '', 'bgImageOpacity' => 1],
        'elements' => array_merge([
            cert_r(-70, 90, 170, 170, ['shape' => 'ellipse', 'fill' => '#7b2ff7', 'opacity' => 0.08]),
            cert_r(850, 420, 170, 170, ['shape' => 'ellipse', 'fill' => '#e8438b', 'opacity' => 0.1]),
            cert_r(0, 0, 960, 34, ['fill' => '#7b2ff7', 'fill2' => '#e8438b', 'gradAngle' => 90]),
            cert_r(0, 646, 960, 34, ['fill' => '#e8438b', 'fill2' => '#7b2ff7', 'gradAngle' => 90]),
            cert_t('{{site_title}}', 80, 66, 800, 50, 'Poppins', 34, '#2b1a5e', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 2, 'autoFit' => true]),
            cert_t('Certificate of Participation', 80, 120, 800, 28, 'Poppins', 16, '#e8438b', ['weight' => '700', 'uppercase' => true, 'letterSpacing' => 4]),
            cert_t('Congratulations to', 80, 184, 800, 24, 'Poppins', 15, '#555555'),
            cert_t('{{student_name}}', 80, 212, 800, 76, 'Pacifico', 46, '#e8438b', ['autoFit' => true]),
            cert_t('of {{college}}, {{course}} for participating in', 80, 296, 800, 26, 'Poppins', 15, '#555555', ['autoFit' => true]),
            cert_t('{{event_name}}', 80, 334, 800, 56, 'Poppins', 28, '#7b2ff7', ['weight' => '700', 'autoFit' => true]),
            cert_t('organized by the {{department}} Department', 80, 396, 800, 26, 'Poppins', 15, '#555555', ['autoFit' => true]),
            cert_t('Dated: {{date}}  •  Serial: {{serial}}', 80, 432, 800, 22, 'Poppins', 12, '#888888'),
        ], cert_sign_block(190, 'hod', 'hod_name', 'Head of Department', '#2b1a5e', 'Poppins', '#888888', 14),
           cert_sign_block(770, 'handler', 'coordinator_name', 'Event Coordinator', '#2b1a5e', 'Poppins', '#888888', 14)),
    ]];

    // 7. EMERALD PRESTIGE (NEW)
    $P['emerald'] = ['name' => 'Emerald Prestige', 'config' => [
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

    // 8. CYBER TECH DARK (NEW)
    $P['cyber'] = ['name' => 'Cyber Tech Dark', 'config' => [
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

    // 9. SUNSET CORAL RIBBON (NEW)
    $P['sunset'] = ['name' => 'Sunset Coral', 'config' => [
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

    // 10. VINTAGE PARCHMENT (NEW)
    $P['vintage'] = ['name' => 'Vintage Parchment', 'config' => [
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

    // 11. IMPERIAL PURPLE & GOLD (NEW)
    $P['imperial'] = ['name' => 'Imperial Purple', 'config' => [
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

    // 12. ROSE GOLD ELEGANCE (NEW)
    $P['rosegold'] = ['name' => 'Rose Gold Elegance', 'config' => [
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

    // 13. BLANK CANVAS (START FROM SCRATCH) (NEW)
    $P['blank'] = ['name' => 'Blank Canvas (Start Fresh)', 'config' => [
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

    return $P;
}

if (!function_exists('upload_limit_bytes')) {
    // the smaller of PHP's upload_max_filesize / post_max_size (minus a little for the other form fields)
    function upload_limit_bytes() {
        $conv = function ($v) { $v = trim((string)$v); $n = (int)$v; $u = strtolower(substr($v, -1)); if ($u === 'g') $n *= 1073741824; elseif ($u === 'm') $n *= 1048576; elseif ($u === 'k') $n *= 1024; return $n; };
        $a = $conv(ini_get('upload_max_filesize')); $b = $conv(ini_get('post_max_size'));
        $m = min($a > 0 ? $a : PHP_INT_MAX, $b > 0 ? $b : PHP_INT_MAX);
        return $m === PHP_INT_MAX ? 0 : max(0, $m - 100 * 1024);
    }
}
if (!function_exists('upload_err_text')) {
    function upload_err_text($c) {
        switch ($c) {
            case UPLOAD_ERR_INI_SIZE: case UPLOAD_ERR_FORM_SIZE:
                return 'The file is larger than this server allows (limit ' . ini_get('upload_max_filesize') . '). Please use a smaller PNG.';
            case UPLOAD_ERR_PARTIAL: return 'The upload was interrupted. Please try again.';
            case UPLOAD_ERR_NO_TMP_DIR: case UPLOAD_ERR_CANT_WRITE: return 'The server could not store the upload (temporary folder problem). Please try again or contact your host.';
            default: return 'The upload failed (error code ' . $c . '). Please try again.';
        }
    }
}
if (!function_exists('png_inspect')) {
    // PNG ONLY. Returns [ok, end_offset_of_IEND, reason]. Accepts real-world PNGs (padding after IEND, bad CRC in
    // non-essential chunks) but checks what matters: signature, IHDR, CRC of essential chunks, IEND.
    function png_inspect($path) {
        $size = @filesize($path);
        if ($size === false || $size < 45) return [false, 0, 'the file is empty or too small to be an image'];
        if ($size > 8 * 1024 * 1024) return [false, 0, 'the image is larger than 8 MB'];
        $d = @file_get_contents($path);
        if ($d === false) return [false, 0, 'the file could not be read'];
        if (substr($d, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            if (substr($d, 0, 3) === "\xFF\xD8\xFF") return [false, 0, 'this is a JPEG photo, not a PNG - open it in any image editor and save/export it as PNG'];
            if (substr($d, 0, 3) === 'GIF') return [false, 0, 'this is a GIF, not a PNG'];
            if (substr($d, 0, 4) === 'RIFF') return [false, 0, 'this looks like a WEBP image, not a PNG'];
            if (substr($d, 0, 2) === 'BM') return [false, 0, 'this is a BMP image, not a PNG'];
            return [false, 0, 'it is not a PNG image (wrong file signature)'];
        }
        $off = 8; $first = true;
        while ($off + 12 <= $size) {
            $len = unpack('N', substr($d, $off, 4))[1];
            $type = substr($d, $off + 4, 4);
            if (!preg_match('/^[A-Za-z]{4}$/', $type)) return [false, 0, 'damaged PNG (bad chunk header)'];
            if ($len < 0 || $off + 12 + $len > $size) return [false, 0, 'damaged PNG (the file is cut off - upload it again)'];
            if ($first) {
                if ($type !== 'IHDR' || $len !== 13) return [false, 0, 'damaged PNG (missing image header)'];
                $w = unpack('N', substr($d, $off + 8, 4))[1];
                $h = unpack('N', substr($d, $off + 12, 4))[1];
                if ($w < 1 || $h < 1 || $w > 20000 || $h > 20000 || $w * $h > 60000000) return [false, 0, 'the image is too large in pixels (' . $w . ' x ' . $h . ')'];
                $first = false;
            }
            if ((ord($type[0]) & 0x20) === 0) {   // essential (upper-case) chunk -> CRC must be right
                $crc = unpack('N', substr($d, $off + 8 + $len, 4))[1];
                if (sprintf('%u', crc32(substr($d, $off + 4, 4 + $len))) !== sprintf('%u', $crc)) return [false, 0, 'damaged PNG (the image data is corrupted)'];
            }
            $off += 12 + $len;
            if ($type === 'IEND') return [true, $off, ''];
        }
        return [false, 0, 'damaged PNG (the file is cut off - upload it again)'];
    }
}
if (!function_exists('png_file_is_valid')) {
    function png_file_is_valid($path) { $r = png_inspect($path); return $r[0]; }
}
if (!function_exists('uploads_dir_ready')) {
    // creates the folder and drops an empty index.html so it can never be browsed as a file list
    function uploads_dir_ready($dir) {
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
        if (is_dir($dir) && !file_exists($dir . 'index.html')) { @file_put_contents($dir . 'index.html', ''); }
    }
}

// ---------- custom (uploaded) fonts ----------
// Detects a real font file by its binary structure (not by file name). Returns [ext, css_format] or null.
function cert_font_detect($path) {
    $size = @filesize($path);
    if ($size === false || $size < 64 || $size > 3 * 1024 * 1024) return null;
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    $head = fread($fh, 12);
    if (strlen($head) < 12) { fclose($fh); return null; }
    $sig = substr($head, 0, 4);

    if ($sig === 'wOFF' || $sig === 'wOF2') {
        fclose($fh);
        $len = unpack('N', substr($head, 8, 4))[1];          // header "length" must equal the real file size
        if ($len !== $size) return null;
        return $sig === 'wOFF' ? ['woff', 'woff'] : ['woff2', 'woff2'];
    }
    if ($sig === "\x00\x01\x00\x00" || $sig === 'true' || $sig === 'OTTO') {
        $n = unpack('n', substr($head, 4, 2))[1];             // number of tables
        if ($n < 1 || $n > 100) { fclose($fh); return null; }
        $dir = fread($fh, $n * 16);
        fclose($fh);
        if (strlen($dir) < $n * 16) return null;
        for ($i = 0; $i < $n; $i++) {                         // every table must lie inside the file
            $r = unpack('Noffset/Nlength', substr($dir, $i * 16 + 8, 8));
            if ($r['offset'] + $r['length'] > $size + 3) return null;
        }
        return $sig === 'OTTO' ? ['otf', 'opentype'] : ['ttf', 'truetype'];
    }
    fclose($fh);
    return null;
}

// @font-face rules for a department's uploaded fonts (inputs are re-sanitised on output)
function cert_fontface_css($fonts) {
    $css = '';
    $okfmt = ['truetype', 'opentype', 'woff', 'woff2'];
    foreach ($fonts as $f) {
        $name = preg_replace('/[^A-Za-z0-9 _\-]/', '', (string)($f['name'] ?? ''));
        $file = (string)($f['file'] ?? '');
        $fmt  = (string)($f['format'] ?? '');
        if ($name === '' || !in_array($fmt, $okfmt, true) || !preg_match('#^uploads/fonts/[A-Za-z0-9_.\-]+$#', $file)) continue;
        $css .= '@font-face{font-family:"' . $name . '";src:url("' . $file . '") format("' . $fmt . '");font-display:swap;}' . "\n";
    }
    return $css;
}

// JS renderer (single source of truth for designer preview AND final certificate)
function cert_renderer_js($custom = []) {
    $fonts = json_encode(array_keys(cert_fonts()));
    $customJson = json_encode(array_values($custom), JSON_UNESCAPED_UNICODE);
    $js = <<<'JS'
var CERT_W = 960, CERT_H = 680;
function certNum(v, d) { v = parseFloat(v); return isNaN(v) ? d : v; }
function certFont(name) {
    var ok = (typeof CERT_FONTS !== 'undefined' && CERT_FONTS.indexOf(name) > -1) ||
             (typeof CERT_CUSTOM !== 'undefined' && CERT_CUSTOM.indexOf(name) > -1);
    return (ok ? '"' + name + '",' : '') + 'serif';
}
function certFillText(t, data) {
    return String(t == null ? '' : t).replace(/\{\{\s*(\w+)\s*\}\}/g, function (m, k) {
        return (data && data[k] !== undefined && data[k] !== null) ? data[k] : '';
    });
}
function certBg(fill, fill2, angle) {
    if (fill && fill2) return 'linear-gradient(' + certNum(angle, 90) + 'deg,' + fill + ',' + fill2 + ')';
    return fill || 'transparent';
}
function certBuildNode(el, data, opts) {
    var n = document.createElement('div');
    n.className = 'cert-el';
    n.setAttribute('data-eid', el.id || '');
    var s = n.style;
    s.position = 'absolute';
    s.left = certNum(el.x, 0) + 'px';
    s.top = certNum(el.y, 0) + 'px';
    s.width = certNum(el.w, 100) + 'px';
    s.height = certNum(el.h, 40) + 'px';
    s.boxSizing = 'border-box';
    if (certNum(el.rotate, 0) !== 0) s.transform = 'rotate(' + certNum(el.rotate, 0) + 'deg)';
    s.opacity = (el.opacity === undefined || el.opacity === null) ? 1 : el.opacity;

    if (el.type === 'text') {
        s.display = 'flex';
        s.alignItems = ({ top: 'flex-start', middle: 'center', bottom: 'flex-end' })[el.valign || 'middle'] || 'center';
        var inner = document.createElement('div');
        inner.className = 'cert-txt';
        var st = inner.style;
        st.width = '100%';
        st.textAlign = el.align || 'center';
        st.whiteSpace = 'pre-wrap';
        st.wordWrap = 'break-word';
        st.fontFamily = certFont(el.font);
        st.fontSize = certNum(el.size, 20) + 'px';
        st.color = el.color || '#000000';
        st.fontWeight = el.weight || '400';
        st.fontStyle = el.italic ? 'italic' : 'normal';
        st.letterSpacing = certNum(el.letterSpacing, 0) + 'px';
        st.lineHeight = certNum(el.lineHeight, 1.2);
        var txt = certFillText(el.text, data);
        if (el.uppercase) txt = txt.toUpperCase();
        inner.textContent = txt;
        n.appendChild(inner);
        n._autoFit = !!el.autoFit;
    } else if (el.type === 'shape') {
        s.background = certBg(el.fill, el.fill2, el.gradAngle);
        if (certNum(el.borderWidth, 0) > 0) s.border = certNum(el.borderWidth, 0) + 'px ' + (el.borderStyle || 'solid') + ' ' + (el.borderColor || '#000000');
        s.borderRadius = el.shape === 'ellipse' ? '50%' : certNum(el.radius, 0) + 'px';
    } else if (el.type === 'image' || el.type === 'sign') {
        var src = el.type === 'image' ? el.src : (el.source === 'hod' ? data.hod_signature_url : data.handler_signature_url);
        if (el.type === 'image') s.borderRadius = certNum(el.radius, 0) + 'px';
        if (src) {
            var img = document.createElement('img');
            img.src = src;
            img.style.cssText = 'width:100%;height:100%;display:block;object-fit:' + (el.fit || 'contain') + ';';
            img.draggable = false;
            n.appendChild(img);
        } else if (opts && opts.designer) {
            s.border = '1px dashed #9aa3b2';
            s.display = 'flex'; s.alignItems = 'center'; s.justifyContent = 'center';
            s.color = '#9aa3b2'; s.fontSize = '12px'; s.fontFamily = 'sans-serif'; s.textAlign = 'center';
            n.textContent = el.type === 'image' ? 'Image' : (el.source === 'hod' ? 'HOD Signature' : 'Coordinator Signature');
        }
    }
    return n;
}
function certAutoFit(root) {
    var list = root.querySelectorAll('.cert-el');
    for (var i = 0; i < list.length; i++) {
        var n = list[i];
        if (!n._autoFit) continue;
        var inner = n.firstChild;
        var size = parseFloat(inner.style.fontSize), guard = 0;
        while (guard++ < 80 && size > 8 && (inner.offsetHeight > n.clientHeight + 1 || inner.scrollWidth > inner.clientWidth + 1)) {
            size -= 1;
            inner.style.fontSize = size + 'px';
        }
    }
}
function renderCertificate(root, config, data, opts) {
    root.innerHTML = '';
    var c = config.canvas || {};
    var rs = root.style;
    rs.position = 'relative';
    rs.width = CERT_W + 'px';
    rs.height = CERT_H + 'px';
    rs.overflow = 'hidden';
    rs.background = certBg(c.bg || '#ffffff', c.bg2, c.gradAngle);
    if (c.bgImage) {
        var bi = document.createElement('div');
        bi.style.cssText = 'position:absolute;left:0;top:0;width:100%;height:100%;background-size:cover;background-position:center;';
        bi.style.backgroundImage = 'url("' + String(c.bgImage).replace(/"/g, '%22') + '")';
        bi.style.opacity = (c.bgImageOpacity === undefined || c.bgImageOpacity === '') ? 1 : c.bgImageOpacity;
        root.appendChild(bi);
    }
    (config.elements || []).forEach(function (el) {
        if (el.hidden) return;
        root.appendChild(certBuildNode(el, data || {}, opts || {}));
    });
    certAutoFit(root);
}
function certLoadFonts(config) {
    if (!document.fonts || !document.fonts.load) return Promise.resolve();
    var seen = {}, ps = [];
    (config.elements || []).forEach(function (e) {
        if (e.type !== 'text' || !e.font) return;
        var key = e.font + '|' + (e.weight || 400) + '|' + (e.italic ? 1 : 0);
        if (seen[key]) return;
        seen[key] = 1;
        ps.push(document.fonts.load((e.italic ? 'italic ' : '') + (e.weight || '400') + ' 20px "' + e.font + '"', 'AaBb1'));
    });
    return Promise.all(ps).catch(function () {});
}
JS;
    return 'var CERT_FONTS = ' . $fonts . ";\nvar CERT_CUSTOM = " . $customJson . ";\n" . $js;
}