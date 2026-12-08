<?php
date_default_timezone_set('Asia/Manila');

/* 
==========================================================================
 SYSTEM SPECIFICATION & ARCHITECTURE (BLACK & RED THEME)
==========================================================================
 1. Database Connection & Helper Functions
 2. Authentication & Data Validation (Login / Logout)
 3. CRUD Logic Handling (Information, User Management, & QR Scanner)
 4. Navigation & Layout Framework (Black & Red Design)
 5. Modules (Dashboard, Info Mgmt, Attendance QR Scan, Reports, Users, Logs)
==========================================================================
*/

// --- SECTION 1: DATABASE CONNECTION & CONFIGURATION ---
$configFile = __DIR__ . '/config.php';
$requestHost = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);

if (is_file($configFile)) {
    $dbConfig = require $configFile;
} elseif (in_array($requestHost, ['localhost', '127.0.0.1'], true)) {
    $dbConfig = [
        'host' => 'localhost',
        'database' => 'org_attendance',
        'username' => 'root',
        'password' => '',
    ];
} else {
    error_log('Database configuration is missing.');
    http_response_code(500);
    exit('Application configuration is missing. Add config.php using config.example.php.');
}

if (
    !is_array($dbConfig)
    || empty($dbConfig['host'])
    || empty($dbConfig['database'])
    || empty($dbConfig['username'])
    || !array_key_exists('password', $dbConfig)
) {
    error_log('Database configuration is incomplete.');
    http_response_code(500);
    exit('Application configuration is incomplete. Check config.php.');
}

try {
    $pdo = new PDO(
        "mysql:host={$dbConfig['host']};dbname={$dbConfig['database']};charset=utf8mb4",
        $dbConfig['username'],
        $dbConfig['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+08:00'"
        ]
    );
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Database connection failed. Check the hosting database settings.');
}

session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$onepass_config = [];
$onepass_config_file = __DIR__ . '/onepass-config.php';
if (is_file($onepass_config_file)) {
    $loaded_onepass_config = require $onepass_config_file;
    if (!is_array($loaded_onepass_config)) {
        error_log('OnePass configuration must return an array.');
        http_response_code(500);
        exit('OnePass configuration is invalid.');
    }
    $onepass_config = $loaded_onepass_config;
}
$onepass_client_id = $onepass_config['client_id'] ?? '';
$onepass_client_secret = $onepass_config['client_secret'] ?? '';
$onepass_redirect_uri = $onepass_config['redirect_uri'] ?? '';
$onepass_redirect_parts = is_string($onepass_redirect_uri) ? parse_url($onepass_redirect_uri) : false;
$onepass_configured = is_string($onepass_client_id)
    && $onepass_client_id !== ''
    && is_string($onepass_client_secret)
    && $onepass_client_secret !== ''
    && is_array($onepass_redirect_parts)
    && ($onepass_redirect_parts['scheme'] ?? '') === 'https'
    && isset($onepass_redirect_parts['host']);

function onepass_registration_url(?int $event_id): string {
    $url = 'index.php?action=register_event';
    if ($event_id !== null && $event_id > 0) {
        $url .= '&event_id=' . rawurlencode((string)$event_id);
    }
    return $url;
}

function onepass_request_json(string $url, ?string $post_body = null, array $headers = []): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is not available.');
    }

    $request_headers = array_merge(['Accept: application/json'], $headers);
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Could not initialize the OnePass request.');
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $request_headers,
    ];
    if ($post_body !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $post_body;
    }
    if (!curl_setopt_array($curl, $options)) {
        curl_close($curl);
        throw new RuntimeException('Could not configure the OnePass request.');
    }

    $response = curl_exec($curl);
    $http_status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curl_error = $response === false ? curl_error($curl) : '';
    curl_close($curl);

    if (!is_string($response)) {
        error_log('OnePass request failed: ' . $curl_error);
        throw new RuntimeException('The OnePass service could not be reached.');
    }
    if ($http_status < 200 || $http_status >= 300) {
        error_log('OnePass request returned HTTP ' . $http_status . '.');
        throw new RuntimeException('The OnePass service rejected the sign-in request.');
    }

    $decoded_response = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded_response)) {
        error_log('OnePass returned an invalid JSON response.');
        throw new RuntimeException('The OnePass service returned an invalid response.');
    }
    return $decoded_response;
}

if (($_GET['action'] ?? '') === 'onepass_clear') {
    unset($_SESSION['onepass_student_id'], $_SESSION['onepass_error']);
    session_regenerate_id(true);
    header('Location: ' . onepass_registration_url(null), true, 303);
    exit();
}

if (($_GET['action'] ?? '') === 'onepass_login') {
    $requested_event_id = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT);
    $onepass_event_id = is_int($requested_event_id) && $requested_event_id > 0 ? $requested_event_id : null;

    if (!$onepass_configured) {
        $_SESSION['onepass_error'] = 'OnePass sign-in is not configured yet. You can still enter your Member/Student ID.';
        header('Location: ' . onepass_registration_url($onepass_event_id), true, 303);
        exit();
    }

    session_regenerate_id(true);
    $onepass_state = bin2hex(random_bytes(32));
    $_SESSION['onepass_oauth_state'] = $onepass_state;
    $_SESSION['onepass_event_id'] = $onepass_event_id;
    $authorize_query = http_build_query([
        'client_id' => $onepass_client_id,
        'redirect_uri' => $onepass_redirect_uri,
        'response_type' => 'code',
        'scope' => 'openid profile email student_id',
        'state' => $onepass_state,
    ], '', '&', PHP_QUERY_RFC3986);
    header('Location: https://onepass-gdbe.onrender.com/oauth/authorize?' . $authorize_query, true, 302);
    exit();
}

