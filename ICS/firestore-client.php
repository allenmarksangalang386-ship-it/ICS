<?php
declare(strict_types=1);

/*
 * Firebase backend client (Firestore + Cloud Storage) over the Google
 * REST APIs, authenticated with a service-account key (server-side only).
 *
 * No Composer dependencies: the OAuth2 access token is minted by signing
 * a JWT with the service account's RSA key (openssl) and exchanging it at
 * oauth2.googleapis.com, then cached in the system temp directory until
 * shortly before expiry. All Firestore data goes through the
 * firestore.googleapis.com REST API; event images go to Cloud Storage.
 *
 * The service account JSON must live OUTSIDE the web-served directory
 * (see firebase-config.example.php). This key bypasses Firestore security
 * rules entirely, so treat it like a root password: never expose it via
 * the web server, never commit it.
 *
 * Return contract mirrors onepass_http_json(): every low-level call
 * returns ['status' => int, 'body' => array, 'transport_error' => ?string]
 * and never throws. The fb_*_or_throw wrappers convert failures to
 * RuntimeException for the application layer.
 */

function fb_config(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $config = [];
    $config_file = __DIR__ . '/firebase-config.php';
    if (is_file($config_file)) {
        $loaded = require $config_file;
        if (is_array($loaded)) {
            $config = $loaded;
        }
    }

    $string = static function (string $key) use ($config): string {
        $value = $config[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    };

    $service_account_file = $string('service_account_file');
    if ($service_account_file !== '') {
        // Relative paths resolve against the project root (one level up
        // from this web directory) so the key stays out of the web root.
        if (!preg_match('/\A(?:[a-zA-Z]:[\\\\\/]|\/)/', $service_account_file)) {
            $service_account_file = dirname(__DIR__) . DIRECTORY_SEPARATOR
                . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $service_account_file), DIRECTORY_SEPARATOR);
        }
    }

    $database_id = $string('database_id');

    $cached = [
        'project_id' => $string('project_id'),
        'database_id' => $database_id !== '' ? $database_id : '(default)',
        'storage_bucket' => $string('storage_bucket'),
        'service_account_file' => $service_account_file,
    ];
    return $cached;
}

function fb_service_account(): ?array
{
    static $cached = null;
    static $loaded = false;
    if ($loaded) {
        return $cached;
    }
    $loaded = true;

    $file = fb_config()['service_account_file'];
    if ($file === '' || !is_file($file) || !is_readable($file)) {
        return null;
    }
    $decoded = json_decode((string)file_get_contents($file), true);
    if (!is_array($decoded)
        || ($decoded['type'] ?? '') !== 'service_account'
        || empty($decoded['client_email'])
        || empty($decoded['private_key'])
    ) {
        error_log('Firebase service account file is invalid; Firebase features are disabled.');
        return null;
    }
    $cached = $decoded;
    return $cached;
}

function fb_is_configured(): bool
{
    $config = fb_config();
    return $config['project_id'] !== '' && fb_service_account() !== null;
}

function fb_access_token(): ?string
{
    $account = fb_service_account();
    if ($account === null) {
        return null;
    }

    $project = fb_config()['project_id'];
    $cache_file = sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'ics_firebase_token_' . substr(hash('sha256', $project . '|' . $account['client_email']), 0, 16) . '.json';
    $now = time();
    if (is_file($cache_file) && is_readable($cache_file)) {
        $cached = json_decode((string)file_get_contents($cache_file), true);
        if (is_array($cached)
            && is_string($cached['access_token'] ?? null)
            && (int)($cached['expires_at'] ?? 0) > $now + 120
        ) {
            return $cached['access_token'];
        }
    }

    $b64 = static fn(string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
        . '.' . $b64(json_encode([
            'iss' => $account['client_email'],
            'scope' => 'https://www.googleapis.com/auth/datastore https://www.googleapis.com/auth/devstorage.read_write',
            'aud' => 'https://oauth2.googleapis.com/token',
            'exp' => $now + 3600,
            'iat' => $now,
        ]));
    $signature = '';
    if (!openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
        error_log('Firebase: could not sign the service-account JWT.');
        return null;
    }

    $result = fb_http_json(
        'https://oauth2.googleapis.com/token',
        http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned . '.' . $b64($signature),
        ], '', '&', PHP_QUERY_RFC3986),
        ['Content-Type: application/x-www-form-urlencoded'],
        false
    );
    $token = $result['body']['access_token'] ?? null;
    if ($result['transport_error'] !== null || !is_string($token) || $token === '') {
        error_log('Firebase token exchange failed (HTTP ' . $result['status'] . ').');
        return null;
    }

    $expires_in = (int)($result['body']['expires_in'] ?? 3600);
    @file_put_contents($cache_file, json_encode([
        'access_token' => $token,
        'expires_at' => $now + max(60, $expires_in),
    ]), LOCK_EX);
    return $token;
}

