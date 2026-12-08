
<!-- --- SECTION 4: USER INTERFACE (WHITE & RED THEME) --- -->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Digital Attendance System</title>
    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
    <link rel="stylesheet" href="assets/css/application.css?v=20261208-qr-scanner-controls">
</head>
<body>
    <?php $is_admin = $is_admin ?? (($_SESSION['role'] ?? '') !== 'Staff'); ?>

    <header>
        <div class="header-brand">
            <img class="header-logo" src="ics-logo.png" alt="Integrated Computer Society logo">
            <h1>Org Digital Attendance System</h1>
        </div>
        <div>User: <strong><?= htmlspecialchars($_SESSION['username']) ?></strong> (<?= $_SESSION['role'] ?>) | <a class="logout-link" href="index.php?action=logout">Logout</a></div>
    </header>

    <nav>
        <a href="index.php?page=dashboard" class="<?= $page === 'dashboard' ? 'active' : '' ?>">Dashboard</a>
        <a href="index.php?page=members" class="<?= $page === 'members' ? 'active' : '' ?>">Information Management</a>
        <a href="index.php?page=events" class="<?= in_array($page, ['events', 'event_attendance'], true) ? 'active' : '' ?>">Events & Take Attendance</a>
        <a href="index.php?page=reports" class="<?= $page === 'reports' ? 'active' : '' ?>">Reports</a>
        <a href="index.php?page=users" class="<?= $page === 'users' ? 'active' : '' ?>">Officers</a>
        <a href="index.php?page=logs" class="<?= $page === 'logs' ? 'active' : '' ?>">Activity Logs</a>
    </nav>

    <div class="container">

    <?php if (!$is_admin): ?>
        <div class="alert-danger">Staff access is view-only. A management-role account is required to make changes.</div>
    <?php endif; ?>

    <!-- Notifications -->
    <?php if (isset($_SESSION['msg'])): ?>
        <?php
            $flash_message = $_SESSION['msg'];
            $flash_status = $_SESSION['msg_status'] ?? null;
            unset($_SESSION['msg'], $_SESSION['msg_status']);
        ?>
        <div class="alert-success<?= $flash_status !== null ? ' checkin-success' : '' ?>"<?= $flash_status !== null ? ' role="status" aria-live="polite"' : '' ?>>
            <span><?= htmlspecialchars($flash_message, ENT_QUOTES, 'UTF-8') ?></span>
            <?php if ($flash_status !== null): ?>
                <span class="checkin-result">
                    <strong>Status:</strong>
                    <span class="status-badge result-status <?= attendance_status_class((string)$flash_status) ?>"><?= htmlspecialchars((string)$flash_status, ENT_QUOTES, 'UTF-8') ?></span>
                </span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (isset($_SESSION['msg_err'])): ?>
        <div class="alert-danger"><?= $_SESSION['msg_err']; unset($_SESSION['msg_err']); ?></div>
    <?php endif; ?>
    <?php if (isset($_SESSION['event_checkin_result'])): ?>
        <?php
            $event_checkin_result = $_SESSION['event_checkin_result'];
            unset($_SESSION['event_checkin_result']);
            $event_checkin_success = ($event_checkin_result['type'] ?? '') === 'success';
        ?>
        <div id="event-checkin-modal" class="event-checkin-modal" role="presentation">
            <section class="event-checkin-dialog" role="dialog" aria-modal="true" aria-labelledby="event-checkin-title" aria-describedby="event-checkin-message">
                <h2 id="event-checkin-title"><?= $event_checkin_success ? 'Event Check-in Successful' : 'Event Check-in Failed' ?></h2>
                <p id="event-checkin-message"><?= htmlspecialchars((string)($event_checkin_result['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
                <?php if ($event_checkin_success): ?>
                    <?php $event_result_status = (string)($event_checkin_result['status'] ?? 'Present'); ?>
                    <div><span class="status-badge result-status <?= attendance_status_class($event_result_status) ?>"><?= htmlspecialchars($event_result_status, ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php endif; ?>
                <button type="button" class="btn" id="event-checkin-close">Close</button>
            </section>
        </div>
        <script src="assets/js/event-checkin-modal.js?v=20261027"></script>
    <?php endif; ?>

    <!-- --- SECTION 5: MODULES --- -->

    <?php if ($page === 'dashboard'): ?>
        <!-- MODULE 1: DASHBOARD -->
        <div class="dashboard-header">
            <div>
                <h2>Dashboard Overview</h2>
                <p>Attendance and event activity at a glance.</p>
            </div>
            <div class="dashboard-date"><?= htmlspecialchars(date('l, F j, Y'), ENT_QUOTES, 'UTF-8') ?> <span>(PHT)</span></div>
        </div>
        <?php
            require_once __DIR__ . '/../dashboard-attendance-data.php';
            $total_members = $pdo->query("SELECT COUNT(*) FROM members")->fetchColumn();
            $today_present = $pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE() AND status = 'Present'")->fetchColumn();
            $today_late    = $pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE() AND status = 'Late'")->fetchColumn();
            $today_attendance_records = $pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE()")->fetchColumn();
            $dashboard_attendance_points = get_dashboard_attendance_points($pdo, (int)$total_members);
            $total_users   = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
            $upcoming_events = $pdo->query("SELECT COUNT(*) FROM events WHERE event_date >= CURDATE()")->fetchColumn();
            $event_registrations = $pdo->query("
                SELECT COUNT(*)
                FROM event_registrations er
                JOIN events e ON e.id = er.event_id
                WHERE e.event_date >= CURDATE() AND er.approval_status IN ('Pending', 'Approved')
            ")->fetchColumn();
            $approved_event_registrations = $pdo->query("
                SELECT COUNT(*)
                FROM event_registrations er
                JOIN events e ON e.id = er.event_id
                WHERE e.event_date >= CURDATE() AND er.approval_status = 'Approved'
            ")->fetchColumn();
            $pending_event_approvals = $pdo->query("
                SELECT COUNT(*)
                FROM event_registrations er
                JOIN events e ON e.id = er.event_id
                WHERE e.event_date >= CURDATE() AND er.approval_status = 'Pending'
            ")->fetchColumn();
        ?>
        <section class="dashboard-section dashboard-section-boxed" aria-labelledby="dashboard-organization-title">
            <div class="dashboard-section-heading">
                <h3 id="dashboard-organization-title">Organization</h3>
                <span>Members and system access</span>
            </div>
            <div class="dashboard-stats-grid dashboard-stats-two">
                <div class="dashboard-stat-card">
                    <span class="dashboard-stat-label">Total Members</span>
                    <strong class="dashboard-stat-value"><?= (int)$total_members ?></strong>
                    <span class="dashboard-stat-detail">Registered in the member directory</span>
                </div>
                <div class="dashboard-stat-card">
                    <span class="dashboard-stat-label">Officers</span>
                    <strong class="dashboard-stat-value"><?= (int)$total_users ?></strong>
                    <span class="dashboard-stat-detail">Accounts with system access</span>
                </div>
            </div>
        </section>
        <section class="dashboard-section attendance-timeline" aria-labelledby="dashboard-timeline-title">
            <div class="attendance-timeline-header">
                <h3 id="dashboard-timeline-title">Attendance Timeline</h3>
                <label class="attendance-timeline-filter">
                    <span>Show</span>
                    <select id="attendance-timeline-metric" aria-label="Attendance timeline status">
                        <option value="attendance">Attendance</option>
                        <option value="present">Present</option>
                        <option value="late">Late</option>
                        <option value="absent">Absent</option>
                    </select>
                </label>
            </div>
            <p class="attendance-timeline-description">Daily percentage of members over the last 8 days.</p>
            <p id="attendance-timeline-status" class="attendance-timeline-status" role="status" aria-live="polite">
                Auto-refreshes every minute.
            </p>
            <div
                id="attendance-timeline-chart"
                class="attendance-timeline-chart"
                data-points="<?= htmlspecialchars(json_encode($dashboard_attendance_points, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>"
            >
                <svg class="attendance-timeline-svg" viewBox="0 0 760 300" role="img" aria-labelledby="attendance-timeline-svg-title attendance-timeline-svg-description">
                    <title id="attendance-timeline-svg-title">Attendance percentage over the last 8 days</title>
                    <desc id="attendance-timeline-svg-description">A line chart showing the selected attendance status as a percentage of all members.</desc>
                    <g class="attendance-chart-grid" aria-hidden="true"></g>
                    <g class="attendance-chart-y-labels" aria-hidden="true"></g>
                    <path class="attendance-chart-line" aria-hidden="true"></path>
                    <g class="attendance-chart-points" aria-hidden="true"></g>
                    <g class="attendance-chart-x-labels" aria-hidden="true"></g>
                </svg>
                <p class="attendance-chart-empty" hidden>No attendance records are available for this period.</p>
            </div>
        </section>
        <section class="dashboard-section dashboard-section-boxed" aria-labelledby="dashboard-attendance-title">
            <div class="dashboard-section-heading">
                <h3 id="dashboard-attendance-title">Today's Attendance</h3>
                <span>Daily check-ins recorded so far</span>
            </div>
            <div class="dashboard-stats-grid">
                <div class="dashboard-stat-card stat-green">
                    <span class="dashboard-stat-label">Present</span>
                    <strong class="dashboard-stat-value"><?= (int)$today_present ?></strong>
                    <span class="dashboard-stat-detail">Checked in on time</span>
                </div>
                <div class="dashboard-stat-card stat-amber">
                    <span class="dashboard-stat-label">Late</span>
                    <strong class="dashboard-stat-value"><?= (int)$today_late ?></strong>
                    <span class="dashboard-stat-detail">Checked in after the cutoff</span>
                </div>
                <div class="dashboard-stat-card">
                    <span class="dashboard-stat-label">Total Check-ins</span>
                    <strong class="dashboard-stat-value"><?= (int)$today_attendance_records ?></strong>
                    <span class="dashboard-stat-detail">All attendance records for today</span>
                </div>
            </div>
        </section>
        <section class="dashboard-section dashboard-section-boxed" aria-labelledby="dashboard-events-title">
            <div class="dashboard-section-heading">
                <h3 id="dashboard-events-title">Events and Registration</h3>
                <span>Upcoming events and requests that still occupy a slot</span>
            </div>
            <div class="dashboard-stats-grid dashboard-stats-four">
                <div class="dashboard-stat-card stat-blue">
                    <span class="dashboard-stat-label">Upcoming Events</span>
                    <strong class="dashboard-stat-value"><?= (int)$upcoming_events ?></strong>
                    <span class="dashboard-stat-detail">Scheduled today or later</span>
                </div>
                <div class="dashboard-stat-card stat-green">
                    <span class="dashboard-stat-label">Event Registrations</span>
                    <strong class="dashboard-stat-value"><?= (int)$event_registrations ?></strong>
                    <span class="dashboard-stat-detail">Pending and approved requests</span>
                </div>
                <div class="dashboard-stat-card stat-green">
                    <span class="dashboard-stat-label">Approved Registrations</span>
                    <strong class="dashboard-stat-value"><?= (int)$approved_event_registrations ?></strong>
                    <span class="dashboard-stat-detail">Approved requests for upcoming events</span>
                </div>
                <div class="dashboard-stat-card stat-amber">
                    <span class="dashboard-stat-label">Awaiting Approval</span>
                    <strong class="dashboard-stat-value"><?= (int)$pending_event_approvals ?></strong>
                    <span class="dashboard-stat-detail">Pending requests for upcoming events</span>
                    <?php if ($is_admin): ?>
                        <a class="btn dashboard-stat-action" href="index.php?page=reports&amp;approval_status=Pending">Review pending</a>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <div class="dashboard-actions">
            <a class="btn" href="index.php?page=events">Open Event Dashboard</a>
            <a class="btn" href="index.php?page=reports">View Reports</a>
        </div>
        <script src="assets/js/dashboard-attendance.js?v=20261208-live-refresh"></script>

    <?php elseif ($page === 'events'): ?>
        <h2>Event Dashboard<?= $is_admin ? '' : ' (View Only)' ?></h2>
        <?php if ($is_admin): ?>
            <div class="card">
                <h3>Create Event</h3>
                <form method="POST" action="index.php?page=events" class="form-inline" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="text" name="title" maxlength="150" placeholder="Event title" required>
                    <input type="date" name="event_date" required>
                    <input type="time" name="event_time">
                    <input type="text" name="location" maxlength="150" placeholder="Location" required>
                    <input type="number" name="slot_limit" min="1" step="1" placeholder="Slot limit" required>
                    <input type="text" name="description" maxlength="500" placeholder="Description (optional)">
                    <label class="event-image-field" for="event-image">
                        Event image (optional, JPG/PNG/WebP, max 5 MB)
                        <input id="event-image" type="file" name="event_image" accept="image/jpeg,image/png,image/webp">
                    </label>
                    <button type="submit" name="action_event_create" class="btn">Create Event</button>
                </form>
            </div>
        <?php endif; ?>
        <div class="card">
            <h3>Events, Capacity & Registration</h3>
            <table>
                <tr><th>Event</th><th>Date / Time</th><th>Location</th><th>Registered / Slots</th><th>Checked In</th><th>Registration</th><th><?= $is_admin ? 'Actions' : 'View' ?></th></tr>
                <?php
                $events = $pdo->query("
                    SELECT e.*,
                           (SELECT COUNT(*) FROM event_registrations er WHERE er.event_id = e.id AND er.approval_status IN ('Pending', 'Approved')) AS registration_count,
                           (SELECT COUNT(*) FROM event_registrations er WHERE er.event_id = e.id AND er.approval_status = 'Pending') AS pending_count,
                           (SELECT COUNT(*) FROM event_registrations er WHERE er.event_id = e.id AND er.checked_in_at IS NOT NULL) AS checked_in_count
                    FROM events e
                    ORDER BY e.event_date DESC, e.event_time DESC, e.id DESC
                ")->fetchAll();
                if (empty($events)):
                ?>
                    <tr><td colspan="7">Wala pang event. Gumawa ng event sa form sa itaas.</td></tr>
                <?php else: foreach ($events as $event): ?>
                    <tr>
                        <td>
                            <?php if (!empty($event['image_path'])): ?>
                                <img class="event-thumbnail" src="<?= htmlspecialchars($event['image_path'], ENT_QUOTES, 'UTF-8') ?>" alt="">
                            <?php endif; ?>
                            <strong><?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?></strong><br><small><?= htmlspecialchars($event['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></small>
                            <?php if ($is_admin): ?>
                                <form method="POST" action="index.php?page=events" class="event-image-form" enctype="multipart/form-data">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>">
                                    <label for="event-image-<?= (int)$event['id'] ?>"><?= !empty($event['image_path']) ? 'Replace image' : 'Add image' ?></label>
                                    <input id="event-image-<?= (int)$event['id'] ?>" type="file" name="event_image" accept="image/jpeg,image/png,image/webp" required>
                                    <button type="submit" name="action_event_image_update" class="btn">Upload image</button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($event['event_date'], ENT_QUOTES, 'UTF-8') ?><?= $event['event_time'] ? '<br>' . htmlspecialchars(substr($event['event_time'], 0, 5), ENT_QUOTES, 'UTF-8') : '' ?></td>
                        <td><?= htmlspecialchars($event['location'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= (int)$event['registration_count'] ?> / <?= (int)$event['slot_limit'] ?><br><small><?= (int)$event['pending_count'] ?> pending approval</small></td>
                        <td><?= (int)$event['checked_in_count'] ?></td>
                        <td><?= (int)$event['registration_open'] ? 'Open' : 'Closed' ?></td>
                        <td>
                            <a class="btn" href="index.php?page=event_attendance&amp;event_id=<?= (int)$event['id'] ?>"><?= $is_admin ? 'Event Take Attendance' : 'View Event Roster' ?></a>
                            <?php if ($is_admin): ?>
                                <a class="btn btn-success" href="index.php?action=register_event&amp;event_id=<?= (int)$event['id'] ?>" target="_blank" rel="noopener">Public Event Link</a>
                                <form method="POST" action="index.php?page=events" class="event-toggle-form">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>">
                                    <input type="hidden" name="registration_open" value="<?= (int)$event['registration_open'] ? '0' : '1' ?>">
                                    <button type="submit" name="action_event_toggle" class="btn <?= (int)$event['registration_open'] ? 'btn-danger' : 'btn-success' ?>"><?= (int)$event['registration_open'] ? 'Close Registration' : 'Open Registration' ?></button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </table>
            <?php if ($is_admin): ?>
                <p>Gamitin ang <strong>Public Event Link</strong> sa event row para direktang i-share ang registration page ng event na iyon.</p>
            <?php endif; ?>
        </div>

    <?php elseif ($page === 'event_attendance'): ?>
        <?php
            $event_id = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $event_stmt = $pdo->prepare('SELECT * FROM events WHERE id = ?');
            $event_stmt->execute([$event_id]);
            $selected_event = $event_stmt->fetch();
        ?>
        <h2><?= $is_admin ? 'Event Take Attendance & Roster' : 'Event Roster (View Only)' ?></h2>
        <?php if (!$selected_event): ?>
            <div class="card"><p>Hindi nahanap ang event.</p><a class="btn" href="index.php?page=events">Back to Events</a></div>
        <?php else: ?>
            <?php
                $roster_stmt = $pdo->prepare("
                    SELECT er.id AS registration_id, er.approval_status, m.member_code, m.first_name, m.last_name, m.department, er.registered_at, er.checked_in_at
                    FROM event_registrations er
                    JOIN members m ON m.id = er.member_id
                    WHERE er.event_id = ?
                    ORDER BY m.last_name, m.first_name
                ");
                $roster_stmt->execute([$event_id]);
                $event_roster = $roster_stmt->fetchAll();
                $eligible_event_member_codes = [];
                foreach ($event_roster as $roster_member) {
                    if ($roster_member['approval_status'] === 'Approved' && $roster_member['checked_in_at'] === null) {
                        $eligible_event_member_codes[] = $roster_member['member_code'];
                    }
                }
                $roster_count_stmt = $pdo->prepare("
                    SELECT
                        SUM(approval_status IN ('Pending', 'Approved')) AS active_count,
                        SUM(approval_status = 'Pending') AS pending_count
                    FROM event_registrations
                    WHERE event_id = ?
                ");
                $roster_count_stmt->execute([$event_id]);
                $roster_counts = $roster_count_stmt->fetch() ?: ['active_count' => 0, 'pending_count' => 0];
            ?>
            <div class="card">
                <h3><?= htmlspecialchars($selected_event['title'], ENT_QUOTES, 'UTF-8') ?></h3>
                <p><?= htmlspecialchars($selected_event['event_date'], ENT_QUOTES, 'UTF-8') ?>
                    <?= $selected_event['event_time'] ? ' at ' . htmlspecialchars(substr($selected_event['event_time'], 0, 5), ENT_QUOTES, 'UTF-8') : '' ?>
                    | <?= htmlspecialchars($selected_event['location'], ENT_QUOTES, 'UTF-8') ?>
                    | <?= (int)$roster_counts['active_count'] ?> / <?= (int)$selected_event['slot_limit'] ?> slots
                    | <?= (int)$roster_counts['pending_count'] ?> pending approval</p>
            </div>
            <?php if ($is_admin): ?>
            <div class="event-checkin-layout">
                <div class="card checkin-panel">
                    <h3>Scan Registered Member QR</h3>
                    <div
                        id="event-reader"
                        class="qr-reader"
                        data-eligible-member-codes="<?= htmlspecialchars(json_encode($eligible_event_member_codes, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>"
                    ></div>
                    <p id="event-scan-status" class="event-scan-status" role="status" aria-live="polite">
                        Only approved members who have not checked in can be scanned.
                    </p>
                </div>
                <div class="card checkin-panel">
                    <h3>Manual / Scanned Check-in</h3>
                    <form id="event-checkin-form" method="POST" action="index.php?page=event_attendance&amp;event_id=<?= $event_id ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="event_id" value="<?= $event_id ?>">
                        <label for="event_member_code">Member/Student ID</label>
                        <input type="text" id="event_member_code" class="checkin-input" name="member_code" maxlength="50" required>
                        <button type="submit" name="action_event_checkin" class="btn btn-success">Check In to This Event</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
            <div class="card">
                <h3>Registered Members<?= $is_admin ? '' : ' (View Only)' ?></h3>
                <div class="table-scroll">
                <table>
                    <tr><th>Member ID</th><th>Name</th><th>Department</th><th>Registered</th><th>Approval</th><th>Event Attendance</th><?php if ($is_admin): ?><th>Actions</th><?php endif; ?></tr>
                    <?php if (empty($event_roster)): ?>
                        <tr><td colspan="<?= $is_admin ? '7' : '6' ?>">Wala pang member na naka-register sa event na ito.</td></tr>
                    <?php else: foreach ($event_roster as $roster_member): ?>
                        <?php $event_status = event_checkin_status($roster_member['checked_in_at'], $selected_event['event_date'], $selected_event['event_time']); ?>
                        <tr>
                            <td><?= htmlspecialchars($roster_member['member_code'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($roster_member['first_name'] . ' ' . $roster_member['last_name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($roster_member['department'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($roster_member['registered_at'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><span class="status-badge <?= $roster_member['approval_status'] === 'Approved' ? 'status-present' : ($roster_member['approval_status'] === 'Rejected' ? 'status-absent' : 'status-late') ?>"><?= htmlspecialchars($roster_member['approval_status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td>
                                <span class="status-badge <?= attendance_status_class($event_status) ?>"><?= htmlspecialchars($event_status, ENT_QUOTES, 'UTF-8') ?></span>
                                <?php if ($roster_member['checked_in_at']): ?><br><small><?= htmlspecialchars($roster_member['checked_in_at'], ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?>
                            </td>
                            <?php if ($is_admin): ?><td>
                                <?php if ($roster_member['approval_status'] === 'Pending'): ?>
                                    <?php foreach (['Approved' => 'Approve', 'Rejected' => 'Reject'] as $next_status => $button_label): ?>
                                        <form method="POST" action="index.php?page=event_attendance&amp;event_id=<?= $event_id ?>" class="inline-registration-form">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="event_id" value="<?= $event_id ?>">
                                            <input type="hidden" name="registration_id" value="<?= (int)$roster_member['registration_id'] ?>">
                                            <input type="hidden" name="approval_status" value="<?= $next_status ?>">
                                            <button type="submit" name="action_event_registration_approval" class="btn <?= $next_status === 'Approved' ? 'btn-success' : 'btn-danger' ?>"><?= $button_label ?></button>
                                        </form>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <form method="POST" action="index.php?page=event_attendance&amp;event_id=<?= $event_id ?>" data-confirm="Sigurado ka bang aalisin ang member na ito sa event roster? Mabubura rin ang check-in record nito.">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="event_id" value="<?= $event_id ?>">
                                    <input type="hidden" name="registration_id" value="<?= (int)$roster_member['registration_id'] ?>">
                                    <button type="submit" name="action_event_registration_delete" class="btn btn-danger">Delete</button>
                                </form>
                            </td><?php endif; ?>
                        </tr>
                    <?php endforeach; endif; ?>
                </table>
                </div>
                <p>Event status: Present kung naka-check in bago o eksakto sa oras ng event; Late kung pagkatapos ng oras ng event. Kung walang itinakdang oras ang event, Present ang status ng naka-check in.</p>
                <?php if ($is_admin): ?><p>Pending registrations reserve a slot. Only approved members can check in; rejecting a request releases its reserved slot.</p><?php endif; ?>
            </div>
            <?php if ($is_admin): ?>
            <script src="assets/js/event-qr-scanner.js?v=20261208-validated-auto-checkin-v2"></script>
            <?php endif; ?>
        <?php endif; ?>

    <?php elseif ($page === 'members'): ?>
        <!-- MODULE 2: INFORMATION MANAGEMENT & AUTO QR GENERATOR -->
        <h2>Information Management<?= $is_admin ? ' & Auto QR Generator' : ' (View Only)' ?></h2>

        <?php if ($is_admin): ?>
        <div class="card">
            <h3>Add New Member (Auto QR Generation)</h3>
            <p>Or share the <a href="index.php?action=register_member" target="_blank" rel="noopener">public member registration form</a>.</p>
            <form method="POST" action="index.php?page=members" class="form-inline">
                <input type="text" name="member_code" placeholder="Member/Student ID" required>
                <input type="text" name="first_name" placeholder="First Name" required>
                <input type="text" name="last_name" placeholder="Last Name" required>
                <input type="text" name="department" placeholder="Department/Course" required>
                <select name="year_level" aria-label="Year level" required>
                    <option value="">Year Level</option>
                    <option value="1">1st Year</option>
                    <option value="2">2nd Year</option>
                    <option value="3">3rd Year</option>
                    <option value="4">4th Year</option>
                </select>
                <select name="section" aria-label="Section" required>
                    <option value="">Section</option>
                    <option value="A">A</option>
                    <option value="B">B</option>
                </select>
                <button type="submit" name="action_member_add" class="btn">Add Record</button>
            </form>
        </div>
        <?php endif; ?>

        <div class="card">
            <h3>Members Directory</h3>
            <table>
                <tr>
                    <th>QR Code</th>
                    <th>ID Code</th>
                    <th>Full Name</th>
                    <th>Department</th>
                    <th>Year &amp; Section</th>
                    <?php if ($is_admin): ?><th>Actions</th><?php endif; ?>
                </tr>
                <?php
                $members = $pdo->query("SELECT * FROM members ORDER BY id DESC")->fetchAll();
                foreach ($members as $m):
                    $qr_api_url = "https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=" . urlencode($m['member_code']);
                ?>
                <tr>
                    <td>
                        <img src="<?= $qr_api_url ?>" alt="QR Code" class="qr-img"><br>
                        <a href="<?= $qr_api_url ?>" target="_blank" class="qr-download">Download/Print</a>
                    </td>
                    <td><strong><?= htmlspecialchars($m['member_code']) ?></strong></td>
                    <td><?= htmlspecialchars($m['first_name'] . ' ' . $m['last_name']) ?></td>
                    <td><?= htmlspecialchars($m['department']) ?></td>
                    <td><?= $m['year_level'] !== null && $m['section'] !== null ? (int)$m['year_level'] . htmlspecialchars($m['section'], ENT_QUOTES, 'UTF-8') : 'Not set' ?></td>
                    <?php if ($is_admin): ?>
                    <td>
                        <a href="index.php?page=members&action_member_delete=<?= $m['id'] ?>" class="btn btn-danger" data-confirm="Sigurado ka bang gusto mong burahin ito?">Delete</a>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>


    <?php elseif ($page === 'attendance'): ?>
        <!-- MODULE: QR SCANNER & MANUAL ATTENDANCE -->
        <?php if ($is_admin): ?>
        <h2>Take Attendance</h2>

        <div class="attendance-layout">
            <!-- Camera Scanner Card -->
            <div class="card checkin-panel">
                <h3>Scan Student QR Code</h3>
                <div id="reader" class="qr-reader"></div>
            </div>

            <!-- Manual Submission Form -->
            <div class="card checkin-panel">
                <h3>Manual / Scanned Entry</h3>
                <form id="attendance-form" method="POST" action="index.php?page=attendance">
                    <p>
                        <label>Student ID / Scanned Code:</label><br>
                        <input type="text" id="member_code_input" class="attendance-code-input" name="member_code" placeholder="Scan or enter ID" required>
                    </p>
                    <p class="attendance-time-note">
                        Time In and automatic status use Philippine Time (PHT, UTC+8). Present before <?= htmlspecialchars(ATTENDANCE_LATE_CUTOFF, ENT_QUOTES, 'UTF-8') ?>; Late after that.
                    </p>
                    <button type="submit" name="action_take_attendance" class="btn btn-success attendance-submit">Submit Attendance</button>
                </form>
            </div>
        </div>

        <script src="assets/js/attendance-qr-scanner.js?v=20261027"></script>
        <?php else: ?>
        <h2>Attendance (View Only)</h2>
        <div class="card">
            <p>Staff accounts cannot record or edit attendance. Use Reports to view attendance records.</p>
            <a class="btn" href="index.php?page=reports">View Attendance Reports</a>
        </div>
        <?php endif; ?>


    <?php elseif ($page === 'reports'): ?>
        <!-- MODULE 3: REPORTS -->
        <h2>Attendance Reports</h2>
        <?php $selected_date = $_GET['filter_date'] ?? date('Y-m-d'); ?>
        <div class="card">
            <form method="GET" action="index.php" class="form-inline">
                <input type="hidden" name="page" value="reports">
                <label>Filter Date: </label>
                <input type="date" name="filter_date" value="<?= $selected_date ?>">
                <button type="submit" class="btn">Apply Filter</button>
            </form>
        </div>

        <div class="card">
            <h3>Records for Date: <?= htmlspecialchars($selected_date) ?></h3>
            <table>
                <tr><th>Member Code</th><th>Name</th><th>Department</th><th>Status</th><th>Time In (PHT, UTC+8)</th><?php if ($is_admin): ?><th>Action</th><?php endif; ?></tr>
                <?php
                $stmt = $pdo->prepare("
                    SELECT a.*, m.member_code, m.first_name, m.last_name, m.department 
                    FROM attendance a 
                    JOIN members m ON a.member_id = m.id 
                    WHERE a.attendance_date = ?
                    ORDER BY a.time_in ASC
                ");
                $stmt->execute([$selected_date]);
                $records = $stmt->fetchAll();

                if (empty($records)) {
                    echo "<tr><td colspan='" . ($is_admin ? '6' : '5') . "'>Walang records para sa petsang ito.</td></tr>";
                } else {
                    foreach ($records as $r):
                ?>
                <tr>
                    <td><?= htmlspecialchars($r['member_code']) ?></td>
                    <td><?= htmlspecialchars($r['first_name'] . ' ' . $r['last_name']) ?></td>
                    <td><?= htmlspecialchars($r['department']) ?></td>
                    <td><span class="status-badge <?= attendance_status_class($r['status']) ?>"><?= htmlspecialchars($r['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td><?= htmlspecialchars($r['time_in']) ?></td>
                    <?php if ($is_admin): ?>
                    <td>
                        <form method="POST" action="index.php?page=reports" data-confirm="Sigurado ka bang buburahin ang attendance record na ito?">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="attendance_id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="filter_date" value="<?= htmlspecialchars($selected_date, ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" name="action_attendance_delete" class="btn btn-danger">Delete</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; } ?>
            </table>
        </div>

        <?php
            $report_event_id = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT);
            $report_event_id = is_int($report_event_id) && $report_event_id > 0 ? $report_event_id : 0;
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
            $report_events = $pdo->query('SELECT id, title, event_date FROM events ORDER BY event_date DESC, title')->fetchAll();
            $event_report_conditions = [];
            $event_report_params = [];
            if ($report_event_id > 0) {
                $event_report_conditions[] = 'e.id = ?';
                $event_report_params[] = $report_event_id;
            }
            if ($report_approval_status !== '') {
                $event_report_conditions[] = 'er.approval_status = ?';
                $event_report_params[] = $report_approval_status;
            }
            if ($event_date_from !== '') {
                $event_report_conditions[] = 'e.event_date >= ?';
                $event_report_params[] = $event_date_from;
            }
            if ($event_date_to !== '') {
                $event_report_conditions[] = 'e.event_date <= ?';
                $event_report_params[] = $event_date_to;
            }
            $event_report_sql = "
                SELECT e.id AS event_id, e.title AS event_title, e.event_date,
                       m.member_code, m.first_name, m.last_name, m.department,
                       er.registered_at, er.approval_status, er.checked_in_at
                FROM event_registrations er
                JOIN events e ON e.id = er.event_id
                JOIN members m ON m.id = er.member_id
            ";
            if ($event_report_conditions) {
                $event_report_sql .= ' WHERE ' . implode(' AND ', $event_report_conditions);
            }
            $event_report_sql .= ' ORDER BY e.event_date DESC, e.title, m.last_name, m.first_name';
            $event_report_stmt = $pdo->prepare($event_report_sql);
            $event_report_stmt->execute($event_report_params);
            $event_report_records = $event_report_stmt->fetchAll();
        ?>
        <div class="card">
            <h3>Event Registration Report</h3>
            <form method="GET" action="index.php" class="form-inline">
                <input type="hidden" name="page" value="reports">
                <input type="hidden" name="filter_date" value="<?= htmlspecialchars((string)$selected_date, ENT_QUOTES, 'UTF-8') ?>">
                <label for="report-event-id">Event</label>
                <select id="report-event-id" name="event_id">
                    <option value="0">All events</option>
                    <?php foreach ($report_events as $report_event): ?>
                        <option value="<?= (int)$report_event['id'] ?>" <?= $report_event_id === (int)$report_event['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($report_event['title'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($report_event['event_date'], ENT_QUOTES, 'UTF-8') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <label for="event-date-from">Event date from</label>
                <input id="event-date-from" type="date" name="event_date_from" value="<?= htmlspecialchars($event_date_from, ENT_QUOTES, 'UTF-8') ?>">
                <label for="event-date-to">to</label>
                <input id="event-date-to" type="date" name="event_date_to" value="<?= htmlspecialchars($event_date_to, ENT_QUOTES, 'UTF-8') ?>">
                <label for="approval-status-filter">Approval</label>
                <select id="approval-status-filter" name="approval_status">
                    <option value="">All statuses</option>
                    <?php foreach (['Pending', 'Approved', 'Rejected'] as $status_option): ?>
                        <option value="<?= $status_option ?>" <?= $report_approval_status === $status_option ? 'selected' : '' ?>><?= $status_option ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn">Filter Event Report</button>
                <a class="btn" href="index.php?page=reports">Clear Filters</a>
            </form>
            <div class="table-scroll">
                <table>
                    <tr><th>Event</th><th>Event Date</th><th>Member ID</th><th>Name</th><th>Department</th><th>Registered</th><th>Approval</th><th>Event Check-in</th><?php if ($is_admin): ?><th>Action</th><?php endif; ?></tr>
                    <?php if (!$event_report_records): ?>
                        <tr><td colspan="<?= $is_admin ? '9' : '8' ?>">Walang event registration na tumutugma sa filters.</td></tr>
                    <?php else: foreach ($event_report_records as $event_record): ?>
                        <tr>
                            <td><?= htmlspecialchars($event_record['event_title'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($event_record['event_date'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($event_record['member_code'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($event_record['first_name'] . ' ' . $event_record['last_name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($event_record['department'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($event_record['registered_at'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><span class="status-badge <?= $event_record['approval_status'] === 'Approved' ? 'status-present' : ($event_record['approval_status'] === 'Rejected' ? 'status-absent' : 'status-late') ?>"><?= htmlspecialchars($event_record['approval_status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td><?= $event_record['checked_in_at'] ? htmlspecialchars($event_record['checked_in_at'], ENT_QUOTES, 'UTF-8') : 'Not checked in' ?></td>
                            <?php if ($is_admin): ?>
                                <td><a class="btn" href="index.php?page=event_attendance&amp;event_id=<?= (int)$event_record['event_id'] ?>">Manage</a></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; endif; ?>
                </table>
            </div>
        </div>

    <?php elseif ($page === 'users'): ?>
        <!-- MODULE 4: USER MANAGEMENT -->
        <h2>Officers<?= $is_admin ? '' : ' (View Only)' ?></h2>

        <?php if ($is_super_admin): ?>
        <div class="card">
            <h3>Create Officer</h3>
            <form method="POST" action="index.php?page=users" class="form-inline">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="text" name="username" placeholder="Username" required>
                <input type="password" name="password" placeholder="Password" required>
                <input type="text" name="full_name" placeholder="Full Name" required>
                <select name="role">
                    <option value="Staff">Staff</option>
                    <option value="Committees">Committees</option>
                    <option value="President">President</option>
                    <option value="Vice President">Vice President</option>
                </select>
                <button type="submit" name="action_user_add" class="btn">Create Account</button>
            </form>
        </div>
        <?php endif; ?>

        <div class="card">
            <h3>Officers List</h3>
            <table>
                <tr><th>Username</th><th>Full Name</th><th>Role</th><th>Created At</th><?php if ($is_admin): ?><th>Actions</th><?php endif; ?></tr>
                <?php
                $users = $pdo->query("SELECT * FROM users ORDER BY id DESC")->fetchAll();
                foreach ($users as $u):
                ?>
                <tr>
                    <td><?= htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($u['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($u['role'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= $u['created_at'] ?></td>
                    <?php if ($is_admin): ?>
                    <td>
                        <?php if ($u['role'] !== 'Super Admin'): ?>
                            <form method="POST" action="index.php?page=users" class="form-inline">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action_user_update" value="<?= (int)$u['id'] ?>">
                                <input type="text" name="username" value="<?= htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8') ?>" maxlength="50" required aria-label="Username">
                                <input type="text" name="full_name" value="<?= htmlspecialchars($u['full_name'], ENT_QUOTES, 'UTF-8') ?>" maxlength="100" required aria-label="Full name">
                                <select name="role" aria-label="Role">
                                    <option value="Staff" <?= $u['role'] === 'Staff' ? 'selected' : '' ?>>Staff</option>
                                    <option value="Committees" <?= $u['role'] === 'Committees' ? 'selected' : '' ?>>Committees</option>
                                    <option value="President" <?= $u['role'] === 'President' ? 'selected' : '' ?>>President</option>
                                    <option value="Vice President" <?= $u['role'] === 'Vice President' ? 'selected' : '' ?>>Vice President</option>
                                </select>
                                <input type="password" name="password" placeholder="New password (optional)" maxlength="4096" aria-label="New password, optional">
                                <button type="submit" class="btn">Save Changes</button>
                            </form>
                            <?php if ($is_super_admin && (int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                                <form method="POST" action="index.php?page=users" data-confirm="Burahin ang user?">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action_user_delete" value="<?= (int)$u['id'] ?>">
                                    <button type="submit" class="btn btn-danger">Delete</button>
                                </form>
                            <?php endif; ?>
                        <?php else: ?>
                            <em class="protected-account-label">Protected Super Admin</em>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>


    <?php elseif ($page === 'logs'): ?>
        <!-- MODULE 5: AUDIT TRAIL / ACTIVITY LOGS -->
        <h2>Activity Logs</h2>
        <div class="card">
            <table>
                <tr><th>Timestamp</th><th>User</th><th>Action</th><th>Details</th><th>Date</th></tr>
                <?php
                $logs = $pdo->query("
                    SELECT l.*, u.username 
                    FROM activity_logs l 
                    LEFT JOIN users u ON l.user_id = u.id 
                    ORDER BY l.created_at DESC 
                    LIMIT 50
                ")->fetchAll();

                foreach ($logs as $log):
                ?>
                <tr>
                    <td><?= $log['created_at'] ?></td>
                    <td><?= htmlspecialchars($log['username'] ?? 'System') ?></td>
                    <td><strong class="log-action"><?= htmlspecialchars($log['action']) ?></strong></td>
                    <td><?= htmlspecialchars($log['details']) ?></td>
                    <td><?= htmlspecialchars(substr((string)$log['created_at'], 0, 10), ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>

    </div>
    <script src="assets/js/ui-actions.js?v=20261027"></script>
</body>
</html>