if (($_GET['action'] ?? '') === 'onepass_callback') {
    $expected_onepass_state = $_SESSION['onepass_oauth_state'] ?? '';
    $callback_event_id = filter_var($_SESSION['onepass_event_id'] ?? null, FILTER_VALIDATE_INT);
    $callback_event_id = is_int($callback_event_id) && $callback_event_id > 0 ? $callback_event_id : null;
    $registration_url = onepass_registration_url($callback_event_id);
    unset($_SESSION['onepass_oauth_state'], $_SESSION['onepass_event_id']);

    $fail_onepass_login = static function (string $message) use ($registration_url): void {
        $_SESSION['onepass_error'] = $message;
        header('Location: ' . $registration_url, true, 303);
        exit();
    };

    $returned_onepass_state = $_GET['state'] ?? null;
    if (
        !is_string($expected_onepass_state)
        || $expected_onepass_state === ''
        || !is_string($returned_onepass_state)
        || !hash_equals($expected_onepass_state, $returned_onepass_state)
    ) {
        $fail_onepass_login('OnePass sign-in could not be verified. Please try again.');
    }
    if (isset($_GET['error'])) {
        $fail_onepass_login('OnePass sign-in was canceled. You can try again or enter your Member/Student ID.');
    }

    $authorization_code = $_GET['code'] ?? null;
    if (!is_string($authorization_code) || $authorization_code === '' || !$onepass_configured) {
        $fail_onepass_login('OnePass sign-in could not be completed. Please try again.');
    }

    try {
        $token_response = onepass_request_json(
            'https://onepass-gdbe.onrender.com/oauth/token',
            http_build_query([
                'grant_type' => 'authorization_code',
                'client_id' => $onepass_client_id,
                'client_secret' => $onepass_client_secret,
                'code' => $authorization_code,
                'redirect_uri' => $onepass_redirect_uri,
            ], '', '&', PHP_QUERY_RFC3986),
            ['Content-Type: application/x-www-form-urlencoded']
        );
        $access_token = $token_response['access_token'] ?? null;
        if (!is_string($access_token) || $access_token === '') {
            throw new RuntimeException('The OnePass token response did not contain an access token.');
        }

        $user_info = onepass_request_json(
            'https://onepass-gdbe.onrender.com/oauth/userinfo',
            null,
            ['Authorization: Bearer ' . $access_token]
        );
        $raw_student_id = $user_info['student_id'] ?? null;
        if (!is_string($raw_student_id) && !is_int($raw_student_id)) {
            throw new RuntimeException('OnePass did not return a student ID.');
        }
        $verified_student_id = trim((string)$raw_student_id);
        if (
            $verified_student_id === ''
            || mb_strlen($verified_student_id, 'UTF-8') > 50
            || preg_match('/[\x00-\x1F\x7F]/', $verified_student_id) === 1
            || ($user_info['email_verified'] ?? false) !== true
            || ($user_info['status'] ?? '') !== 'active'
        ) {
            throw new RuntimeException('OnePass returned an unverified or inactive member.');
        }

        $existing_member = $pdo->prepare('SELECT id FROM members WHERE member_code = ?');
        $existing_member->execute([$verified_student_id]);
        if (!$existing_member->fetch()) {
            $fail_onepass_login('Your verified OnePass student ID is not in this attendance system yet. Ask an officer to add it first.');
        }

        session_regenerate_id(true);
        $_SESSION['onepass_student_id'] = $verified_student_id;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    } catch (RuntimeException $exception) {
        error_log('OnePass sign-in failed: ' . $exception->getMessage());
        $fail_onepass_login('OnePass could not verify your account right now. Please try again or enter your Member/Student ID.');
    }

    header('Location: ' . $registration_url, true, 303);
    exit();
}
if (!empty($_SESSION['user_id'])) {
    $session_user = $pdo->prepare('SELECT username, role FROM users WHERE id = ?');
    $session_user->execute([$_SESSION['user_id']]);
    $current_user = $session_user->fetch();

    if (!$current_user) {
        $_SESSION = [];
        session_destroy();
        header('Location: index.php');
        exit();
    }

    $_SESSION['username'] = $current_user['username'];
    $_SESSION['role'] = $current_user['role'];
    if (
        $current_user['role'] === 'Super Admin'
        && (int)($_SESSION['super_admin_verified_user_id'] ?? 0) !== (int)$_SESSION['user_id']
    ) {
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role'], $_SESSION['super_admin_verified_user_id']);
        session_regenerate_id(true);
        header('Location: index.php');
        exit();
    }
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

const ATTENDANCE_LATE_CUTOFF = '08:30:00';

function attendance_status_class(string $status): string {
    switch ($status) {
        case 'Present':
            return 'status-present';
        case 'Late':
            return 'status-late';
        case 'Absent':
            return 'status-absent';
        default:
            return 'status-pending';
    }
}

function event_checkin_status(?string $checked_in_at, string $event_date, ?string $event_time): string {
    if ($checked_in_at === null) {
        return 'Not checked in';
    }

    if ($event_time === null || $event_time === '') {
        return 'Present';
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $event_start = new DateTimeImmutable($event_date . ' ' . $event_time, $timezone);
    $check_in = new DateTimeImmutable($checked_in_at, $timezone);

    return $check_in > $event_start ? 'Late' : 'Present';
}

function save_event_image_upload($file): ?string {
    if ($file === null) {
        return null;
    }

    if (!is_array($file) || !isset($file['error']) || !is_int($file['error'])) {
        throw new RuntimeException('Hindi valid ang event image upload.');
    }

    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $upload_errors = [
            UPLOAD_ERR_INI_SIZE => 'Lampas sa server upload limit ang larawan. Pumili ng mas maliit na file.',
            UPLOAD_ERR_FORM_SIZE => 'Lampas sa 5 MB ang larawan. Pumili ng mas maliit na file.',
            UPLOAD_ERR_PARTIAL => 'Hindi kumpleto ang pag-upload ng larawan. Subukan muli.',
            UPLOAD_ERR_NO_TMP_DIR => 'Hindi available ang temporary upload folder. Makipag-ugnayan sa hosting support.',
            UPLOAD_ERR_CANT_WRITE => 'Hindi maisulat ang larawan sa server. Suriin ang storage permissions.',
            UPLOAD_ERR_EXTENSION => 'Pinigilan ng server ang pag-upload ng larawan.',
        ];
        throw new RuntimeException($upload_errors[$file['error']] ?? 'Hindi na-upload ang larawan. Subukan muli.');
    }

    $temporary_path = $file['tmp_name'] ?? '';
    $file_size = $file['size'] ?? 0;
    if (!is_string($temporary_path) || !is_uploaded_file($temporary_path)) {
        throw new RuntimeException('Hindi valid ang uploaded image file.');
    }
    if (!is_int($file_size) || $file_size < 1 || $file_size > 5 * 1024 * 1024) {
        throw new RuntimeException('Ang event image ay dapat mas maliit sa 5 MB.');
    }

    $image_info = @getimagesize($temporary_path);
    $extensions_by_mime = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $mime_type = is_array($image_info) ? ($image_info['mime'] ?? '') : '';
    if (!isset($extensions_by_mime[$mime_type])) {
        throw new RuntimeException('JPG, PNG, o WebP na larawan lamang ang maaaring i-upload.');
    }

    $width = (int)($image_info[0] ?? 0);
    $height = (int)($image_info[1] ?? 0);
    if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $width * $height > 25000000) {
        throw new RuntimeException('Masyadong malaki ang dimensions ng larawan. Gumamit ng image na hanggang 6000 × 6000 pixels.');
    }

    $upload_directory = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'events';
    if (!is_dir($upload_directory) && !@mkdir($upload_directory, 0755, true) && !is_dir($upload_directory)) {
        throw new RuntimeException('Hindi magawa ang event image folder. Suriin ang hosting permissions.');
    }
    if (!is_writable($upload_directory)) {
        throw new RuntimeException('Hindi writable ang event image folder. Suriin ang hosting permissions.');
    }

    $file_name = bin2hex(random_bytes(16)) . '.' . $extensions_by_mime[$mime_type];
    $destination = $upload_directory . DIRECTORY_SEPARATOR . $file_name;
    if (!move_uploaded_file($temporary_path, $destination)) {
        throw new RuntimeException('Hindi ma-save ang event image. Subukan muli o suriin ang hosting permissions.');
    }

    return 'uploads/events/' . $file_name;
}