/** Low-level JSON HTTP call; never throws (see file header). */
function fb_http_json(string $url, ?string $post_body, array $headers, bool $auth = true, string $method = '', int $timeout = 15): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => [], 'transport_error' => 'The PHP cURL extension is not available.'];
    }
    if ($auth) {
        $token = fb_access_token();
        if ($token === null) {
            return ['status' => 0, 'body' => [], 'transport_error' => 'Firebase credentials are unavailable.'];
        }
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $curl = curl_init($url);
    if ($curl === false) {
        return ['status' => 0, 'body' => [], 'transport_error' => 'Could not initialize the Firebase request.'];
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
    ];
    if ($method !== '') {
        $options[CURLOPT_CUSTOMREQUEST] = strtoupper($method);
    }
    if ($post_body !== null) {
        if ($method === '') {
            $options[CURLOPT_POST] = true;
        }
        $options[CURLOPT_POSTFIELDS] = $post_body;
    }
    if (!curl_setopt_array($curl, $options)) {
        curl_close($curl);
        return ['status' => 0, 'body' => [], 'transport_error' => 'Could not configure the Firebase request.'];
    }

    $response = curl_exec($curl);
    $http_status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curl_error = $response === false ? curl_error($curl) : '';
    curl_close($curl);

    if (!is_string($response)) {
        error_log('Firebase request failed: ' . $curl_error);
        return ['status' => $http_status, 'body' => [], 'transport_error' => 'The Firebase service could not be reached.'];
    }
    $decoded = json_decode($response, true);
    return [
        'status' => $http_status,
        'body' => is_array($decoded) ? $decoded : [],
        'transport_error' => null,
    ];
}

function fb_database_segment(): string
{
    $database_id = fb_config()['database_id'];
    return $database_id === '(default)' ? '(default)' : rawurlencode($database_id);
}

function fb_documents_url(): string
{
    return 'https://firestore.googleapis.com/v1/projects/' . fb_config()['project_id']
        . '/databases/' . fb_database_segment() . '/documents';
}

function fb_doc_url(string $collection, string $id): string
{
    return fb_documents_url() . '/' . rawurlencode($collection) . '/' . rawurlencode($id);
}

/** PHP scalar -> Firestore typed value. */
function fb_encode_value($value): array
{
    if ($value === null) {
        return ['nullValue' => null];
    }
    if (is_bool($value)) {
        return ['booleanValue' => $value];
    }
    if (is_int($value)) {
        return ['integerValue' => (string)$value];
    }
    if (is_float($value)) {
        return ['doubleValue' => $value];
    }
    return ['stringValue' => (string)$value];
}

function fb_decode_value(array $value)
{
    if (array_key_exists('stringValue', $value)) {
        return (string)$value['stringValue'];
    }
    if (array_key_exists('integerValue', $value)) {
        return (int)$value['integerValue'];
    }
    if (array_key_exists('doubleValue', $value)) {
        return (float)$value['doubleValue'];
    }
    if (array_key_exists('booleanValue', $value)) {
        return (bool)$value['booleanValue'];
    }
    if (array_key_exists('timestampValue', $value)) {
        return (string)$value['timestampValue'];
    }
    if (array_key_exists('arrayValue', $value)) {
        $out = [];
        foreach (($value['arrayValue']['values'] ?? []) as $item) {
            $out[] = is_array($item) ? fb_decode_value($item) : null;
        }
        return $out;
    }
    return null;
}

/** Firestore document body -> flat assoc array with an injected 'id'. */
function fb_decode_document(array $document): array
{
    $name = (string)($document['name'] ?? '');
    $id = $name !== '' ? substr($name, strrpos($name, '/') + 1) : '';
    $fields = ['id' => $id];
    foreach (($document['fields'] ?? []) as $key => $value) {
        $fields[$key] = is_array($value) ? fb_decode_value($value) : null;
    }
    return $fields;
}

