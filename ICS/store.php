<?php
declare(strict_types=1);

/*
 * Domain store: the only Firestore-aware application data layer.
 *
 * Collections (document ids in parentheses):
 *   users               (auto)   username, password (hash), full_name, role,
 *                                super_admin_password_hash, super_admin_failed_attempts,
 *                                super_admin_locked_until, created_at
 *   members             (member_code) first_name, last_name, department,
 *                                year_level, section, created_at,
 *                                onepass_sub, onepass_member_number, onepass_email
 *   events              (auto)   title, description, image_path (Storage URL),
 *                                event_date, event_time, location, slot_limit,
 *                                registration_open, created_by, created_at
 *   event_registrations ("{eventId}__{memberCode}") event_id, member_id (=member_code),
 *                                approval_status, registered_at, checked_in_at
 *   attendance          ("{memberCode}__{date}") member_id, attendance_date,
 *                                status, time_in, created_at
 *   activity_logs       (auto)   user_id, action, details, created_at
 *
 * Dates/timestamps are stored as 'Y-m-d H:i:s' (Asia/Manila) strings,
 * exactly like the previous MySQL schema, so display code and string
 * comparisons keep working unchanged. Deterministic ids make member,
 * registration, and attendance uniqueness structural (create fails with
 * ALREADY_EXISTS on duplicates) instead of relying on unique indexes.
 */

require_once __DIR__ . '/firestore-client.php';

function store_now(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * Session cookie hardening + baseline security headers. Must be called
 * BEFORE session_start(). Secure is set whenever the request is HTTPS
 * (production); plain-HTTP localhost dev stays cookie-compatible with
 * non-browser clients. SameSite=Lax still allows the top-level
 * cross-site GET redirect back from OnePass.
 */
function app_send_security_headers(): void
{
    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $secure = $is_https;

    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=()');
}

/* ------------------------------- Users ------------------------------- */

function store_find_user_by_username(string $username): ?array
{
    return fb_find_by('users', 'username', $username);
}

function store_find_user_by_id(string $id): ?array
{
    return $id !== '' ? fb_find('users', $id) : null;
}

function store_create_user(array $fields): array
{
    $fields += [
        'super_admin_password_hash' => null,
        'super_admin_failed_attempts' => 0,
        'super_admin_locked_until' => null,
        'created_at' => store_now(),
    ];
    return fb_create_or_throw('users', null, $fields);
}

function store_update_user(string $id, array $fields): void
{
    fb_update_or_throw('users', $id, $fields);
}

function store_delete_user(string $id): void
{
    fb_delete_or_throw('users', $id);
}

/** All users, newest first (matches the old ORDER BY id DESC listing). */
function store_list_users(): array
{
    return fb_query('users', [], ['created_at', 'DESCENDING']);
}

/* ------------------------------ Members ------------------------------ */

function store_find_member_by_code(string $member_code): ?array
{
    return $member_code !== '' ? fb_find('members', $member_code) : null;
}

function store_find_member_by_serial(string $serial): ?array
{
    return $serial !== '' ? fb_find_by('members', 'onepass_member_number', $serial) : null;
}

function store_find_member_by_sub(string $sub): ?array
{
    return $sub !== '' ? fb_find_by('members', 'onepass_sub', $sub) : null;
}

/**
 * Create the member (id = member_code) or merge-update the given fields.
 * Used by OnePass auto-sync: present claims overwrite, absent ones leave
 * existing values untouched (callers only pass present claims).
 */
function store_upsert_member(string $member_code, array $fields): array
{
    $existing = store_find_member_by_code($member_code);
    if ($existing === null) {
        $fields += [
            'member_code' => $member_code,
            'first_name' => 'OnePass',
            'last_name' => 'Member',
            'department' => 'Not specified',
            'year_level' => null,
            'section' => null,
            'created_at' => store_now(),
            'onepass_sub' => null,
            'onepass_member_number' => null,
            'onepass_email' => null,
        ];
        $result = fb_create_document('members', $member_code, $fields);
        if (fb_result_already_exists($result)) {
            // Concurrent first sign-in won the race; merge into theirs.
            fb_update_or_throw('members', $member_code, $fields);
            return store_find_member_by_code($member_code) ?? $fields + ['id' => $member_code];
        }
        if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
            throw new RuntimeException('The member record could not be saved.');
        }
        return fb_decode_document($result['body']);
    }
    fb_update_or_throw('members', $member_code, $fields);
    return store_find_member_by_code($member_code) ?? $existing;
}

