function onScanSuccess(decodedText, decodedResult) {
                document.getElementById('member_code_input').value = decodedText;
                document.getElementById('attendance-form').submit();
            }

            let html5QrcodeScanner = new Html5QrcodeScanner(
                "reader", { fps: 10, qrbox: {width: 250, height: 250} }, false);
            html5QrcodeScanner.render(onScanSuccess);
