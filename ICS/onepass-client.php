<?php
declare(strict_types=1);

/*
 * Native OnePass integration client (server-side, no browser SDK required).
 *
 * Implements the surfaces documented in the OnePass Developer Portal docs
 * (OAuth 2.0 Integration Guide, API Reference, Scope Catalog):
 *  - Authorization Code flow: /oauth/authorize -> /oauth/token -> /oauth/userinfo
 *  - Token lifecycle: refresh (60-minute access tokens) and revocation
 *  - Verification Level 1 (public, zero PII):  POST /api/v1/verify
 *  - Verification Level 2 (organizer):         POST /api/v1/verify/organizer
 *  - Member directory sync (developer token):  GET  /api/members
 *  - Notifications (service token):            POST /api/v1/notifications/send
 *  - Trust badge:                              GET  /badges/{client_id}.svg
 *
 * Trust model: confidential-client server-to-server calls over TLS with the
 * client secret / bearer tokens. The published JWKS contains no usable key
 * material for the HS256 id_token (oct key without `k`), so identity claims
 * are taken from the authenticated /oauth/userinfo response on the token
 * exchange, never from an unverified id_token.
 *
 * Every feature fails safe: when a credential is not configured, or OnePass
 * is unreachable, callers fall back to the existing local member records and
 * manual Member/Student ID entry. Nothing here grants local officer access.
 */

require_once __DIR__ . '/store.php';

/**
 * Load key/value pairs from a .env file (without external dependencies).
 * Checks the project root (.env one level above ICS/) first, then __DIR__/.env.
 */
function onepass_load_env(?string $env_file = null): array
{
    $candidates = $env_file !== null
        ? [$env_file]
        : [dirname(__DIR__) . '/.env', __DIR__ . '/.env'];

    $vars = [];
    foreach ($candidates as $path) {
        if (!is_string($path) || $path === '' || !is_file($path) || !is_readable($path)) {
            continue;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            continue;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = trim(substr($trimmed, 7));
            }
            $eq_pos = strpos($trimmed, '=');
            if ($eq_pos === false || $eq_pos === 0) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eq_pos));
            $value = trim(substr($trimmed, $eq_pos + 1));
            if ($key === '') {
                continue;
            }
            $len = strlen($value);
            if ($len >= 2 && (($value[0] === '"' && $value[$len - 1] === '"') || ($value[0] === "'" && $value[$len - 1] === "'"))) {
                $value = substr($value, 1, -1);
            }
            $vars[$key] = $value;
        }
        break;
    }

    return $vars;
}

/**
 * Derive the local OAuth callback URL from the active HTTP request when
 * ONEPASS_REDIRECT_URI is left blank in .env / onepass-config.php.
 */
