<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>New Member Registration - Digital Attendance System</title>
    <link rel="stylesheet" href="assets/css/member-registration.css?v=20261208-qr-action-label">
</head>
<body>
    <div class="login-card">
        <h2>New Member Registration</h2>
        <?php if ($member_registration_success): ?>
            <?php $qr_api_url = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=' . urlencode($registered_member_code); ?>
            <div class="qr-result">
                <div class="alert success">Matagumpay na nakapag-register. Narito ang iyong member QR code.</div>
                <img src="<?= htmlspecialchars($qr_api_url, ENT_QUOTES, 'UTF-8') ?>" alt="Member QR code">
                <div class="qr-actions">
                    <a href="<?= htmlspecialchars($qr_api_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"><span class="qr-action-label">Download QR Code</span></a>
                    <button type="button" class="print-action">Print QR Code</button>
                </div>
            </div>
        <?php else: ?>
            <?php if ($member_registration_error): ?>
                <div class="alert"><?= htmlspecialchars($member_registration_error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <form method="POST" action="index.php?action=register_member">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="form-group">
                    <label for="member_code">Member/Student ID</label>
                    <input id="member_code" type="text" name="member_code" maxlength="50" value="<?= htmlspecialchars($member_code, ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="form-group">
                    <label for="first_name">First Name</label>
                    <input id="first_name" type="text" name="first_name" maxlength="50" value="<?= htmlspecialchars($first_name, ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="form-group">
                    <label for="last_name">Last Name</label>
                    <input id="last_name" type="text" name="last_name" maxlength="50" value="<?= htmlspecialchars($last_name, ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="form-group">
                    <label for="department">Department/Course</label>
                    <input id="department" type="text" name="department" maxlength="100" value="<?= htmlspecialchars($department, ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="form-group">
                    <label for="year_level">Year Level</label>
                    <select id="year_level" name="year_level" required>
                        <option value="">Pumili ng year level</option>
                        <?php foreach (['1' => '1st Year', '2' => '2nd Year', '3' => '3rd Year', '4' => '4th Year'] as $value => $label): ?>
                            <option value="<?= $value ?>" <?= $year_level === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="section">Section</label>
                    <select id="section" name="section" required>
                        <option value="">Pumili ng section</option>
                        <?php foreach (['A', 'B'] as $section_option): ?>
                            <option value="<?= $section_option ?>" <?= $section === $section_option ? 'selected' : '' ?>><?= $section_option ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" name="register_member_btn" class="btn-submit">Register Member</button>
            </form>
        <?php endif; ?>
        <p class="qr-result back-login"><a class="back-login-btn" href="index.php">Back to Login</a></p>
    </div>
    <script src="assets/js/ui-actions.js?v=20261027"></script>
</body>
</html>
