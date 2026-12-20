(function () {
    'use strict';

    const activeCharts = [];
    const colors = {
        root: '#173B65',
        allocated: '#3979B9',
        unallocated: '#8492A6',
        department: '#3979B9',
        'allocation-group': '#6E9BC7',
        request: '#DCEBFA',
        funded: '#27845B',
        unfunded: '#A8B3C1',
        submitted: '#3979B9',
        under_review: '#D69A32',
        approved: '#27845B',
        partially_approved: '#3979B9',
        rejected: '#C74646',
        draft: '#8492A6',
        cancelled: '#8492A6',
        other: '#8492A6'
    };

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (character) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            }[character];
        });
    }

    function formatCurrency(cents) {
        const amount = Number(cents) / 100;
        return 'Rs. ' + amount.toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function nodeColor(node) {
        if (node.kind === 'status') {
            return colors[node.status] || colors.other;
        }
        return colors[node.kind] || colors.department;
    }

    function downstreamNodes(startName, links) {
        const reachable = new Set([startName]);
        let changed = true;

        while (changed) {
            changed = false;
            links.forEach(function (link) {
                if (reachable.has(link.source) && !reachable.has(link.target)) {
                    reachable.add(link.target);
                    changed = true;
                }
            });
        }

        return reachable;
    }

    function showChartError(container, message, error) {
        if (error) {
            console.error('UBMS Sankey chart could not be initialized.', error);
        }
        container.textContent = message;
        container.classList.add('dashboard-sankey-message', 'dashboard-sankey-message--error');
        container.setAttribute('role', 'status');
    }

    function initializeChart(container) {
        if (container.dataset.sankeyInitialized === 'true') {
            return;
        }
        container.dataset.sankeyInitialized = 'true';

        if (!window.echarts || typeof window.echarts.init !== 'function') {
            showChartError(container, 'The Sankey chart library is unavailable. Reload the page or contact support.');
            return;
        }

        const dataElement = document.getElementById(container.dataset.chartDataId);
        if (!dataElement) {
            showChartError(container, 'The Sankey chart data is unavailable.');
            return;
        }

        let chartData;
        try {
            chartData = JSON.parse(dataElement.textContent);
        } catch (error) {
            showChartError(container, 'The Sankey chart data could not be read.', error);
            return;
        }

        if (
            !chartData ||
            !Array.isArray(chartData.nodes) ||
            !Array.isArray(chartData.links) ||
            chartData.links.length === 0
        ) {
            showChartError(container, 'There is no positive-value flow to display.');
            return;
        }

        container.textContent = '';

        const labelByName = new Map();
        const nodesByDepth = new Map();
        chartData.nodes.forEach(function (node) {
            labelByName.set(node.name, node.label);
            const depth = Number(node.depth) || 0;
            nodesByDepth.set(depth, (nodesByDepth.get(depth) || 0) + 1);
        });
        const deepestNodeCount = Math.max.apply(null, Array.from(nodesByDepth.values()));
        container.style.height = Math.max(460, 130 + deepestNodeCount * 27) + 'px';

        const chart = window.echarts.init(container, null, { renderer: 'canvas' });
        const requestDetailsUrl = container.dataset.requestDetailsUrl || '';
        let selectedDepartmentId = null;

        function applySelection() {
            let reachable = null;
            if (selectedDepartmentId !== null) {
                const departmentNode = chartData.nodes.find(function (node) {
                    return node.kind === 'department' &&
                        Number(node.departmentId) === selectedDepartmentId;
                });
                if (departmentNode) {
                    reachable = downstreamNodes(departmentNode.name, chartData.links);
                }
            }

            const nodes = chartData.nodes.map(function (node) {
                const isVisible = !reachable || reachable.has(node.name);
                return Object.assign({}, node, {
                    itemStyle: {
                        color: nodeColor(node),
                        borderColor: node.kind === 'request' ? '#3979B9' : '#FFFFFF',
                        borderWidth: node.kind === 'request' ? 1 : 0,
                        opacity: isVisible ? 1 : 0.18
                    }
                });
            });
            const links = chartData.links.map(function (link) {
                const isVisible = !reachable ||
                    (reachable.has(link.source) && reachable.has(link.target));
                return Object.assign({}, link, {
                    lineStyle: {
                        opacity: isVisible ? 0.34 : 0.035
                    }
                });
            });

            chart.setOption({
                series: [{
                    data: nodes,
                    links: links
                }]
            });
        }

        chart.setOption({
            animationDuration: 450,
            animationDurationUpdate: 250,
            aria: { enabled: true },
            tooltip: {
                trigger: 'item',
                confine: true,
                backgroundColor: '#FFFFFF',
                borderColor: '#D8E2ED',
                textStyle: { color: '#253449', fontFamily: 'Roboto, Arial, sans-serif' },
                formatter: function (params) {
                    const data = params.data || {};
                    if (params.dataType === 'edge') {
                        const source = labelByName.get(data.source) || data.source;
                        const target = labelByName.get(data.target) || data.target;
                        return '<div class="dashboard-sankey-tooltip"><strong>' +
                            escapeHtml(source) + ' → ' + escapeHtml(target) +
                            '</strong><br>' + escapeHtml(formatCurrency(data.value)) + '</div>';
                    }

                    const label = data.label || labelByName.get(params.name) || params.name;
                    const hint = data.kind === 'request'
                        ? '<br>Click to open request details.'
                        : data.kind === 'department'
                            ? '<br>Click to highlight this department’s allocations.'
                            : '';
                    return '<div class="dashboard-sankey-tooltip"><strong>' +
                        escapeHtml(label) + '</strong>' + hint + '</div>';
                }
            },
            series: [{
                type: 'sankey',
                orient: 'horizontal',
                nodeAlign: 'justify',
                nodeWidth: 18,
                nodeGap: 14,
                layoutIterations: 32,
                draggable: false,
                left: 18,
                right: 180,
                top: 20,
                bottom: 20,
                emphasis: { focus: 'adjacency' },
                label: {
                    position: 'right',
                    distance: 7,
                    color: '#253449',
                    fontFamily: 'Roboto, Arial, sans-serif',
                    fontSize: 12,
                    width: 155,
                    overflow: 'truncate',
                    formatter: function (params) {
                        const node = params.data || {};
                        return node.label || labelByName.get(params.name) || params.name;
                    }
                },
                lineStyle: {
                    color: 'source',
                    opacity: 0.34,
                    curveness: 0.48
                },
                data: [],
                links: []
            }]
        });

        applySelection();
        chart.on('click', { dataType: 'node' }, function (params) {
            const node = params.data || {};
            if (node.kind === 'department' && Number.isInteger(Number(node.departmentId))) {
                const departmentId = Number(node.departmentId);
                if (departmentId > 0) {
                    selectedDepartmentId = selectedDepartmentId === departmentId
                        ? null
                        : departmentId;
                    applySelection();
                }
                return;
            }

            if (
                node.kind === 'request' &&
                Number.isInteger(Number(node.requestId)) &&
                Number(node.requestId) > 0 &&
                requestDetailsUrl !== ''
            ) {
                window.location.assign(
                    requestDetailsUrl + '?request_id=' + encodeURIComponent(node.requestId)
                );
            }
        });

        const resizeObserver = typeof ResizeObserver === 'function'
            ? new ResizeObserver(function () { chart.resize(); })
            : null;
        if (resizeObserver) {
            resizeObserver.observe(container);
        } else {
            window.addEventListener('resize', function () { chart.resize(); }, { passive: true });
        }

        activeCharts.push({ chart: chart, resizeObserver: resizeObserver });
    }

    document.querySelectorAll('[data-sankey-chart]').forEach(initializeChart);

    window.addEventListener('pagehide', function () {
        activeCharts.forEach(function (entry) {
            if (entry.resizeObserver) {
                entry.resizeObserver.disconnect();
            }
            entry.chart.dispose();
        });
    });
})();