function onepass_detect_redirect_uri(): string
{
    $host = is_string($_SERVER['HTTP_HOST'] ?? null) ? trim($_SERVER['HTTP_HOST']) : '';
    $script = is_string($_SERVER['SCRIPT_NAME'] ?? null) ? trim($_SERVER['SCRIPT_NAME']) : '';
    if ($host === '' || $script === '' || preg_match('/^[a-z0-9.-]+(?::\d{1,5})?$/i', $host) !== 1) {
        return '';
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $scheme = $https ? 'https' : 'http';
    $dir = str_replace('\\', '/', dirname($script));
    $dir = ($dir === '/' || $dir === '.') ? '' : rtrim($dir, '/');
    return $scheme . '://' . $host . $dir . '/index.php?action=onepass_callback';
}

function onepass_client_config(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $config = [];
    $config_file = __DIR__ . '/onepass-config.php';
    if (is_file($config_file)) {
        $loaded = require $config_file;
        if (is_array($loaded)) {
            $config = $loaded;
        } else {
            error_log('OnePass configuration must return an array; checking .env fallback.');
        }
    }

    $env = onepass_load_env();
    $env_get = static function (string $key) use ($env): string {
        if (isset($env[$key]) && is_string($env[$key]) && trim($env[$key]) !== '') {
            return trim($env[$key]);
        }
        $from_proc = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return is_string($from_proc) ? trim($from_proc) : '';
    };

    $env_map = [
        'ONEPASS_OIDC_CLIENT_ID' => 'client_id',
        'ONEPASS_OIDC_CLIENT_SECRET' => 'client_secret',
        'ONEPASS_REDIRECT_URI' => 'redirect_uri',
        'ONEPASS_PAT_TOKEN' => 'personal_access_token',
        'ONEPASS_BASE_URL' => 'base_url',
        'ONEPASS_SCOPES' => 'scopes',
        'ONEPASS_SERVICE_TOKEN' => 'service_token',
        'ONEPASS_ORGANIZER_TOKEN' => 'organizer_token',
        'ONEPASS_NOTIFICATION_CATEGORY' => 'notification_category',
        'ONEPASS_ALLOW_OFFLINE_LINKED_QR' => 'allow_offline_linked_qr',
    ];
    foreach ($env_map as $env_key => $cfg_key) {
        $val = $env_get($env_key);
        if ($val !== '') {
            $config[$cfg_key] = $val;
        }
    }

    if (!is_string($config['redirect_uri'] ?? null) || trim((string)$config['redirect_uri']) === '') {
        $detected_redirect = onepass_detect_redirect_uri();
        if ($detected_redirect !== '') {
            $config['redirect_uri'] = $detected_redirect;
        }
    }

    $base_url = is_string($config['base_url'] ?? null) ? trim($config['base_url']) : '';
    $base_url = rtrim($base_url, '/');
    $base_host = $base_url !== '' ? strtolower((string)(parse_url($base_url, PHP_URL_HOST) ?? '')) : '';
    $base_scheme = $base_url !== '' ? strtolower((string)(parse_url($base_url, PHP_URL_SCHEME) ?? '')) : '';
    $is_localhost = in_array($base_host, ['localhost', '127.0.0.1'], true);
    if ($base_url === '' || !in_array($base_scheme, ['https', 'http'], true) || ($base_scheme === 'http' && !$is_localhost)) {
        $base_url = 'https://onepass-gdbe.onrender.com';
    }

    $scopes = is_string($config['scopes'] ?? null) ? trim($config['scopes']) : '';
    $scope_tokens = $scopes === '' ? [] : preg_split('/\s+/', $scopes);
    $scopes_valid = $scope_tokens !== false && $scope_tokens !== [];
    foreach ($scope_tokens ?: [] as $scope_token) {
        if (!preg_match('/^[a-z0-9][a-z0-9:._-]*$/i', (string)$scope_token)) {
            $scopes_valid = false;
            break;
        }
    }
    if (!$scopes_valid) {
        // Standard Campus Application scopes: openid (mandatory), profile,
        // email, student_id. The `qr` scope is intentionally NOT in this
        // fallback: it requires administrator approval first, and requesting
        // an unapproved scope can fail the whole authorize request. Opt in
        // via ONEPASS_SCOPES in .env (or onepass-config.php 'scopes') once
        // the qr scope is approved in the Developer Console.
        $scopes = 'openid profile email student_id';
    }

    $string = static function (string $key) use ($config): string {
        $value = $config[$key] ?? '';
        return is_string($value) ? trim($value) : (is_int($value) ? (string)$value : '');
    };

    $cached = [
        'base_url' => $base_url,
        'client_id' => $string('client_id'),
        'client_secret' => $string('client_secret'),
        'redirect_uri' => $string('redirect_uri'),
        'scopes' => $scopes,
        'personal_access_token' => $string('personal_access_token'),
        'service_token' => $string('service_token'),
        'organizer_token' => $string('organizer_token'),
        'notification_category' => $string('notification_category'),
        // Gate policy is OnePass-QR-only with live server-side verification.
        // This opt-in escape hatch additionally accepts a locally linked
        // serial while OnePass is unreachable (default: off / fail closed).
        'allow_offline_linked_qr' => filter_var($config['allow_offline_linked_qr'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ];
    // Organizer verification accepts an administrator/operator bearer token;
    // operators typically hold either a personal access token or the app's
    // service token, so fall back in that order when no dedicated one is set.
    if ($cached['organizer_token'] === '') {
        $cached['organizer_token'] = $cached['personal_access_token'] !== ''
            ? $cached['personal_access_token']
            : $cached['service_token'];
    }

    return $cached;
}

function onepass_is_configured(array $config): bool
{
    $redirect_uri = $config['redirect_uri'];
    if ($config['client_id'] === '' || $config['client_secret'] === '' || $redirect_uri === '') {
        return false;
    }
    $parts = parse_url($redirect_uri);
    if (!is_array($parts) || empty($parts['host'])) {
        return false;
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)$parts['host']);
    if ($scheme === 'https') {
        return true;
    }
    // OnePass sandbox/test keys allow localhost HTTP callbacks (Integration
    // Guide). Production keys require HTTPS, which OnePass enforces itself.
    return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true);
}

function onepass_authorize_url(array $config, string $state, array $options = []): string
{
    $query = [
        'client_id' => $config['client_id'],
        'redirect_uri' => $config['redirect_uri'],
        'response_type' => 'code',
        'scope' => $config['scopes'],
        'state' => $state,
    ];
    if (!empty($options['prompt_none'])) {
        // Silent SSO restore (Integration Guide): OnePass never renders a
        // login/consent screen; it redirects back with a code, or with
        // error=login_required / error=consent_required, which the caller
        // treats as "fall back to the interactive button" (no loop).
        $query['prompt'] = 'none';
    } elseif (!empty($options['prompt_add_account'])) {
        // Let a student sign in with a second OnePass account without
        // signing out of the first (Integration Guide, step 3).
        $query['prompt'] = 'add_account';
    }
    return $config['base_url'] . '/oauth/authorize?'
        . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Low-level JSON HTTP call. Returns status/body/transport_error and never
 * throws, so gate flows can distinguish "explicitly invalid" (HTTP 200 with
 * valid=false) from "unavailable" (transport error / 401 / 403).
 *
 * @return array{status:int, body:array, transport_error:?string}
 */
function onepass_http_json(
    string $url,
    ?string $post_body = null,
    array $headers = [],
    int $connect_timeout = 3,
    int $timeout = 10
): array {
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => [], 'transport_error' => 'The PHP cURL extension is not available.'];
    }

    $curl = curl_init($url);
    if ($curl === false) {
        return ['status' => 0, 'body' => [], 'transport_error' => 'Could not initialize the OnePass request.'];
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => $connect_timeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
    ];
    if ($post_body !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $post_body;
    }
    if (!curl_setopt_array($curl, $options)) {
        curl_close($curl);
        return ['status' => 0, 'body' => [], 'transport_error' => 'Could not configure the OnePass request.'];
    }

    $response = curl_exec($curl);
    $http_status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curl_error = $response === false ? curl_error($curl) : '';
    curl_close($curl);

    if (!is_string($response)) {
        error_log('OnePass request failed: ' . $curl_error);
        return ['status' => $http_status, 'body' => [], 'transport_error' => 'The OnePass service could not be reached.'];
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        if ($http_status >= 200 && $http_status < 300) {
            return ['status' => $http_status, 'body' => [], 'transport_error' => 'OnePass returned an invalid response.'];
        }
        $decoded = [];
    }

    return ['status' => $http_status, 'body' => $decoded, 'transport_error' => null];
}

