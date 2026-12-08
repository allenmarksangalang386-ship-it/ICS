(function () {
                const modal = document.getElementById('event-checkin-modal');
                const closeButton = document.getElementById('event-checkin-close');
                function closeModal() {
                    modal.hidden = true;
                }
                closeButton.focus();
                closeButton.addEventListener('click', closeModal);
                modal.addEventListener('click', function (event) {
                    if (event.target === modal) closeModal();
                });
                document.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && !modal.hidden) closeModal();
                });
            })();