function remove_event_image_file(?string $image_path): void {
    if ($image_path === null) {
        return;
    }

    if (!preg_match('/\Auploads\/events\/[a-f0-9]{32}\.(?:jpg|png|webp)\z/', $image_path)) {
        error_log('Refusing to remove event image with an unexpected path.');
        return;
    }

    $image_file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $image_path);
    if (is_file($image_file) && !unlink($image_file)) {
        error_log('Failed to remove event image file: ' . $image_file);
    }
}

// Audit Trail Helper Function
function log_activity($pdo, $action, $details = '') {
    $user_id = $_SESSION['user_id'] ?? null;
    $stmt = $pdo->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
    $stmt->execute([$user_id, $action, $details]);
}

// Data Input Sanitization
function sanitize($data) {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}


// --- SECTION 2: AUTHENTICATION & ROUTING LOGIC ---
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    if (isset($_SESSION['user_id'])) {
        try {
            log_activity($pdo, "User Logout", "User logged out.");
        } catch (Throwable $e) {
            error_log('Failed to record logout activity: ' . $e->getMessage());
        }
    }
    $_SESSION = [];
    $cookie_params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $cookie_params['path'],
        $cookie_params['domain'],
        $cookie_params['secure'],
        $cookie_params['httponly']
    );
    session_destroy();
    header("Location: index.php", true, 303);
    exit();
}

if (isset($_GET['cancel_super_admin_login'])) {
    unset($_SESSION['pending_super_admin_id'], $_SESSION['pending_super_admin_started_at']);
    session_regenerate_id(true);
    header('Location: index.php');
    exit();
}

$login_error = '';
$member_registration_error = '';
$member_code = '';
$first_name = '';
$last_name = '';
$department = '';
$year_level = '';
$section = '';
$is_member_registration = isset($_GET['action']) && $_GET['action'] === 'register_member';
$show_member_qr = $is_member_registration && ($_GET['registered'] ?? '') === 'member';
if (!$show_member_qr) {
    unset($_SESSION['registered_member_code']);
}
$registered_member_code = '';
if ($show_member_qr) {
    $registered_member_code = $_SESSION['registered_member_code'] ?? '';
}
$member_registration_success = $registered_member_code !== '';

if (
    ($_SESSION['role'] ?? '') === 'Staff'
    && in_array($_GET['action'] ?? '', ['register_member', 'register_event'], true)
) {
    http_response_code(403);
    exit('Staff accounts are read-only. Log out to use a public registration form.');
}

if ($is_member_registration && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_member_btn'])) {
    $member_code = isset($_POST['member_code']) && is_string($_POST['member_code']) ? trim($_POST['member_code']) : '';
    $first_name = isset($_POST['first_name']) && is_string($_POST['first_name']) ? trim($_POST['first_name']) : '';
    $last_name = isset($_POST['last_name']) && is_string($_POST['last_name']) ? trim($_POST['last_name']) : '';
    $department = isset($_POST['department']) && is_string($_POST['department']) ? trim($_POST['department']) : '';
    $year_level = isset($_POST['year_level']) && is_string($_POST['year_level']) ? trim($_POST['year_level']) : '';
    $section = isset($_POST['section']) && is_string($_POST['section']) ? trim($_POST['section']) : '';
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $member_registration_error = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif (
        $member_code === ''
        || mb_strlen($member_code, 'UTF-8') > 50
        || $first_name === ''
        || mb_strlen($first_name, 'UTF-8') > 50
        || $last_name === ''
        || mb_strlen($last_name, 'UTF-8') > 50
        || $department === ''
        || mb_strlen($department, 'UTF-8') > 100
        || !in_array($year_level, ['1', '2', '3', '4'], true)
        || !in_array($section, ['A', 'B'], true)
    ) {
        $member_registration_error = 'Pakilagyan nang tama ang lahat ng fields.';
    } else {
        try {
            $stmt = $pdo->prepare("INSERT INTO members (member_code, first_name, last_name, department, year_level, section) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$member_code, $first_name, $last_name, $department, (int)$year_level, $section]);
            log_activity($pdo, "Member Registration", "Registered member $member_code ($first_name $last_name)");
            $_SESSION['registered_member_code'] = $member_code;
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            header("Location: index.php?action=register_member&registered=member");
            exit();
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $member_registration_error = 'May nakarehistro na gamit ang Member/Student ID na iyan.';
            } else {
                throw $e;
            }
        }
    }
}

$is_event_registration = isset($_GET['action']) && $_GET['action'] === 'register_event';
$show_event_qr = $is_event_registration && ($_GET['registered'] ?? '') === 'event';
if (!$show_event_qr) {
    unset($_SESSION['registered_event_member_code'], $_SESSION['registered_event_title']);
}
$registered_event_member_code = $show_event_qr ? ($_SESSION['registered_event_member_code'] ?? '') : '';
$registered_event_title = $show_event_qr ? ($_SESSION['registered_event_title'] ?? '') : '';
$event_registration_error = '';
$onepass_error = is_string($_SESSION['onepass_error'] ?? null) ? $_SESSION['onepass_error'] : '';
unset($_SESSION['onepass_error']);
$onepass_student_id = is_string($_SESSION['onepass_student_id'] ?? null)
    ? $_SESSION['onepass_student_id']
    : '';