/** Throwing wrapper for the OIDC token/userinfo steps (non-2xx == failure). */
function onepass_request_json(
    string $url,
    ?string $post_body = null,
    array $headers = [],
    int $connect_timeout = 3,
    int $timeout = 10
): array {
    $result = onepass_http_json($url, $post_body, $headers, $connect_timeout, $timeout);
    if ($result['transport_error'] !== null) {
        throw new RuntimeException($result['transport_error']);
    }
    if ($result['status'] < 200 || $result['status'] >= 300) {
        $detail = is_string($result['body']['message'] ?? null) ? (string)$result['body']['message'] : '';
        error_log('OnePass request returned HTTP ' . $result['status'] . '.');
        throw new RuntimeException(
            'The OnePass service rejected the request (HTTP ' . $result['status'] . ')'
                . ($detail !== '' ? ': ' . mb_substr($detail, 0, 200, 'UTF-8') : '') . '.'
        );
    }
    return $result['body'];
}

function onepass_exchange_code(array $config, string $code): array
{
    return onepass_request_json(
        $config['base_url'] . '/oauth/token',
        http_build_query([
            'grant_type' => 'authorization_code',
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'code' => $code,
            'redirect_uri' => $config['redirect_uri'],
        ], '', '&', PHP_QUERY_RFC3986),
        ['Content-Type: application/x-www-form-urlencoded']
    );
}

function onepass_refresh_tokens(array $config, string $refresh_token): array
{
    return onepass_request_json(
        $config['base_url'] . '/oauth/token',
        http_build_query([
            'grant_type' => 'refresh_token',
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'refresh_token' => $refresh_token,
        ], '', '&', PHP_QUERY_RFC3986),
        ['Content-Type: application/x-www-form-urlencoded']
    );
}

function onepass_fetch_userinfo(array $config, string $access_token): array
{
    return onepass_request_json(
        $config['base_url'] . '/oauth/userinfo',
        null,
        ['Authorization: Bearer ' . $access_token]
    );
}

/** Best-effort RFC 7009 revocation. Returns false on any failure; callers ignore it. */
function onepass_revoke_token(array $config, string $token): bool
{
    if ($config['client_id'] === '' || $config['client_secret'] === '' || trim($token) === '') {
        return false;
    }
    try {
        $result = onepass_http_json(
            $config['base_url'] . '/oauth/revoke',
            http_build_query([
                'token' => $token,
                'token_type_hint' => 'access_token',
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
            ], '', '&', PHP_QUERY_RFC3986),
            ['Content-Type: application/x-www-form-urlencoded'],
            2,
            4
        );
        return $result['transport_error'] === null
            && $result['status'] >= 200 && $result['status'] < 300;
    } catch (Throwable $e) {
        error_log('OnePass token revocation failed: ' . $e->getMessage());
        return false;
    }
}

function onepass_session_keys(): array
{
    return [
        'onepass_student_id', 'onepass_sub', 'onepass_member_number', 'onepass_email',
        'onepass_name', 'onepass_course', 'onepass_year_level', 'onepass_section_raw',
        'onepass_photo_url', 'onepass_qr_payload', 'onepass_qr_signature_verified',
        'onepass_access_token', 'onepass_refresh_token',
        'onepass_token_expires_at',
    ];
}

function onepass_clear_session_identity(): void
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        return;
    }
    foreach (onepass_session_keys() as $key) {
        unset($_SESSION[$key]);
    }
}

/** Claims currently held server-side in this session, in userinfo key shape. */
function onepass_session_claims(): array
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        return [];
    }
    $claims = [];
    $map = [
        'student_id' => 'onepass_student_id',
        'sub' => 'onepass_sub',
        'member_number' => 'onepass_member_number',
        'email' => 'onepass_email',
        'name' => 'onepass_name',
        'course' => 'onepass_course',
        'year_level' => 'onepass_year_level',
        'section' => 'onepass_section_raw',
        'photo_url' => 'onepass_photo_url',
        'qr_payload' => 'onepass_qr_payload',
    ];
    foreach ($map as $claim => $session_key) {
        if (is_string($_SESSION[$session_key] ?? null) && $_SESSION[$session_key] !== '') {
            $claims[$claim] = $_SESSION[$session_key];
        }
    }
    return $claims;
}

/**
 * Store userinfo claims + tokens in the server-side PHP session.
 * Access tokens live 60 minutes; refresh tokens (when issued) are rotated
 * atomically by onepass_fresh_access_token().
 */
