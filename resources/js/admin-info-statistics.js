/**
 * Charts for the admin statistics page. Data is the JSON block in the page.
 */
$(function () {
    const $root = $('#admin-info-statistics');
    if (!$root.length || $root.data('chartsReady')) {
        return;
    }
    $root.data('chartsReady', 1);

    const $data = $('#admin-info-statistics-data');
    if (!$data.length || !window.Chart) {
        $('.admin-info-chart').text('Charts could not be loaded.');
        return;
    }

    const charts = JSON.parse($data.text());
    const stateColours = {
        placeholder: '#94a3b8',
        draft: '#d97706',
        complete: '#059669',
        published: '#2563eb',
    };

    Chart.defaults.font.family = 'system-ui, sans-serif';
    Chart.defaults.plugins.legend.labels.boxWidth = 12;

    function formatCount(value) {
        return Number(value).toLocaleString('en-GB');
    }

    function canvas(id) {
        const element = document.getElementById(id);
        return element ? element.getContext('2d') : null;
    }

    function horizontalBar(id, labels, values, colours) {
        const context = canvas(id);
        if (!context || !labels.length) {
            return;
        }
        new Chart(context, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    data: values,
                    backgroundColor: colours || '#0369a1',
                    borderWidth: 0,
                }],
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function (item) {
                                return formatCount(item.parsed.x);
                            },
                        },
                    },
                },
                scales: {
                    x: { beginAtZero: true, ticks: { callback: formatCount } },
                    y: { ticks: { autoSkip: false } },
                },
            },
        });
    }

    function doughnut(id, labels, values, colours) {
        const context = canvas(id);
        if (!context || !labels.length) {
            return;
        }
        new Chart(context, {
            type: 'doughnut',
            data: {
                labels: labels,
                datasets: [{
                    data: values,
                    backgroundColor: colours,
                    borderWidth: 1,
                    borderColor: '#fff',
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    tooltip: {
                        callbacks: {
                            label: function (item) {
                                return item.label + ': ' + formatCount(item.parsed);
                            },
                        },
                    },
                },
            },
        });
    }

    const spans = charts.spans_by_type || { labels: [], values: [], colours: [] };
    horizontalBar('admin-info-chart-spans', spans.labels, spans.values, spans.colours);

    const states = charts.states_by_type || { labels: [], states: [], series: {} };
    const stateContext = canvas('admin-info-chart-states');
    if (stateContext && states.labels.length) {
        new Chart(stateContext, {
            type: 'bar',
            data: {
                labels: states.labels,
                datasets: (states.states || []).map(function (state) {
                    return {
                        label: state.charAt(0).toUpperCase() + state.slice(1),
                        data: states.series[state] || [],
                        backgroundColor: stateColours[state] || '#64748b',
                        borderWidth: 0,
                    };
                }),
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    tooltip: {
                        callbacks: {
                            label: function (item) {
                                return item.dataset.label + ': ' + formatCount(item.parsed.x);
                            },
                        },
                    },
                },
                scales: {
                    x: { stacked: true, beginAtZero: true, ticks: { callback: formatCount } },
                    y: { stacked: true, ticks: { autoSkip: false } },
                },
            },
        });
    }

    const access = charts.access || { labels: [], values: [], colours: [] };
    doughnut('admin-info-chart-access', access.labels, access.values, access.colours);

    const buckets = charts.degree_buckets || { labels: [], values: [] };
    const bucketContext = canvas('admin-info-chart-buckets');
    if (bucketContext && buckets.labels.length) {
        new Chart(bucketContext, {
            type: 'bar',
            data: {
                labels: buckets.labels,
                datasets: [{
                    label: 'Spans',
                    data: buckets.values,
                    backgroundColor: '#0369a1',
                    borderWidth: 0,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function (item) {
                                return formatCount(item.parsed.y) + ' spans';
                            },
                        },
                    },
                },
                scales: {
                    y: { beginAtZero: true, ticks: { callback: formatCount } },
                },
            },
        });
    }

    const connectionStates = charts.connection_states || { labels: [], values: [], colours: [] };
    doughnut(
        'admin-info-chart-connection-states',
        connectionStates.labels,
        connectionStates.values,
        connectionStates.colours
    );

    const connectionTypes = charts.connections_by_type || { labels: [], values: [] };
    horizontalBar('admin-info-chart-connection-types', connectionTypes.labels, connectionTypes.values, '#0f766e');

    const average = charts.average_by_type || { labels: [], values: [], spans: [] };
    const averageContext = canvas('admin-info-chart-average');
    if (averageContext && average.labels.length) {
        new Chart(averageContext, {
            type: 'bar',
            data: {
                labels: average.labels,
                datasets: [{
                    data: average.values,
                    backgroundColor: '#7c3aed',
                    borderWidth: 0,
                }],
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function (item) {
                                const spanCount = average.spans[item.dataIndex] || 0;
                                return Number(item.parsed.x).toLocaleString('en-GB', { maximumFractionDigits: 1 })
                                    + ' across '
                                    + formatCount(spanCount)
                                    + ' spans';
                            },
                        },
                    },
                },
                scales: {
                    x: { beginAtZero: true },
                    y: { ticks: { autoSkip: false } },
                },
            },
        });
    }

    const orphans = charts.orphans_by_type || { labels: [], values: [], colours: [] };
    horizontalBar('admin-info-chart-orphans', orphans.labels, orphans.values, orphans.colours);

    const dates = charts.dates_by_type || { labels: [], missing_start: [], open_ended: [], bounded: [] };
    const dateContext = canvas('admin-info-chart-dates');
    if (dateContext && dates.labels.length) {
        new Chart(dateContext, {
            type: 'bar',
            data: {
                labels: dates.labels,
                datasets: [
                    { label: 'No start date', data: dates.missing_start, backgroundColor: '#94a3b8', borderWidth: 0 },
                    { label: 'Open-ended', data: dates.open_ended, backgroundColor: '#d97706', borderWidth: 0 },
                    { label: 'Start and end', data: dates.bounded, backgroundColor: '#059669', borderWidth: 0 },
                ],
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    x: { stacked: true, beginAtZero: true, ticks: { callback: formatCount } },
                    y: { stacked: true, ticks: { autoSkip: false } },
                },
            },
        });
    }

    const created = charts.created || { labels: [], spans: [], connections: [] };
    const createdContext = canvas('admin-info-chart-created');
    if (createdContext && created.labels.length) {
        new Chart(createdContext, {
            type: 'line',
            data: {
                labels: created.labels,
                datasets: [
                    {
                        label: 'Content spans',
                        data: created.spans,
                        borderColor: '#0369a1',
                        backgroundColor: '#0369a1',
                        tension: 0.2,
                        pointRadius: 2,
                    },
                    {
                        label: 'Connections',
                        data: created.connections,
                        borderColor: '#0f766e',
                        backgroundColor: '#0f766e',
                        tension: 0.2,
                        pointRadius: 2,
                    },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: { beginAtZero: true, ticks: { callback: formatCount } },
                },
            },
        });
    }

    (charts.subtypes || []).forEach(function (subtype, index) {
        horizontalBar(
            'admin-info-chart-subtype-' + index,
            subtype.labels,
            subtype.values,
            subtype.colours
        );
    });
});