$event_member_code = $onepass_student_id;
$has_scoped_event = array_key_exists('event_id', $_GET);
$event_id_parameter = $_GET['event_id'] ?? null;
$parsed_public_event_id = is_string($event_id_parameter) || is_int($event_id_parameter)
    ? filter_var($event_id_parameter, FILTER_VALIDATE_INT)
    : false;
$public_event_id = $has_scoped_event && is_int($parsed_public_event_id) && $parsed_public_event_id > 0
    ? $parsed_public_event_id
    : ($has_scoped_event ? -1 : 0);
$selected_event_id = $public_event_id;

if ($is_event_registration && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_event_btn'])) {
    $posted_member_code = isset($_POST['member_code']) && is_string($_POST['member_code'])
        ? trim($_POST['member_code'])
        : '';
    $event_member_code = $onepass_student_id !== '' ? $onepass_student_id : $posted_member_code;
    $selected_event_id = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $event_registration_error = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif ($has_scoped_event && $selected_event_id !== $public_event_id) {
        $event_registration_error = 'Hindi tugma ang napiling event sa public registration link.';
    } elseif ($event_member_code === '' || mb_strlen($event_member_code, 'UTF-8') > 50 || $selected_event_id < 1) {
        $event_registration_error = 'Ilagay ang valid na Member/Student ID at pumili ng event.';
    } else {
        try {
            $pdo->beginTransaction();
            $event_stmt = $pdo->prepare("SELECT id, title, event_date, registration_open, slot_limit FROM events WHERE id = ? FOR UPDATE");
            $event_stmt->execute([$selected_event_id]);
            $event = $event_stmt->fetch();

            if (!$event || !(int)$event['registration_open'] || $event['event_date'] < date('Y-m-d')) {
                $event_registration_error = 'Hindi bukas ang registration para sa event na ito.';
            } else {
                $member_stmt = $pdo->prepare("SELECT id FROM members WHERE member_code = ?");
                $member_stmt->execute([$event_member_code]);
                $member = $member_stmt->fetch();

                if (!$member) {
                    $event_registration_error = 'Hindi nahanap ang Member/Student ID. Magparehistro muna bilang member.';
                } else {
                    $existing_stmt = $pdo->prepare("SELECT id, approval_status FROM event_registrations WHERE event_id = ? AND member_id = ?");
                    $existing_stmt->execute([$selected_event_id, $member['id']]);
                    $existing_registration = $existing_stmt->fetch();

                    if ($existing_registration && $existing_registration['approval_status'] !== 'Rejected') {
                        $event_registration_error = 'Naka-register na ang member na ito sa event.';
                    } else {
                        $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM event_registrations WHERE event_id = ? AND approval_status IN ('Pending', 'Approved')");
                        $count_stmt->execute([$selected_event_id]);
                        $registration_count = (int)$count_stmt->fetchColumn();

                        if ($registration_count >= (int)$event['slot_limit']) {
                            $event_registration_error = 'Ubos na ang slots para sa event na ito.';
                        } else {
                            if ($existing_registration) {
                                $insert_stmt = $pdo->prepare("
                                    UPDATE event_registrations
                                    SET approval_status = 'Pending', registered_at = CURRENT_TIMESTAMP, checked_in_at = NULL
                                    WHERE id = ? AND approval_status = 'Rejected'
                                ");
                                $insert_stmt->execute([$existing_registration['id']]);
                            } else {
                                $insert_stmt = $pdo->prepare("INSERT INTO event_registrations (event_id, member_id) VALUES (?, ?)");
                                $insert_stmt->execute([$selected_event_id, $member['id']]);
                            }
                            $pdo->commit();

                            $_SESSION['registered_event_member_code'] = $event_member_code;
                            $_SESSION['registered_event_title'] = $event['title'];
                            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                            header("Location: index.php?action=register_event&registered=event" . ($has_scoped_event ? "&event_id=$public_event_id" : ''));
                            exit();
                        }
                    }
                }
            }

            $pdo->rollBack();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if (isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062) {
                $event_registration_error = 'Naka-register na ang member na ito sa event.';
            } else {
                throw $e;
            }
        }
    }
}

if ($is_event_registration):
    $events_query = "
        SELECT e.id, e.title, e.description, e.image_path, e.event_date, e.event_time, e.location, e.slot_limit,
               (SELECT COUNT(*) FROM event_registrations er WHERE er.event_id = e.id AND er.approval_status IN ('Pending', 'Approved')) AS registration_count
        FROM events e
        WHERE e.registration_open = 1 AND e.event_date >= ?
    ";
    $events_parameters = [date('Y-m-d')];
    if ($has_scoped_event) {
        $events_query .= ' AND e.id = ?';
        $events_parameters[] = $public_event_id;
    }
    $events_stmt = $pdo->prepare($events_query . ' ORDER BY e.event_date, e.event_time, e.id');
    $events_stmt->execute($events_parameters);
    $available_events = $events_stmt->fetchAll();
    $available_events = array_values(array_filter($available_events, static function ($event) {
        return (int)$event['registration_count'] < (int)$event['slot_limit'];
    }));
    require __DIR__ . '/templates/event-registration.php';
    exit();
endif;

if ($is_member_registration):
    require __DIR__ . '/templates/member-registration.php';
    exit();
endif;

if (($_GET['page'] ?? '') === 'public_events'):
    require __DIR__ . '/templates/public-events.php';
    exit();
endif;

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_POST['super_admin_setup_btn']) || isset($_POST['super_admin_verify_btn']))
) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $pending_id = filter_var($_SESSION['pending_super_admin_id'] ?? null, FILTER_VALIDATE_INT);
    $pending_since = (int)($_SESSION['pending_super_admin_started_at'] ?? 0);
    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $login_error = 'Nag-expire ang security form. I-refresh ang page at subukan muli.';
    } elseif (
        $pending_id === false || $pending_id < 1
        || $pending_since < 1 || time() - $pending_since > 300
    ) {
        unset($_SESSION['pending_super_admin_id'], $_SESSION['pending_super_admin_started_at']);
        $login_error = 'Nag-expire ang Super Admin verification. Mag-login muli.';
    } else {
        $stmt = $pdo->prepare('SELECT id, username, password, role, super_admin_password_hash, super_admin_failed_attempts, super_admin_locked_until FROM users WHERE id = ?');
        $stmt->execute([$pending_id]);
        $pending_user = $stmt->fetch();

        if (!$pending_user || $pending_user['role'] !== 'Super Admin') {
            unset($_SESSION['pending_super_admin_id'], $_SESSION['pending_super_admin_started_at']);
            $login_error = 'Hindi valid ang Super Admin login. Mag-login muli.';
        } elseif (
            $pending_user['super_admin_locked_until'] !== null
            && strtotime($pending_user['super_admin_locked_until']) > time()
        ) {
            $login_error = 'Pansamantalang naka-lock ang Super Admin verification. Subukan muli pagkalipas ng 15 minuto.';
        } elseif (isset($_POST['super_admin_setup_btn'])) {
            $primary_password = isset($_POST['primary_password']) && is_string($_POST['primary_password']) ? $_POST['primary_password'] : '';
            $second_password = isset($_POST['second_password']) && is_string($_POST['second_password']) ? $_POST['second_password'] : '';
            $confirm_password = isset($_POST['confirm_second_password']) && is_string($_POST['confirm_second_password']) ? $_POST['confirm_second_password'] : '';

            if ($pending_user['super_admin_password_hash'] !== null) {
                $login_error = 'Naka-setup na ang pangalawang password. Gamitin ang verification form.';
            } elseif (!password_verify($primary_password, $pending_user['password'])) {
                $stmt = $pdo->prepare(
                    'UPDATE users SET super_admin_failed_attempts = LEAST(super_admin_failed_attempts + 1, 5), '
                    . 'super_admin_locked_until = CASE WHEN super_admin_failed_attempts + 1 >= 5 THEN DATE_ADD(NOW(), INTERVAL 15 MINUTE) ELSE super_admin_locked_until END '
                    . 'WHERE id = ? AND role = ?'
                );
                $stmt->execute([$pending_id, 'Super Admin']);
                $login_error = (int)$pending_user['super_admin_failed_attempts'] >= 4
                    ? 'Hindi tama ang kasalukuyang password. Naka-lock ang verification nang 15 minuto.'
                    : 'Hindi tama ang kasalukuyang password.';
            } elseif (
                strlen($second_password) < 12
                || strlen($second_password) > 4096
                || $second_password !== $confirm_password
                || hash_equals($primary_password, $second_password)
            ) {
                $login_error = 'Gumamit ng magkaibang pangalawang password na may hindi bababa sa 12 character at ilagay ito nang magkapareho sa confirmation.';
            } else {
                $second_hash = password_hash($second_password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare('UPDATE users SET super_admin_password_hash = ?, super_admin_failed_attempts = 0, super_admin_locked_until = NULL WHERE id = ? AND role = ? AND super_admin_password_hash IS NULL');
                $stmt->execute([$second_hash, $pending_id, 'Super Admin']);
                if ($stmt->rowCount() !== 1) {
                    http_response_code(409);
                    exit('Hindi na-save ang pangalawang password. I-refresh ang page at mag-login muli.');
                }
                $pending_user['super_admin_password_hash'] = $second_hash;
            }
        } else {
            $second_password = isset($_POST['second_password']) && is_string($_POST['second_password']) ? $_POST['second_password'] : '';
            if (
                $pending_user['super_admin_password_hash'] === null
                || !password_verify($second_password, $pending_user['super_admin_password_hash'])
            ) {
                $stmt = $pdo->prepare(
                    'UPDATE users SET super_admin_failed_attempts = LEAST(super_admin_failed_attempts + 1, 5), '
                    . 'super_admin_locked_until = CASE WHEN super_admin_failed_attempts + 1 >= 5 THEN DATE_ADD(NOW(), INTERVAL 15 MINUTE) ELSE super_admin_locked_until END '
                    . 'WHERE id = ? AND role = ?'
                );
                $stmt->execute([$pending_id, 'Super Admin']);
                $login_error = (int)$pending_user['super_admin_failed_attempts'] >= 4
                    ? 'Maling pangalawang password. Naka-lock ang verification nang 15 minuto.'
                    : 'Maling pangalawang password.';
            } else {
                $stmt = $pdo->prepare('UPDATE users SET super_admin_failed_attempts = 0, super_admin_locked_until = NULL WHERE id = ?');
                $stmt->execute([$pending_id]);
            }
        }

        if ($login_error === '' && !empty($pending_user['super_admin_password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$pending_user['id'];
            $_SESSION['username'] = $pending_user['username'];
            $_SESSION['role'] = 'Super Admin';
            $_SESSION['super_admin_verified_user_id'] = (int)$pending_user['id'];
            unset($_SESSION['pending_super_admin_id'], $_SESSION['pending_super_admin_started_at']);
            log_activity($pdo, 'User Login', "Super Admin {$pending_user['username']} completed two-password login.");
            header('Location: index.php?page=dashboard');
            exit();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login_btn'])) {
    $username = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $login_error = 'Nag-expire ang login form. I-refresh ang page at subukan muli.';
    } elseif (!empty($username) && !empty($password)) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            if ($user['role'] === 'Super Admin') {
                session_regenerate_id(true);
                $_SESSION['pending_super_admin_id'] = (int)$user['id'];
                $_SESSION['pending_super_admin_started_at'] = time();
                header('Location: index.php?super_admin_step=1');
                exit();
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int)$user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role'] = $user['role'];

                log_activity($pdo, "User Login", "User {$user['username']} successfully logged in.");
                header("Location: index.php?page=dashboard");
                exit();
            }
        } else {
            $login_error = "Maling username o password.";
        }
    } else {
        $login_error = "Paki-fill up ang lahat ng fields.";
    }
}