function onepass_store_session_claims(array $user_info, array $token_response): void
{
    $text = static function (string $key, int $max = 500) use ($user_info): string {
        $value = $user_info[$key] ?? null;
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        $value = trim((string)$value);
        if ($value === '' || mb_strlen($value, 'UTF-8') > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return '';
        }
        return $value;
    };
    $_SESSION['onepass_student_id'] = $text('student_id', 50);
    $_SESSION['onepass_sub'] = $text('sub', 191);
    $_SESSION['onepass_member_number'] = $text('member_number', 50);
    $_SESSION['onepass_email'] = $text('email', 191);
    $_SESSION['onepass_name'] = $text('name', 200);
    $_SESSION['onepass_course'] = $text('course', 200);
    $_SESSION['onepass_year_level'] = $text('year_level', 100);
    $_SESSION['onepass_section_raw'] = $text('section', 100);
    // avatar scope: claims are documented as photo_url (some responses use
    // the OIDC-standard picture claim instead) — accept either.
    $photo_url = $text('photo_url', 500);
    if ($photo_url === '') {
        $photo_url = $text('picture', 500);
    }
    $_SESSION['onepass_photo_url'] = $photo_url !== '' && filter_var($photo_url, FILTER_VALIDATE_URL) !== false
        ? $photo_url
        : '';

    // qr scope (only present when approved): the signed verify payload for
    // this student's Digital ID QR. Kept server-side in the session so
    // API clients can submit it as onepass_query/onepass_sig without the
    // student re-scanning their QR. The server still verifies it live at
    // the gate; the claim alone never grants check-in.
    $_SESSION['onepass_qr_payload'] = $text('qr_payload', 2000);
    $_SESSION['onepass_qr_signature_verified'] = ($user_info['signature_verified'] ?? false) === true;

    $access_token = $token_response['access_token'] ?? null;
    $_SESSION['onepass_access_token'] = is_string($access_token) ? $access_token : '';
    $refresh_token = $token_response['refresh_token'] ?? null;
    $_SESSION['onepass_refresh_token'] = is_string($refresh_token) && $refresh_token !== ''
        ? $refresh_token
        : ($_SESSION['onepass_refresh_token'] ?? '');
    $expires_in = filter_var($token_response['expires_in'] ?? null, FILTER_VALIDATE_INT);
    $_SESSION['onepass_token_expires_at'] = time()
        + (is_int($expires_in) && $expires_in > 0 ? $expires_in : 3600);
}

/**
 * Return a still-valid access token for native calls in this session,
 * refreshing (and rotating) it when it is about to expire. Returns null
 * when the student has no usable OnePass token in this session.
 */
function onepass_fresh_access_token(array $config): ?string
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        return null;
    }
    $access_token = $_SESSION['onepass_access_token'] ?? '';
    $expires_at = (int)($_SESSION['onepass_token_expires_at'] ?? 0);
    if (is_string($access_token) && $access_token !== '' && $expires_at > time() + 60) {
        return $access_token;
    }

    $refresh_token = $_SESSION['onepass_refresh_token'] ?? '';
    if (!is_string($refresh_token) || $refresh_token === '' || !onepass_is_configured($config)) {
        return null;
    }

    try {
        $token_response = onepass_refresh_tokens($config, $refresh_token);
    } catch (RuntimeException $e) {
        error_log('OnePass token refresh failed: ' . $e->getMessage());
        unset($_SESSION['onepass_access_token'], $_SESSION['onepass_refresh_token'], $_SESSION['onepass_token_expires_at']);
        return null;
    }

    $new_access = $token_response['access_token'] ?? null;
    if (!is_string($new_access) || $new_access === '') {
        return null;
    }
    $_SESSION['onepass_access_token'] = $new_access;
    $new_refresh = $token_response['refresh_token'] ?? null;
    if (is_string($new_refresh) && $new_refresh !== '') {
        $_SESSION['onepass_refresh_token'] = $new_refresh;
    }
    $expires_in = filter_var($token_response['expires_in'] ?? null, FILTER_VALIDATE_INT);
    $_SESSION['onepass_token_expires_at'] = time() + (is_int($expires_in) && $expires_in > 0 ? $expires_in : 3600);
    return $new_access;
}

/**
 * Parse a scanned QR payload. Accepts: a local Member/Student ID (returns
 * null), a bare OnePass serial (OP-26-M-000001), a OnePass verify URL
 * (?query=...&sig=...), or a small JSON payload with query/sig keys.
 *
 * @return array{query:string, sig:string}|null
 */
function onepass_parse_qr_payload(string $text): ?array
{
    $value = trim(html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
    if ($value === '' || mb_strlen($value, 'UTF-8') > 2000) {
        return null;
    }

    if (str_starts_with($value, '{')) {
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            $query = $decoded['query'] ?? $decoded['member_number'] ?? $decoded['serial'] ?? null;
            $sig = $decoded['sig'] ?? $decoded['signature'] ?? '';
            if (is_string($query) && trim($query) !== '') {
                return onepass_normalize_qr_payload(trim($query), is_string($sig) ? trim($sig) : '');
            }
        }
        return null;
    }

    if (preg_match('/^OP-[A-Z0-9][A-Z0-9-]*$/i', $value) === 1) {
        return onepass_normalize_qr_payload(strtoupper($value), '');
    }

    $query_string = parse_url($value, PHP_URL_QUERY);
    if (is_string($query_string) && $query_string !== '') {
        $params = [];
        parse_str($query_string, $params);
        $query = $params['query'] ?? null;
        if (is_string($query) && trim($query) !== '') {
            $host = strtolower((string)(parse_url($value, PHP_URL_HOST) ?? ''));
            $path = strtolower((string)(parse_url($value, PHP_URL_PATH) ?? ''));
            $sig = $params['sig'] ?? '';
            $looks_onepass = str_contains($host, 'onepass')
                || str_contains($path, 'verify')
                || (is_string($sig) && $sig !== '')
                || preg_match('/^OP-/i', trim($query)) === 1;
            if ($looks_onepass) {
                return onepass_normalize_qr_payload(
                    trim($query),
                    is_string($sig) ? trim($sig) : ''
                );
            }
        }
    }

    return null;
}

