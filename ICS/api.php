<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/dashboard-attendance-data.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

app_send_security_headers();
session_start();

try {
    fb_ping();
} catch (RuntimeException $e) {
    error_log('API Firebase connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('{"error":"Database connection failed."}');
}

require_once __DIR__ . '/onepass-client.php';
$onepass_config = onepass_client_config();

/**
 * Resolve a submitted identifier to a local member_code. Students are
 * OnePass-only: with $require_onepass, only a verified OnePass session
 * (registrations) or a resolved OnePass QR payload (bare serial or verify
 * URL, verified server-side) is accepted — a plain manually submitted
 * Member/Student ID is rejected. Returns the local member_code, or
 * responds with an API error.
 */
function api_resolve_member_code(array $onepass_config, string $submitted, ?string $posted_query, ?string $posted_sig, bool $prefer_verified_identity = false, bool $require_onepass = false): string
{
    // Only public registrations may inherit the browser session's verified
    // OnePass identity. Officer check-ins must always use the scanned code.
    if ($prefer_verified_identity) {
        $verified_student_id = $_SESSION['onepass_student_id'] ?? null;
        if (is_string($verified_student_id) && $verified_student_id !== '') {
            return $verified_student_id;
        }
    }

    $payload = onepass_parse_qr_payload($submitted);
    if ($payload === null && $posted_query !== null && $posted_query !== '') {
        $payload = onepass_normalize_qr_payload($posted_query, (string)$posted_sig);
    }
    if ($payload === null) {
        if ($require_onepass) {
            api_response(422, ['error' => 'OnePass sign-in or a OnePass QR is required.']);
        }
        if ($submitted === '' || mb_strlen($submitted, 'UTF-8') > 50) {
            api_response(422, ['error' => 'A valid member_code is required.']);
        }
        return $submitted;
    }

    $resolved = onepass_resolve_gate_identity($onepass_config, $payload);
    if ($resolved['outcome'] === 'resolved') {
        return (string)$resolved['member_code'];
    }
    if ($resolved['outcome'] === 'invalid') {
        api_response(403, ['error' => 'OnePass membership for this QR is not active.']);
    }
    if ($resolved['outcome'] === 'unmapped') {
        api_response(422, ['error' => 'This OnePass QR is not linked to a local member yet. The student must sign in with OnePass first (or be synced by an officer).']);
    }
    api_response(422, ['error' => 'OnePass verification is unavailable right now. Retry shortly.']);
}

function api_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function api_read_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        api_response(400, ['error' => 'A JSON request body is required.']);
    }

    try {
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        api_response(400, ['error' => 'Request body must be valid JSON.']);
    }

    if (!is_array($data)) {
        api_response(400, ['error' => 'JSON request body must be an object.']);
    }

    return $data;
}

function api_require_csrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        api_response(403, ['error' => 'CSRF token is missing or invalid. Fetch a token from GET ?route=csrf-token.']);
    }
}

function api_require_login(): void
{
    if (empty($_SESSION['user_id'])) {
        api_response(401, ['error' => 'Log in through the web application before using this endpoint.']);
    }

    $user = store_find_user_by_id((string)$_SESSION['user_id']);
    if ($user === null) {
        $_SESSION = [];
        session_destroy();
        api_response(401, ['error' => 'Your account is no longer available. Log in again.']);
    }

    $_SESSION['username'] = $user['username'];
    $_SESSION['role'] = $user['role'];
    if (
        $user['role'] === 'Super Admin'
        && (string)($_SESSION['super_admin_verified_user_id'] ?? '') !== (string)$_SESSION['user_id']
    ) {
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role']);
        api_response(401, ['error' => 'Complete the two-password Super Admin login before using this endpoint.']);
    }
}

function api_require_admin(): void
{
    api_require_login();
    if (!in_array($_SESSION['role'] ?? '', ['Committees', 'President', 'Vice President', 'Super Admin'], true)) {
        api_response(403, ['error' => 'Staff accounts are read-only.']);
    }
}