function fb_encode_fields(array $fields): array
{
    $encoded = [];
    foreach ($fields as $key => $value) {
        $encoded[$key] = fb_encode_value($value);
    }
    return $encoded;
}

/**
 * Connectivity/config probe used at bootstrap (mirrors the old MySQL
 * connection check). Throws RuntimeException with a friendly message.
 */
function fb_ping(): void
{
    if (!fb_is_configured()) {
        throw new RuntimeException('Firebase is not configured. Add firebase-config.php (see firebase-config.example.php) and the service account key.');
    }
    // One round-trip per request is wasteful; cache a successful probe
    // for a minute (failures are never cached, so fixing the config or
    // enabling the API is picked up immediately).
    $ping_cache = sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'ics_firebase_ping_' . substr(hash('sha256', fb_config()['project_id'] . '|' . fb_config()['database_id']), 0, 16) . '.txt';
    if (is_file($ping_cache) && (time() - (int)filemtime($ping_cache)) < 60) {
        return;
    }
    $result = fb_http_json(
        'https://firestore.googleapis.com/v1/projects/' . fb_config()['project_id']
            . '/databases/' . fb_database_segment() . '/documents:listCollectionIds',
        '{}',
        ['Content-Type: application/json'],
        true,
        'POST',
        10
    );
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        $detail = is_string($result['body']['error']['message'] ?? null)
            ? (string)$result['body']['error']['message'] : '';
        error_log('Firebase ping failed (HTTP ' . $result['status'] . '): ' . $detail);
        throw new RuntimeException(
            'Firestore could not be reached. Enable the Firestore API and create the (default) database, '
            . 'then check the service account permissions.'
        );
    }
    @file_put_contents($ping_cache, 'ok', LOCK_EX);
}

/** @return array{status:int, body:array, transport_error:?string} */
function fb_create_document(string $collection, ?string $id, array $fields): array
{
    $url = fb_documents_url() . '/' . rawurlencode($collection)
        . ($id !== null && $id !== '' ? '?documentId=' . rawurlencode($id) : '');
    return fb_http_json(
        $url,
        json_encode(['fields' => fb_encode_fields($fields)], JSON_UNESCAPED_SLASHES),
        ['Content-Type: application/json']
    );
}

/** @return array{status:int, body:array, transport_error:?string} */
function fb_get_document(string $collection, string $id): array
{
    return fb_http_json(fb_doc_url($collection, $id), null, [], true, 'GET');
}

/** Patch fields on a document (creates it if absent). Returns HTTP result. */
function fb_update_document(string $collection, string $id, array $fields): array
{
    $mask = implode('&updateMask.fieldPaths=', array_map('rawurlencode', array_keys($fields)));
    return fb_http_json(
        fb_doc_url($collection, $id) . '?updateMask.fieldPaths=' . $mask,
        json_encode(['fields' => fb_encode_fields($fields)], JSON_UNESCAPED_SLASHES),
        ['Content-Type: application/json'],
        true,
        'PATCH'
    );
}

function fb_delete_document(string $collection, string $id): array
{
    return fb_http_json(fb_doc_url($collection, $id), null, [], true, 'DELETE');
}

function fb_build_structured_query(string $collection, array $filters, ?array $order_by, ?int $limit): array
{
    $structured = ['from' => [['collectionId' => $collection]]];
    if ($filters !== []) {
        $field_filters = [];
        foreach ($filters as [$field, $operator, $value]) {
            $field_filters[] = ['fieldFilter' => [
                'field' => ['fieldPath' => $field],
                'op' => $operator,
                'value' => fb_encode_value($value),
            ]];
        }
        $structured['where'] = count($field_filters) === 1
            ? $field_filters[0]
            : ['compositeFilter' => ['op' => 'AND', 'filters' => $field_filters]];
    }
    if ($order_by !== null) {
        $structured['orderBy'] = [[
            'field' => ['fieldPath' => $order_by[0]],
            'direction' => strtoupper((string)($order_by[1] ?? 'ASCENDING')),
        ]];
    }
    if ($limit !== null && $limit > 0) {
        $structured['limit'] = $limit;
    }
    return $structured;
}

function fb_decode_query_rows(array $body): array
{
    $documents = [];
    foreach ($body as $row) {
        if (is_array($row['document'] ?? null)) {
            $documents[] = fb_decode_document($row['document']);
        }
    }
    return $documents;
}

