<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Upcoming Events - Digital Attendance System</title>
    <link rel="stylesheet" href="assets/css/public-events.css?v=20261202-event-images-1">
</head>
<body>
    <main class="events-page">
        <header class="events-header">
            <div class="events-brand">
                <img src="ics-logo.png" alt="Integrated Computer Society logo">
                <div>
                    <strong>Integrated Computer Society</strong>
                    <p>Digital Attendance System</p>
                </div>
            </div>
            <a href="index.php">Back to Login</a>
        </header>
        <section aria-labelledby="events-title">
            <div class="events-heading">
                <h1 id="events-title">Upcoming Events</h1>
                <p>Tingnan ang mga event na bukas pa ang registration at mag-register gamit ang iyong Member/Student ID.</p>
            </div>
            <p id="events-status" class="events-message" role="status" aria-live="polite">Naglo-load ng events...</p>
            <div id="event-list" class="event-list"></div>
        </section>
    </main>
    <script src="assets/js/public-events.js?v=20261202-event-images-1"></script>
</body>
</html>