function api_log_activity(string $action, string $details): void
{
    store_log_activity(
        is_string($_SESSION['user_id'] ?? null) ? $_SESSION['user_id'] : null,
        $action,
        $details
    );
}

/** Validate a Firestore event document id from the route; returns it unchanged. */
function api_event_id(string $value): string
{
    if (preg_match('/\A[A-Za-z0-9_-]+\z/', $value) !== 1) {
        api_response(400, ['error' => 'Event ID is invalid.']);
    }
    return $value;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$route = trim((string)($_GET['route'] ?? $_SERVER['PATH_INFO'] ?? ''), '/');
$segments = $route === '' ? [] : explode('/', $route);

try {
    if ($method === 'GET' && $segments === ['csrf-token']) {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        api_response(200, ['csrf_token' => $_SESSION['csrf_token']]);
    }

    if ($method === 'GET' && $segments === ['dashboard-attendance']) {
        api_require_login();
        $totalMembers = count(store_list_members());
        api_response(200, [
            'points' => get_dashboard_attendance_points($totalMembers),
        ]);
    }

    if ($method === 'GET' && $segments === ['members']) {
        api_require_login();
        $members = array_map(static function (array $member): array {
            return [
                'id' => (string)$member['id'],
                'member_code' => $member['member_code'] ?? (string)$member['id'],
                'first_name' => $member['first_name'] ?? '',
                'last_name' => $member['last_name'] ?? '',
                'department' => $member['department'] ?? '',
                'year_level' => isset($member['year_level']) && $member['year_level'] !== null ? (int)$member['year_level'] : null,
                'section' => $member['section'] ?? null,
                'created_at' => $member['created_at'] ?? null,
            ];
        }, store_list_members());
        api_response(200, ['members' => $members]);
    }

    if ($method === 'GET' && $segments === ['events']) {
        // One parallel batch: events + grouped pending/approved counts.
        $events_batch = fb_batch_query([
            'events' => ['events', [], ['event_date', 'DESCENDING'], null],
            'pending_regs' => ['event_registrations', [['approval_status', 'EQUAL', 'Pending']], null, null],
            'approved_regs' => ['event_registrations', [['approval_status', 'EQUAL', 'Approved']], null, null],
        ]);
        $registration_counts = [];
        foreach ($events_batch['pending_regs'] as $pending_row) {
            $eid = (string)($pending_row['event_id'] ?? '');
            $registration_counts[$eid] = ($registration_counts[$eid] ?? 0) + 1;
        }
        foreach ($events_batch['approved_regs'] as $approved_row) {
            $eid = (string)($approved_row['event_id'] ?? '');
            $registration_counts[$eid] = ($registration_counts[$eid] ?? 0) + 1;
        }
        $events = [];
        foreach ($events_batch['events'] as $event) {
            if (empty($event['registration_open']) || (string)$event['event_date'] < date('Y-m-d')) {
                continue;
            }
            $registration_count = $registration_counts[(string)$event['id']] ?? 0;
            if ($registration_count >= (int)$event['slot_limit']) {
                continue;
            }
            $events[] = [
                'id' => (string)$event['id'],
                'title' => $event['title'] ?? '',
                'description' => $event['description'] ?? null,
                'image_path' => $event['image_path'] ?? null,
                'event_date' => $event['event_date'] ?? '',
                'event_time' => $event['event_time'] ?? null,
                'location' => $event['location'] ?? '',
                'slot_limit' => (int)$event['slot_limit'],
                'registration_count' => $registration_count,
                'available_slots' => max(0, (int)$event['slot_limit'] - $registration_count),
            ];
        }
        usort($events, static function ($a, $b) {
            return strcmp((string)$a['event_date'], (string)$b['event_date'])
                ?: strcmp((string)($a['event_time'] ?? ''), (string)($b['event_time'] ?? ''))
                ?: strcmp((string)$a['id'], (string)$b['id']);
        });
        api_response(200, ['events' => $events]);
    }

    if ($method === 'POST' && $segments === ['events']) {
        api_require_admin();
        api_require_csrf();
        $data = api_read_json();

        $title = trim((string)($data['title'] ?? ''));
        $description = trim((string)($data['description'] ?? ''));
        $eventDate = (string)($data['event_date'] ?? '');
        $eventTime = (string)($data['event_time'] ?? '');
        $location = trim((string)($data['location'] ?? ''));
        $slotLimit = filter_var($data['slot_limit'] ?? null, FILTER_VALIDATE_INT);
        $date = DateTime::createFromFormat('!Y-m-d', $eventDate);

        if (
            $title === '' || mb_strlen($title, 'UTF-8') > 150
            || $location === '' || mb_strlen($location, 'UTF-8') > 150
            || !$date || $date->format('Y-m-d') !== $eventDate
            || $eventDate < date('Y-m-d')
            || ($eventTime !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $eventTime))
            || $slotLimit === false || $slotLimit < 1
            || mb_strlen($description, 'UTF-8') > 65535
        ) {
            api_response(422, ['error' => 'Provide a title, valid event date, location, and positive slot limit.']);
        }

        $created_event = store_create_event([
            'title' => $title,
            'description' => $description !== '' ? $description : null,
            'event_date' => $eventDate,
            'event_time' => $eventTime !== '' ? $eventTime : null,
            'location' => $location,
            'slot_limit' => $slotLimit,
            'created_by' => $_SESSION['user_id'],
        ]);
        api_log_activity('Create Event (API)', "Created event: $title");
        api_response(201, ['message' => 'Event created.', 'event_id' => (string)$created_event['id']]);
    }

    if (count($segments) === 3 && $segments[0] === 'events' && $segments[2] === 'registrations') {
        $eventId = api_event_id($segments[1]);

        if ($method === 'POST') {
            if (($_SESSION['role'] ?? '') === 'Staff') {
                api_response(403, ['error' => 'Staff accounts are read-only.']);
            }
            api_require_csrf();
            $data = api_read_json();
            $memberCode = api_resolve_member_code(
                $onepass_config,
                trim((string)($data['member_code'] ?? '')),
                isset($data['onepass_query']) && is_string($data['onepass_query']) ? trim($data['onepass_query']) : null,
                isset($data['onepass_sig']) && is_string($data['onepass_sig']) ? trim($data['onepass_sig']) : null,
                true,
                true
            );

            $event = store_find_event($eventId);
            if ($event === null || empty($event['registration_open']) || (string)$event['event_date'] < date('Y-m-d')) {
                api_response(404, ['error' => 'Event not found or registration is closed.']);
            }

            $member = store_find_member_by_code($memberCode);
            if ($member === null) {
                api_response(404, ['error' => 'Member ID was not found.']);
            }

            $existingRegistration = store_find_registration($eventId, $memberCode);
            if ($existingRegistration !== null && ($existingRegistration['approval_status'] ?? '') !== 'Rejected') {
                api_response(409, ['error' => 'Member is already registered for this event.']);
            }

            if (store_count_registrations($eventId, ['Pending', 'Approved']) >= (int)$event['slot_limit']) {
                api_response(409, ['error' => 'Event has no available slots.']);
            }

            if ($existingRegistration !== null) {
                store_update_registration((string)$existingRegistration['id'], [
                    'approval_status' => 'Pending',
                    'registered_at' => store_now(),
                    'checked_in_at' => null,
                ]);
                $registrationId = (string)$existingRegistration['id'];
            } else {
                $createdRegistration = store_create_registration($eventId, $memberCode);
                if ($createdRegistration === null) {
                    api_response(409, ['error' => 'Member is already registered for this event.']);
                }
                $registrationId = (string)$createdRegistration['id'];
            }
            api_response(201, [
                'message' => 'Registration request submitted and pending officer approval.',
                'registration_id' => $registrationId,
                'approval_status' => 'Pending',
            ]);
        }

        if ($method === 'GET') {
            api_require_login();
            if (store_find_event($eventId) === null) {
                api_response(404, ['error' => 'Event not found.']);
            }

            $roster_batch = fb_batch_query([
                'members' => ['members', [], ['created_at', 'DESCENDING'], null],
                'registrations' => ['event_registrations', [['event_id', 'EQUAL', $eventId]], null, null],
            ]);
            $members_by_code = [];
            foreach ($roster_batch['members'] as $known_member) {
                $members_by_code[(string)$known_member['member_code']] = $known_member;
            }
            $registrations = [];
            foreach ($roster_batch['registrations'] as $registration_row) {
                $registration_member = $members_by_code[(string)($registration_row['member_id'] ?? '')] ?? null;
                if ($registration_member === null) {
                    continue;
                }
                $registrations[] = [
                    'registration_id' => (string)$registration_row['id'],
                    'member_code' => $registration_member['member_code'],
                    'first_name' => $registration_member['first_name'] ?? '',
                    'last_name' => $registration_member['last_name'] ?? '',
                    'department' => $registration_member['department'] ?? '',
                    'registered_at' => $registration_row['registered_at'] ?? null,
                    'approval_status' => $registration_row['approval_status'] ?? '',
                    'checked_in_at' => $registration_row['checked_in_at'] ?? null,
                ];
            }
            usort($registrations, static function ($a, $b) {
                return strcmp((string)$a['last_name'], (string)$b['last_name'])
                    ?: strcmp((string)$a['first_name'], (string)$b['first_name']);
            });
            api_response(200, ['event_id' => $eventId, 'registrations' => $registrations]);
        }
    }

    if ($method === 'POST' && count($segments) === 3 && $segments[0] === 'events' && $segments[2] === 'check-ins') {
        api_require_admin();
        api_require_csrf();
        $eventId = api_event_id($segments[1]);
        $data = api_read_json();
        $memberCode = api_resolve_member_code(
            $onepass_config,
            trim((string)($data['member_code'] ?? '')),
            isset($data['onepass_query']) && is_string($data['onepass_query']) ? trim($data['onepass_query']) : null,
            isset($data['onepass_sig']) && is_string($data['onepass_sig']) ? trim($data['onepass_sig']) : null,
            false,
            true
        );

        $registration = store_find_registration($eventId, $memberCode);
        if ($registration === null) {
            api_response(404, ['error' => 'Member is not registered for this event.']);
        }
        if (($registration['checked_in_at'] ?? null) !== null) {
            api_response(409, ['error' => 'Member is already checked in.']);
        }
        if (($registration['approval_status'] ?? '') !== 'Approved') {
            api_response(403, [
                'error' => ($registration['approval_status'] ?? '') === 'Pending'
                    ? 'Registration is pending authorized officer approval.'
                    : 'Registration was rejected.',
            ]);
        }

        $member = store_find_member_by_code($memberCode);
        store_update_registration((string)$registration['id'], [
            'checked_in_at' => date('Y-m-d H:i:s'),
        ]);
        api_log_activity('Event Check-in (API)', "Checked in member $memberCode for event ID: $eventId");
        api_response(200, [
            'message' => 'Member checked in.',
            'member' => $member !== null ? trim(($member['first_name'] ?? '') . ' ' . ($member['last_name'] ?? '')) : $memberCode,
        ]);
    }

    if ($method !== 'GET' && $method !== 'POST') {
        header('Allow: GET, POST');
        api_response(405, ['error' => 'Method not allowed.']);
    }

    api_response(404, ['error' => 'API route not found.']);
} catch (Throwable $e) {
    error_log('API request failed: ' . $e->getMessage());
    api_response(500, ['error' => 'The API request could not be completed.']);
}