/** Merge-update OnePass link fields on an existing member. */
function store_link_member(string $member_code, array $link_fields): void
{
    if ($link_fields !== []) {
        fb_update_or_throw('members', $member_code, $link_fields);
    }
}

/** Delete a member plus their registrations and attendance (old FK cascade). */
function store_delete_member_cascade(string $member_code): void
{
    foreach (fb_query('event_registrations', [['member_id', 'EQUAL', $member_code]]) as $registration) {
        fb_delete_or_throw('event_registrations', (string)$registration['id']);
    }
    foreach (fb_query('attendance', [['member_id', 'EQUAL', $member_code]]) as $record) {
        fb_delete_or_throw('attendance', (string)$record['id']);
    }
    fb_delete_or_throw('members', $member_code);
}

function store_list_members(): array
{
    return fb_query('members', [], ['created_at', 'DESCENDING']);
}

/* ------------------------------- Events ------------------------------ */

function store_create_event(array $fields): array
{
    $fields += [
        'description' => null,
        'image_path' => '',
        'event_time' => null,
        'registration_open' => true,
        'created_by' => null,
        'created_at' => store_now(),
    ];
    return fb_create_or_throw('events', null, $fields);
}

function store_find_event(string $id): ?array
{
    return $id !== '' ? fb_find('events', $id) : null;
}

function store_update_event(string $id, array $fields): void
{
    fb_update_or_throw('events', $id, $fields);
}

function store_list_events(): array
{
    return fb_query('events', [], ['event_date', 'DESCENDING']);
}

/** Delete an event, its registrations, and its storage image. */
function store_delete_event_cascade(string $id): void
{
    $event = store_find_event($id);
    foreach (store_list_registrations_by_event($id) as $registration) {
        fb_delete_or_throw('event_registrations', (string)$registration['id']);
    }
    if ($event !== null) {
        fb_storage_delete_by_url(is_string($event['image_path'] ?? null) ? $event['image_path'] : null);
    }
    fb_delete_or_throw('events', $id);
}

/* --------------------------- Registrations --------------------------- */

function store_registration_id(string $event_id, string $member_code): string
{
    return $event_id . '__' . $member_code;
}

function store_find_registration(string $event_id, string $member_code): ?array
{
    return fb_find('event_registrations', store_registration_id($event_id, $member_code));
}

function store_find_registration_by_id(string $registration_id): ?array
{
    return $registration_id !== '' ? fb_find('event_registrations', $registration_id) : null;
}

/**
 * Create a registration with a deterministic id.
 * Returns the decoded document, or null when the member already has one
 * for this event (ALREADY_EXISTS).
 */
function store_create_registration(string $event_id, string $member_code, array $fields = []): ?array
{
    $fields += [
        'event_id' => $event_id,
        'member_id' => $member_code,
        'approval_status' => 'Pending',
        'registered_at' => store_now(),
        'checked_in_at' => null,
    ];
    $result = fb_create_document(
        'event_registrations',
        store_registration_id($event_id, $member_code),
        $fields
    );
    if (fb_result_already_exists($result)) {
        return null;
    }
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        throw new RuntimeException('The registration could not be saved.');
    }
    return fb_decode_document($result['body']);
}

function store_update_registration(string $registration_id, array $fields): void
{
    fb_update_or_throw('event_registrations', $registration_id, $fields);
}

function store_delete_registration(string $registration_id): void
{
    fb_delete_or_throw('event_registrations', $registration_id);
}

