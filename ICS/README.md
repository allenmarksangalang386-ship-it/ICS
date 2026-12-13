# Org Digital Attendance System

A server-rendered attendance and event-registration application for an organization. The application uses PHP, Cloud Firestore and Firebase Storage (accessed server-side with a service account key), HTML, CSS, JavaScript, and PHP sessions; it has no frontend build step. `index.php` handles requests and application logic, PHP templates render the HTML, and standalone CSS/JavaScript files provide presentation and browser interactions.

## Contents

- [Requirements and technologies](#requirements-and-technologies)
- [Project files](#project-files)
- [Installation](#installation)
- [Accounts and permissions](#accounts-and-permissions)
- [Application screens and workflows](#application-screens-and-workflows)
- [Time and status rules](#time-and-status-rules)
- [Database](#database)
- [Event REST API](#event-rest-api)
- [Security and deployment notes](#security-and-deployment-notes)
- [Troubleshooting](#troubleshooting)

## Requirements and technologies

- PHP 8.0 or newer with `curl`, `openssl`, and `mbstring` enabled
- A Firebase project with the Cloud Firestore API enabled, a `(default)` Firestore database created, Cloud Storage available, and a service account key (Project settings → Service accounts → Generate new private key)
- Apache with `.htaccess` support for the included access restrictions
- HTTPS on the deployed site, especially when using a phone camera to scan QR codes; browser camera APIs generally require a secure context (localhost is suitable for local development)
- A browser with JavaScript enabled for QR scanning and interactive dialogs

PHP sets the application and database connection timezone to Philippine Time (`Asia/Manila`, UTC+08:00). The interface is ordinary server-rendered PHP and HTML with CSS and JavaScript; there is no Composer, npm, or frontend compilation requirement.

The app loads the `html5-qrcode` 2.3.8 browser library from `unpkg.com` for camera scanning, which requires the visitor's browser to have internet access. The app no longer generates local member QR images; students present the QR from their OnePass Digital ID.

## Project files

| File | Purpose |
| --- | --- |
| `index.php` | Main application controller: authentication, request handling, database operations, and routing |
| `api.php` | Same-origin JSON API for event listings, registrations, rosters, and check-ins |
| `templates/` | PHP view templates for login, public registration, public events, and the signed-in application |
| `assets/css/` | Separate stylesheets for public forms, login, public events, and the signed-in application |
| `assets/js/` | Separate browser scripts for public event listings, login feedback, event check-in, QR scanning, confirmations, and printing |
| `config.example.php` | Legacy MySQL configuration template from the pre-Firebase database; no longer used by the app (kept for reference) |
| `firebase-config.example.php` | Firebase configuration template; copy to `firebase-config.php` (project id, storage bucket, service account key path) |
| `firestore-client.php` | Server-side Firebase client: service-account OAuth, Firestore REST CRUD/query, Cloud Storage uploads |
| `store.php` | Domain data layer over Firestore (users, members, events, registrations, attendance, activity logs) |
| `firestore-seed.php` | CLI seed that creates the first Super Admin account in Firestore (`php firestore-seed.php [username] [password]`) |
| `onepass-client.php` | Native server-side OnePass client: OIDC sign-in (interactive + silent `prompt=none` restore), token refresh/revoke, QR verification (public + organizer), member directory sync, notifications, trust badge |
| `templates/onepass-button.php` + `assets/css/onepass-button.css` | Official OnePass default button (Identity Button Kit, crimson) shared partial used by every student sign-in prompt |
| `onepass_integration_upgrade.sql` | Additive migration linking local members to OnePass subject/serial/email for existing installations |
| `database.sql` | Legacy MySQL fresh-install schema from before the Firebase migration; no longer used (kept for reference/backup) |
| `event_upgrade.sql` | Additive migration to create event tables in an existing installation |
| `event_image_upgrade.sql` | Adds the optional event image path to existing event records |
| `super_admin_upgrade.sql` | Promotes the existing `len` account to the single Super Admin role |
| `super_admin_2password_upgrade.sql` | Adds storage and temporary lockout fields for Super Admin's separate second password |
| `officer_roles_upgrade.sql` | Adds President and Vice President roles to an existing installation |
| `committees_role_upgrade.sql` | Renames existing Admin roles to Committees |
| `members_year_section_upgrade.sql` | Adds optional year-level and section fields to existing member records |
| `.htaccess` | Disables directory listings and blocks direct web access to configuration and SQL files |
| `uploads/events/.htaccess` | Disables directory listings and PHP execution for uploaded event images |
| `ics-logo.png` | ICS logo used on the login and application screens |
| `dragon-background.png` | Low-opacity animated background used on dashboard/application screens |
| `attendance-hosting.zip` | Deployment bundle containing the app, documentation, SQL files, configuration template, and required image assets; it does not contain the live `config.php` |

`attendance-background.jpg` is present in the source folder but is not referenced by the current application. It is not required to run the app. The legacy `*.sql` files are no longer imported anywhere; the included `.htaccess` denies direct downloads of them and of the config files regardless.

## Installation

### Firebase setup (required before first run)

1. In the Firebase Console for the project, open **Build → Firestore Database → Create database** and create the `(default)` database (production mode is fine — the app only talks to Firestore server-side with a service account key, which bypasses security rules). If the console/API reports the Firestore API has never been used, enable it from the link in the error, wait a few minutes for propagation, then retry.
2. In **Project settings → Service accounts**, generate a new private key (JSON) and save it **outside the web-served directory** (for this repository: `firebase-service-account.json` at the project root, one level above `ICS/`). Never commit it and never place it under `public_html`.
3. Copy `firebase-config.example.php` to `firebase-config.php` and set `project_id`, `storage_bucket`, and `service_account_file` (absolute path recommended on hosting).

### Shared hosting / cPanel

1. Upload `index.php`, `api.php`, `.htaccess`, `firebase-config.example.php`, `onepass-config.example.php`, `firestore-client.php`, `store.php`, `dashboard-attendance-data.php`, `onepass-client.php`, `templates/`, `assets/`, `uploads/`, `ics-logo.png`, and `dragon-background.png` to the application folder, such as `public_html` or `public_html/attendance`. Keep the directory structure intact. `attendance-hosting.zip` is a ready-made bundle of exactly these files (without live config or keys). Keep the service account JSON outside `public_html` and point `service_account_file` at its server path.
2. On the server, copy `firebase-config.example.php` to `firebase-config.php` and `onepass-config.example.php` to `onepass-config.php` with real values. The included `.htaccess` blocks direct HTTP access to both config files and any adminsdk JSON dropped in the web root.
3. From a shell/SSH session (or hosting cron-runner with PHP CLI), seed the first Super Admin: `php firestore-seed.php [username] [password]` (defaults `admin` / `admin123` — change it immediately). Collections are created automatically on first write; there is no schema import step anymore.
4. Open the app over HTTPS and sign in with the seeded account, then set its second password when prompted.
5. Verify login, public member registration, event registration, daily attendance, reports, and logout. Allow camera access when scanning QR codes.

### OnePass native integration (students/members: OnePass-only)

OnePass is the complete identity system for **student members** and is integrated server-side in PHP (`onepass-client.php`): the browser only redirects for the OAuth consent step, and every later OnePass call (token exchange, userinfo, refresh/revoke, QR verification, directory sync, notifications) happens server-to-server. **Officer/admin accounts do not use OnePass**: the preseeded local accounts (including Super Admin with its second-password step) keep their local username/password login, and roles remain preseeded/stored locally in `users`. OnePass never grants local officer roles.

Student/member rules under this model:

- **Member registration is OnePass-only.** There is no manual member form. A student signs in with OnePass and the local member record is **auto-created on first sign-in and synchronized from the verified claims on every later sign-in** (student ID, name, course/department, year level, section, plus the OnePass subject/serial/email link). Officers cannot manually add student members; they use the directory sync (below) or ask the student to sign in once.
- **Event registration requires a verified OnePass session.** The verified Student ID is locked (posted IDs are ignored), and the callback auto-sync guarantees the member record exists before registering. If OnePass returns an inactive/unverified account, sign-in fails.
- **Token lifecycle (students)** — access tokens (60 minutes) and refresh tokens (when issued) are kept in the server-side PHP session and rotated on refresh; "Use another account" and student logout revoke the token with OnePass (`POST /oauth/revoke`) and support `prompt=add_account`.
- **Official button everywhere** — every student sign-in prompt (login drawer, member registration, event registration, and the officer share button in Information Management) renders the official OnePass default button (`templates/onepass-button.php`, unmodified kit CSS in `assets/css/onepass-button.css`). The button points at the local `onepass_login` endpoint so the OAuth state stays server-side; the authorize URL is never built in the browser.
- **Silent SSO restore** — opening member/event registration with no usable OnePass identity first tries a silent `prompt=none` authorization (one attempt per view per session). If OnePass already has an active session and consent, the student lands back verified and auto-synced with no screen shown; `login_required`/`consent_required` fall back quietly to the button (never a loop). A session whose access token expired and cannot be refreshed also re-enters through this silent path.
- **OnePass-QR-only gates.** Event check-in and daily attendance accept **only** OnePass QR payloads (bare serial `OP-26-M-000001` or signed verify URL), in the web UI and the JSON API. Local member QR codes and manually typed Student IDs are rejected. For OnePass payloads the server verifies membership live: organizer verification (`POST /api/v1/verify/organizer`) when an organizer token is configured, otherwise the public zero-PII verdict (`POST /api/v1/verify`, `{query, sig}`) plus the locally linked serial. An explicit inactive verdict, an unlinked serial, or an unverifiable payload fails closed; afterwards the local rules (approved registration, one check-in per event/day) are still enforced. Set `allow_offline_linked_qr` in `onepass-config.php` only as a deliberate outage escape hatch to also accept locally linked serials while OnePass is unreachable (default: off).
- **Directory sync (officers)** — Information Management has a **Sync OnePass Directory** button (management roles). It fetches `GET /api/members` with the configured personal access token, links local members to their OnePass subject/serial/email, and fills empty department/year/section. It never creates or deletes local members (creation happens via student sign-in).
- **Notifications (optional)** — when a service token with the approved `notification.send` scope and a declared category are configured, approving/rejecting an event registration sends the member a OnePass notification. It is best-effort: failures are written to the activity log and never block or undo the officer's decision.
- **Trust badge** — when a client ID is configured, the login and public registration pages show the live OnePass badge (`/badges/{client_id}.svg`).

Setup:

1. In the OnePass Developer Console, register a production application with this exact redirect URI: `https://ais.ifree.page/attendance/index.php?action=onepass_callback`.
2. Request the `openid` (mandatory), `profile`, `email`, `student_id`, and `avatar` scopes — all standard, no review needed — plus `qr`, which is academic and **requires administrator approval with a justification** (e.g. "server-side attendance gate verification of signed QR payloads via the verify API"). Request **only** scopes approved for the app: OnePass blocks and audits unapproved scope requests, and an unapproved scope can fail the whole authorize request, so enable `qr` in `onepass-config.php` only after approval lands. OnePass sign-in remains unavailable until the application is approved and OIDC is enabled.
3. Copy `onepass-config.example.php` to `onepass-config.php` on the hosting server. Add the Client ID and Client Secret and keep the redirect URI exactly as registered. The included `.htaccess` blocks direct web access to both config files. Optional keys enable the extra features: `personal_access_token` (directory sync + organizer verification), `service_token` and `notification_category` (notifications), `organizer_token` (dedicated organizer bearer), `allow_offline_linked_qr` (default `false`), `base_url`, and `scopes` (approved scopes only). Sandbox/test keys may use `http://localhost` callbacks; production requires HTTPS.
4. No schema migration is needed on Firestore: the `members` collection stores `onepass_sub`, `onepass_member_number`, and `onepass_email` fields (null until linked), created on first write. Members cannot pass the OnePass-QR-only gate until linked (student signs in once with OnePass, or an officer runs directory sync). Fresh installs no longer preseed sample student members.
5. Do not put the Client Secret or any bearer/service token in browser code or share them in chat. Claims are taken from the authenticated `/oauth/userinfo` response during the server-to-server token exchange (the published JWKS exposes no usable key for the HS256 `id_token`, so it is never trusted unverified), and only active accounts with verified email are accepted.

## Accounts and permissions

- **Super Admin** is the single designated account that can create or delete system accounts. It also has all management permissions.
- Super Admin login requires the normal account password and a separate second password. On first login after the two-password update, the Super Admin sets a distinct second password (minimum 12 characters). Only the hashes are stored; five incorrect second-password attempts lock verification for 15 minutes.
- **President**, **Vice President**, and **Committees** have the same management permissions: create/delete member records, manage events and registrations, record daily and event attendance, delete daily attendance records, and edit non-Super-Admin officer account details and roles. They cannot create/delete system accounts or assign the Super Admin role.
- **Staff** can view the dashboard, member directory, event list and rosters, attendance reports, account list, and activity logs. Staff cannot create or modify records; the application also rejects restricted write operations on the server.
- **Signed-out visitors** can use the public member registration form and register an existing member for an open event. Staff accounts are prevented from using the public registration forms/API.
- System account passwords are stored as PHP password hashes. The Super Admin can create `President`, `Vice President`, `Committees`, and `Staff` accounts; the Super Admin role is not assignable from the user form and cannot be deleted from the account list.

The `firestore-seed.php` CLI creates `admin` as the Super Admin (default password `admin123` unless overridden — change it immediately). There are no preseeded student members: student records are auto-created from verified OnePass claims on first sign-in. The app refreshes signed-in roles from Firestore on each request, so permission changes take effect immediately. Treat the initial credentials as public defaults and change the password immediately. (The `*_upgrade.sql` files and `database.sql` are legacy artifacts of the previous MySQL database and no longer apply.)

## Application screens and workflows

### Login and navigation

The app uses a white-and-red visual theme across the public forms, event directory, and signed-in application. The login screen keeps its original centered dark card and animated ICS logo, with a pale-pink-to-red background gradient and red accents. A side tab opens an animated **For Members** drawer with the official **Sign in with OnePass** button (direct SSO entry) plus **New to the org**, **Sign up for an event**, and **View upcoming events** links without requiring a system account. The drawer closes using its close button, the backdrop, or Escape. After login, the app shows a logo loading overlay, then the shared application header, navigation, and dashboard.

Navigation links lead to the following screens:

| Screen | What it displays or does |
| --- | --- |
| **Dashboard** | Groups member and officer totals, today's Present/Late/total check-ins, and upcoming events with total, approved, and pending registration counts into clearly labeled responsive sections. Management roles also get a direct link to review pending approvals. |
| **Information Management** | Lists OnePass serials, Student IDs, names, departments, year levels, and sections. Student records come from OnePass (auto-created on sign-in); management roles can run the OnePass directory sync, delete records, or open the public OnePass sign-in page. Staff see the directory read-only. |
| **Events & Take Attendance** | Lists event image, title/description, date/time, location, registered/slot counts, check-in count, and registration state. Management roles can create events with an optional JPG, PNG, or WebP image (up to 5 MB), or add/replace an image on an existing event. They can also open/close registration, open each event's take-attendance scanner, and copy/open its public registration link. |
| **Event Take Attendance & Roster** | A management-role account opens a specific event from Events, then scans or enters IDs to check in approved attendees and manage registrations. Staff can view event rosters only. |
| **Reports** | Shows daily attendance records for a selected date and an event-registration report with event, member, approval, and check-in details. The event report can be filtered by event, event-date range, and approval status. Management roles can delete daily attendance records or open an event roster to manage approvals. |
| **Officers** | Lists account usernames, full names, roles, and creation times. Only the single Super Admin can create or delete non-Super-Admin accounts. Committees, President, and Vice President can edit non-Super-Admin account usernames, names, passwords, and roles. Staff can view the list only. |
| **Activity Logs** | Shows the latest 50 activity entries with timestamp, user, action, details, and a separate date column beside the details. |

### Public member registration (OnePass-only)

Open `index.php?action=register_member` or use the public form link on the Information Management screen. There is no manual form: the student signs in with OnePass, and the member record (Student ID, name, course/department, year level, section) is auto-created or synchronized from the verified OnePass claims. Year/section values OnePass does not provide parseably show `Not set` until synced from a later sign-in or directory sync. Officers cannot manually add student members; the **Sync OnePass Directory** action on Information Management links existing records to OnePass serials.

### Event creation and registration

A Committees, President, Vice President, or Super Admin account can create an event with a title, date, optional time, location, positive slot limit, optional description, and optional JPG, PNG, or WebP image up to 5 MB. They can also add or replace an image on existing events. Images are stored under `uploads/events/` with generated filenames; the server validates image type and dimensions and blocks PHP execution in that directory. The upload directory must be writable by PHP. These roles can also close/reopen registration and share the event-specific public link. The public event directory is `index.php?page=public_events`; it loads upcoming, open events with remaining slots from `api.php?route=events` and links each event to its public registration form. The general public event form is `index.php?action=register_event`; event-specific links scope that form to one event.

Available public events are displayed as selectable cards with optional event image, date, location, remaining slots, and an Admin-approval notice. The event directory API and registration form use the application’s Asia/Manila date and the same open-registration, upcoming-date, and remaining-capacity rules. An event registration requires a verified OnePass sign-in (which auto-syncs the member record), an event whose registration is open and whose date is today or later, and an available slot. New requests start as **Pending** and reserve a slot immediately. A member can have one active request per event; a previously rejected member may submit a new request if capacity remains. Registration checks capacity in a database transaction.

From the event roster, a Committees, President, Vice President, or Super Admin account can approve or reject pending requests. Rejection releases the reserved slot; only approved members can check in. These roles can also remove a registration (which also removes its check-in and frees its slot), or check in an approved attendee by scanning their OnePass Digital ID QR (OnePass-QR-only). A centered result dialog reports success and Present/Late status, or explains failures such as an unapproved attendee, an unregistered attendee, or a duplicate check-in.

### Daily attendance

Daily attendance remains available at `index.php?page=attendance` for a Committees, President, Vice President, or Super Admin account. Scan the student's OnePass Digital ID QR (OnePass-QR-only; local QR codes and manually typed Student IDs are rejected). A valid member can have one attendance record per day; repeat submissions are rejected. The system records the PHT time-in and derives Present/Late using the cutoff below. Event attendance is accessed from **Events & Take Attendance** and is tied to the selected event.

## Time and status rules

- Daily attendance is **Present** at or before `08:30:00` PHT and **Late** after that cutoff.
- Event check-in is **Present** when checked in at or before the scheduled event start and **Late** after the start.
- When an event has no scheduled time, a checked-in attendee is **Present**. A roster entry without a check-in is **Not checked in**.
- Event registration is available only while registration is open, the event date is today or later, and capacity remains.
- Pending and approved event registrations count toward capacity; rejected registrations do not.
- The database allows an `Absent` attendance status, but the current attendance-taking flow records Present or Late; it does not automatically create Absent rows.

## Database

Cloud Firestore (no relational schema; collections are created on first write). The domain layer in `store.php` is the only code that touches collections. Document ids are Firestore ids (strings); `members` are keyed by `member_code`, registrations by `{eventId}__{memberCode}`, and attendance by `{memberCode}__{date}`, which makes those uniqueness rules structural instead of index-based. Event images are objects in Firebase Storage (`events/...` keys); events store the download URL in `image_path`.

| Collection | Purpose and principal fields |
| --- | --- |
| `users` | Login and role records: `username`, password hash, `full_name`, `role` (`Super Admin`, `President`, `Vice President`, `Committees`, or `Staff`), Super Admin second-password hash + lockout fields, and `created_at` |
| `members` | Member directory (id = `member_code`): `first_name`, `last_name`, `department`, optional `year_level` (1-4), `section` (A/B), `created_at`, and OnePass link fields (`onepass_sub`, `onepass_member_number`, `onepass_email`) |
| `attendance` | Daily check-in (id = `{memberCode}__{date}`): `member_id`, `attendance_date`, status (`Present`, `Late`, or `Absent`), `time_in`, and `created_at` |
| `events` | Event details: title, description, optional `image_path` (Storage URL), date, optional time, location, `slot_limit`, `registration_open`, creating user, and creation time |
| `event_registrations` | Event/member relationship (id = `{eventId}__{memberCode}`) with approval status (`Pending`, `Approved`, `Rejected`), registration and optional check-in timestamps |
| `activity_logs` | Audit entries with optional user reference, action, details, and timestamp |

Deleting a member also deletes their registrations and attendance. Deleting an event deletes its registrations and its Storage image. Back up Firestore (console export/scheduled export) before destructive operations; `database.sql` and the `*_upgrade.sql` files are legacy MySQL artifacts kept only for reference.

## Event REST API

`api.php` exposes same-origin JSON routes backed by the Firestore store (`store.php`) and the PHP session cookie. It does not use API keys or enable cross-origin access. Entity ids (`id`, `event_id`, `registration_id`) are Firestore document ids — opaque strings, not integers. Replace `https://your-domain/path-to-app` below with the deployed app URL.

| Method | Route | Access | Result |
| --- | --- | --- | --- |
| `GET` | `api.php?route=csrf-token` | Session-bound; login not required | Returns a CSRF token |
| `GET` | `api.php?route=members` | Logged-in session | Returns the Information Management member directory |
| `GET` | `api.php?route=events` | Public | Lists upcoming, open events with available capacity and optional `image_path` |
| `POST` | `api.php?route=events` | Committees, President, Vice President, or Super Admin session and CSRF token | Creates an event |
| `POST` | `api.php?route=events/{id}/registrations` | Public session and CSRF token; Staff session denied | Submits a OnePass-verified member's request as Pending (verified OnePass session, or resolved OnePass QR via `onepass_query`/`onepass_sig`; plain manual IDs are rejected) |
| `GET` | `api.php?route=events/{id}/registrations` | Logged-in session | Returns an event roster |
| `POST` | `api.php?route=events/{id}/check-ins` | Committees, President, Vice President, or Super Admin session and CSRF token | Checks in a registered member from a verified OnePass QR (`member_code` carrying a OnePass serial/verify URL, or `onepass_query`/`onepass_sig` fields; plain manual IDs are rejected) |

The members directory endpoint returns `{ "members": [...] }`, with each member's `id`, `member_code`, `first_name`, `last_name`, `department`, `year_level`, `section`, and `created_at`. It requires the same logged-in PHP session as Information Management; unauthenticated requests receive `401`.

For JSON write requests, send `Content-Type: application/json`, the `X-CSRF-Token` header, and the same PHP session cookie used to fetch the token. Public event registration does not require login, but does require that session cookie and token. Management operations must use an authorized Committees, President, Vice President, or Super Admin session.

Example public registration with `curl` (OnePass-only: use a verified OnePass session cookie from the web sign-in, or a OnePass QR payload; the member record must already be OnePass-linked):

```sh
curl -b cookies.txt -c cookies.txt \
  "https://your-domain/path-to-app/api.php?route=csrf-token"

curl -b cookies.txt -c cookies.txt \
  -H "Content-Type: application/json" \
  -H "X-CSRF-Token: TOKEN_FROM_PREVIOUS_RESPONSE" \
  -d '{"onepass_query":"OP-26-M-000001"}' \
  "https://your-domain/path-to-app/api.php?route=events/1/registrations"
```

Event creation accepts `title`, optional `description`, `event_date` (`YYYY-MM-DD`), optional `event_time` (`HH:MM` or `HH:MM:SS`), `location`, and a positive integer `slot_limit`. Registration requests accept a verified OnePass session or `{"onepass_query":"OP-...","onepass_sig":"..."}`; check-in requests accept a OnePass serial/verify URL in `member_code` or the `onepass_query`/`onepass_sig` fields. Plain manually submitted Student IDs are rejected (`422`). A successful registration response includes `"approval_status":"Pending"`; a Committees, President, Vice President, or Super Admin account must approve it before check-in.

Common response codes:

- `200` successful read or check-in
- `201` event created or member registered
- `400` missing/invalid JSON body or invalid event ID
- `401` login required
- `403` invalid/missing CSRF token or insufficient role
- `404` event, member, or registration not found (including closed registration)
- `405` unsupported HTTP method
- `409` full event, duplicate event registration, or duplicate check-in
- `422` invalid input fields
- `500` server-side error; details are written to the PHP/server error log

## Security and deployment notes

- Serve the deployed application over HTTPS. Do not expose `config.php` or SQL dumps.
- Use a unique database user with access limited to the application database.
- Change the seeded Super Admin password as appropriate (officer accounts are local; OnePass is for students/members only).
- Keep the application files and database backups up to date.
- The included `.htaccess` restrictions require Apache and an AllowOverride configuration that honors the file. Apply equivalent restrictions in the hosting control panel/web-server configuration if `.htaccess` is not supported.
- Camera scanning loads `html5-qrcode` from unpkg, and OnePass verification is a server-to-server dependency. Consider these external dependencies when assessing privacy and availability requirements.

## Troubleshooting

- **Database configuration missing/incomplete:** The app exits with "Database connection failed" when `firebase-config.php` or the service account key is missing/invalid, or when the Firestore API/database has not been enabled in the Firebase project yet. Verify `project_id`, `storage_bucket`, and the key path, then re-check the Firebase Console (Firestore API enabled, `(default)` database exists). Server error logs record the exact Google API error.
- **Firestore API not enabled (403 on `listCollectionIds`):** Enable the Cloud Firestore API from the link in the console error, create the `(default)` database under Build → Firestore Database, wait a few minutes for propagation, then run `php firestore-seed.php`.
- **PDO MySQL or `mbstring` errors:** Enable the PHP extensions in the hosting PHP selector or XAMPP configuration.
- **Camera scanner unavailable:** Use HTTPS (or localhost for local development), allow camera access in the browser, and ensure the `html5-qrcode` CDN is reachable.
- **OnePass QR does not verify:** Ensure the server can reach OnePass, the serial is linked to a local member (student signed in once, or officer ran directory sync), and `allow_offline_linked_qr` expectations match the deployment config.
- **Event registration is unavailable:** Confirm the event is dated today or later, registration is open, slots remain, and the member has already been added to the directory.
