(function () {
    'use strict';

    const activeCharts = [];
    const palette = [
        '#F27C78', '#F4A261', '#64A5E8', '#9B8AD9', '#E78AC3', '#8BCB88',
        '#C65E5B', '#C27A38', '#447EBD', '#7968BD', '#BA5E95', '#609D62'
    ];
    const colors = {
        root: '#173B65',
        allocated: '#45BFA3',
        unallocated: '#F6C85F',
        funded: '#8BCB88',
        unfunded: '#A3AFBD',
        submitted: '#22B8CF',
        under_review: '#F4A261',
        approved: '#64A5E8',
        partially_approved: '#9B8AD9',
        rejected: '#F27C78',
        draft: '#8BCB88',
        cancelled: '#9B8AD9',
        other: '#A3AFBD'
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

    function formatCurrencyAmount(amount) {
        const match = String(amount || '').trim().match(/^(-?)(\d+)(?:\.(\d{1,2}))?$/);
        if (!match) {
            return 'Unavailable';
        }

        const whole = match[2].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        const fraction = (match[3] || '').padEnd(2, '0');
        return 'Rs. ' + (match[1] || '') + whole + '.' + fraction;
    }

    function formatStatus(status) {
        return String(status || 'Unavailable')
            .replace(/_/g, ' ')
            .replace(/\b[a-z]/g, function (letter) { return letter.toUpperCase(); });
    }

    function mixWithWhite(color, ratio) {
        const value = parseInt(color.slice(1), 16);
        const red = (value >> 16) & 255;
        const green = (value >> 8) & 255;
        const blue = value & 255;
        const mix = function (channel) {
            return Math.round(channel + (255 - channel) * ratio).toString(16).padStart(2, '0');
        };
        return '#' + mix(red) + mix(green) + mix(blue);
    }

    function departmentColor(node) {
        if (Number.isInteger(Number(node.departmentId)) && Number(node.departmentId) > 0) {
            return palette[(Number(node.departmentId) - 1) % palette.length];
        }

        const key = String(node.departmentKey || node.departmentName || node.name || '');
        let hash = 0;
        for (let index = 0; index < key.length; index += 1) {
            hash = ((hash * 31) + key.charCodeAt(index)) >>> 0;
        }
        return palette[hash % palette.length];
    }

    function nodeColor(node) {
        if (['department', 'allocation-group', 'request'].includes(node.kind)) {
            const base = departmentColor(node);
            return node.kind === 'allocation-group'
                ? mixWithWhite(base, 0.13)
                : node.kind === 'request'
                    ? mixWithWhite(base, 0.25)
                    : base;
        }
        if (node.kind === 'status') {
            return colors[node.status] || palette[6];
        }
        return colors[node.kind] || palette[6];
    }

    function conciseLabel(node, fallback, layout, compact) {
        if (node.kind === 'root' && compact) {
            return node.name === 'department-request-value'
                ? 'Department\nRequest Value'
                : 'University\nBudget';
        }
        if (node.kind === 'root' && node.name === 'department-request-value') {
            return 'Department\nRequest Value';
        }

        let label = String(node.labelText || (typeof node.label === 'string' ? node.label : '') || fallback || '');
        if (node.kind === 'allocation-group') {
            return 'Approved/Finalized';
        }

        const maxLength = node.kind === 'request'
            ? (compact ? 16 : 18)
            : node.kind === 'department'
                ? (compact ? 18 : 21)
                : 24;
        if (label.length > maxLength) {
            if (node.kind === 'request') {
                const suffix = label.split(/[-\s]+/).pop();
                return suffix.length <= 8
                    ? '…' + suffix
                    : '…' + label.slice(-(maxLength - 1));
            }
            label = label.slice(0, maxLength - 1).trimEnd() + '…';
        }
        if (layout.labelWidth < 130 && label.length > 15) {
            label = label.slice(0, 14).trimEnd() + '…';
        }
        return label;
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
        const tooltipLabelByName = new Map();
        const nodesByDepth = new Map();
        const flowTotalsByNode = new Map();
        const nodesByName = new Map();
        chartData.nodes.forEach(function (node) {
            nodesByName.set(node.name, node);
            tooltipLabelByName.set(node.name, node.requestTitle || node.label || node.name);
            const depth = Number(node.depth) || 0;
            nodesByDepth.set(depth, (nodesByDepth.get(depth) || 0) + 1);
        });
        const deepestNodeCount = Math.max.apply(null, Array.from(nodesByDepth.values()));
        const deepestDepth = Math.max.apply(null, Array.from(nodesByDepth.keys()));
        const isDepartmentChart = chartData.nodes.some(function (node) {
            return node.kind === 'root' && node.name === 'department-request-value';
        });
        chartData.links.forEach(function (link) {
            const sourceTotals = flowTotalsByNode.get(link.source) || { incoming: 0, outgoing: 0 };
            const targetTotals = flowTotalsByNode.get(link.target) || { incoming: 0, outgoing: 0 };
            sourceTotals.outgoing += Number(link.value);
            targetTotals.incoming += Number(link.value);
            flowTotalsByNode.set(link.source, sourceTotals);
            flowTotalsByNode.set(link.target, targetTotals);
        });

        const isCompact = function () {
            return window.matchMedia && window.matchMedia('(max-width: 700px)').matches;
        };
        const isTablet = function () {
            return window.matchMedia && window.matchMedia('(max-width: 1100px)').matches;
        };
        const chartLayout = function () {
            const manyLevels = deepestDepth >= 4;
            if (isCompact()) {
                return {
                    minimumWidth: manyLevels ? 760 : 590,
                    left: isDepartmentChart ? 140 : manyLevels ? 112 : 100,
                    right: manyLevels ? 116 : 115,
                    nodeWidth: 16,
                    labelWidth: 120,
                    labelDistance: 6,
                    fontSize: 12
                };
            }
            if (isTablet()) {
                return {
                    minimumWidth: manyLevels ? 850 : 680,
                    left: isDepartmentChart ? 150 : manyLevels ? 120 : 105,
                    right: manyLevels ? 140 : 135,
                    nodeWidth: 18,
                    labelWidth: 135,
                    labelDistance: 7,
                    fontSize: 13
                };
            }
            return {
                minimumWidth: manyLevels ? 930 : 700,
                left: isDepartmentChart ? 165 : manyLevels ? 125 : 115,
                right: 155,
                nodeWidth: 20,
                labelWidth: 150,
                labelDistance: 8,
                fontSize: 14
            };
        };
        const chartHeight = function () {
            const minimum = isCompact() ? 250 : isTablet() ? 280 : 300;
            const maximum = isCompact() ? 290 : isTablet() ? 320 : 350;
            const base = isCompact() ? 230 : isTablet() ? 250 : 260;
            const perBranch = isCompact() ? 14 : isTablet() ? 16 : 18;
            return Math.min(maximum, Math.max(minimum, base + deepestNodeCount * perBranch));
        };
        const nodeGap = function () {
            return Math.max(6, Math.min(14, Math.floor((chartHeight() - 32) / (deepestNodeCount * 8))));
        };
        chartData.nodes.forEach(function (node) {
            labelByName.set(node.name, conciseLabel(node, node.name, chartLayout(), isCompact()));
        });
        const linkColor = function (link) {
            const target = nodesByName.get(link.target);
            const source = nodesByName.get(link.source);
            if (source && source.kind === 'status' && target && target.kind === 'unfunded') {
                return nodeColor(source);
            }
            return nodeColor(target || source || {});
        };

        container.style.minWidth = chartLayout().minimumWidth + 'px';
        container.style.height = chartHeight() + 'px';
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
                const totals = flowTotalsByNode.get(node.name) || { incoming: 0, outgoing: 0 };
                return Object.assign({}, node, {
                    value: totals.outgoing || totals.incoming,
                    labelText: node.label,
                    label: { position: node.kind === 'root' ? 'left' : 'right' },
                    itemStyle: {
                        color: nodeColor(node),
                        borderColor: '#FFFFFF',
                        borderWidth: 1.5,
                        opacity: isVisible ? 1 : 0.16
                    }
                });
            });
            const links = chartData.links.map(function (link) {
                const isVisible = !reachable ||
                    (reachable.has(link.source) && reachable.has(link.target));
                return Object.assign({}, link, {
                    lineStyle: {
                        color: linkColor(link),
                        opacity: isVisible ? 0.78 : 0.04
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
                borderColor: '#E4EAF0',
                textStyle: { color: '#253449', fontFamily: 'Roboto, Arial, sans-serif' },
                formatter: function (params) {
                    const data = params.data || {};
                    if (params.dataType === 'edge') {
                        const source = tooltipLabelByName.get(data.source) || data.source;
                        const target = tooltipLabelByName.get(data.target) || data.target;
                        return '<div class="dashboard-sankey-tooltip"><strong>' +
                            escapeHtml(source) + ' → ' + escapeHtml(target) +
                            '</strong><br>Amount: ' + escapeHtml(formatCurrency(data.value)) + '</div>';
                    }

                    const label = tooltipLabelByName.get(params.name) || data.label || params.name;
                    const totals = flowTotalsByNode.get(params.name) || { incoming: 0, outgoing: 0 };
                    const amount = totals.outgoing || totals.incoming;
                    if (data.kind === 'request') {
                        const allocationStatuses = Array.isArray(data.allocationStatuses)
                            ? data.allocationStatuses.map(formatStatus).join(', ')
                            : 'Unavailable';
                        return '<div class="dashboard-sankey-tooltip"><strong>' +
                            escapeHtml(label) +
                            '</strong><br>Request code: ' + escapeHtml(data.requestCode || data.labelText || 'Unavailable') +
                            '<br>Department: ' + escapeHtml(data.departmentName || 'Unavailable') +
                            '<br>Requested amount: ' + escapeHtml(formatCurrencyAmount(data.requestedAmount)) +
                            '<br>Allocated amount: ' + escapeHtml(formatCurrency(
                                typeof data.allocatedCents === 'number' ? data.allocatedCents : amount
                            )) +
                            '<br>Request status: ' + escapeHtml(formatStatus(data.requestStatus)) +
                            '<br>Allocation status: ' + escapeHtml(allocationStatuses) +
                            '<br>Click to open request details.</div>';
                    }
                    const hint = data.kind === 'department'
                        ? '<br>Click to highlight this department’s allocations.'
                        : '';
                    return '<div class="dashboard-sankey-tooltip"><strong>' +
                        escapeHtml(label) + '</strong><br>Amount: ' +
                        escapeHtml(formatCurrency(amount)) + hint + '</div>';
                }
            },
            series: [{
                type: 'sankey',
                orient: 'horizontal',
                nodeAlign: 'justify',
                nodeWidth: chartLayout().nodeWidth,
                nodeGap: nodeGap(),
                layoutIterations: 64,
                draggable: false,
                left: chartLayout().left,
                right: chartLayout().right,
                top: 12,
                bottom: 12,
                emphasis: {
                    focus: 'adjacency',
                    lineStyle: { opacity: 0.94 }
                },
                blur: {
                    itemStyle: { opacity: 0.22 },
                    lineStyle: { opacity: 0.1 }
                },
                label: {
                    position: 'right',
                    distance: chartLayout().labelDistance,
                    color: '#253449',
                    fontFamily: 'Roboto, Arial, sans-serif',
                    fontSize: chartLayout().fontSize,
                    width: chartLayout().labelWidth,
                    overflow: 'truncate',
                    hideOverlap: true,
                    formatter: function (params) {
                        const node = params.data || {};
                        return conciseLabel(
                            node,
                            labelByName.get(params.name) || params.name,
                            chartLayout(),
                            isCompact()
                        );
                    }
                },
                lineStyle: {
                    color: 'target',
                    opacity: 0.78,
                    curveness: 0.4
                },
                data: [],
                links: []
            }]
        });

        applySelection();

        function resizeChart() {
            const layout = chartLayout();
            container.style.minWidth = layout.minimumWidth + 'px';
            container.style.height = chartHeight() + 'px';
            chart.setOption({
                series: [{
                    left: layout.left,
                    right: layout.right,
                    nodeWidth: layout.nodeWidth,
                    nodeGap: nodeGap(),
                    label: {
                        distance: layout.labelDistance,
                        fontSize: layout.fontSize,
                        width: layout.labelWidth
                    }
                }]
            });
            chart.resize();
        }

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
            ? new ResizeObserver(resizeChart)
            : null;
        if (resizeObserver) {
            resizeObserver.observe(container);
        }
        window.addEventListener('resize', resizeChart, { passive: true });

        activeCharts.push({ chart: chart, resizeObserver: resizeObserver, resizeHandler: resizeChart });
    }

    document.querySelectorAll('[data-sankey-chart]').forEach(initializeChart);

    window.addEventListener('pagehide', function () {
        activeCharts.forEach(function (entry) {
            if (entry.resizeObserver) {
                entry.resizeObserver.disconnect();
            }
            window.removeEventListener('resize', entry.resizeHandler);
            entry.chart.dispose();
        });
    });
})();
