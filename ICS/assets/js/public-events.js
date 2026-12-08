const eventList = document.getElementById('event-list');
        const eventsStatus = document.getElementById('events-status');

        function addEventDetail(container, label, value) {
            const detail = document.createElement('div');
            const detailLabel = document.createElement('span');
            detailLabel.className = 'event-detail-label';
            detailLabel.textContent = label + ': ';
            detail.append(detailLabel, document.createTextNode(value));
            container.append(detail);
        }

        function formatEventDate(value) {
            const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value));
            return match ? `${match[2]}/${match[3]}/${match[1]}` : String(value);
        }

        function renderEvent(event) {
            const id = Number(event.id);
            if (!Number.isSafeInteger(id) || id < 1) {
                throw new Error('May event na may invalid na ID.');
            }

            const card = document.createElement('article');
            card.className = 'event-card';

            if (event.image_path) {
                const image = document.createElement('img');
                image.className = 'event-image';
                image.src = String(event.image_path);
                image.alt = '';
                image.loading = 'lazy';
                image.decoding = 'async';
                card.append(image);
            }

            const title = document.createElement('h2');
            title.textContent = String(event.title ?? 'Untitled event');
            card.append(title);

            if (event.description) {
                const description = document.createElement('p');
                description.className = 'event-description';
                description.textContent = String(event.description);
                card.append(description);
            }

            const details = document.createElement('div');
            details.className = 'event-details';
            const eventTime = event.event_time ? String(event.event_time).slice(0, 5) : 'TBA';
            addEventDetail(details, 'Petsa', formatEventDate(event.event_date));
            addEventDetail(details, 'Oras', eventTime);
            addEventDetail(details, 'Lugar', String(event.location ?? 'TBA'));

            const availableSlots = Number(event.available_slots);
            if (!Number.isInteger(availableSlots) || availableSlots < 1) {
                throw new Error('May event na may invalid na bilang ng available slots.');
            }
            const capacity = document.createElement('div');
            capacity.className = 'event-capacity';
            capacity.textContent = `${availableSlots} slot(s) available · Kailangan ng officer approval`;
            details.append(capacity);
            card.append(details);

            const registerLink = document.createElement('a');
            registerLink.className = 'event-register-link';
            registerLink.href = `index.php?action=register_event&event_id=${encodeURIComponent(id)}`;
            registerLink.textContent = 'Mag-register';
            card.append(registerLink);

            return card;
        }

        async function loadEvents() {
            eventList.replaceChildren();
            eventsStatus.className = 'events-message';
            eventsStatus.replaceChildren(document.createTextNode('Naglo-load ng events...'));
            eventsStatus.hidden = false;

            try {
                const response = await fetch('api.php?route=events', {
                    headers: { Accept: 'application/json' }
                });
                const payload = await response.json();
                if (!response.ok) {
                    throw new Error(payload.error || 'Hindi ma-load ang events.');
                }
                if (!payload || !Array.isArray(payload.events)) {
                    throw new Error('Hindi valid ang response mula sa events API.');
                }

                const cards = payload.events.map(renderEvent);
                if (cards.length === 0) {
                    eventsStatus.textContent = 'Walang available na event sa ngayon. Bumalik muli para makita ang mga susunod na event.';
                    return;
                }

                eventList.replaceChildren(...cards);
                eventsStatus.hidden = true;
            } catch (error) {
                eventsStatus.className = 'events-message error';
                eventsStatus.replaceChildren(document.createTextNode(
                    `Hindi maipakita ang events: ${error instanceof Error ? error.message : 'May naganap na error.'} `
                ));
                const retryButton = document.createElement('button');
                retryButton.type = 'button';
                retryButton.textContent = 'Subukan muli';
                retryButton.addEventListener('click', loadEvents);
                eventsStatus.append(retryButton);
            }
        }

        loadEvents();
