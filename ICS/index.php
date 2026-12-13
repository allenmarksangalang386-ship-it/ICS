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
// The system database is Cloud Firestore, reached server-side through
// store.php / firestore-client.php (service account key, kept outside
// this web directory). There is no local database server anymore.
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/dashboard-attendance-data.php';

app_send_security_headers();
session_start();

try {
    fb_ping();
} catch (RuntimeException $e) {
    error_log('Firebase connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Database connection failed. Check the Firebase configuration (firebase-config.php, service account key, Firestore API enabled).');
}
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Native OnePass integration (OIDC sign-in, QR verification, directory
// sync, notifications). All OnePass HTTP logic lives in onepass-client.php;
// when onepass-config.php is absent/incomplete, student sign-in and
// OnePass QR check-in fail closed with a clear message instead.
require_once __DIR__ . '/onepass-client.php';
$onepass_config = onepass_client_config();
$onepass_client_id = $onepass_config['client_id'];
$onepass_configured = onepass_is_configured($onepass_config);
$onepass_trust_badge_url = onepass_trust_badge_url($onepass_config);

function onepass_registration_url(?string $event_id, string $return_to = 'event'): string {
    if ($return_to === 'member') {
        return 'index.php?action=register_member';
    }
    $url = 'index.php?action=register_event';
    if ($event_id !== null && $event_id !== '') {
        $url .= '&event_id=' . rawurlencode($event_id);
    }
    return $url;
}

/** Loop-guard key for the one-shot silent SSO attempt per registration view. */
function onepass_silent_key(string $return_to, ?string $event_id): string {
    if ($return_to === 'member') {
        return 'member';
    }
    return 'event:' . ($event_id !== null && $event_id !== '' ? $event_id : 'general');
}

/** Sanitize an event document id coming from the request ('' when invalid). */
function request_event_id($value): string {
    if (!is_string($value) && !is_int($value)) {
        return '';
    }
    $value = trim((string)$value);
    return ($value !== '' && preg_match('/\A[A-Za-z0-9_-]+\z/', $value) === 1) ? $value : '';
}

/** Verified OnePass claims held in this session (empty when not signed in). */
function onepass_verified_claims(): array {
    return onepass_session_claims();
}

if (($_GET['action'] ?? '') === 'onepass_clear') {
    $onepass_return_to = (($_GET['return'] ?? '') === 'member') ? 'member' : 'event';
    $onepass_event_id = request_event_id($_GET['event_id'] ?? null) ?: null;
    // Disconnect natively: revoke the access token with OnePass (best
    // effort, short timeout) before dropping the verified identity.
    $onepass_access_token = $_SESSION['onepass_access_token'] ?? '';
    if ($onepass_configured && is_string($onepass_access_token) && $onepass_access_token !== '') {
        onepass_revoke_token($onepass_config, $onepass_access_token);
    }
    onepass_clear_session_identity();
    unset($_SESSION['onepass_error'], $_SESSION['onepass_silent_attempt'], $_SESSION['onepass_silent_tried']);
    session_regenerate_id(true);
    if (!empty($_GET['add_account'])) {
        // Straight back into OnePass with the account picker, returning to
        // the same registration form afterwards.
        $login_url = 'index.php?action=onepass_login&add_account=1&return=' . $onepass_return_to;
        if ($onepass_event_id !== null) {
            $login_url .= '&event_id=' . $onepass_event_id;
        }
        header('Location: ' . $login_url, true, 303);
    } else {
        header('Location: ' . onepass_registration_url($onepass_event_id, $onepass_return_to), true, 303);
    }
    exit();
}

if (($_GET['action'] ?? '') === 'onepass_silent') {
    $onepass_event_id = request_event_id($_GET['event_id'] ?? null) ?: null;
    $onepass_return_to = (($_GET['return'] ?? '') === 'member') ? 'member' : 'event';
    $silent_key = onepass_silent_key($onepass_return_to, $onepass_event_id);

    // One attempt per registration view per session: a failed silent try
    // (login_required / consent_required) must fall back to the interactive
    // button on the registration page, never loop back here.
    if (!$onepass_configured || !empty($_SESSION['onepass_silent_tried'][$silent_key] ?? false)) {
        header('Location: ' . onepass_registration_url($onepass_event_id, $onepass_return_to), true, 303);
        exit();
    }
    $_SESSION['onepass_silent_tried'][$silent_key] = true;

    session_regenerate_id(true);
    $onepass_state = bin2hex(random_bytes(32));
    $_SESSION['onepass_oauth_state'] = $onepass_state;
    $_SESSION['onepass_event_id'] = $onepass_event_id;
    $_SESSION['onepass_return'] = $onepass_return_to;
    $_SESSION['onepass_silent_attempt'] = true;
    $authorize_url = onepass_authorize_url($onepass_config, $onepass_state, [
        'prompt_none' => true,
    ]);
    header('Location: ' . $authorize_url, true, 302);
    exit();
}

if (($_GET['action'] ?? '') === 'onepass_login') {
    $onepass_event_id = request_event_id($_GET['event_id'] ?? null) ?: null;
    $onepass_return_to = (($_GET['return'] ?? '') === 'member') ? 'member' : 'event';

    if (!$onepass_configured) {
        $_SESSION['onepass_error'] = 'OnePass sign-in is not configured yet. Student registration requires OnePass — please try again later.';
        header('Location: ' . onepass_registration_url($onepass_event_id, $onepass_return_to), true, 303);
        exit();
    }

    // An explicit button click always gets a fresh interactive attempt,
    // even if a silent try already failed for this view.
    unset($_SESSION['onepass_silent_tried'][onepass_silent_key($onepass_return_to, $onepass_event_id)]);

    session_regenerate_id(true);
    $onepass_state = bin2hex(random_bytes(32));
    $_SESSION['onepass_oauth_state'] = $onepass_state;
    $_SESSION['onepass_event_id'] = $onepass_event_id;
    $_SESSION['onepass_return'] = $onepass_return_to;
    unset($_SESSION['onepass_silent_attempt']);
    $authorize_url = onepass_authorize_url($onepass_config, $onepass_state, [
        // "Use another account" signs in with a second OnePass account
        // without signing out of the first.
        'prompt_add_account' => !empty($_GET['add_account']),
    ]);
    header('Location: ' . $authorize_url, true, 302);
    exit();
}

if (($_GET['action'] ?? '') === 'onepass_callback') {
    $expected_onepass_state = $_SESSION['onepass_oauth_state'] ?? '';
    $callback_event_id = request_event_id($_SESSION['onepass_event_id'] ?? null) ?: null;
    $callback_return_to = (($_SESSION['onepass_return'] ?? '') === 'member') ? 'member' : 'event';
    $registration_url = onepass_registration_url($callback_event_id, $callback_return_to);
    $was_silent_attempt = !empty($_SESSION['onepass_silent_attempt']);
    unset($_SESSION['onepass_oauth_state'], $_SESSION['onepass_event_id'], $_SESSION['onepass_return'], $_SESSION['onepass_silent_attempt']);

    $fail_onepass_login = static function (string $message) use ($registration_url): void {
        $_SESSION['onepass_error'] = $message;
        header('Location: ' . $registration_url, true, 303);
        exit();
    };

    // Silent attempts (prompt=none) that come back without a code
    // (error=login_required / consent_required, or a state mismatch) fall
    // back quietly to the registration page's interactive button — no
    // error message, and the tried-flag set in onepass_silent prevents a
    // redirect loop. Failures after a code was issued (token exchange,
    // userinfo, sync) still surface a real error below.
    $silent_fallback = static function () use ($registration_url): void {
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
        if ($was_silent_attempt) {
            $silent_fallback();
        }
        $fail_onepass_login('OnePass sign-in could not be verified. Please try again.');
    }
    if (isset($_GET['error'])) {
        if ($was_silent_attempt) {
            $silent_fallback();
        }
        $fail_onepass_login('OnePass sign-in was canceled. You can try again.');
    }

    $authorization_code = $_GET['code'] ?? null;
    if (!is_string($authorization_code) || $authorization_code === '' || !$onepass_configured) {
        $fail_onepass_login('OnePass sign-in could not be completed. Please try again.');
    }

    try {
        $token_response = onepass_exchange_code($onepass_config, $authorization_code);
        $access_token = $token_response['access_token'] ?? null;
        if (!is_string($access_token) || $access_token === '') {
            throw new RuntimeException('The OnePass token response did not contain an access token.');
        }

        $user_info = onepass_fetch_userinfo($onepass_config, $access_token);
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

        // OnePass is the system of record for student members: create the
        // local member record from the verified claims on first sign-in,
        // and refresh/link it on every later sign-in. This also links the
        // OnePass serial/subject so the student's OnePass QR resolves at
        // the gate. Officers authenticate locally and are unaffected.
        $synced_member_id = onepass_auto_sync_member($user_info);
        if ($synced_member_id === null) {
            throw new RuntimeException('OnePass verified the student but the local member record could not be synchronized.');
        }

        session_regenerate_id(true);
        // Store verified claims + tokens server-side in the session. The
        // refresh token lets native calls (profile re-checks) survive the
        // 60-minute access-token lifetime without another sign-in.
        onepass_store_session_claims($user_info, $token_response);
        unset($_SESSION['onepass_silent_tried'][onepass_silent_key($callback_return_to, $callback_event_id)]);
        if ($callback_return_to === 'member') {
            $_SESSION['registered_member_code'] = $verified_student_id;
        }
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    } catch (RuntimeException $exception) {
        error_log('OnePass sign-in failed: ' . $exception->getMessage());
        $fail_onepass_login('OnePass could not verify your account right now. Please try again.');
    }

    if ($callback_return_to === 'member') {
        $registration_url .= '&registered=member';
    }
    header('Location: ' . $registration_url, true, 303);
    exit();
}
if (!empty($_SESSION['user_id'])) {
    $current_user = store_find_user_by_id((string)$_SESSION['user_id']);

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
        && (string)($_SESSION['super_admin_verified_user_id'] ?? '') !== (string)$_SESSION['user_id']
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

    // Event images live in Firebase Storage; the returned value is the
    // public download URL stored on the event document.
    $binary = file_get_contents($temporary_path);
    if ($binary === false || $binary === '') {
        throw new RuntimeException('Hindi mabasa ang event image. Subukan muli.');
    }

    $object_name = 'events/' . bin2hex(random_bytes(16)) . '.' . $extensions_by_mime[$mime_type];
    return fb_storage_upload($object_name, $binary, $mime_type);
}

function remove_event_image_file(?string $image_path): void {
    if ($image_path === null || $image_path === '') {
        return;
    }

    // Current images are Firebase Storage download URLs.
    if (str_contains($image_path, 'firebasestorage.googleapis.com')) {
        fb_storage_delete_by_url($image_path);
        return;
    }

    // Legacy local uploads (pre-Firebase events) still clean up safely.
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
function log_activity($action, $details = '') {
    $user_id = $_SESSION['user_id'] ?? null;
    store_log_activity(is_string($user_id) ? $user_id : null, (string)$action, (string)$details);
}

// Data Input Sanitization
function sanitize($data) {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}


// --- SECTION 2: AUTHENTICATION & ROUTING LOGIC ---
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    // If this browser session also holds a verified OnePass identity,
    // disconnect it natively (best effort) before destroying the session.
    $onepass_access_token = $_SESSION['onepass_access_token'] ?? '';
    if ($onepass_configured && is_string($onepass_access_token) && $onepass_access_token !== '') {
        onepass_revoke_token($onepass_config, $onepass_access_token);
    }
    if (isset($_SESSION['user_id'])) {
        try {
            log_activity("User Logout", "User logged out.");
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

// Student members are OnePass-only: the member record is auto-created /
// synchronized from verified OnePass claims in the OAuth callback
// (onepass_auto_sync_member). There is no manual member-registration form
// anymore; this page is the OnePass sign-in entry plus the success view.
$onepass_verified_student_id = is_string($_SESSION['onepass_student_id'] ?? null)
    ? $_SESSION['onepass_student_id']
    : '';
$registered_member = null;
if ($member_registration_success && $registered_member_code !== '') {
    $registered_member = store_find_member_by_code((string)$registered_member_code);
}
if ($is_member_registration && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['onepass_error'] = 'OnePass na lang ang gamit sa member registration. Mag-sign in gamit ang OnePass account mo para awtomatikong ma-sync ang member record mo.';
    header('Location: index.php?action=register_member', true, 303);
    exit();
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
$onepass_verified_name = is_string($_SESSION['onepass_name'] ?? null)
    ? $_SESSION['onepass_name']
    : '';
$onepass_verified_member_number = is_string($_SESSION['onepass_member_number'] ?? null)
    ? $_SESSION['onepass_member_number']
    : '';
$onepass_verified_photo_url = is_string($_SESSION['onepass_photo_url'] ?? null)
    ? $_SESSION['onepass_photo_url']
    : '';
$event_member_code = $onepass_student_id;
$has_scoped_event = array_key_exists('event_id', $_GET);
$public_event_id = '';
if ($has_scoped_event) {
    $public_event_id = request_event_id($_GET['event_id'] ?? null) ?: '__invalid__';
}
$selected_event_id = $public_event_id;

if ($is_event_registration && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_event_btn'])) {
    // OnePass-only: registration requires a verified OnePass session. The
    // member record was auto-created/synchronized during the OAuth callback,
    // and any posted member_code is ignored in favor of the verified ID.
    $event_member_code = $onepass_student_id;
    $selected_event_id = request_event_id($_POST['event_id'] ?? null);
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $event_registration_error = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif ($onepass_student_id === '') {
        $event_registration_error = 'Kailangang mag-sign in muna gamit ang OnePass bago mag-register sa event.';
    } elseif ($has_scoped_event && $selected_event_id !== $public_event_id) {
        $event_registration_error = 'Hindi tugma ang napiling event sa public registration link.';
    } elseif ($event_member_code === '' || mb_strlen($event_member_code, 'UTF-8') > 50 || $selected_event_id === '') {
        $event_registration_error = 'Pumili ng event muna.';
    } else {
        $event = store_find_event($selected_event_id);

        if ($event === null || empty($event['registration_open']) || (string)$event['event_date'] < date('Y-m-d')) {
            $event_registration_error = 'Hindi bukas ang registration para sa event na ito.';
        } else {
            $member = store_find_member_by_code($event_member_code);

            if ($member === null) {
                // Should not normally happen (callback auto-syncs), but
                // fail closed rather than registering an unknown ID.
                $event_registration_error = 'Hindi pa na-sync ang OnePass member record mo. Mag-sign in ulit gamit ang OnePass.';
            } else {
                $existing_registration = store_find_registration($selected_event_id, $event_member_code);

                if ($existing_registration !== null && ($existing_registration['approval_status'] ?? '') !== 'Rejected') {
                    $event_registration_error = 'Naka-register na ang member na ito sa event.';
                } else {
                    $registration_count = store_count_registrations($selected_event_id, ['Pending', 'Approved']);

                    if ($registration_count >= (int)$event['slot_limit']) {
                        $event_registration_error = 'Ubos na ang slots para sa event na ito.';
                    } else {
                        if ($existing_registration !== null) {
                            store_update_registration((string)$existing_registration['id'], [
                                'approval_status' => 'Pending',
                                'registered_at' => store_now(),
                                'checked_in_at' => null,
                            ]);
                        } else {
                            $created_registration = store_create_registration($selected_event_id, $event_member_code);
                            if ($created_registration === null) {
                                $event_registration_error = 'Naka-register na ang member na ito sa event.';
                            }
                        }

                        if ($event_registration_error === '') {
                            $_SESSION['registered_event_member_code'] = $event_member_code;
                            $_SESSION['registered_event_title'] = $event['title'];
                            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                            header("Location: index.php?action=register_event&registered=event" . ($has_scoped_event ? '&event_id=' . rawurlencode($public_event_id) : ''));
                            exit();
                        }
                    }
                }
            }
        }
    }
}

// Silent SSO restore: a returning student with an active OnePass session
// (and existing consent) is signed back in without any screen, instead of
// facing the button again. Runs only when this session has no usable
// OnePass identity: no verified claims, or claims whose access token has
// expired and cannot be refreshed. Skipped for signed-in officers, on the
// just-registered success views, and after one failed attempt (the
// tried-flag is set in the onepass_silent handler, so this never loops).
if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && $onepass_configured
    && empty($_SESSION['user_id'])
    && ($is_member_registration || $is_event_registration)
    && !$show_member_qr
    && !$show_event_qr
) {
    $silent_return_to = $is_member_registration ? 'member' : 'event';
    $silent_event_id = ($is_event_registration && $public_event_id !== '' && $public_event_id !== '__invalid__') ? $public_event_id : null;
    $silent_key = onepass_silent_key($silent_return_to, $silent_event_id);
    $onepass_token_usable = $onepass_student_id !== ''
        && onepass_fresh_access_token($onepass_config) !== null;
    if (!$onepass_token_usable && empty($_SESSION['onepass_silent_tried'][$silent_key] ?? false)) {
        $silent_url = 'index.php?action=onepass_silent&return=' . $silent_return_to;
        if ($silent_event_id !== null) {
            $silent_url .= '&event_id=' . $silent_event_id;
        }
        header('Location: ' . $silent_url, true, 302);
        exit();
    }
}

if ($is_event_registration):
    $available_events = [];
    foreach (store_list_events() as $available_event) {
        if (empty($available_event['registration_open']) || (string)$available_event['event_date'] < date('Y-m-d')) {
            continue;
        }
        if ($has_scoped_event && (string)$available_event['id'] !== $public_event_id) {
            continue;
        }
        $available_event['registration_count'] = store_count_registrations((string)$available_event['id'], ['Pending', 'Approved']);
        if ($available_event['registration_count'] >= (int)$available_event['slot_limit']) {
            continue;
        }
        $available_events[] = $available_event;
    }
    usort($available_events, static function ($a, $b) {
        return strcmp((string)$a['event_date'], (string)$b['event_date'])
            ?: strcmp((string)($a['event_time'] ?? ''), (string)($b['event_time'] ?? ''))
            ?: strcmp((string)$a['id'], (string)$b['id']);
    });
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
    $pending_id = is_string($_SESSION['pending_super_admin_id'] ?? null) ? $_SESSION['pending_super_admin_id'] : '';
    $pending_since = (int)($_SESSION['pending_super_admin_started_at'] ?? 0);
    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $login_error = 'Nag-expire ang security form. I-refresh ang page at subukan muli.';
    } elseif (
        $pending_id === ''
        || $pending_since < 1 || time() - $pending_since > 300
    ) {
        unset($_SESSION['pending_super_admin_id'], $_SESSION['pending_super_admin_started_at']);
        $login_error = 'Nag-expire ang Super Admin verification. Mag-login muli.';
    } else {
        $pending_user = store_find_user_by_id($pending_id);
        // Shared lockout bookkeeping: +1 failed attempt, capped at 5,
        // locking verification for 15 minutes at the cap.
        $record_failed_attempt = static function () use ($pending_id, $pending_user): void {
            $attempts = min(5, (int)($pending_user['super_admin_failed_attempts'] ?? 0) + 1);
            store_update_user($pending_id, [
                'super_admin_failed_attempts' => $attempts,
                'super_admin_locked_until' => $attempts >= 5
                    ? date('Y-m-d H:i:s', time() + 900)
                    : ($pending_user['super_admin_locked_until'] ?? null),
            ]);
        };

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
                $record_failed_attempt();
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
                // Re-check before writing: a concurrent request may have
                // set the second password first (the loaded record was
                // proof it was null when this request started).
                $fresh_pending = store_find_user_by_id($pending_id);
                if (!empty($fresh_pending['super_admin_password_hash'] ?? null)) {
                    http_response_code(409);
                    exit('Hindi na-save ang pangalawang password. I-refresh ang page at mag-login muli.');
                }
                store_update_user($pending_id, [
                    'super_admin_password_hash' => $second_hash,
                    'super_admin_failed_attempts' => 0,
                    'super_admin_locked_until' => null,
                ]);
                $pending_user['super_admin_password_hash'] = $second_hash;
            }
        } else {
            $second_password = isset($_POST['second_password']) && is_string($_POST['second_password']) ? $_POST['second_password'] : '';
            if (
                $pending_user['super_admin_password_hash'] === null
                || !password_verify($second_password, $pending_user['super_admin_password_hash'])
            ) {
                $record_failed_attempt();
                $login_error = (int)$pending_user['super_admin_failed_attempts'] >= 4
                    ? 'Maling pangalawang password. Naka-lock ang verification nang 15 minuto.'
                    : 'Maling pangalawang password.';
            } else {
                store_update_user($pending_id, [
                    'super_admin_failed_attempts' => 0,
                    'super_admin_locked_until' => null,
                ]);
            }
        }

        if ($login_error === '' && !empty($pending_user['super_admin_password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (string)$pending_user['id'];
            $_SESSION['username'] = $pending_user['username'];
            $_SESSION['role'] = 'Super Admin';
            $_SESSION['super_admin_verified_user_id'] = (string)$pending_user['id'];
            unset($_SESSION['pending_super_admin_id'], $_SESSION['pending_super_admin_started_at']);
            log_activity('User Login', "Super Admin {$pending_user['username']} completed two-password login.");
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
        $user = store_find_user_by_username($username);

        // Login throttling: 5 consecutive wrong passwords lock the account
        // for 15 minutes (same policy as the Super Admin second password).
        // The error stays generic so lock state is not leaked to attackers.
        $login_locked = $user !== null
            && !empty($user['login_locked_until'])
            && strtotime((string)$user['login_locked_until']) > time();

        if ($user && !$login_locked && password_verify($password, $user['password'])) {
            if ((int)($user['login_failed_attempts'] ?? 0) > 0 || !empty($user['login_locked_until'])) {
                store_update_user((string)$user['id'], [
                    'login_failed_attempts' => 0,
                    'login_locked_until' => null,
                ]);
            }
            if ($user['role'] === 'Super Admin') {
                session_regenerate_id(true);
                $_SESSION['pending_super_admin_id'] = (string)$user['id'];
                $_SESSION['pending_super_admin_started_at'] = time();
                header('Location: index.php?super_admin_step=1');
                exit();
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id'] = (string)$user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role'] = $user['role'];

                log_activity("User Login", "User {$user['username']} successfully logged in.");
                header("Location: index.php?page=dashboard");
                exit();
            }
        } else {
            if ($user !== null && !$login_locked) {
                $failed_attempts = min(5, (int)($user['login_failed_attempts'] ?? 0) + 1);
                store_update_user((string)$user['id'], [
                    'login_failed_attempts' => $failed_attempts,
                    'login_locked_until' => $failed_attempts >= 5
                        ? date('Y-m-d H:i:s', time() + 900)
                        : ($user['login_locked_until'] ?? null),
                ]);
            }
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
    $pending_id = is_string($_SESSION['pending_super_admin_id'] ?? null) ? $_SESSION['pending_super_admin_id'] : '';
    if ($pending_id !== '' && $pending_since > 0 && time() - $pending_since <= 300) {
        $candidate = store_find_user_by_id($pending_id);
        if ($candidate !== null && ($candidate['role'] ?? '') === 'Super Admin') {
            $pending_super_admin = $candidate;
        }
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
    'action_user_add',
    'action_user_update',
    'action_user_delete',
    'action_attendance_delete',
    'action_take_attendance',
    'action_onepass_member_sync',
    'action_member_delete',
];
$requested_mutation = array_intersect($admin_mutation_actions, array_keys($_POST)) !== [];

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
        || $event_date < date('Y-m-d')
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
                store_create_event([
                    'title' => $title,
                    'description' => $description !== '' ? $description : null,
                    'image_path' => $event_image_path ?? '',
                    'event_date' => $event_date,
                    'event_time' => $event_time !== '' ? $event_time : null,
                    'location' => $location,
                    'slot_limit' => $slot_limit,
                    'created_by' => $_SESSION['user_id'],
                ]);
            } catch (RuntimeException $e) {
                remove_event_image_file($event_image_path);
                $_SESSION['msg_err'] = 'Hindi na-save ang event. Subukan muli.';
                log_activity('Create Event Failed', $e->getMessage());
                header('Location: index.php?page=events');
                exit();
            }
            log_activity('Create Event', "Created event: $title");
            $_SESSION['msg'] = 'Matagumpay na nadagdag ang event.';
        }
    }
    header('Location: index.php?page=events');
    exit();
}

if (isset($_POST['action_event_image_update'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = request_event_id($_POST['event_id'] ?? null);

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif ($event_id === '') {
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
            $existing_event = store_find_event($event_id);

            if ($existing_event === null) {
                remove_event_image_file($event_image_path);
                $_SESSION['msg_err'] = 'Hindi nahanap ang event.';
            } else {
                try {
                    store_update_event($event_id, ['image_path' => $event_image_path]);
                } catch (RuntimeException $e) {
                    remove_event_image_file($event_image_path);
                    $_SESSION['msg_err'] = 'Hindi na-update ang event image. Subukan muli.';
                    log_activity('Update Event Image Failed', $e->getMessage());
                    header('Location: index.php?page=events');
                    exit();
                }

                if (is_string($existing_event['image_path'])) {
                    remove_event_image_file($existing_event['image_path']);
                }
                log_activity('Update Event Image', "Updated image for event ID: $event_id");
                $_SESSION['msg'] = 'Matagumpay na na-update ang event image.';
            }
        }
    }

    header('Location: index.php?page=events');
    exit();
}

if (isset($_POST['action_event_toggle'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = request_event_id($_POST['event_id'] ?? null);
    $registration_open = ($_POST['registration_open'] ?? '') === '1';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif ($event_id === '') {
        $_SESSION['msg_err'] = 'Hindi valid ang event.';
    } else {
        $existing_event = store_find_event($event_id);
        if ($existing_event !== null) {
            store_update_event($event_id, ['registration_open' => $registration_open]);
            $_SESSION['msg'] = 'Na-update ang event registration status.';
            log_activity('Update Event', "Updated registration status for event ID: $event_id");
        } else {
            $_SESSION['msg'] = 'Walang nabagong event.';
        }
    }
    header('Location: index.php?page=events');
    exit();
}

if (isset($_POST['action_event_registration_delete'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = request_event_id($_POST['event_id'] ?? null);
    $registration_id = isset($_POST['registration_id']) && is_string($_POST['registration_id'])
        ? trim($_POST['registration_id']) : '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif ($event_id === '' || $registration_id === '') {
        $_SESSION['msg_err'] = 'Hindi valid ang event registration.';
    } else {
        $registration = store_find_registration_by_id($registration_id);

        if ($registration !== null && (string)($registration['event_id'] ?? '') === $event_id) {
            store_delete_registration($registration_id);
            $_SESSION['msg'] = 'Inalis ang member sa event roster at nabakante ang slot.';
            log_activity('Delete Event Registration', "Deleted registration ID: $registration_id from event ID: $event_id");
        } else {
            $_SESSION['msg_err'] = 'Hindi nakita ang registration na aalisin sa roster.';
        }
    }
    header('Location: index.php?page=event_attendance&event_id=' . rawurlencode($event_id));
    exit();
}

if (isset($_POST['action_event_registration_approval'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = request_event_id($_POST['event_id'] ?? null);
    $registration_id = isset($_POST['registration_id']) && is_string($_POST['registration_id'])
        ? trim($_POST['registration_id']) : '';
    $approval_status = $_POST['approval_status'] ?? '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif (
        $event_id === '' || $registration_id === ''
        || !in_array($approval_status, ['Approved', 'Rejected'], true)
    ) {
        $_SESSION['msg_err'] = 'Hindi valid ang approval request.';
    } else {
        $registration = store_find_registration_by_id($registration_id);
        $approval_applied = $registration !== null
            && (string)($registration['event_id'] ?? '') === $event_id
            && ($registration['approval_status'] ?? '') === 'Pending';

        if ($approval_applied) {
            store_update_registration($registration_id, ['approval_status' => $approval_status]);
            $_SESSION['msg'] = $approval_status === 'Approved'
                ? 'Na-approve ang event registration.'
                : 'Na-reject ang event registration at nabakante ang slot.';
            log_activity(
                $approval_status === 'Approved' ? 'Approve Event Registration' : 'Reject Event Registration',
                "Set registration ID: $registration_id to $approval_status for event ID: $event_id"
            );
            // Native OnePass notification (opt-in via service token +
            // declared category): tell the member the decision in OnePass
            // instead of making them come back to check. Best effort only:
            // a OnePass outage must never undo or block the approval above.
            try {
                $notify_member = store_find_member_by_code((string)($registration['member_id'] ?? ''));
                $notify_event = store_find_event($event_id);
                if ($notify_member !== null && $notify_event !== null
                    && is_string($notify_member['onepass_sub'] ?? null) && $notify_member['onepass_sub'] !== ''
                ) {
                    $notice = onepass_send_notification(
                        $onepass_config,
                        $notify_member['onepass_sub'],
                        $approval_status === 'Approved' ? 'Event registration approved' : 'Event registration update',
                        $approval_status === 'Approved'
                            ? 'Approved na ang iyong registration para sa "' . $notify_event['title'] . '". Maaari ka nang mag-check in pagdating sa event.'
                            : 'May update sa iyong registration para sa "' . $notify_event['title'] . '". Makipag-ugnayan sa officer para sa detalye.'
                    );
                    log_activity(
                        'OnePass Notification',
                        'Registration ' . $approval_status . ' notice for member ' . $notify_member['member_code']
                            . ': ' . $notice['outcome'] . ' - ' . $notice['message']
                    );
                }
            } catch (Throwable $e) {
                error_log('OnePass notification after approval failed: ' . $e->getMessage());
            }
        } else {
            $_SESSION['msg_err'] = 'Hindi na pending ang registration o hindi ito nakita.';
        }
    }
    header('Location: index.php?page=event_attendance&event_id=' . rawurlencode($event_id));
    exit();
}

if (isset($_POST['action_event_checkin'])) {
    unset($_SESSION['msg_status']);
    unset($_SESSION['event_checkin_result']);
    $csrf_token = $_POST['csrf_token'] ?? '';
    $event_id = request_event_id($_POST['event_id'] ?? null);
    $member_code = isset($_POST['member_code']) && is_string($_POST['member_code']) ? trim($_POST['member_code']) : '';

    // OnePass-QR-only gate: the scanner extracts query/sig into hidden
    // fields; a OnePass verify URL/serial in the visible field is parsed as
    // well. Local QR codes and manually typed local IDs are rejected.
    $onepass_payload = onepass_parse_qr_payload($member_code);
    if ($onepass_payload === null) {
        $posted_query = isset($_POST['onepass_query']) && is_string($_POST['onepass_query']) ? trim($_POST['onepass_query']) : '';
        $posted_sig = isset($_POST['onepass_sig']) && is_string($_POST['onepass_sig']) ? trim($_POST['onepass_sig']) : '';
        $onepass_payload = $posted_query !== '' ? onepass_normalize_qr_payload($posted_query, $posted_sig) : null;
    }
    $onepass_identity_error = $onepass_payload === null
        ? 'OnePass QR lang ang tinatanggap sa check-in. Mag-scan ng OnePass Digital ID QR ng student.'
        : '';
    $onepass_csrf_valid = is_string($csrf_token) && hash_equals($_SESSION['csrf_token'] ?? '', $csrf_token);
    if ($onepass_payload !== null && $onepass_csrf_valid) {
        // Resolve first: the OnePass verification call must never precede
        // or block the Firestore writes below.
        $resolved_identity = onepass_resolve_gate_identity($onepass_config, $onepass_payload);
        if ($resolved_identity['outcome'] === 'resolved') {
            $member_code = (string)$resolved_identity['member_code'];
        } elseif ($resolved_identity['outcome'] === 'invalid') {
            $onepass_identity_error = 'Hindi active ang OnePass membership ng QR na ito. Hindi maaaring mag-check in.';
        } elseif ($resolved_identity['outcome'] === 'unmapped') {
            $onepass_identity_error = 'Na-verify ang OnePass QR pero hindi pa ito naka-link sa local member record. Kailangang mag-sign in muna ang student gamit ang OnePass (awtomatikong ma-li-link ang record), o i-sync ng officer sa Information Management.';
        } else {
            $onepass_identity_error = 'Hindi ma-verify ang OnePass QR ngayon. Subukang i-scan ulit pagkalipas ng ilang sandali.';
        }
    }

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
        $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
    } elseif ($onepass_identity_error !== '') {
        $_SESSION['msg_err'] = $onepass_identity_error;
        $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
    } elseif ($event_id === '' || $member_code === '' || mb_strlen($member_code, 'UTF-8') > 50) {
        $_SESSION['msg_err'] = 'Mag-scan ng valid na OnePass QR.';
        $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
    } else {
        $registration = store_find_registration($event_id, $member_code);
        $member = $registration !== null ? store_find_member_by_code($member_code) : null;

        if ($registration === null || $member === null) {
            $_SESSION['msg_err'] = 'Hindi naka-register ang member na ito sa event na pinili.';
            $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
        } elseif (($registration['checked_in_at'] ?? null) !== null) {
            $_SESSION['msg_err'] = 'Naka-check in na ang member na ito sa event.';
            $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
        } elseif (($registration['approval_status'] ?? '') !== 'Approved') {
            $_SESSION['msg_err'] = ($registration['approval_status'] ?? '') === 'Pending'
                ? 'Pending pa ang registration na ito. Kailangan munang i-approve ng authorized officer.'
                : 'Rejected ang registration na ito at hindi maaaring mag-check in.';
            $_SESSION['event_checkin_result'] = ['type' => 'error', 'message' => $_SESSION['msg_err']];
        } else {
            $event_details = store_find_event($event_id);
            if ($event_details === null) {
                throw new RuntimeException('Event disappeared during check-in.');
            }
            $checked_in_at = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
            $checkin_time = $checked_in_at->format('Y-m-d H:i:s');
            store_update_registration((string)$registration['id'], ['checked_in_at' => $checkin_time]);
            $event_status = event_checkin_status($checkin_time, (string)$event_details['event_date'], $event_details['event_time'] !== null ? (string)$event_details['event_time'] : null);
            $_SESSION['msg'] = 'Event check-in recorded para kay ' . $member['first_name'] . ' ' . $member['last_name'] . '.';
            $_SESSION['msg_status'] = $event_status;
            $_SESSION['event_checkin_result'] = [
                'type' => 'success',
                'status' => $event_status,
                'message' => $_SESSION['msg'],
            ];
            log_activity('Event Check-in', "Checked in member $member_code for event ID: $event_id");
        }
    }
    header('Location: index.php?page=event_attendance&event_id=' . rawurlencode($event_id));
    exit();
}

// Student members are provisioned by OnePass only (auto-created on first
// OnePass sign-in, or linked via the officer-triggered directory sync).
// There is deliberately no manual add-member handler anymore.

// CRUD: Delete Member (document id == member_code). POST + CSRF only:
// a state-changing GET would let any cross-site image tag delete members
// from a logged-in officer's browser.
if (isset($_POST['action_member_delete'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'] ?? '', $csrf_token)) {
        http_response_code(403);
        exit('Invalid security token. Please refresh the page and try again.');
    }
    $id = is_string($_POST['action_member_delete']) ? trim($_POST['action_member_delete']) : '';
    if ($id !== '') {
        store_delete_member_cascade($id);
    }
    log_activity("Delete Member", "Deleted member ID: $id");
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
        if (store_find_user_by_username(sanitize($uname)) !== null) {
            http_response_code(422);
            exit('Username already exists.');
        }
        store_create_user([
            'username' => sanitize($uname),
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'full_name' => sanitize($fname),
            'role' => $role,
        ]);
        log_activity("Create User", "Created system user: $uname");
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

    $id = is_string($_POST['action_user_update'] ?? null) ? trim($_POST['action_user_update']) : '';
    $uname = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
    $fname = isset($_POST['full_name']) && is_string($_POST['full_name']) ? trim($_POST['full_name']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    $role = isset($_POST['role']) && is_string($_POST['role']) ? $_POST['role'] : '';

    if (
        $id === ''
        || $uname === '' || strlen($uname) > 50
        || $fname === '' || strlen($fname) > 100
        || ($password !== '' && strlen($password) > 4096)
        || !in_array($role, ['Committees', 'President', 'Vice President', 'Staff'], true)
    ) {
        http_response_code(422);
        exit('Provide a valid username, full name, optional password, and officer role.');
    }

    $target_user = store_find_user_by_id($id);
    if ($target_user === null) {
        http_response_code(404);
        exit('System user not found.');
    }
    if ($target_user['role'] === 'Super Admin') {
        http_response_code(403);
        exit('The Super Admin account cannot be edited here.');
    }

    $user_updates = [
        'username' => sanitize($uname),
        'full_name' => sanitize($fname),
        'role' => $role,
    ];
    if ($password !== '') {
        $user_updates['password'] = password_hash($password, PASSWORD_DEFAULT);
    }
    store_update_user($id, $user_updates);

    log_activity('Update User', "Updated system user ID: $id");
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

    $id = is_string($_POST['action_user_delete'] ?? null) ? trim($_POST['action_user_delete']) : '';
    if ($id === '') {
        http_response_code(422);
        exit('Invalid system user ID.');
    }
    if ($id !== (string)$_SESSION['user_id']) {
        $target_user = store_find_user_by_id($id);
        if ($target_user !== null && ($target_user['role'] ?? '') !== 'Super Admin') {
            store_delete_user($id);
            log_activity("Delete User", "Deleted system user ID: $id");
        }
    }
    header("Location: index.php?page=users");
    exit();
}

if (isset($_POST['action_attendance_delete'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $attendance_id = isset($_POST['attendance_id']) && is_string($_POST['attendance_id'])
        ? trim($_POST['attendance_id']) : '';
    $selected_date = isset($_POST['filter_date']) && is_string($_POST['filter_date']) ? $_POST['filter_date'] : '';
    $parsed_date = DateTimeImmutable::createFromFormat('!Y-m-d', $selected_date);

    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } elseif (
        $attendance_id === ''
        || !$parsed_date
        || $parsed_date->format('Y-m-d') !== $selected_date
    ) {
        $_SESSION['msg_err'] = 'Hindi valid ang attendance record o petsa.';
    } else {
        $attendance_doc = fb_find('attendance', $attendance_id);
        $attendance_deleted = $attendance_doc !== null
            && (string)($attendance_doc['attendance_date'] ?? '') === $selected_date;
        if ($attendance_deleted) {
            store_delete_attendance($attendance_id);
        }

        if ($attendance_deleted) {
            $_SESSION['msg'] = 'Matagumpay na nabura ang attendance record.';
            log_activity('Delete Attendance', "Deleted attendance record ID: $attendance_id for $selected_date");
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
    $raw_member_code = isset($_POST['member_code']) && is_string($_POST['member_code'])
        ? trim((string)$_POST['member_code'])
        : '';
    // OnePass-QR-only gate: resolve the scanned OnePass QR (serial or
    // verify URL) to the linked local member via /api/v1/verify[/organizer].
    // Local QR codes and manually typed local IDs are rejected.
    $onepass_payload = onepass_parse_qr_payload($raw_member_code);
    if ($onepass_payload === null) {
        $posted_query = isset($_POST['onepass_query']) && is_string($_POST['onepass_query']) ? trim($_POST['onepass_query']) : '';
        $posted_sig = isset($_POST['onepass_sig']) && is_string($_POST['onepass_sig']) ? trim($_POST['onepass_sig']) : '';
        $onepass_payload = $posted_query !== '' ? onepass_normalize_qr_payload($posted_query, $posted_sig) : null;
    }
    $onepass_identity_error = $onepass_payload === null
        ? 'OnePass QR lang ang tinatanggap sa attendance. Mag-scan ng OnePass Digital ID QR ng student.'
        : '';
    if ($onepass_payload !== null) {
        $resolved_identity = onepass_resolve_gate_identity($onepass_config, $onepass_payload);
        if ($resolved_identity['outcome'] === 'resolved') {
            $raw_member_code = (string)$resolved_identity['member_code'];
        } elseif ($resolved_identity['outcome'] === 'invalid') {
            $onepass_identity_error = 'Hindi active ang OnePass membership ng QR na ito. Hindi maire-record ang attendance.';
        } elseif ($resolved_identity['outcome'] === 'unmapped') {
            $onepass_identity_error = 'Na-verify ang OnePass QR pero hindi pa ito naka-link sa local member record. Kailangang mag-sign in muna ang student gamit ang OnePass, o i-sync ng officer sa Information Management.';
        } else {
            $onepass_identity_error = 'Hindi ma-verify ang OnePass QR ngayon. Subukang i-scan ulit pagkalipas ng ilang sandali.';
        }
    }
    $member_code = sanitize($onepass_identity_error !== '' ? '' : $raw_member_code);
    if ($onepass_identity_error !== '') {
        $_SESSION['msg_err'] = $onepass_identity_error;
        header("Location: index.php?page=attendance");
        exit();
    }
    $attendance_time = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $date        = $attendance_time->format('Y-m-d');
    $time        = $attendance_time->format('H:i:s');
    $status      = (strtotime($time) > strtotime(ATTENDANCE_LATE_CUTOFF)) ? 'Late' : 'Present';

    $member = store_find_member_by_code($member_code);

    if ($member) {
        $created_attendance = store_create_attendance($member_code, $date, [
            'status' => $status,
            'time_in' => $time,
        ]);
        if ($created_attendance !== null) {
            log_activity("Record Attendance", "Recorded $status for Member: {$member['first_name']} {$member['last_name']} ($member_code) at $time");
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
// OnePass directory sync (management roles): link existing local members
// to their OnePass sub/serial/email from GET /api/members. Officer-triggered
// on demand instead of a cron job, which shared hosting may not provide.
if (isset($_POST['action_onepass_member_sync'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf_token) || !hash_equals($_SESSION['csrf_token'] ?? '', $csrf_token)) {
        $_SESSION['msg_err'] = 'Nag-expire ang form. I-refresh ang page at subukan muli.';
    } else {
        try {
            $sync_counts = onepass_sync_member_directory($onepass_config);
            $sync_message = 'OnePass sync done: fetched ' . $sync_counts['fetched']
                . ', linked ' . $sync_counts['linked']
                . ', updated ' . $sync_counts['updated']
                . ', skipped (not in local members) ' . $sync_counts['skipped']
                . ', errors ' . $sync_counts['errors'] . '.';
            $_SESSION['msg'] = $sync_message;
            log_activity('OnePass Directory Sync', $sync_message);
        } catch (RuntimeException $e) {
            $_SESSION['msg_err'] = $e->getMessage();
            log_activity('OnePass Directory Sync', 'Sync failed: ' . $e->getMessage());
        }
    }
    header('Location: index.php?page=members');
    exit();
}

// --- Template data (Firestore) ---
// The application template is a pure view: every query it used to run
// inline is prepared here and passed in as variables.
if ($page === 'dashboard') {
    // One parallel batch for every independent dashboard read.
    $today_key = date('Y-m-d');
    $chart_start_key = date('Y-m-d', strtotime('-7 days'));
    $dashboard_batch = fb_batch_query([
        'members' => ['members', [], ['created_at', 'DESCENDING'], null],
        'users' => ['users', [], ['created_at', 'DESCENDING'], null],
        'recent_attendance' => ['attendance', [
            ['attendance_date', 'GREATER_THAN_OR_EQUAL', $chart_start_key],
            ['attendance_date', 'LESS_THAN_OR_EQUAL', $today_key],
        ], null, null],
        'events' => ['events', [], ['event_date', 'DESCENDING'], null],
        'pending_regs' => ['event_registrations', [['approval_status', 'EQUAL', 'Pending']], null, null],
        'approved_regs' => ['event_registrations', [['approval_status', 'EQUAL', 'Approved']], null, null],
    ]);
    $members_for_counts = $dashboard_batch['members'];
    $total_members = count($members_for_counts);
    $users_for_counts = $dashboard_batch['users'];
    $total_users = count($users_for_counts);

    // One 8-day attendance fetch feeds both today's cards and the chart.
    $recent_attendance = $dashboard_batch['recent_attendance'];
    $today_present = 0;
    $today_late = 0;
    $today_attendance_records = 0;
    foreach ($recent_attendance as $today_record) {
        if ((string)($today_record['attendance_date'] ?? '') !== $today_key) {
            continue;
        }
        $today_attendance_records++;
        if (($today_record['status'] ?? '') === 'Present') {
            $today_present++;
        } elseif (($today_record['status'] ?? '') === 'Late') {
            $today_late++;
        }
    }
    $dashboard_attendance_points = get_dashboard_attendance_points($total_members, $recent_attendance);

    $all_events = $dashboard_batch['events'];
    $upcoming_event_id_set = [];
    foreach ($all_events as $dashboard_event) {
        if ((string)$dashboard_event['event_date'] >= $today_key) {
            $upcoming_event_id_set[(string)$dashboard_event['id']] = true;
        }
    }
    $upcoming_events = count($upcoming_event_id_set);
    // Grouped by-status fetches (from the batch above) instead of one per event.
    $event_registrations = 0;
    $approved_event_registrations = 0;
    $pending_event_approvals = 0;
    foreach ($dashboard_batch['pending_regs'] as $pending_registration) {
        if (isset($upcoming_event_id_set[(string)($pending_registration['event_id'] ?? '')])) {
            $event_registrations++;
            $pending_event_approvals++;
        }
    }
    foreach ($dashboard_batch['approved_regs'] as $approved_registration) {
        if (isset($upcoming_event_id_set[(string)($approved_registration['event_id'] ?? '')])) {
            $event_registrations++;
            $approved_event_registrations++;
        }
    }
} elseif ($page === 'members') {
    $members = store_list_members();
} elseif ($page === 'events') {
    // One parallel batch instead of per-event count queries.
    $events_batch = fb_batch_query([
        'events' => ['events', [], ['event_date', 'DESCENDING'], null],
        'pending_regs' => ['event_registrations', [['approval_status', 'EQUAL', 'Pending']], null, null],
        'approved_regs' => ['event_registrations', [['approval_status', 'EQUAL', 'Approved']], null, null],
        'all_regs' => ['event_registrations', [], null, null],
    ]);
    $reg_counts = [];
    $pending_counts = [];
    $checked_counts = [];
    foreach ($events_batch['pending_regs'] as $pending_row) {
        $eid = (string)($pending_row['event_id'] ?? '');
        $reg_counts[$eid] = ($reg_counts[$eid] ?? 0) + 1;
        $pending_counts[$eid] = ($pending_counts[$eid] ?? 0) + 1;
    }
    foreach ($events_batch['approved_regs'] as $approved_row) {
        $eid = (string)($approved_row['event_id'] ?? '');
        $reg_counts[$eid] = ($reg_counts[$eid] ?? 0) + 1;
    }
    foreach ($events_batch['all_regs'] as $any_row) {
        if (($any_row['checked_in_at'] ?? null) !== null) {
            $eid = (string)($any_row['event_id'] ?? '');
            $checked_counts[$eid] = ($checked_counts[$eid] ?? 0) + 1;
        }
    }
    $events = [];
    foreach ($events_batch['events'] as $listed_event) {
        $listed_id = (string)$listed_event['id'];
        $listed_event['registration_count'] = $reg_counts[$listed_id] ?? 0;
        $listed_event['pending_count'] = $pending_counts[$listed_id] ?? 0;
        $listed_event['checked_in_count'] = $checked_counts[$listed_id] ?? 0;
        $events[] = $listed_event;
    }
    usort($events, static function ($a, $b) {
        return strcmp((string)$b['event_date'], (string)$a['event_date'])
            ?: strcmp((string)($b['event_time'] ?? ''), (string)($a['event_time'] ?? ''));
    });
} elseif ($page === 'event_attendance') {
    $event_attendance_id = request_event_id($_GET['event_id'] ?? null);
    $selected_event = $event_attendance_id !== '' ? store_find_event($event_attendance_id) : null;
    $event_roster = [];
    $roster_active_count = 0;
    $roster_pending_count = 0;
    if ($selected_event !== null) {
        $roster_batch = fb_batch_query([
            'members' => ['members', [], ['created_at', 'DESCENDING'], null],
            'registrations' => ['event_registrations', [['event_id', 'EQUAL', $event_attendance_id]], null, null],
        ]);
        $members_by_code = [];
        foreach ($roster_batch['members'] as $known_member) {
            $members_by_code[(string)$known_member['member_code']] = $known_member;
        }
        foreach ($roster_batch['registrations'] as $registration_row) {
            $roster_member = $members_by_code[(string)($registration_row['member_id'] ?? '')] ?? null;
            if ($roster_member === null) {
                continue;
            }
            if (in_array($registration_row['approval_status'] ?? '', ['Pending', 'Approved'], true)) {
                $roster_active_count++;
            }
            if (($registration_row['approval_status'] ?? '') === 'Pending') {
                $roster_pending_count++;
            }
            $event_roster[] = [
                'registration_id' => (string)$registration_row['id'],
                'approval_status' => $registration_row['approval_status'] ?? '',
                'member_code' => $roster_member['member_code'],
                'first_name' => $roster_member['first_name'] ?? '',
                'last_name' => $roster_member['last_name'] ?? '',
                'department' => $roster_member['department'] ?? '',
                'registered_at' => $registration_row['registered_at'] ?? '',
                'checked_in_at' => $registration_row['checked_in_at'] ?? null,
            ];
        }
        usort($event_roster, static function ($a, $b) {
            return strcmp((string)$a['last_name'], (string)$b['last_name'])
                ?: strcmp((string)$a['first_name'], (string)$b['first_name']);
        });
    }
} elseif ($page === 'reports') {
    $selected_date = $_GET['filter_date'] ?? date('Y-m-d');

    // One parallel batch for members, the day's attendance, events, and
    // all registrations (report filters are applied in PHP below).
    $reports_batch = fb_batch_query([
        'members' => ['members', [], ['created_at', 'DESCENDING'], null],
        'attendance' => ['attendance', [['attendance_date', 'EQUAL', (string)$selected_date]], null, null],
        'events' => ['events', [], ['event_date', 'DESCENDING'], null],
        'all_regs' => ['event_registrations', [], null, null],
    ]);
    $members_by_code = [];
    foreach ($reports_batch['members'] as $known_member) {
        $members_by_code[(string)$known_member['member_code']] = $known_member;
    }

    $attendance_rows = $reports_batch['attendance'];
    usort($attendance_rows, static fn($a, $b) => strcmp((string)($a['time_in'] ?? ''), (string)($b['time_in'] ?? '')));
    $records = [];
    foreach ($attendance_rows as $attendance_row) {
        $record_member = $members_by_code[(string)($attendance_row['member_id'] ?? '')] ?? null;
        if ($record_member === null) {
            continue;
        }
        $records[] = [
            'id' => (string)$attendance_row['id'],
            'member_code' => $record_member['member_code'],
            'first_name' => $record_member['first_name'] ?? '',
            'last_name' => $record_member['last_name'] ?? '',
            'department' => $record_member['department'] ?? '',
            'status' => $attendance_row['status'] ?? '',
            'time_in' => $attendance_row['time_in'] ?? '',
        ];
    }

    $report_event_id = request_event_id($_GET['event_id'] ?? null);
    $report_approval_status = $_GET['approval_status'] ?? '';
    if (!in_array($report_approval_status, ['Pending', 'Approved', 'Rejected'], true)) {
        $report_approval_status = '';
    }
    $event_date_from = isset($_GET['event_date_from']) && is_string($_GET['event_date_from']) ? $_GET['event_date_from'] : '';
    $event_date_to = isset($_GET['event_date_to']) && is_string($_GET['event_date_to']) ? $_GET['event_date_to'] : '';
    foreach (['event_date_from', 'event_date_to'] as $date_filter_name) {
        $date_filter_value = $date_filter_name === 'event_date_from' ? $event_date_from : $event_date_to;
        if ($date_filter_value !== '') {
            $parsed_filter_date = DateTimeImmutable::createFromFormat('!Y-m-d', $date_filter_value);
            if (!$parsed_filter_date || $parsed_filter_date->format('Y-m-d') !== $date_filter_value) {
                if ($date_filter_name === 'event_date_from') {
                    $event_date_from = '';
                } else {
                    $event_date_to = '';
                }
            }
        }
    }

    $report_events = $reports_batch['events'];
    usort($report_events, static function ($a, $b) {
        return strcmp((string)$b['event_date'], (string)$a['event_date'])
            ?: strcmp((string)$a['title'], (string)$b['title']);
    });

    $events_by_id = [];
    foreach ($report_events as $report_event_row) {
        $events_by_id[(string)$report_event_row['id']] = $report_event_row;
    }
    $event_report_records = [];
    foreach ($reports_batch['all_regs'] as $report_registration) {
        if ($report_event_id !== '' && (string)($report_registration['event_id'] ?? '') !== $report_event_id) {
            continue;
        }
        if ($report_approval_status !== '' && ($report_registration['approval_status'] ?? '') !== $report_approval_status) {
            continue;
        }
        $report_event_row = $events_by_id[(string)($report_registration['event_id'] ?? '')] ?? null;
        if ($report_event_row === null) {
            continue;
        }
        if ($event_date_from !== '' && (string)$report_event_row['event_date'] < $event_date_from) {
            continue;
        }
        if ($event_date_to !== '' && (string)$report_event_row['event_date'] > $event_date_to) {
            continue;
        }
        $report_member = $members_by_code[(string)($report_registration['member_id'] ?? '')] ?? null;
        if ($report_member === null) {
            continue;
        }
        $event_report_records[] = [
            'event_id' => (string)$report_event_row['id'],
            'event_title' => $report_event_row['title'] ?? '',
            'event_date' => $report_event_row['event_date'] ?? '',
            'member_code' => $report_member['member_code'],
            'first_name' => $report_member['first_name'] ?? '',
            'last_name' => $report_member['last_name'] ?? '',
            'department' => $report_member['department'] ?? '',
            'registered_at' => $report_registration['registered_at'] ?? '',
            'approval_status' => $report_registration['approval_status'] ?? '',
            'checked_in_at' => $report_registration['checked_in_at'] ?? null,
        ];
    }
    usort($event_report_records, static function ($a, $b) {
        return strcmp((string)$b['event_date'], (string)$a['event_date'])
            ?: strcmp((string)$a['event_title'], (string)$b['event_title'])
            ?: strcmp((string)$a['last_name'], (string)$b['last_name'])
            ?: strcmp((string)$a['first_name'], (string)$b['first_name']);
    });
} elseif ($page === 'users') {
    $users = store_list_users();
} elseif ($page === 'logs') {
    $logs_batch = fb_batch_query([
        'users' => ['users', [], ['created_at', 'DESCENDING'], null],
        'logs' => ['activity_logs', [], ['created_at', 'DESCENDING'], 50],
    ]);
    $users_by_id = [];
    foreach ($logs_batch['users'] as $log_user) {
        $users_by_id[(string)$log_user['id']] = $log_user['username'] ?? '';
    }
    $logs = [];
    foreach ($logs_batch['logs'] as $log_row) {
        $log_row['username'] = $users_by_id[(string)($log_row['user_id'] ?? '')] ?? null;
        $logs[] = $log_row;
    }
}

require __DIR__ . '/templates/application.php';
