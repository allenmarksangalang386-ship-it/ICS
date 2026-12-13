(function () {
    const input = document.getElementById('member_code_input');
    const form = document.getElementById('attendance-form');
    const status = document.getElementById('attendance-scan-status');
    if (!input || !form || typeof Html5QrcodeScanner !== 'function') {
        return;
    }

    let submitting = false;

    function onScanSuccess(decodedText) {
        if (submitting) {
            return;
        }

        // OnePass-QR-only gate: non-OnePass codes are rejected instantly
        // on the device without submitting; OnePass payloads are handed
        // to the server (hidden query/sig fields) for verification.
        const onepassPayload = window.OnePassQR ? window.OnePassQR.parse(decodedText) : null;
        if (!onepassPayload) {
            if (status) {
                status.classList.add('error');
                status.textContent = 'OnePass QR required. Local QR codes are no longer accepted.';
            }
            return;
        }

        window.OnePassQR.applyToForm(form, onepassPayload);
        input.value = onepassPayload.query;
        if (status) {
            status.classList.remove('error');
            status.textContent = 'OnePass QR detected. Verifying with OnePass…';
        }

        if (!form.reportValidity()) {
            return;
        }
        submitting = true;
        form.requestSubmit();
    }

    const html5QrcodeScanner = new Html5QrcodeScanner(
        'reader', { fps: 10, qrbox: { width: 250, height: 250 } }, false);
    html5QrcodeScanner.render(onScanSuccess);
}());