function onepass_normalize_qr_payload(string $query, string $sig): ?array
{
    $query = trim($query);
    $sig = trim($sig);
    if ($query === '' || mb_strlen($query, 'UTF-8') > 100 || mb_strlen($sig, 'UTF-8') > 500) {
        return null;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $query) === 1 || preg_match('/[\x00-\x1F\x7F]/', $sig) === 1) {
        return null;
    }
    return ['query' => $query, 'sig' => $sig];
}

function onepass_verify_outcome(array $response): array
{
    $data = is_array($response['data'] ?? null) ? $response['data'] : [];
    $valid = ($response['valid'] ?? $data['valid'] ?? false) === true;
    $status = $data['status'] ?? $response['status'] ?? null;
    $status = is_string($status) ? strtolower(trim($status)) : null;
    if ($valid && $status !== null && $status !== '' && $status !== 'active') {
        $valid = false;
    }
    $verification_id = $response['verification_id'] ?? $data['verification_id'] ?? null;
    return [
        'valid' => $valid,
        'status' => $status,
        'verification_id' => is_string($verification_id) ? $verification_id : null,
        'message' => is_string($response['message'] ?? null) ? (string)$response['message'] : '',
    ];
}

/**
 * Level 1 public verification: zero PII, no credentials.
 * Outcome is exactly one of: valid | invalid | unavailable.
 */
function onepass_verify_public(array $config, array $payload): array
{
    $body = ['query' => $payload['query']];
    if (($payload['sig'] ?? '') !== '') {
        $body['sig'] = $payload['sig'];
    }
    $result = onepass_http_json(
        $config['base_url'] . '/api/v1/verify',
        json_encode($body, JSON_UNESCAPED_SLASHES),
        ['Content-Type: application/json']
    );
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        if ($result['status'] !== 0) {
            error_log('OnePass public verification returned HTTP ' . $result['status'] . '.');
        }
        return ['outcome' => 'unavailable', 'source' => 'public', 'verification_id' => null, 'status' => null, 'message' => ''];
    }
    $verdict = onepass_verify_outcome($result['body']);
    return [
        'outcome' => $verdict['valid'] ? 'valid' : 'invalid',
        'source' => 'public',
        'verification_id' => $verdict['verification_id'],
        'status' => $verdict['status'],
        'message' => $verdict['message'],
    ];
}

/**
 * Level 2 organizer verification: requires an administrator/operator bearer
 * token (personal access token or service token). Returns minimal check-in
 * identifiers when valid. Never call this from an anonymous kiosk.
 */
function onepass_verify_organizer(array $config, array $payload): array
{
    $token = $config['organizer_token'];
    if ($token === '') {
        return ['outcome' => 'unavailable', 'source' => 'organizer', 'identifier' => [], 'message' => 'No organizer token configured.'];
    }

    $body = ['query' => $payload['query']];
    if (($payload['sig'] ?? '') !== '') {
        $body['sig'] = $payload['sig'];
    }
    $result = onepass_http_json(
        $config['base_url'] . '/api/v1/verify/organizer',
        json_encode($body, JSON_UNESCAPED_SLASHES),
        ['Content-Type: application/json', 'Authorization: Bearer ' . $token]
    );
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        // 401/403 means the configured credential is not an accepted
        // organizer/operator context; treat as unavailable, not invalid.
        if ($result['status'] !== 0) {
            error_log('OnePass organizer verification returned HTTP ' . $result['status'] . '.');
        }
        return ['outcome' => 'unavailable', 'source' => 'organizer', 'identifier' => [], 'message' => ''];
    }

    $verdict = onepass_verify_outcome($result['body']);
    $identifier = [];
    $scopes = [$result['body'], is_array($result['body']['data'] ?? null) ? $result['body']['data'] : []];
    $pick = static function (array $keys) use ($scopes): string {
        foreach ($scopes as $scope) {
            foreach ($keys as $key) {
                $value = $scope[$key] ?? null;
                if (is_string($value) && trim($value) !== '' && mb_strlen($value, 'UTF-8') <= 200) {
                    return trim($value);
                }
                if (is_int($value)) {
                    return (string)$value;
                }
            }
        }
        return '';
    };
    $identifier['student_id'] = $pick(['student_id', 'student_number']);
    $identifier['member_number'] = $pick(['member_number', 'serial', 'op_serial']);
    $identifier['display_name'] = $pick(['display_name', 'shortened_name', 'member_name', 'name']);

    return [
        'outcome' => $verdict['valid'] ? 'valid' : 'invalid',
        'source' => 'organizer',
        'identifier' => $identifier,
        'verification_id' => $verdict['verification_id'],
        'status' => $verdict['status'],
        'message' => $verdict['message'],
    ];
}

/**
 * Firestore is schemaless: member link fields (onepass_sub /
 * onepass_member_number / onepass_email) always exist, possibly null.
 * Kept as a no-op for call-site compatibility.
 */
function onepass_member_link_columns_exist(): bool
{
    return true;
}

function onepass_find_member(string $column, string $value): ?array
{
    if ($value === '') {
        return null;
    }
    try {
        if ($column === 'member_code') {
            return store_find_member_by_code($value);
        }
        if ($column === 'onepass_member_number') {
            return store_find_member_by_serial($value);
        }
    } catch (Throwable $e) {
        error_log('OnePass member lookup failed: ' . $e->getMessage());
    }
    return null;
}

