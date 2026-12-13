(function () {
    'use strict';

    // Mirror of onepass_parse_qr_payload() in onepass-client.php.
    // Accepts a bare OnePass serial (OP-26-M-000001), a OnePass verify URL
    // (?query=...&sig=...), or a small JSON payload. Plain local
    // Member/Student IDs return null and keep the original fast path.
    function parse(text) {
        if (typeof text !== 'string') {
            return null;
        }
        var value = text.trim();
        if (!value || value.length > 2000) {
            return null;
        }

        if (value.charAt(0) === '{') {
            try {
                var decoded = JSON.parse(value);
                var jsonQuery = decoded.query || decoded.member_number || decoded.serial;
                var jsonSig = decoded.sig || decoded.signature || '';
                if (typeof jsonQuery === 'string' && jsonQuery.trim() !== '') {
                    return normalize(jsonQuery.trim(), typeof jsonSig === 'string' ? jsonSig.trim() : '');
                }
            } catch (error) {
                return null;
            }
            return null;
        }

        if (/^OP-[A-Z0-9][A-Z0-9-]*$/i.test(value)) {
            return normalize(value.toUpperCase(), '');
        }

        try {
            var url = new URL(value);
            var query = url.searchParams.get('query');
            if (query) {
                var sig = url.searchParams.get('sig') || '';
                var looksOnePass = url.hostname.toLowerCase().indexOf('onepass') !== -1
                    || url.pathname.toLowerCase().indexOf('verify') !== -1
                    || sig !== ''
                    || /^OP-/i.test(query);
                if (looksOnePass) {
                    return normalize(query.trim(), sig.trim());
                }
            }
        } catch (error) {
            return null;
        }

        return null;
    }

    function normalize(query, sig) {
        if (!query || query.length > 100 || sig.length > 500) {
            return null;
        }
        if (/[\x00-\x1F\x7F]/.test(query) || /[\x00-\x1F\x7F]/.test(sig)) {
            return null;
        }
        return { query: query, sig: sig };
    }

    // Copy a parsed payload into a form's hidden onepass_query/onepass_sig
    // fields (created by the templates) so the server can verify it.
    function applyToForm(form, payload) {
        if (!form || !payload) {
            return;
        }
        var queryInput = form.querySelector('[name="onepass_query"]');
        var sigInput = form.querySelector('[name="onepass_sig"]');
        if (queryInput) {
            queryInput.value = payload.query;
        }
        if (sigInput) {
            sigInput.value = payload.sig;
        }
    }

    window.OnePassQR = { parse: parse, normalize: normalize, applyToForm: applyToForm };
}());
