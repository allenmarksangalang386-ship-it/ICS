<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/dashboard-attendance-data.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$requestHost = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
$configFile = __DIR__ . '/config.php';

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
    error_log('API database configuration is missing.');
    http_response_code(500);
    exit('{"error":"Application configuration is missing."}');
}

if (
    !is_array($dbConfig)
    || empty($dbConfig['host'])
    || empty($dbConfig['database'])
    || empty($dbConfig['username'])
    || !array_key_exists('password', $dbConfig)
) {
    error_log('API database configuration is incomplete.');
    http_response_code(500);
    exit('{"error":"Application configuration is incomplete."}');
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
    error_log('API database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('{"error":"Database connection failed."}');
}

session_start();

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

function api_require_login(PDO $pdo): void
{
    if (empty($_SESSION['user_id'])) {
        api_response(401, ['error' => 'Log in through the web application before using this endpoint.']);
    }

    $stmt = $pdo->prepare('SELECT username, role FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user) {
        $_SESSION = [];
        session_destroy();
        api_response(401, ['error' => 'Your account is no longer available. Log in again.']);
    }

    $_SESSION['username'] = $user['username'];
    $_SESSION['role'] = $user['role'];
    if (
        $user['role'] === 'Super Admin'
        && (int)($_SESSION['super_admin_verified_user_id'] ?? 0) !== (int)$_SESSION['user_id']
    ) {
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role']);
        api_response(401, ['error' => 'Complete the two-password Super Admin login before using this endpoint.']);
    }
}

function api_require_admin(PDO $pdo): void
{
    api_require_login($pdo);
    if (!in_array($_SESSION['role'] ?? '', ['Committees', 'President', 'Vice President', 'Super Admin'], true)) {
        api_response(403, ['error' => 'Staff accounts are read-only.']);
    }
}

function api_log_activity(PDO $pdo, string $action, string $details): void
{
    $stmt = $pdo->prepare('INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)');
    $stmt->execute([$_SESSION['user_id'] ?? null, $action, $details]);
}

function api_event_id(string $value): int
{
    if (!ctype_digit($value) || (int)$value < 1) {
        api_response(400, ['error' => 'Event ID must be a positive integer.']);
    }
    return (int)$value;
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
        api_require_login($pdo);
        $totalMembers = (int)$pdo->query('SELECT COUNT(*) FROM members')->fetchColumn();
        api_response(200, [
            'points' => get_dashboard_attendance_points($pdo, $totalMembers),
        ]);
    }

    if ($method === 'GET' && $segments === ['members']) {
        api_require_login($pdo);
        $stmt = $pdo->query("
            SELECT id, member_code, first_name, last_name, department, year_level, section, created_at
            FROM members
            ORDER BY id DESC
        ");
        $members = array_map(static function (array $member): array {
            $member['id'] = (int)$member['id'];
            if ($member['year_level'] !== null) {
                $member['year_level'] = (int)$member['year_level'];
            }
            return $member;
        }, $stmt->fetchAll());
        api_response(200, ['members' => $members]);
    }

    if ($method === 'GET' && $segments === ['events']) {
        $stmt = $pdo->prepare("
            SELECT e.id, e.title, e.description, e.image_path, e.event_date, e.event_time, e.location, e.slot_limit,
                   (SELECT COUNT(*) FROM event_registrations er WHERE er.event_id = e.id AND er.approval_status IN ('Pending', 'Approved')) AS registration_count
            FROM events e
            WHERE e.registration_open = 1 AND e.event_date >= ?
            ORDER BY e.event_date, e.event_time, e.id
        ");
        $stmt->execute([date('Y-m-d')]);
        $events = array_values(array_filter($stmt->fetchAll(), static function (array $event): bool {
            return (int)$event['registration_count'] < (int)$event['slot_limit'];
        }));
        $events = array_map(static function (array $event): array {
            $event['id'] = (int)$event['id'];
            $event['slot_limit'] = (int)$event['slot_limit'];
            $event['registration_count'] = (int)$event['registration_count'];
            $event['available_slots'] = max(0, $event['slot_limit'] - $event['registration_count']);
            return $event;
        }, $events);
        api_response(200, ['events' => $events]);
    }

    if ($method === 'POST' && $segments === ['events']) {
        api_require_admin($pdo);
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
            || ($eventTime !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $eventTime))
            || $slotLimit === false || $slotLimit < 1
            || mb_strlen($description, 'UTF-8') > 65535
        ) {
            api_response(422, ['error' => 'Provide a title, valid event date, location, and positive slot limit.']);
        }

        $stmt = $pdo->prepare("
            INSERT INTO events (title, description, event_date, event_time, location, slot_limit, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $title,
            $description !== '' ? $description : null,
            $eventDate,
            $eventTime !== '' ? $eventTime : null,
            $location,
            $slotLimit,
            $_SESSION['user_id'],
        ]);
        $eventId = (int)$pdo->lastInsertId();
        api_log_activity($pdo, 'Create Event (API)', "Created event: $title");
        api_response(201, ['message' => 'Event created.', 'event_id' => $eventId]);
    }

    if (count($segments) === 3 && $segments[0] === 'events' && $segments[2] === 'registrations') {
        $eventId = api_event_id($segments[1]);

        if ($method === 'POST') {
            if (($_SESSION['role'] ?? '') === 'Staff') {
                api_response(403, ['error' => 'Staff accounts are read-only.']);
            }
            api_require_csrf();
            $data = api_read_json();
            $memberCode = trim((string)($data['member_code'] ?? ''));

            if ($memberCode === '' || mb_strlen($memberCode, 'UTF-8') > 50) {
                api_response(422, ['error' => 'A valid member_code is required.']);
            }

            $pdo->beginTransaction();
            $eventStmt = $pdo->prepare('SELECT id, title, event_date, registration_open, slot_limit FROM events WHERE id = ? FOR UPDATE');
            $eventStmt->execute([$eventId]);
            $event = $eventStmt->fetch();
            if (!$event || !(int)$event['registration_open'] || $event['event_date'] < date('Y-m-d')) {
                $pdo->rollBack();
                api_response(404, ['error' => 'Event not found or registration is closed.']);
            }

            $memberStmt = $pdo->prepare('SELECT id FROM members WHERE member_code = ?');
            $memberStmt->execute([$memberCode]);
            $member = $memberStmt->fetch();
            if (!$member) {
                $pdo->rollBack();
                api_response(404, ['error' => 'Member ID was not found.']);
            }

            $existingStmt = $pdo->prepare('SELECT id, approval_status FROM event_registrations WHERE event_id = ? AND member_id = ?');
            $existingStmt->execute([$eventId, $member['id']]);
            $existingRegistration = $existingStmt->fetch();
            if ($existingRegistration && $existingRegistration['approval_status'] !== 'Rejected') {
                $pdo->rollBack();
                api_response(409, ['error' => 'Member is already registered for this event.']);
            }

            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM event_registrations WHERE event_id = ? AND approval_status IN ('Pending', 'Approved')");
            $countStmt->execute([$eventId]);
            if ((int)$countStmt->fetchColumn() >= (int)$event['slot_limit']) {
                $pdo->rollBack();
                api_response(409, ['error' => 'Event has no available slots.']);
            }

            if ($existingRegistration) {
                $insertStmt = $pdo->prepare("
                    UPDATE event_registrations
                    SET approval_status = 'Pending', registered_at = CURRENT_TIMESTAMP, checked_in_at = NULL
                    WHERE id = ? AND approval_status = 'Rejected'
                ");
                $insertStmt->execute([$existingRegistration['id']]);
                $registrationId = (int)$existingRegistration['id'];
            } else {
                $insertStmt = $pdo->prepare('INSERT INTO event_registrations (event_id, member_id) VALUES (?, ?)');
                $insertStmt->execute([$eventId, $member['id']]);
                $registrationId = (int)$pdo->lastInsertId();
            }
            $pdo->commit();
            api_response(201, [
                'message' => 'Registration request submitted and pending officer approval.',
                'registration_id' => $registrationId,
                'approval_status' => 'Pending',
            ]);
        }

        if ($method === 'GET') {
            api_require_login($pdo);
            $eventCheck = $pdo->prepare('SELECT id FROM events WHERE id = ?');
            $eventCheck->execute([$eventId]);
            if (!$eventCheck->fetch()) {
                api_response(404, ['error' => 'Event not found.']);
            }

            $stmt = $pdo->prepare("
                SELECT er.id AS registration_id, m.member_code, m.first_name, m.last_name, m.department,
                       er.registered_at, er.approval_status, er.checked_in_at
                FROM event_registrations er
                JOIN members m ON m.id = er.member_id
                WHERE er.event_id = ?
                ORDER BY m.last_name, m.first_name
            ");
            $stmt->execute([$eventId]);
            api_response(200, ['event_id' => $eventId, 'registrations' => $stmt->fetchAll()]);
        }
    }

    if ($method === 'POST' && count($segments) === 3 && $segments[0] === 'events' && $segments[2] === 'check-ins') {
        api_require_admin($pdo);
        api_require_csrf();
        $eventId = api_event_id($segments[1]);
        $data = api_read_json();
        $memberCode = trim((string)($data['member_code'] ?? ''));

        if ($memberCode === '' || mb_strlen($memberCode, 'UTF-8') > 50) {
            api_response(422, ['error' => 'A valid member_code is required.']);
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("
            SELECT er.id, er.checked_in_at, er.approval_status, m.first_name, m.last_name
            FROM event_registrations er
            JOIN members m ON m.id = er.member_id
            WHERE er.event_id = ? AND m.member_code = ?
            FOR UPDATE
        ");
        $stmt->execute([$eventId, $memberCode]);
        $registration = $stmt->fetch();
        if (!$registration) {
            $pdo->rollBack();
            api_response(404, ['error' => 'Member is not registered for this event.']);
        }
        if ($registration['checked_in_at'] !== null) {
            $pdo->rollBack();
            api_response(409, ['error' => 'Member is already checked in.']);
        }
        if ($registration['approval_status'] !== 'Approved') {
            $pdo->rollBack();
            api_response(403, [
                'error' => $registration['approval_status'] === 'Pending'
                    ? 'Registration is pending authorized officer approval.'
                    : 'Registration was rejected.',
            ]);
        }

        $updateStmt = $pdo->prepare('UPDATE event_registrations SET checked_in_at = NOW() WHERE id = ? AND checked_in_at IS NULL');
        $updateStmt->execute([$registration['id']]);
        api_log_activity($pdo, 'Event Check-in (API)', "Checked in member $memberCode for event ID: $eventId");
        $pdo->commit();
        api_response(200, [
            'message' => 'Member checked in.',
            'member' => trim($registration['first_name'] . ' ' . $registration['last_name']),
        ]);
    }

    if ($method !== 'GET' && $method !== 'POST') {
        header('Allow: GET, POST');
        api_response(405, ['error' => 'Method not allowed.']);
    }

    api_response(404, ['error' => 'API route not found.']);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('API request failed: ' . $e->getMessage());
    api_response(500, ['error' => 'The API request could not be completed.']);
}