// Render Login Page if not logged in
if (!isset($_SESSION['user_id'])) {
    $pending_super_admin = null;
    $pending_since = (int)($_SESSION['pending_super_admin_started_at'] ?? 0);
    $pending_id = filter_var($_SESSION['pending_super_admin_id'] ?? null, FILTER_VALIDATE_INT);
    if ($pending_id !== false && $pending_id > 0 && $pending_since > 0 && time() - $pending_since <= 300) {
        $stmt = $pdo->prepare('SELECT id, username, super_admin_password_hash FROM users WHERE id = ? AND role = ?');
        $stmt->execute([$pending_id, 'Super Admin']);
        $pending_super_admin = $stmt->fetch();
    } else {
        unset($_SESSION['pending_super_admin_id'], $_SESSION['pending_super_admin_started_at']);
    }
    require __DIR__ . '/templates/login.php';
    exit();
}


// --- SECTION 3: CRUD & HANDLERS ---
$page = $_GET['page'] ?? 'dashboard';
$is_super_admin = ($_SESSION['role'] ?? '') === 'Super Admin';
$is_admin = in_array($_SESSION['role'] ?? '', ['Committees', 'President', 'Vice President', 'Super Admin'], true);
$admin_mutation_actions = [
    'action_event_create',
    'action_event_image_update',
    'action_event_toggle',
    'action_event_registration_approval',
    'action_event_registration_delete',
    'action_event_checkin',
    'action_member_add',
    'action_user_add',
    'action_user_update',
    'action_user_delete',
    'action_attendance_delete',
    'action_take_attendance',
];
$requested_mutation = array_intersect($admin_mutation_actions, array_keys($_POST)) !== []
    || isset($_GET['action_member_delete']);

