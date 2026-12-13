<?php

// Copy to firebase-config.php on the server. Never commit the real file:
// together with the service account key it grants full database access.
// (The repository .gitignore already excludes ICS/firebase-config.php.)

return [
    // Firebase project hosting the Firestore database and Storage bucket.
    'project_id' => 'event-management-b7946',

    // Firestore database id: '(default)' or a named database. Create it
    // in a region near your users (e.g. asia-southeast2 / asia-east2 for
    // the Philippines) — database location cannot be changed afterwards,
    // and every query pays the round-trip to that region.
    'database_id' => '(default)',

    // Cloud Storage bucket for event images.
    'storage_bucket' => 'event-management-b7946.firebasestorage.app',

    // Service account key (JSON downloaded from Firebase Console ->
    // Project settings -> Service accounts -> Generate new private key).
    // ABSOLUTE path recommended. Relative paths resolve against the
    // project root ONE LEVEL ABOVE this web directory, so keep the key
    // outside the web-served folder. Default: the repository root file
    // 'firebase-service-account.json' (git-ignored).
    'service_account_file' => 'firebase-service-account.json',
];