/**
 * Resolve a scanned OnePass QR payload to a local member for gate check-in.
 * Precedence: organizer verdict + identifier (one call when a token is
 * configured), then public verdict + local serial mapping. Gate policy is
 * OnePass-QR-only: a payload whose membership cannot be verified live is
 * unavailable (fail closed), unless allow_offline_linked_qr was explicitly
 * enabled in config, in which case a locally linked serial is accepted
 * while OnePass is unreachable. Callers must still enforce their local
 * rules (approved registration, duplicates) afterwards.
 *
 * @return array{outcome:string, member_code:?string, member_id:?string, source:string, message:string}
 */
function onepass_resolve_gate_identity(array $config, array $payload): array
{
    $serial = $payload['query'];
    $by_serial = onepass_find_member('onepass_member_number', $serial);
    $resolved = static function (?array $member, string $source) {
        return $member === null
            ? null
            : [
                'outcome' => 'resolved',
                'member_code' => (string)$member['member_code'],
                'member_id' => (string)$member['id'],
                'source' => $source,
                'message' => '',
            ];
    };

    if ($config['organizer_token'] !== '') {
        $organizer = onepass_verify_organizer($config, $payload);
        if ($organizer['outcome'] === 'invalid') {
            return ['outcome' => 'invalid', 'member_code' => null, 'member_id' => null, 'source' => 'organizer', 'message' => $organizer['message'] ?? ''];
        }
        if ($organizer['outcome'] === 'valid') {
            $identifier = $organizer['identifier'] ?? [];
            $member = null;
            if (($identifier['student_id'] ?? '') !== '') {
                $member = onepass_find_member('member_code', $identifier['student_id']);
            }
            if ($member === null && ($identifier['member_number'] ?? '') !== '') {
                $member = onepass_find_member('onepass_member_number', $identifier['member_number'])
                    ?? onepass_find_member('member_code', $identifier['member_number']);
            }
            $member = $member ?? $by_serial;
            $found = $resolved($member, 'organizer');
            if ($found !== null) {
                return $found;
            }
            return ['outcome' => 'unmapped', 'member_code' => null, 'member_id' => null, 'source' => 'organizer', 'message' => ''];
        }
        // Unavailable (auth/transport): fall through to the public verdict.
    }

    $public = onepass_verify_public($config, $payload);
    if ($public['outcome'] === 'invalid') {
        return ['outcome' => 'invalid', 'member_code' => null, 'member_id' => null, 'source' => 'public', 'message' => $public['message']];
    }
    if ($public['outcome'] === 'valid') {
        $found = $resolved($by_serial, 'public');
        if ($found !== null) {
            return $found;
        }
        // Level 1 is zero-PII by design: without a locally linked serial we
        // cannot (and must not try to) identify the member from it.
        return ['outcome' => 'unmapped', 'member_code' => null, 'member_id' => null, 'source' => 'public', 'message' => ''];
    }

    if (!empty($config['allow_offline_linked_qr'])) {
        $found = $resolved($by_serial, 'local-mapping');
        if ($found !== null) {
            return $found;
        }
    }
    return ['outcome' => 'unavailable', 'member_code' => null, 'member_id' => null, 'source' => 'public', 'message' => ''];
}

/**
 * Link a local member (member_code = Firestore document id) to OnePass
 * identifiers (sub / serial / email). Best effort; never throws.
 * Claims are taken from a userinfo-shaped array.
 */
function onepass_link_member(string $member_code, array $claims): bool
{
    if ($member_code === '') {
        return false;
    }
    $updates = [];
    $text = static function ($value, int $max): string {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        $value = trim((string)$value);
        return ($value === '' || mb_strlen($value, 'UTF-8') > $max) ? '' : $value;
    };
    $sub = $text($claims['sub'] ?? null, 191);
    if ($sub !== '') {
        $updates['onepass_sub'] = $sub;
    }
    $member_number = $text($claims['member_number'] ?? null, 50);
    if ($member_number !== '') {
        $updates['onepass_member_number'] = $member_number;
    }
    $email = $text($claims['email'] ?? null, 191);
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
        $updates['onepass_email'] = $email;
    }
    if ($updates === []) {
        return false;
    }
    try {
        store_link_member($member_code, $updates);
        return true;
    } catch (Throwable $e) {
        error_log('OnePass member link failed: ' . $e->getMessage());
        return false;
    }
}

function onepass_link_member_by_student_id(array $claims): bool
{
    $student_id = isset($claims['student_id']) && is_string($claims['student_id'])
        ? trim($claims['student_id'])
        : '';
    if ($student_id === '') {
        return false;
    }
    $member = onepass_find_member('member_code', $student_id);
    return $member !== null && onepass_link_member($student_id, $claims);
}

/**
 * OnePass is the system of record for student members: create the local
 * member document from verified claims on first sign-in, and refresh/
 * match it (by student_id == member_code) on every later sign-in. Claim
 * fields that are present overwrite local values; unparseable/absent
 * claims leave existing local values untouched. Returns the member_code
 * (the Firestore document id), or null on failure.
 */