if (!$is_admin && $requested_mutation) {
    http_response_code(403);
    exit('Staff accounts are read-only. Contact a management-role account (Committees, President, Vice President, or Super Admin) to make changes.');
}

if ($requested_mutation && (isset($_POST['action_user_add']) || isset($_POST['action_user_delete'])) && !$is_super_admin) {
    http_response_code(403);
    exit('Only the Super Admin can create or delete system users.');
}

if (isset($_POST['action_event_create'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $title = isset($_POST['title']) && is_string($_POST['title']) ? trim($_POST['title']) : '';
    $description = isset($_POST['description']) && is_string($_POST['description']) ? trim($_POST['description']) : '';
    $event_date = isset($_POST['event_date']) && is_string($_POST['event_date']) ? $_POST['event_date'] : '';
    $event_time = isset($_POST['event_time']) && is_string($_POST['event_time']) ? $_POST['event_time'] : '';
    $location = isset($_POST['location']) && is_string($_POST['location']) ? trim($_POST['location']) : '';
    $slot_limit = filter_var($_POST['slot_limit'] ?? null, FILTER_VALIDATE_INT);
    $valid_date = DateTime::createFromFormat('Y-m-d', $event_date);

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif (
        $title === '' || mb_strlen($title, 'UTF-8') > 150
        || $location === '' || mb_strlen($location, 'UTF-8') > 150
        || !$valid_date || $valid_date->format('Y-m-d') !== $event_date
        || ($event_time !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $event_time))
        || $slot_limit === false || $slot_limit < 1
        || mb_strlen($description, 'UTF-8') > 65535
    ) {
        $_SESSION['msg_err'] = 'Pakisuri ang event title, date, location, at slot limit.';
    } else {
        $event_image_path = null;
        $event_image_error = null;
        try {
            $event_image_path = save_event_image_upload($_FILES['event_image'] ?? null);
        } catch (RuntimeException $e) {
            $event_image_error = $e->getMessage();
            $_SESSION['msg_err'] = $event_image_error;
        }

        if ($event_image_error === null) {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO events (title, description, image_path, event_date, event_time, location, slot_limit, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $title,
                    $description !== '' ? $description : null,
                    $event_image_path,
                    $event_date,
                    $event_time !== '' ? $event_time : null,
                    $location,
                    $slot_limit,
                    $_SESSION['user_id'],
                ]);
            } catch (PDOException $e) {
                remove_event_image_file($event_image_path);
                throw $e;
            }
            log_activity($pdo, 'Create Event', "Created event: $title");
            $_SESSION['msg'] = 'Matagumpay na nadagdag ang event.';
        }
    }
    header('Location: index.php?page=events');
    exit();
}