/** Registrations for one event (unsorted; callers sort/join as needed). */
function store_list_registrations_by_event(string $event_id): array
{
    return fb_query('event_registrations', [['event_id', 'EQUAL', $event_id]]);
}

/** All registrations whose event is in the given id set, optionally filtered by status. */
function store_list_registrations_by_events(array $event_ids, ?string $approval_status = null): array
{
    $out = [];
    foreach ($event_ids as $event_id) {
        $filters = [['event_id', 'EQUAL', (string)$event_id]];
        if ($approval_status !== null) {
            $filters[] = ['approval_status', 'EQUAL', $approval_status];
        }
        $out = array_merge($out, fb_query('event_registrations', $filters));
    }
    return $out;
}

/** All registrations with one status (or all when null), for grouped counting. */
function store_list_registrations_by_status(?string $status): array
{
    return $status === null
        ? fb_query('event_registrations')
        : fb_query('event_registrations', [['approval_status', 'EQUAL', $status]]);
}

/** Count registrations for an event in the given statuses. */
function store_count_registrations(string $event_id, array $statuses): int
{
    $count = 0;
    foreach ($statuses as $status) {
        $count += count(fb_query(
            'event_registrations',
            [['event_id', 'EQUAL', $event_id], ['approval_status', 'EQUAL', $status]],
            null,
            null
        ));
    }
    return $count;
}

/** Checked-in count for one event. */
function store_count_event_checkins(string $event_id): int
{
    $count = 0;
    foreach (store_list_registrations_by_event($event_id) as $registration) {
        if (($registration['checked_in_at'] ?? null) !== null) {
            $count++;
        }
    }
    return $count;
}

/* ----------------------------- Attendance ---------------------------- */

function store_attendance_id(string $member_code, string $date): string
{
    return $member_code . '__' . $date;
}

function store_find_attendance(string $member_code, string $date): ?array
{
    return fb_find('attendance', store_attendance_id($member_code, $date));
}

/**
 * Create today's attendance row. Returns the document, or null when the
 * member already has one for that date (ALREADY_EXISTS).
 */
function store_create_attendance(string $member_code, string $date, array $fields): ?array
{
    $fields += [
        'member_id' => $member_code,
        'attendance_date' => $date,
        'created_at' => store_now(),
    ];
    $result = fb_create_document('attendance', store_attendance_id($member_code, $date), $fields);
    if (fb_result_already_exists($result)) {
        return null;
    }
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        throw new RuntimeException('The attendance record could not be saved.');
    }
    return fb_decode_document($result['body']);
}

function store_delete_attendance(string $attendance_id): void
{
    fb_delete_or_throw('attendance', $attendance_id);
}

/** Attendance rows for one date, earliest time first.
 *  No server-side orderBy: filtering on attendance_date while ordering
 *  by time_in would require a composite index; sorting here is free. */
function store_list_attendance_by_date(string $date): array
{
    $rows = fb_query('attendance', [['attendance_date', 'EQUAL', $date]]);
    usort($rows, static fn($a, $b) => strcmp((string)($a['time_in'] ?? ''), (string)($b['time_in'] ?? '')));
    return $rows;
}

/** Attendance rows with attendance_date between two 'Y-m-d' dates (inclusive). */
function store_list_attendance_between(string $from, string $to): array
{
    return fb_query(
        'attendance',
        [['attendance_date', 'GREATER_THAN_OR_EQUAL', $from], ['attendance_date', 'LESS_THAN_OR_EQUAL', $to]]
    );
}

/* ----------------------------- Activity logs ----------------------------- */

function store_log_activity(?string $user_id, string $action, string $details): void
{
    fb_create_or_throw('activity_logs', null, [
        'user_id' => $user_id,
        'action' => $action,
        'details' => $details,
        'created_at' => store_now(),
    ]);
}

/** Latest $limit logs, newest first (old LIMIT 50 listing). */
function store_list_logs(int $limit = 50): array
{
    return fb_query('activity_logs', [], ['created_at', 'DESCENDING'], $limit);
}