function onepass_auto_sync_member(array $claims): ?string
{
    $student_id = isset($claims['student_id']) && (is_string($claims['student_id']) || is_int($claims['student_id']))
        ? trim((string)$claims['student_id'])
        : '';
    if ($student_id === '' || mb_strlen($student_id, 'UTF-8') > 50 || preg_match('/[\x00-\x1F\x7F]/', $student_id) === 1) {
        return null;
    }

    [$first_name, $last_name] = isset($claims['name']) && is_string($claims['name'])
        ? onepass_split_name($claims['name'])
        : ['', ''];
    $course = isset($claims['course']) && is_string($claims['course']) ? trim($claims['course']) : '';
    $department = $course !== '' ? mb_substr($course, 0, 100, 'UTF-8') : '';
    $year_level = onepass_parse_year_level($claims['year_level'] ?? null);
    $section = onepass_parse_section($claims['section'] ?? null);

    $fields = [];
    if ($first_name !== '') {
        $fields['first_name'] = $first_name;
    }
    if ($last_name !== '') {
        $fields['last_name'] = $last_name;
    }
    if ($department !== '') {
        $fields['department'] = $department;
    }
    if ($year_level !== null) {
        $fields['year_level'] = $year_level;
    }
    if ($section !== null) {
        $fields['section'] = $section;
    }

    try {
        store_upsert_member($student_id, $fields);
        onepass_link_member($student_id, $claims);
        return $student_id;
    } catch (Throwable $e) {
        error_log('OnePass auto-sync member failed: ' . $e->getMessage());
        return null;
    }
}

function onepass_split_name(string $name): array
{
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
    if ($name === '') {
        return ['', ''];
    }
    $parts = explode(' ', $name, 2);
    return [mb_substr($parts[0], 0, 50, 'UTF-8'), mb_substr($parts[1] ?? $parts[0], 0, 50, 'UTF-8')];
}

/** "2nd Year" | "2" -> 2 ; anything unparseable -> null. */
function onepass_parse_year_level($value): ?int
{
    if (is_int($value)) {
        return in_array($value, [1, 2, 3, 4], true) ? $value : null;
    }
    if (!is_string($value)) {
        return null;
    }
    if (preg_match('/^\s*([1-4])(?:st|nd|rd|th)?\s*(?:year)?\s*$/i', $value, $m) === 1) {
        return (int)$m[1];
    }
    return null;
}

/**
 * Local sections are a single letter (current form: A or B). OnePass section
 * claims look like "CS 2A" / "BSIS 3A": take the trailing letter only when
 * the value ends with "<digit><letter>", otherwise leave it unset for the
 * user/officer to confirm. The field stays editable before submit.
 */
function onepass_parse_section($value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    if (preg_match('/^[ab]$/i', $value) === 1) {
        return strtoupper($value);
    }
    if (preg_match('/\d\s*([ab])\s*$/i', $value, $m) === 1) {
        return strtoupper($m[1]);
    }
    return null;
}

/**
 * Notification payload builder (single place to adjust if OnePass changes
 * its schema). The published API Reference defines the endpoint, credential
 * (service token with the approved notification.send scope + declared
 * category) and gating, but not a field-by-field schema; sending is opt-in
 * via config and failures are logged with OnePass's own message.
 */
function onepass_build_notification_payload(array $config, string $user_id, string $title, string $body): array
{
    return [
        'title' => $title,
        'body' => $body,
        'message' => $body,
        'category' => $config['notification_category'],
        'user_id' => $user_id,
        'sub' => $user_id,
        'audience' => ['type' => 'user', 'user_id' => $user_id, 'id' => $user_id],
    ];
}

/**
 * Send a OnePass notification to one member (by OnePass sub).
 * Opt-in: requires `service_token` (op_srv_..., notification.send scope
 * approved) and a declared `notification_category` in config.
 *
 * @return array{outcome:string, message:string} outcome: sent|skipped|failed
 */
function onepass_send_notification(array $config, string $onepass_user_id, string $title, string $body): array
{
    if ($config['service_token'] === '' || $config['notification_category'] === '') {
        return ['outcome' => 'skipped', 'message' => 'OnePass notifications are not configured (service token/category).'];
    }
    $onepass_user_id = trim($onepass_user_id);
    if ($onepass_user_id === '') {
        return ['outcome' => 'skipped', 'message' => 'Member has no linked OnePass account.'];
    }

    $result = onepass_http_json(
        $config['base_url'] . '/api/v1/notifications/send',
        json_encode(
            onepass_build_notification_payload($config, $onepass_user_id, $title, $body),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ),
        [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $config['service_token'],
        ],
        3,
        8
    );
    if ($result['transport_error'] !== null) {
        return ['outcome' => 'failed', 'message' => $result['transport_error']];
    }
    if ($result['status'] >= 200 && $result['status'] < 300) {
        return ['outcome' => 'sent', 'message' => 'OnePass notification sent.'];
    }
    $detail = is_string($result['body']['message'] ?? null)
        ? (string)$result['body']['message']
        : (is_string($result['body']['error'] ?? null) ? (string)$result['body']['error'] : '');
    error_log('OnePass notification failed with HTTP ' . $result['status'] . '.');
    return [
        'outcome' => 'failed',
        'message' => 'OnePass notification failed (HTTP ' . $result['status'] . ')'
            . ($detail !== '' ? ': ' . mb_substr($detail, 0, 160, 'UTF-8') : '') . '.',
    ];
}

function onepass_trust_badge_url(array $config): string
{
    if ($config['client_id'] === '') {
        return '';
    }
    $base_url = is_string($config['base_url'] ?? null) && $config['base_url'] !== ''
        ? rtrim($config['base_url'], '/')
        : 'https://onepass-gdbe.onrender.com';
    return $base_url . '/badges/' . rawurlencode($config['client_id']) . '.svg';
}

