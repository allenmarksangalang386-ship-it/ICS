<?php

// Copy to onepass-config.php on the server. Never commit the real file:
// it contains the client secret and bearer tokens below.
// (The repository .gitignore already excludes ICS/onepass-config.php.)

return [
    // Developer Console credentials (server-side only).
    'client_id' => '',
    'client_secret' => '',

    // Must match a redirect URI registered exactly in the Developer Console.
    // Production: HTTPS required. Sandbox/test keys may use http://localhost.
    'redirect_uri' => 'https://ais.ifree.page/attendance/index.php?action=onepass_callback',

    // OnePass environment. Production is the default; use
    // 'http://localhost:8000' only against a local OnePass sandbox.
    'base_url' => 'https://onepass-gdbe.onrender.com',

    // Request ONLY scopes approved for this application in the Developer
    // Console. Unapproved scope requests are blocked and audited by OnePass
    // (an unapproved scope can fail the whole authorize request, so do not
    // enable `qr` here until an administrator has approved it).
    // openid (mandatory), profile, email, student_id, avatar are standard;
    // qr requires administrator review with a justification.
    'scopes' => 'openid profile email student_id avatar qr',

    // Optional, each enables one native feature; leave '' to disable it:
    // Developer personal access token (Developer Console). Enables the
    // officer-triggered member directory sync (GET /api/members) and is
    // also accepted as the organizer-verification bearer token.
    'personal_access_token' => '',

    // Optional: service token (op_srv_...) with the approved
    // notification.send scope. Enables OnePass notifications to members
    // (for example, registration approved/rejected). Declare the category
    // in the app manifest first; members control it in Connected Apps.
    'service_token' => '',

    // Optional: dedicated administrator/operator token for organizer QR
    // verification (POST /api/v1/verify/organizer). Falls back to
    // personal_access_token, then service_token, when left empty.
    'organizer_token' => '',

    // Declared notification category (must match the app manifest).
    'notification_category' => '',

    // Gate policy is OnePass-QR-only with live verification. Set true only
    // as a deliberate outage escape hatch: a locally linked OnePass serial
    // is then also accepted while OnePass itself is unreachable.
    'allow_offline_linked_qr' => false,
];
