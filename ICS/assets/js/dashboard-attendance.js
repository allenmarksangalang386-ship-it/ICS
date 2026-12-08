(function () {
    const chart = document.getElementById('attendance-timeline-chart');
    const metricSelect = document.getElementById('attendance-timeline-metric');
    const updateStatus = document.getElementById('attendance-timeline-status');
    if (!chart || !metricSelect || !updateStatus) {
        return;
    }

    let points = JSON.parse(chart.dataset.points || '[]');
    let refreshInProgress = false;
    const svg = chart.querySelector('svg');
    const grid = svg.querySelector('.attendance-chart-grid');
    const yLabels = svg.querySelector('.attendance-chart-y-labels');
    const line = svg.querySelector('.attendance-chart-line');
    const pointGroup = svg.querySelector('.attendance-chart-points');
    const xLabels = svg.querySelector('.attendance-chart-x-labels');
    const emptyMessage = chart.querySelector('.attendance-chart-empty');
    const svgNamespace = 'http://www.w3.org/2000/svg';
    const chartArea = { left: 62, right: 740, top: 20, bottom: 225 };
    const metricNames = {
        attendance: 'Attendance',
        present: 'Present',
        late: 'Late',
        absent: 'Absent'
    };

    function createSvgElement(tagName, attributes) {
        const element = document.createElementNS(svgNamespace, tagName);
        Object.keys(attributes).forEach(function (name) {
            element.setAttribute(name, attributes[name]);
        });
        return element;
    }

    function renderChart() {
        const metric = metricSelect.value;
        const hasRecords = points.some(function (point) {
            return Number(point.attendance) > 0 || Number(point.late) > 0 || Number(point.absent) > 0;
        });
        grid.replaceChildren();
        yLabels.replaceChildren();
        pointGroup.replaceChildren();
        xLabels.replaceChildren();
        emptyMessage.hidden = hasRecords;

        [0, 25, 50, 75, 100].forEach(function (value) {
            const y = chartArea.bottom - (value / 100) * (chartArea.bottom - chartArea.top);
            grid.appendChild(createSvgElement('line', {
                x1: chartArea.left,
                y1: y,
                x2: chartArea.right,
                y2: y
            }));
            const label = createSvgElement('text', {
                x: chartArea.left - 10,
                y: y + 4,
                'text-anchor': 'end'
            });
            label.textContent = value + '%';
            yLabels.appendChild(label);
        });

        const coordinates = points.map(function (point, index) {
            const value = Math.max(0, Math.min(100, Number(point[metric]) || 0));
            const x = points.length > 1
                ? chartArea.left + (index * (chartArea.right - chartArea.left)) / (points.length - 1)
                : (chartArea.left + chartArea.right) / 2;
            const y = chartArea.bottom - (value / 100) * (chartArea.bottom - chartArea.top);
            return { point: point, value: value, x: x, y: y };
        });

        line.setAttribute('d', coordinates.map(function (coordinate, index) {
            return (index === 0 ? 'M' : 'L') + coordinate.x + ' ' + coordinate.y;
        }).join(' '));

        coordinates.forEach(function (coordinate) {
            const dot = createSvgElement('circle', {
                cx: coordinate.x,
                cy: coordinate.y,
                r: 4
            });
            const title = createSvgElement('title', {});
            title.textContent = coordinate.point.label + ': ' + metricNames[metric] + ' ' + coordinate.value.toFixed(1) + '%';
            dot.appendChild(title);
            pointGroup.appendChild(dot);

            const label = createSvgElement('text', {
                x: coordinate.x,
                y: chartArea.bottom + 27,
                'text-anchor': 'middle'
            });
            label.textContent = coordinate.point.label.slice(0, 5);
            xLabels.appendChild(label);
        });

        svg.querySelector('#attendance-timeline-svg-title').textContent =
            metricNames[metric] + ' percentage over the last 8 days';
        svg.querySelector('#attendance-timeline-svg-description').textContent =
            'A line chart showing ' + metricNames[metric].toLowerCase() + ' as a percentage of all members.';
    }

    async function refreshChartData() {
        if (refreshInProgress) {
            return;
        }
        refreshInProgress = true;

        try {
            const response = await fetch('api.php?route=dashboard-attendance', {
                headers: { Accept: 'application/json' },
                cache: 'no-store'
            });
            const payload = await response.json();
            if (!response.ok) {
                throw new Error(payload.error || 'The attendance chart could not be updated.');
            }
            if (
                !payload
                || !Array.isArray(payload.points)
                || payload.points.length !== 8
                || !payload.points.every(function (point) {
                    return point && typeof point.label === 'string'
                        && ['attendance', 'present', 'late', 'absent'].every(function (metric) {
                            return Number.isFinite(Number(point[metric]));
                        });
                })
            ) {
                throw new Error('The attendance chart received invalid data.');
            }

            points = payload.points;
            renderChart();
            updateStatus.classList.remove('error');
            updateStatus.textContent = 'Updated at ' + new Intl.DateTimeFormat('en-PH', {
                timeZone: 'Asia/Manila',
                hour: 'numeric',
                minute: '2-digit'
            }).format(new Date()) + '. Auto-refreshes every minute.';
        } catch (error) {
            updateStatus.classList.add('error');
            updateStatus.textContent = 'Could not update the attendance chart: '
                + (error instanceof Error ? error.message : 'Unknown error.')
                + ' Retrying in one minute.';
            console.error('Attendance chart refresh failed:', error);
        } finally {
            refreshInProgress = false;
        }
    }

    metricSelect.addEventListener('change', renderChart);
    renderChart();
    refreshChartData();
    window.setInterval(refreshChartData, 60000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            refreshChartData();
        }
    });
}());
