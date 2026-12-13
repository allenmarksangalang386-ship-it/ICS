<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Login - Digital Attendance System</title>
    <link rel="stylesheet" href="assets/css/login.css?v=20261203-members-bottom">
    <link rel="stylesheet" href="assets/css/onepass-button.css?v=20261213-official-btn">
</head>
<body>
    <div class="login-card">
        <img class="login-logo" src="ics-logo.png" alt="Integrated Computer Society logo">
        <h2><?= $pending_super_admin ? 'Super Admin Security Check' : 'User Login' ?></h2>
        <?php if ($login_error): ?>
            <div class="alert"><?= htmlspecialchars($login_error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($pending_super_admin): ?>
            <p>Account: <strong><?= htmlspecialchars($pending_super_admin['username'], ENT_QUOTES, 'UTF-8') ?></strong></p>
            <?php if ($pending_super_admin['super_admin_password_hash'] === null): ?>
                <p>Itakda ang hiwalay na pangalawang password. Kailangan itong hindi bababa sa 12 character at iba sa iyong login password.</p>
                <form method="POST" action="index.php?super_admin_step=1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-group">
                        <label for="primary_password">Kasalukuyang login password</label>
                        <input id="primary_password" type="password" name="primary_password" autocomplete="current-password" maxlength="4096" required>
                    </div>
                    <div class="form-group">
                        <label for="second_password">Bagong pangalawang password</label>
                        <input id="second_password" type="password" name="second_password" autocomplete="new-password" minlength="12" maxlength="4096" required>
                    </div>
                    <div class="form-group">
                        <label for="confirm_second_password">Kumpirmahin ang pangalawang password</label>
                        <input id="confirm_second_password" type="password" name="confirm_second_password" autocomplete="new-password" minlength="12" maxlength="4096" required>
                    </div>
                    <button type="submit" name="super_admin_setup_btn" class="btn-submit">I-save at Magpatuloy</button>
                </form>
            <?php else: ?>
                <p>Ilagay ang hiwalay mong pangalawang password upang magpatuloy.</p>
                <form method="POST" action="index.php?super_admin_step=1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-group">
                        <label for="second_password">Pangalawang password</label>
                        <input id="second_password" type="password" name="second_password" autocomplete="current-password" maxlength="4096" required autofocus>
                    </div>
                    <button type="submit" name="super_admin_verify_btn" class="btn-submit">I-verify at Mag-login</button>
                </form>
            <?php endif; ?>
            <p><a href="index.php?cancel_super_admin_login=1">Kanselahin at bumalik sa login</a></p>
        <?php else: ?>
            <form id="login-form" method="POST" action="index.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="form-group">
                    <label>Username</label>
                    <input type="text" name="username" autocomplete="username" required>
                </div>
                <div class="form-group">
                    <label>Password</label>
                    <input type="password" name="password" autocomplete="current-password" required>
                </div>
                <button type="submit" name="login_btn" class="btn-submit">Login</button>
            </form>
            <button type="button" class="member-drawer-toggle" aria-expanded="false" aria-controls="member-drawer">
                For Members
                <span aria-hidden="true">›</span>
            </button>
            <aside id="member-drawer" class="member-drawer" aria-labelledby="member-drawer-title" aria-hidden="true" inert>
                <button type="button" class="member-drawer-close" aria-label="Close member options">×</button>
                <h3 id="member-drawer-title">For Members</h3>
                <?php if (!empty($onepass_configured)): ?>
                    <p><?php $onepass_button_href = 'index.php?action=onepass_login&return=member'; include __DIR__ . '/onepass-button.php'; unset($onepass_button_href); ?></p>
                <?php endif; ?>
                <a class="member-option-link" href="index.php?action=register_member">
                    New to the org
                    <span>New member? Create your member profile.</span>
                </a>
                <a class="member-option-link" href="index.php?action=register_event">
                    Sign up for an event
                    <span>Already a member? Choose an available event.</span>
                </a>
                <a class="member-option-link" href="index.php?page=public_events">
                    View upcoming events
                    <span>Browse event details and remaining slots before registering.</span>
                </a>
            </aside>
        <?php endif; ?>
        <?php if (!empty($onepass_trust_badge_url)): ?>
            <p class="onepass-badge"><img src="<?= htmlspecialchars($onepass_trust_badge_url, ENT_QUOTES, 'UTF-8') ?>" alt="Verified by ICS OnePass" height="24" loading="lazy" style="margin-top:12px" onerror="this.parentElement.style.display='none'"></p>
        <?php endif; ?>
    </div>
    <div id="login-loading" class="login-loading" role="status" aria-live="polite" hidden>
        <img src="ics-logo.png" alt="">
        <span class="login-loading-spinner" aria-hidden="true"></span>
        <p>Logging in, please wait...</p>
    </div>
    <script src="assets/js/login.js?v=20261203-members-toggle"></script>
</body>
</html>