/**
 * Structured query. $filters: list of [field, operator, value] with
 * operator in EQUAL, NOT_EQUAL, LESS_THAN, LESS_THAN_OR_EQUAL,
 * GREATER_THAN, GREATER_THAN_OR_EQUAL. $order_by: [field, 'ASCENDING'|'DESCENDING'].
 * Returns a list of decoded documents (each with 'id').
 */
function fb_query(string $collection, array $filters = [], ?array $order_by = null, ?int $limit = null): array
{
    $structured = fb_build_structured_query($collection, $filters, $order_by, $limit);
    $result = fb_http_json(
        fb_documents_url() . ':runQuery',
        json_encode(['structuredQuery' => $structured], JSON_UNESCAPED_SLASHES),
        ['Content-Type: application/json'],
        true,
        'POST',
        20
    );
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        $detail = is_string($result['body']['error']['message'] ?? null)
            ? (string)$result['body']['error']['message'] : '';
        error_log('Firestore query failed (HTTP ' . $result['status'] . '): ' . $detail);
        throw new RuntimeException('The database query could not be completed.');
    }

    return fb_decode_query_rows($result['body']);
}

/**
 * Run several structured queries concurrently (one shared access token,
 * curl_multi). Each spec: [collection, filters, order_by, limit] with
 * the same shapes as fb_query(). Returns [key => decoded documents].
 * Throws RuntimeException when any query in the batch fails.
 * This collapses the N-sequential-round-trips page pattern (each REST
 * call pays its own TLS handshake) into roughly one round-trip time.
 */
function fb_batch_query(array $specs): array
{
    if ($specs === []) {
        return [];
    }
    if (!function_exists('curl_multi_init')) {
        $out = [];
        foreach ($specs as $key => $spec) {
            $out[$key] = fb_query($spec[0], $spec[1] ?? [], $spec[2] ?? null, $spec[3] ?? null);
        }
        return $out;
    }

    $token = fb_access_token();
    if ($token === null) {
        throw new RuntimeException('Firebase credentials are unavailable.');
    }

    $multi = curl_multi_init();
    $handles = [];
    foreach ($specs as $key => $spec) {
        $structured = fb_build_structured_query($spec[0], $spec[1] ?? [], $spec[2] ?? null, $spec[3] ?? null);
        $curl = curl_init(fb_documents_url() . ':runQuery');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['structuredQuery' => $structured], JSON_UNESCAPED_SLASHES),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
            ],
        ]);
        curl_multi_add_handle($multi, $curl);
        $handles[$key] = $curl;
    }

    $running = 0;
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 2);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $out = [];
    $failed = false;
    foreach ($handles as $key => $curl) {
        $response = curl_multi_getcontent($curl);
        $http_status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($multi, $curl);
        curl_close($curl);
        $decoded = is_string($response) ? json_decode($response, true) : null;
        if (!is_array($decoded) || $http_status < 200 || $http_status >= 300) {
            $detail = is_array($decoded) && is_string($decoded['error']['message'] ?? null)
                ? (string)$decoded['error']['message'] : '';
            error_log('Firestore batch query failed (HTTP ' . $http_status . ') for ' . $key . ': ' . $detail);
            $failed = true;
            continue;
        }
        $out[$key] = fb_decode_query_rows($decoded);
    }
    curl_multi_close($multi);

    if ($failed) {
        throw new RuntimeException('The database query could not be completed.');
    }
    return $out;
}

/** Fetch one document by collection + id; null when absent. */
function fb_find(string $collection, string $id): ?array
{
    $result = fb_get_document($collection, $id);
    if ($result['status'] === 404) {
        return null;
    }
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        throw new RuntimeException('The database record could not be loaded.');
    }
    return fb_decode_document($result['body']);
}

/** First document matching a single equality filter, or null. */
function fb_find_by(string $collection, string $field, $value): ?array
{
    $rows = fb_query($collection, [[$field, 'EQUAL', $value]], null, 1);
    return $rows[0] ?? null;
}

/** Create a document (optionally with a deterministic id); returns decoded doc. */
function fb_create_or_throw(string $collection, ?string $id, array $fields): array
{
    $result = fb_create_document($collection, $id, $fields);
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        $detail = is_string($result['body']['error']['message'] ?? null)
            ? (string)$result['body']['error']['message'] : '';
        error_log('Firestore create failed (HTTP ' . $result['status'] . '): ' . $detail);
        throw new RuntimeException('The record could not be saved.');
    }
    return fb_decode_document($result['body']);
}