if (isset($_POST['action_event_image_update'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif ($event_id < 1) {
        $_SESSION['msg_err'] = 'Hindi valid ang event.';
    } else {
        $event_image_path = null;
        $event_image_error = null;
        try {
            $event_image_path = save_event_image_upload($_FILES['event_image'] ?? null);
        } catch (RuntimeException $e) {
            $event_image_error = $e->getMessage();
        }

        if ($event_image_error !== null) {
            $_SESSION['msg_err'] = $event_image_error;
        } elseif ($event_image_path === null) {
            $_SESSION['msg_err'] = 'Pumili muna ng larawan para sa event.';
        } else {
            $event_stmt = $pdo->prepare('SELECT image_path FROM events WHERE id = ?');
            $event_stmt->execute([$event_id]);
            $existing_event = $event_stmt->fetch();

            if (!$existing_event) {
                remove_event_image_file($event_image_path);
                $_SESSION['msg_err'] = 'Hindi nahanap ang event.';
            } else {
                try {
                    $update_stmt = $pdo->prepare('UPDATE events SET image_path = ? WHERE id = ?');
                    $update_stmt->execute([$event_image_path, $event_id]);
                } catch (PDOException $e) {
                    remove_event_image_file($event_image_path);
                    throw $e;
                }

                if (is_string($existing_event['image_path'])) {
                    remove_event_image_file($existing_event['image_path']);
                }
                log_activity($pdo, 'Update Event Image', "Updated image for event ID: $event_id");
                $_SESSION['msg'] = 'Matagumpay na na-update ang event image.';
            }
        }
    }

    header('Location: index.php?page=events');
    exit();
}

if (isset($_POST['action_event_toggle'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $registration_open = ($_POST['registration_open'] ?? '') === '1' ? 1 : 0;

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif ($event_id < 1) {
        $_SESSION['msg_err'] = 'Hindi valid ang event.';
    } else {
        $stmt = $pdo->prepare('UPDATE events SET registration_open = ? WHERE id = ?');
        $stmt->execute([$registration_open, $event_id]);
        $_SESSION['msg'] = $stmt->rowCount() > 0 ? 'Na-update ang event registration status.' : 'Walang nabagong event.';
        log_activity($pdo, 'Update Event', "Updated registration status for event ID: $event_id");
    }
    header('Location: index.php?page=events');
    exit();
}

if (isset($_POST['action_event_registration_delete'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $registration_id = filter_var($_POST['registration_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif ($event_id < 1 || $registration_id < 1) {
        $_SESSION['msg_err'] = 'Hindi valid ang event registration.';
    } else {
        $stmt = $pdo->prepare("
            DELETE FROM event_registrations
            WHERE id = ? AND event_id = ?
        ");
        $stmt->execute([$registration_id, $event_id]);

        if ($stmt->rowCount() > 0) {
            $_SESSION['msg'] = 'Inalis ang member sa event roster at nabakante ang slot.';
            log_activity($pdo, 'Delete Event Registration', "Deleted registration ID: $registration_id from event ID: $event_id");
        } else {
            $_SESSION['msg_err'] = 'Hindi nakita ang registration na aalisin sa roster.';
        }
    }
    header('Location: index.php?page=event_attendance&event_id=' . $event_id);
    exit();
}

if (isset($_POST['action_event_registration_approval'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $registration_id = filter_var($_POST['registration_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $approval_status = $_POST['approval_status'] ?? '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif (
        $event_id < 1 || $registration_id < 1
        || !in_array($approval_status, ['Approved', 'Rejected'], true)
    ) {
        $_SESSION['msg_err'] = 'Hindi valid ang approval request.';
    } else {
        $stmt = $pdo->prepare("
            UPDATE event_registrations
            SET approval_status = ?
            WHERE id = ? AND event_id = ? AND approval_status = 'Pending'
        ");
        $stmt->execute([$approval_status, $registration_id, $event_id]);

        if ($stmt->rowCount() > 0) {
            $_SESSION['msg'] = $approval_status === 'Approved'
                ? 'Na-approve ang event registration.'
                : 'Na-reject ang event registration at nabakante ang slot.';
            log_activity(
                $pdo,
                $approval_status === 'Approved' ? 'Approve Event Registration' : 'Reject Event Registration',
                "Set registration ID: $registration_id to $approval_status for event ID: $event_id"
            );
        } else {
            $_SESSION['msg_err'] = 'Hindi na pending ang registration o hindi ito nakita.';
        }
    }
    header('Location: index.php?page=event_attendance&event_id=' . $event_id);
    exit();
}

if (isset($_POST['action_event_checkin'])) {
    unset($_SESSION['msg_status']);
    unset($_SESSION['event_checkin_result']);
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $member_code = isset($_POST['member_code']) && is_string($_POST['member_code']) ? trim($_POST['member_code']) : '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
        $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
    } elseif ($event_id < 1 || $member_code === '' || mb_strlen($member_code, 'UTF-8') > 50) {
        $_SESSION['msg_err'] = 'Mag-scan o maglagay ng valid na Member/Student ID.';
        $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
    } else {
        try {
            $pdo->beginTransaction();
            $registration_stmt = $pdo->prepare("
                SELECT er.id, er.checked_in_at, er.approval_status, m.first_name, m.last_name
                FROM event_registrations er
                JOIN members m ON m.id = er.member_id
                WHERE er.event_id = ? AND m.member_code = ?
                FOR UPDATE
            ");
            $registration_stmt->execute([$event_id, $member_code]);
            $registration = $registration_stmt->fetch();

            if (!$registration) {
                $_SESSION['msg_err'] = 'Hindi naka-register ang member na ito sa event na pinili.';
                $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
            } elseif ($registration['checked_in_at'] !== null) {
                $_SESSION['msg_err'] = 'Naka-check in na ang member na ito sa event.';
                $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
            } elseif ($registration['approval_status'] !== 'Approved') {
                $_SESSION['msg_err'] = $registration['approval_status'] === 'Pending'
                    ? 'Pending pa ang registration na ito. Kailangan munang i-approve ng authorized officer.'
                    : 'Rejected ang registration na ito at hindi maaaring mag-check in.';
                $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
            } else {
                $event_stmt = $pdo->prepare('SELECT event_date, event_time FROM events WHERE id = ?');
                $event_stmt->execute([$event_id]);
                $event_details = $event_stmt->fetch();
                if (!$event_details) {
                    throw new RuntimeException('Event disappeared during check-in.');
                }
                $checked_in_at = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
                $checkin_time = $checked_in_at->format('Y-m-d H:i:s');
                $update_stmt = $pdo->prepare('UPDATE event_registrations SET checked_in_at = ? WHERE id = ? AND checked_in_at IS NULL');
                $update_stmt->execute([$checkin_time, $registration['id']]);
                $event_status = event_checkin_status($checkin_time, $event_details['event_date'], $event_details['event_time']);
                $_SESSION['msg'] = 'Event check-in recorded para kay ' . $registration['first_name'] . ' ' . $registration['last_name'] . '.';
                $_SESSION['msg_status'] = $event_status;
                $_SESSION['event_checkin_result'] = [
                    'type' => 'success',
                    'status' => $event_status,
                    'message' => $_SESSION['msg'],
                ];
                log_activity($pdo, 'Event Check-in', "Checked in member $member_code for event ID: $event_id");
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    header('Location: index.php?page=event_attendance&event_id=' . $event_id);
    exit();
}

// CRUD: Add Member
if (isset($_POST['action_member_add'])) {
    $code = sanitize($_POST['member_code']);
    $fname = sanitize($_POST['first_name']);
    $lname = sanitize($_POST['last_name']);
    $dept = sanitize($_POST['department']);
    $member_year_level = isset($_POST['year_level']) && is_string($_POST['year_level']) ? $_POST['year_level'] : '';
    $member_section = isset($_POST['section']) && is_string($_POST['section']) ? $_POST['section'] : '';

    if (
        $code !== '' && $fname !== '' && $lname !== '' && $dept !== ''
        && in_array($member_year_level, ['1', '2', '3', '4'], true)
        && in_array($member_section, ['A', 'B'], true)
    ) {
        $stmt = $pdo->prepare("INSERT INTO members (member_code, first_name, last_name, department, year_level, section) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$code, $fname, $lname, $dept, (int)$member_year_level, $member_section]);
        log_activity($pdo, "Create Member", "Added member $code ($fname $lname)");
    }
    header("Location: index.php?page=members");
    exit();
}

// CRUD: Delete Member
if (isset($_GET['action_member_delete'])) {
    $id = (int)$_GET['action_member_delete'];
    $stmt = $pdo->prepare("DELETE FROM members WHERE id = ?");
    $stmt->execute([$id]);
    log_activity($pdo, "Delete Member", "Deleted member ID: $id");
    header("Location: index.php?page=members");
    exit();
}

// CRUD: Add User
if (isset($_POST['action_user_add'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        http_response_code(403);
        exit('Invalid security token. Please refresh the page and try again.');
    }

    $uname = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    $fname = isset($_POST['full_name']) && is_string($_POST['full_name']) ? trim($_POST['full_name']) : '';
    $role = isset($_POST['role']) && is_string($_POST['role']) ? $_POST['role'] : '';

    if ($uname !== '' && $password !== '' && $fname !== '' && in_array($role, ['Committees', 'President', 'Vice President', 'Staff'], true)) {
        $pword = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (username, password, full_name, role) VALUES (?, ?, ?, ?)");
        $stmt->execute([sanitize($uname), $pword, sanitize($fname), $role]);
        log_activity($pdo, "Create User", "Created system user: $uname");
    } else {
        http_response_code(422);
        exit('Provide a username, password, full name, and a valid officer role.');
    }
    header("Location: index.php?page=users");
    exit();
}

// CRUD: Update User
if (isset($_POST['action_user_update'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        http_response_code(403);
        exit('Invalid security token. Please refresh the page and try again.');
    }

    $id = filter_var($_POST['action_user_update'], FILTER_VALIDATE_INT);
    $uname = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
    $fname = isset($_POST['full_name']) && is_string($_POST['full_name']) ? trim($_POST['full_name']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    $role = isset($_POST['role']) && is_string($_POST['role']) ? $_POST['role'] : '';

    if (
        $id === false || $id < 1
        || $uname === '' || strlen($uname) > 50
        || $fname === '' || strlen($fname) > 100
        || ($password !== '' && strlen($password) > 4096)
        || !in_array($role, ['Committees', 'President', 'Vice President', 'Staff'], true)
    ) {
        http_response_code(422);
        exit('Provide a valid username, full name, optional password, and officer role.');
    }

    $existing_user = $pdo->prepare('SELECT role FROM users WHERE id = ?');
    $existing_user->execute([$id]);
    $target_user = $existing_user->fetch();
    if (!$target_user) {
        http_response_code(404);
        exit('System user not found.');
    }
    if ($target_user['role'] === 'Super Admin') {
        http_response_code(403);
        exit('The Super Admin account cannot be edited here.');
    }

    if ($password === '') {
        $stmt = $pdo->prepare("UPDATE users SET username = ?, full_name = ?, role = ? WHERE id = ? AND role <> 'Super Admin'");
        $stmt->execute([sanitize($uname), sanitize($fname), $role, $id]);
    } else {
        $password_hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE users SET username = ?, full_name = ?, role = ?, password = ? WHERE id = ? AND role <> 'Super Admin'");
        $stmt->execute([sanitize($uname), sanitize($fname), $role, $password_hash, $id]);
    }

    log_activity($pdo, 'Update User', "Updated system user ID: $id");
    header('Location: index.php?page=users');
    exit();
}

// CRUD: Delete User
if (isset($_POST['action_user_delete'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        http_response_code(403);
        exit('Invalid security token. Please refresh the page and try again.');
    }

    $id = filter_var($_POST['action_user_delete'], FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) {
        http_response_code(422);
        exit('Invalid system user ID.');
    }
    if ($id !== $_SESSION['user_id']) {
        $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND role <> 'Super Admin'");
        $stmt->execute([$id]);
        if ($stmt->rowCount() > 0) {
            log_activity($pdo, "Delete User", "Deleted system user ID: $id");
        }
    }
    header("Location: index.php?page=users");
    exit();
}

if (isset($_POST['action_attendance_delete'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $attendance_id = filter_var($_POST['attendance_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $selected_date = isset($_POST['filter_date']) && is_string($_POST['filter_date']) ? $_POST['filter_date'] : '';
    $parsed_date = DateTimeImmutable::createFromFormat('!Y-m-d', $selected_date);

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif (
        $attendance_id < 1
        || !$parsed_date
        || $parsed_date->format('Y-m-d') !== $selected_date
    ) {
        $_SESSION['msg_err'] = 'Hindi valid ang attendance record o petsa.';
    } else {
        $stmt = $pdo->prepare('DELETE FROM attendance WHERE id = ? AND attendance_date = ?');
        $stmt->execute([$attendance_id, $selected_date]);

        if ($stmt->rowCount() > 0) {
            $_SESSION['msg'] = 'Matagumpay na nabura ang attendance record.';
            log_activity($pdo, 'Delete Attendance', "Deleted attendance record ID: $attendance_id for $selected_date");
        } else {
            $_SESSION['msg_err'] = 'Hindi nakita ang attendance record para sa petsang ito.';
        }
    }
    header('Location: index.php?page=reports&filter_date=' . rawurlencode($selected_date));
    exit();
}

// Attendance Processing
if (isset($_POST['action_take_attendance'])) {
    unset($_SESSION['msg_status']);
    $member_code = sanitize($_POST['member_code']);
    $attendance_time = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $date        = $attendance_time->format('Y-m-d');
    $time        = $attendance_time->format('H:i:s');
    $status      = (strtotime($time) > strtotime(ATTENDANCE_LATE_CUTOFF)) ? 'Late' : 'Present';

    $m_stmt = $pdo->prepare("SELECT id, first_name, last_name FROM members WHERE member_code = ?");
    $m_stmt->execute([$member_code]);
    $member = $m_stmt->fetch();

    if ($member) {
        $member_id = $member['id'];
        $chk = $pdo->prepare("SELECT id FROM attendance WHERE member_id = ? AND attendance_date = ?");
        $chk->execute([$member_id, $date]);
        if (!$chk->fetch()) {
            $stmt = $pdo->prepare("INSERT INTO attendance (member_id, attendance_date, status, time_in) VALUES (?, ?, ?, ?)");
            $stmt->execute([$member_id, $date, $status, $time]);
            log_activity($pdo, "Record Attendance", "Recorded $status for Member: {$member['first_name']} {$member['last_name']} ($member_code) at $time");
            $_SESSION['msg'] = "Narecord nang matagumpay ang attendance para kay {$member['first_name']} {$member['last_name']} bilang {$status} sa {$time}.";
            $_SESSION['msg_status'] = $status;
        } else {
            $_SESSION['msg_err'] = "Narecord na ang attendance ngayong araw para sa estudyanteng ito!";
        }
    } else {
        $_SESSION['msg_err'] = "Hindi nahanap ang Student ID/Code!";
    }
    header("Location: index.php?page=attendance");
    exit();
}
require __DIR__ . '/templates/application.php';
