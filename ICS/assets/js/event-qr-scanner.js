(function () {
    const reader = document.getElementById('event-reader');
    const memberCodeInput = document.getElementById('event_member_code');
    const checkinForm = document.getElementById('event-checkin-form');
    const status = document.getElementById('event-scan-status');
    if (!reader || !memberCodeInput || !checkinForm || !status) {
        return;
    }

    let eligibleMemberCodes;
    try {
        eligibleMemberCodes = JSON.parse(reader.dataset.eligibleMemberCodes || '[]');
        if (!Array.isArray(eligibleMemberCodes) || !eligibleMemberCodes.every(function (code) {
            return typeof code === 'string';
        })) {
            throw new Error('Invalid eligible-member list.');
        }
    } catch (error) {
        status.classList.add('error');
        status.textContent = 'Unable to validate this event roster. Use manual check-in after verifying registration.';
        console.error('Event QR validation data is invalid:', error);
        return;
    }

    if (typeof Html5QrcodeScanner !== 'function') {
        status.classList.add('error');
        status.textContent = 'QR scanner is unavailable. Use manual check-in instead.';
        console.error('Html5QrcodeScanner is unavailable.');
        return;
    }

    const eligibleMemberCodeSet = new Set(eligibleMemberCodes);
    const submitButton = checkinForm.querySelector('[name="action_event_checkin"]');
    let checkinSubmitting = false;
    if (eligibleMemberCodes.length === 0) {
        status.textContent = 'No approved members are waiting for check-in.';
    }

    function onEventScanSuccess(decodedText) {
        if (checkinSubmitting) {
            return;
        }

        const memberCode = typeof decodedText === 'string' ? decodedText.trim() : '';
        if (!memberCode || memberCode.length > 50 || !eligibleMemberCodeSet.has(memberCode)) {
            status.classList.add('error');
            status.textContent = 'Not eligible: the QR must belong to an approved member who has not checked in to this event.';
            return;
        }

        memberCodeInput.value = memberCode;
        if (!checkinForm.reportValidity()) {
            return;
        }
        if (!submitButton) {
            status.classList.add('error');
            status.textContent = 'Check-in form is unavailable. Use manual check-in instead.';
            console.error('Event check-in submit button is missing.');
            return;
        }

        status.classList.remove('error');
        status.textContent = 'Member validated. Recording check-in…';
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