function onepass_directory_records(array $body): array
{
    foreach (['data', 'members', 'items', 'results'] as $key) {
        if (isset($body[$key]) && is_array($body[$key])) {
            return array_values($body[$key]);
        }
    }
    if ($body !== [] && array_is_list($body)) {
        return $body;
    }
    return [];
}

/**
 * Fetch the OnePass member directory with the developer personal access
 * token (backend Bearer; docs: GET /api/members, query/course/year_level
 * filters, paginated). Throws RuntimeException on transport/auth failure.
 */
function onepass_fetch_member_directory(array $config): array
{
    $token = $config['personal_access_token'];
    if ($token === '') {
        throw new RuntimeException('OnePass directory sync is not configured. Set ONEPASS_PAT_TOKEN in .env (or personal_access_token in onepass-config.php).');
    }

    $records = [];
    $page = 1;
    $max_pages = 50;
    while ($page <= $max_pages) {
        $url = $config['base_url'] . '/api/members?'
            . http_build_query(['per_page' => 100, 'page' => $page], '', '&', PHP_QUERY_RFC3986);
        $result = onepass_http_json(
            $url,
            null,
            ['Authorization: Bearer ' . $token],
            3,
            15
        );
        if ($result['transport_error'] !== null) {
            throw new RuntimeException($result['transport_error']);
        }
        if ($result['status'] < 200 || $result['status'] >= 300) {
            $detail = is_string($result['body']['message'] ?? null) ? (string)$result['body']['message'] : '';
            throw new RuntimeException(
                'OnePass member directory returned HTTP ' . $result['status']
                    . ($detail !== '' ? ': ' . mb_substr($detail, 0, 160, 'UTF-8') : '') . '.'
            );
        }

        $body = $result['body'];
        $page_records = onepass_directory_records($body);
        $records = array_merge($records, $page_records);

        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        $current = (int)($meta['current_page'] ?? $page);
        $last = (int)($meta['last_page'] ?? $current);
        $next_link = is_array($body['links'] ?? null) ? ($body['links']['next'] ?? null) : null;
        $has_next = ($last > $current)
            || (is_string($next_link) && $next_link !== '')
            || (isset($body['next_page_url']) && is_string($body['next_page_url']) && $body['next_page_url'] !== '');
        if (!$has_next) {
            break;
        }
        $page++;
    }
    return $records;
}

/**
 * OnePass directory sync (officer-triggered; no cron on shared hosting).
 * Links existing local members to their OnePass identifiers and fills
 * empty department/year/section from verified claims. It never creates
 * or deletes local members and never overwrites officer-entered
 * names/departments.
 *
 * @return array{fetched:int, linked:int, updated:int, skipped:int, errors:int}
 */
function onepass_sync_member_directory(array $config): array
{
    $records = onepass_fetch_member_directory($config);
    $counts = ['fetched' => count($records), 'linked' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];

    foreach ($records as $record) {
        if (!is_array($record)) {
            $counts['skipped']++;
            continue;
        }
        try {
            $student_id = '';
            foreach (['student_id', 'member_code', 'code'] as $key) {
                if (isset($record[$key]) && (is_string($record[$key]) || is_int($record[$key]))) {
                    $student_id = trim((string)$record[$key]);
                    break;
                }
            }
            $member_number = '';
            foreach (['member_number', 'serial', 'op_serial'] as $key) {
                if (isset($record[$key]) && (is_string($record[$key]) || is_int($record[$key]))) {
                    $member_number = trim((string)$record[$key]);
                    break;
                }
            }

            $member = null;
            if ($student_id !== '') {
                $member = onepass_find_member('member_code', $student_id);
            }
            if ($member === null && $member_number !== '') {
                $member = onepass_find_member('onepass_member_number', $member_number);
            }
            if ($member === null) {
                $counts['skipped']++;
                continue;
            }

            $claims = [
                'sub' => $record['sub'] ?? $record['user_id'] ?? null,
                'member_number' => $member_number !== '' ? $member_number : null,
                'email' => $record['email'] ?? null,
            ];
            if (onepass_link_member((string)$member['member_code'], $claims)) {
                $counts['linked']++;
            }

            $updates = [];
            $course = isset($record['course']) && is_string($record['course']) ? trim($record['course']) : '';
            $local_department = (string)($member['department'] ?? '');
            if (($local_department === '' || $local_department === 'Not specified') && $course !== '' && mb_strlen($course, 'UTF-8') <= 100) {
                $updates['department'] = $course;
            }
            $year = onepass_parse_year_level($record['year_level'] ?? null);
            if (($member['year_level'] ?? null) === null && $year !== null) {
                $updates['year_level'] = $year;
            }
            $section = onepass_parse_section($record['section'] ?? null);
            if (($member['section'] ?? null) === null && $section !== null) {
                $updates['section'] = $section;
            }
            if ($updates !== []) {
                store_link_member((string)$member['member_code'], $updates);
                $counts['updated']++;
            }
        } catch (Throwable $e) {
            error_log('OnePass directory sync skipped a record: ' . $e->getMessage());
            $counts['errors']++;
        }
    }

    return $counts;
}

if (!function_exists('array_is_list')) {
    // PHP 8.0 compatibility shim (array_is_list is PHP 8.1+).
    function array_is_list(array $array): bool
    {
        $expected = 0;
        foreach ($array as $key => $_) {
            if ($key !== $expected) {
                return false;
            }
            $expected++;
        }
        return true;
    }
}
