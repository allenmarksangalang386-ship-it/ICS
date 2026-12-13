(function () {
    const reader = document.getElementById('event-reader');
    const memberCodeInput = document.getElementById('event_member_code');
    const checkinForm = document.getElementById('event-checkin-form');
    const status = document.getElementById('event-scan-status');
    if (!reader || !memberCodeInput || !checkinForm || !status) {
        return;
    }

    if (typeof Html5QrcodeScanner !== 'function') {
        status.classList.add('error');
        status.textContent = 'QR scanner is unavailable. Scan a OnePass QR when the scanner is available.';
        console.error('Html5QrcodeScanner is unavailable.');
        return;
    }

    const submitButton = checkinForm.querySelector('[name="action_event_checkin"]');
    let checkinSubmitting = false;

    function onEventScanSuccess(decodedText) {
        if (checkinSubmitting) {
            return;
        }

        // OnePass-QR-only gate: local QR codes are rejected instantly on
        // the device; OnePass payloads go to the server, which verifies
        // membership with OnePass and enforces the approved roster there.
        const onepassPayload = window.OnePassQR ? window.OnePassQR.parse(decodedText) : null;
        if (!onepassPayload) {
            status.classList.add('error');
            status.textContent = 'OnePass QR required. Local QR codes are no longer accepted — scan the student OnePass Digital ID QR.';
            return;
        }

        if (!checkinForm.reportValidity()) {
            return;
        }
        if (!submitButton) {
            status.classList.add('error');
            status.textContent = 'Check-in form is unavailable.';
            console.error('Event check-in submit button is missing.');
            return;
        }

        window.OnePassQR.applyToForm(checkinForm, onepassPayload);
        memberCodeInput.value = onepassPayload.query;
        status.classList.remove('error');
        status.textContent = 'OnePass QR detected. Verifying with OnePass…';
        checkinSubmitting = true;
        checkinForm.requestSubmit(submitButton);
    }

    const eventQrScanner = new Html5QrcodeScanner(
        'event-reader',
        { fps: 10, qrbox: { width: 250, height: 250 } },
        false
    );
    eventQrScanner.render(onEventScanSuccess);
}());
