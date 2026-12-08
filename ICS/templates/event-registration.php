<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Event Registration - Digital Attendance System</title>
    <link rel="stylesheet" href="assets/css/event-registration.css?v=20261208-onepass-event-registration">
</head>
<body>
    <div class="login-card">
        <h2>Event Registration</h2>
        <?php if ($registered_event_member_code !== '' && $registered_event_title !== ''): ?>
            <div class="alert success">Naisumite ang registration request mo para sa <?= htmlspecialchars($registered_event_title, ENT_QUOTES, 'UTF-8') ?>. Naka-reserve ang slot habang pending; hintayin ang approval ng officer bago mag-check in.</div>
        <?php else: ?>
            <?php if ($event_registration_error !== ''): ?>
                <div class="alert"><?= htmlspecialchars($event_registration_error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if ($onepass_error !== ''): ?>
                <div class="alert"><?= htmlspecialchars($onepass_error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if (empty($available_events)): ?>
                <div class="alert">Walang available na event o ubos na ang slots.</div>
            <?php else: ?>
                <form method="POST" action="index.php?action=register_event<?= $has_scoped_event ? '&amp;event_id=' . $public_event_id : '' ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <fieldset class="form-group event-registration-fieldset">
                        <legend><?= $has_scoped_event ? 'Event' : 'Pumili ng Event' ?></legend>
                        <div class="event-choice-list">
                            <?php foreach ($available_events as $event): ?>
                                <label class="event-choice">
                                    <input type="radio" name="event_id" value="<?= (int)$event['id'] ?>" <?= $selected_event_id === (int)$event['id'] ? 'checked' : '' ?> required>
                                    <?php if (!empty($event['image_path'])): ?>
                                        <img class="event-choice-image" src="<?= htmlspecialchars($event['image_path'], ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy">
                                    <?php endif; ?>
                                    <span class="event-choice-title"><?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="event-choice-details">
                                        <?= htmlspecialchars($event['event_date'], ENT_QUOTES, 'UTF-8') ?><?= $event['event_time'] ? ' · ' . htmlspecialchars(substr($event['event_time'], 0, 5), ENT_QUOTES, 'UTF-8') : '' ?><br>
                                        <?= htmlspecialchars($event['location'], ENT_QUOTES, 'UTF-8') ?><br>
                                        <?php if (!empty($event['description'])): ?><?= htmlspecialchars($event['description'], ENT_QUOTES, 'UTF-8') ?><br><?php endif; ?>
                                        <?= (int)$event['slot_limit'] - (int)$event['registration_count'] ?> slot(s) available · Officer approval required
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <div class="form-group">
                        <label for="member_code">Member/Student ID</label>
                        <?php if ($onepass_configured && $onepass_student_id === ''): ?>
                            <a class="onepass-sign-in" href="index.php?action=onepass_login<?= $has_scoped_event ? '&amp;event_id=' . (int)$public_event_id : '' ?>">Sign in with OnePass</a>
                            <p class="onepass-help">Verify your student ID with OnePass and fill it in automatically. You may still enter your ID manually.</p>
                        <?php elseif (!$onepass_configured): ?>
                            <p class="onepass-setup-note">OnePass sign-in is being configured. You can still enter your Member/Student ID.</p>
                        <?php else: ?>
                            <div class="onepass-verified">
                                <span>Verified with OnePass</span>
                                <a href="index.php?action=onepass_clear">Use another account</a>
                            </div>
                        <?php endif; ?>
                        <input id="member_code" type="text" name="member_code" maxlength="50" value="<?= htmlspecialchars($event_member_code, ENT_QUOTES, 'UTF-8') ?>" <?= $onepass_student_id !== '' ? 'readonly' : '' ?> required>
                    </div>
                    <button type="submit" name="register_event_btn" class="btn-submit">Sign up for an event</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <p class="back-login"><a class="back-login-btn" href="index.php">Back to Login</a></p>
    </div>
</body>
</html>
