<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>New Member Registration - Digital Attendance System</title>
    <link rel="stylesheet" href="assets/css/member-registration.css?v=20261213-official-btn">
    <link rel="stylesheet" href="assets/css/onepass-button.css?v=20261213-official-btn">
</head>
<body>
    <div class="login-card">
        <h2>New Member Registration</h2>
        <?php if (!empty($onepass_error)): ?>
            <div class="alert"><?= htmlspecialchars($onepass_error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($member_registration_success): ?>
            <div class="qr-result">
                <div class="alert success">Matagumpay na na-sync ang OnePass member record mo. Maaari mo nang gamitin ito sa event registration at attendance gamit ang iyong OnePass Digital ID QR.</div>
                <?php if (!empty($registered_member)): ?>
                    <div class="member-record-summary">
                        <p><strong>Student ID:</strong> <?= htmlspecialchars((string)$registered_member['member_code'], ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Name:</strong> <?= htmlspecialchars(trim((string)$registered_member['first_name'] . ' ' . (string)$registered_member['last_name']), ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Department/Course:</strong> <?= htmlspecialchars((string)$registered_member['department'], ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Year &amp; Section:</strong> <?= $registered_member['year_level'] !== null && $registered_member['section'] !== null ? (int)$registered_member['year_level'] . htmlspecialchars((string)$registered_member['section'], ENT_QUOTES, 'UTF-8') : 'Not set in OnePass' ?></p>
                        <?php if (!empty($registered_member['onepass_member_number'])): ?>
                            <p><strong>OnePass Serial:</strong> <?= htmlspecialchars((string)$registered_member['onepass_member_number'], ENT_QUOTES, 'UTF-8') ?></p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <div class="qr-actions">
                    <a href="index.php?action=register_event"><span class="qr-action-label">Sign Up for an Event</span></a>
                </div>
                <p>Para sa attendance at event check-in, gamitin ang QR sa iyong OnePass Digital ID — hindi na ginagamit ang local QR codes dito.</p>
            </div>
        <?php elseif ($onepass_configured && $onepass_student_id !== ''): ?>
            <div class="onepass-verified">
                <?php if (!empty($onepass_verified_photo_url)): ?>
                    <img class="onepass-avatar" src="<?= htmlspecialchars($onepass_verified_photo_url, ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy" referrerpolicy="no-referrer">
                <?php endif; ?>
                <span>Verified with OnePass<?= !empty($onepass_verified_name) ? ' — ' . htmlspecialchars($onepass_verified_name, ENT_QUOTES, 'UTF-8') : '' ?><?= !empty($onepass_verified_member_number) ? ' · ' . htmlspecialchars($onepass_verified_member_number, ENT_QUOTES, 'UTF-8') : '' ?></span>
                <a href="index.php?action=onepass_clear&amp;return=member&amp;add_account=1">Use another account</a>
            </div>
            <div class="alert success">Naka-sync na ang verified OnePass record mo bilang member. <a href="index.php?action=register_event" style="color:#14532d;text-decoration:underline">Sign up for an event</a> na.</div>
        <?php elseif ($onepass_configured): ?>
            <p>Ang member registration ay OnePass-only. Mag-sign in gamit ang iyong OnePass account at awtomatikong gagawin o i-a-update ang member record mo mula sa verified OnePass profile mo — wala nang manual na form na pupunan.</p>
            <p><?php $onepass_button_href = 'index.php?action=onepass_login&return=member'; include __DIR__ . '/onepass-button.php'; unset($onepass_button_href); ?></p>
            <p class="onepass-help">Kailangan ng active, verified OnePass account. Ang Student ID, pangalan, course, year level, at section ay manggagaling sa OnePass.</p>
        <?php else: ?>
            <div class="alert">Hindi pa naka-configure ang OnePass sign-in. Kailangang mag-sign in gamit ang OnePass para maging member — subukan ulit mamaya.</div>
        <?php endif; ?>
        <?php if (!empty($onepass_trust_badge_url)): ?>
            <p class="onepass-badge"><img src="<?= htmlspecialchars($onepass_trust_badge_url, ENT_QUOTES, 'UTF-8') ?>" alt="Verified by ICS OnePass" height="24" loading="lazy" onerror="this.parentElement.style.display='none'"></p>
        <?php endif; ?>
        <p class="qr-result back-login"><a class="back-login-btn" href="index.php">Back to Login</a></p>
    </div>
    <script src="assets/js/ui-actions.js?v=20261027"></script>
</body>
</html>