function fb_update_or_throw(string $collection, string $id, array $fields): void
{
    $result = fb_update_document($collection, $id, $fields);
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        $detail = is_string($result['body']['error']['message'] ?? null)
            ? (string)$result['body']['error']['message'] : '';
        error_log('Firestore update failed (HTTP ' . $result['status'] . '): ' . $detail);
        throw new RuntimeException('The record could not be updated.');
    }
}

function fb_delete_or_throw(string $collection, string $id): void
{
    $result = fb_delete_document($collection, $id);
    if ($result['status'] === 404) {
        return;
    }
    if ($result['transport_error'] !== null || $result['status'] < 200 || $result['status'] >= 300) {
        throw new RuntimeException('The record could not be deleted.');
    }
}

/** True when a create failed because the document id already exists. */
function fb_result_already_exists(array $result): bool
{
    return $result['status'] === 409
        || (($result['body']['error']['status'] ?? '') === 'ALREADY_EXISTS');
}

/* ---------------- Cloud Storage (event images) ---------------- */

function fb_storage_upload(string $object_name, string $binary, string $content_type): string
{
    $bucket = fb_config()['storage_bucket'];
    if ($bucket === '') {
        throw new RuntimeException('Firebase Storage bucket is not configured.');
    }
    $token = fb_access_token();
    if ($token === null) {
        throw new RuntimeException('Firebase credentials are unavailable.');
    }

    $url = 'https://storage.googleapis.com/upload/storage/v1/b/' . rawurlencode($bucket)
        . '/o?uploadType=media&name=' . rawurlencode($object_name);
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Could not initialize the storage upload.');
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $binary,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
    ]);
    curl_setopt($curl, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $token,
        'Content-Type: ' . $content_type,
    ]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curl_error = $response === false ? curl_error($curl) : '';
    curl_close($curl);
    if (!is_string($response) || $status < 200 || $status >= 300) {
        error_log('Storage upload failed (HTTP ' . $status . '): ' . $curl_error);
        throw new RuntimeException('Hindi ma-upload ang event image sa Firebase Storage. Subukan muli.');
    }

    // Attach a download token so the object can be shown via <img src>
    // (bucket objects are private by default; service account bypasses
    // rules for the API calls themselves, never for public reads).
    $download_token = fb_uuid4();
    $meta_url = 'https://storage.googleapis.com/storage/v1/b/' . rawurlencode($bucket)
        . '/o/' . rawurlencode($object_name);
    $meta = fb_http_json(
        $meta_url,
        json_encode(['metadata' => ['firebaseStorageDownloadTokens' => $download_token]]),
        ['Content-Type: application/json'],
        true,
        'PATCH'
    );
    if ($meta['transport_error'] !== null || $meta['status'] < 200 || $meta['status'] >= 300) {
        error_log('Storage download-token patch failed (HTTP ' . $meta['status'] . ').');
        throw new RuntimeException('Hindi ma-upload ang event image sa Firebase Storage. Subukan muli.');
    }
    return 'https://firebasestorage.googleapis.com/v0/b/' . rawurlencode($bucket)
        . '/o/' . rawurlencode($object_name) . '?alt=media&token=' . $download_token;
}

function fb_storage_delete_by_url(?string $url): void
{
    if ($url === null || $url === '') {
        return;
    }
    // Legacy local uploads are deleted by the caller; only Firebase
    // Storage URLs are handled here.
    if (!str_contains($url, 'firebasestorage.googleapis.com')) {
        return;
    }
    $object = null;
    if (preg_match('/\/o\/([^?]+)/', $url, $m) === 1) {
        $object = rawurldecode($m[1]);
    }
    $bucket = fb_config()['storage_bucket'];
    if ($object === null || $object === '' || $bucket === '') {
        return;
    }
    $result = fb_http_json(
        'https://storage.googleapis.com/storage/v1/b/' . rawurlencode($bucket) . '/o/' . rawurlencode($object),
        null,
        [],
        true,
        'DELETE'
    );
    if ($result['transport_error'] !== null || $result['status'] >= 300) {
        error_log('Storage delete failed (HTTP ' . $result['status'] . ') for object ' . $object . '.');
    }
}

function fb_uuid4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}
