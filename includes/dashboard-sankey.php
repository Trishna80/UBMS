<?php

function ubms_dashboard_sankey_to_cents($amount): ?int
{
    $value = trim((string) $amount);
    if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $value, $matches)) {
        return null;
    }

    $whole = ltrim($matches[2], '0');
    $whole = $whole === '' ? '0' : $whole;
    if (strlen($whole) > 15) {
        return null;
    }

    $cents = ((int) $whole * 100) + (int) str_pad($matches[3] ?? '', 2, '0');
    return ($matches[1] ?? '') === '-' && $cents > 0 ? -$cents : $cents;
}

function ubms_dashboard_sankey_format_cents(int $cents): string
{
    return 'Rs. ' . number_format($cents / 100, 2, '.', ',');
}

function ubms_dashboard_sankey_get_periods(PDO $conn): array
{
    return $conn->query(
        "SELECT budget_period_id, period_name, period_status, total_budget, start_date, end_date
         FROM budget_periods
         ORDER BY CASE WHEN period_status = 'active' THEN 0 ELSE 1 END,
                  start_date DESC, budget_period_id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function ubms_dashboard_sankey_get_active_period(PDO $conn): ?array
{
    $query = $conn->query(
        "SELECT budget_period_id, period_name, period_status, total_budget
         FROM budget_periods
         WHERE period_status = 'active'
         ORDER BY start_date DESC, budget_period_id DESC
         LIMIT 1"
    );
    $period = $query->fetch(PDO::FETCH_ASSOC);
    return $period ?: null;
}

function ubms_dashboard_sankey_add_node(
    array &$nodes,
    string $name,
    string $label,
    string $kind,
    int $depth,
    array $metadata = []
): void {
    $nodes[$name] = array_merge([
        'name' => $name,
        'label' => $label,
        'kind' => $kind,
        'depth' => $depth
    ], $metadata);
}

function ubms_dashboard_sankey_add_link(
    array &$links,
    string $source,
    string $target,
    int $valueCents,
    array $metadata = []
): void {
    if ($valueCents <= 0) {
        return;
    }

    $links[] = array_merge([
        'source' => $source,
        'target' => $target,
        'value' => $valueCents
    ], $metadata);
}

function ubms_dashboard_sankey_chart_is_valid(array $chartData): bool
{
    $nodesByName = [];
    foreach ($chartData['nodes'] ?? [] as $node) {
        if (
            !is_array($node) ||
            !isset($node['name']) ||
            !is_string($node['name']) ||
            $node['name'] === '' ||
            isset($nodesByName[$node['name']])
        ) {
            return false;
        }
        $nodesByName[$node['name']] = true;
    }

    foreach ($chartData['links'] ?? [] as $link) {
        if (
            !is_array($link) ||
            !isset($link['source'], $link['target'], $link['value']) ||
            !is_string($link['source']) ||
            !is_string($link['target']) ||
            !isset($nodesByName[$link['source']], $nodesByName[$link['target']]) ||
            !is_int($link['value']) ||
            $link['value'] <= 0 ||
            $link['value'] > 9007199254740991
        ) {
            return false;
        }
    }

    return true;
}

function ubms_dashboard_sankey_admin_flow(PDO $conn, int $budgetPeriodId): array
{
    $periodQuery = $conn->prepare(
        'SELECT budget_period_id, period_name, period_status, total_budget
         FROM budget_periods
         WHERE budget_period_id = :budget_period_id
         LIMIT 1'
    );
    $periodQuery->execute(['budget_period_id' => $budgetPeriodId]);
    $period = $periodQuery->fetch(PDO::FETCH_ASSOC);
    if (!$period) {
        return [
            'state' => 'invalid-period',
            'warnings' => ['The selected budget period is no longer available.'],
            'chartData' => ['nodes' => [], 'links' => []]
        ];
    }

    $allocationQuery = $conn->prepare(
        'SELECT a.allocation_id, a.allocated_amount, a.allocation_status,
                br.request_id, br.request_code, br.request_title, br.request_status,
                br.requested_amount,
                br.department_id, d.department_name
         FROM allocations AS a
         LEFT JOIN budget_requests AS br ON br.request_id = a.request_id
         LEFT JOIN departments AS d ON d.department_id = br.department_id
         WHERE br.budget_period_id = :budget_period_id
         ORDER BY d.department_name ASC, br.request_title ASC, br.request_id ASC'
    );
    $allocationQuery->execute(['budget_period_id' => $budgetPeriodId]);
    $allocationRows = $allocationQuery->fetchAll(PDO::FETCH_ASSOC);

    $unmappedQuery = $conn->query(
        "SELECT COUNT(*) AS allocation_count,
                COALESCE(SUM(a.allocated_amount), 0) AS allocated_total
         FROM allocations AS a
         LEFT JOIN budget_requests AS br ON br.request_id = a.request_id
         WHERE a.allocation_status IN ('approved', 'finalized')
           AND br.request_id IS NULL"
    );
    $unmappedAllocations = $unmappedQuery->fetch(PDO::FETCH_ASSOC) ?: [
        'allocation_count' => 0,
        'allocated_total' => '0.00'
    ];

    return ubms_dashboard_sankey_build_admin_flow($period, $allocationRows, $unmappedAllocations);
}

function ubms_dashboard_sankey_build_admin_flow(
    array $period,
    array $allocationRows,
    array $unmappedAllocations
): array {
    $budgetCents = ubms_dashboard_sankey_to_cents($period['total_budget'] ?? null);
    $warnings = [];
    if ($budgetCents === null || $budgetCents < 0) {
        return [
            'state' => 'invalid-data',
            'period' => $period,
            'warnings' => ['The selected period has an invalid total budget. The flow is not shown.'],
            'chartData' => ['nodes' => [], 'links' => []]
        ];
    }

    $departments = [];
    $allocatedCents = 0;
    $requestAllocationCents = 0;
    $excludedAllocationCents = 0;
    $excludedAllocationCount = 0;
    $unmappedDepartmentCents = 0;
    $unmappedDepartmentCount = 0;
    $invalidAllocationData = false;
    $eligibleAllocationCount = 0;

    foreach ($allocationRows as $row) {
        $allocationStatus = (string) ($row['allocation_status'] ?? '');
        if (!in_array($allocationStatus, ['approved', 'finalized'], true)) {
            continue;
        }

        $amountCents = ubms_dashboard_sankey_to_cents($row['allocated_amount'] ?? null);
        if ($amountCents === null || $amountCents < 0) {
            $invalidAllocationData = true;
            continue;
        }

        $departmentId = filter_var(
            $row['department_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($departmentId === false) {
            $unmappedDepartmentCount++;
            $unmappedDepartmentCents += $amountCents;
        }

        $requestStatus = (string) ($row['request_status'] ?? '');
        if (!in_array($requestStatus, ['approved', 'partially_approved'], true)) {
            $excludedAllocationCount++;
            $excludedAllocationCents += $amountCents;
            continue;
        }
        if ($amountCents === 0) {
            continue;
        }

        $eligibleAllocationCount++;
        $allocatedCents += $amountCents;
        $requestId = filter_var(
            $row['request_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $departmentKey = $departmentId === false ? 'unmapped' : (string) $departmentId;
        $departmentName = trim((string) ($row['department_name'] ?? ''));
        if ($departmentKey === 'unmapped') {
            $departmentName = 'Department not mapped';
        } elseif ($departmentName === '') {
            $departmentName = 'Department #' . $departmentKey;
        }

        if (!isset($departments[$departmentKey])) {
            $departments[$departmentKey] = [
                'id' => $departmentId === false ? null : (int) $departmentId,
                'name' => $departmentName,
                'amountCents' => 0,
                'requests' => []
            ];
        }
        $departments[$departmentKey]['amountCents'] += $amountCents;
        $requestAllocationCents += $amountCents;

        $requestKey = $requestId === false
            ? 'allocation-' . (int) ($row['allocation_id'] ?? 0)
            : 'request-' . $requestId;
        if (!isset($departments[$departmentKey]['requests'][$requestKey])) {
            $requestCode = trim((string) ($row['request_code'] ?? ''));
            $requestTitle = trim((string) ($row['request_title'] ?? ''));
            $requestLabel = $requestCode !== '' ? $requestCode : '#' . (string) ($requestId ?: 'unknown');
            $departments[$departmentKey]['requests'][$requestKey] = [
                'nodeName' => $requestKey,
                'label' => $requestLabel,
                'requestCode' => $requestCode,
                'requestTitle' => $requestTitle,
                'requestStatus' => $requestStatus,
                'requestedAmount' => trim((string) ($row['requested_amount'] ?? '')),
                'departmentName' => $departmentName,
                'requestId' => $requestId === false ? null : (int) $requestId,
                'amountCents' => 0,
                'allocationStatuses' => []
            ];
        }
        $departments[$departmentKey]['requests'][$requestKey]['amountCents'] += $amountCents;
        $departments[$departmentKey]['requests'][$requestKey]['allocationStatuses'][$allocationStatus] = true;
    }

    $unmappedCount = (int) ($unmappedAllocations['allocation_count'] ?? 0);
    $unmappedCents = ubms_dashboard_sankey_to_cents($unmappedAllocations['allocated_total'] ?? '0.00');
    if ($unmappedCents === null || $unmappedCents < 0) {
        $invalidAllocationData = true;
        $unmappedCents = 0;
    }
    if ($unmappedCount > 0) {
        $warnings[] = $unmappedCount . ' approved/finalized allocation(s) totaling ' .
            ubms_dashboard_sankey_format_cents($unmappedCents) .
            ' have no matching request and cannot be assigned to a budget period.';
    }
    if ($unmappedDepartmentCount > 0) {
        $warnings[] = $unmappedDepartmentCount . ' allocation(s) totaling ' .
            ubms_dashboard_sankey_format_cents($unmappedDepartmentCents) .
            ' for this period have no department mapping. Eligible requests are shown under Department not mapped; ineligible request statuses remain excluded.';
    }
    if ($excludedAllocationCount > 0) {
        $warnings[] = $excludedAllocationCount . ' approved/finalized allocation(s) totaling ' .
            ubms_dashboard_sankey_format_cents($excludedAllocationCents) .
            ' belong to requests outside approved or partially approved status and were excluded.';
    }
    if ($invalidAllocationData) {
        $warnings[] = 'One or more allocation amounts are invalid. The flow is not shown.';
    }

    $departmentAllocationCents = 0;
    foreach ($departments as $department) {
        $departmentAllocationCents += $department['amountCents'];
    }
    if ($departmentAllocationCents !== $allocatedCents || $requestAllocationCents !== $allocatedCents) {
        $warnings[] = 'Allocation totals do not reconcile across department and request branches. The flow is not shown.';
        $invalidAllocationData = true;
    }

    $base = [
        'period' => $period,
        'budgetCents' => $budgetCents,
        'allocatedCents' => $allocatedCents,
        'unallocatedCents' => null,
        'allocationCount' => $eligibleAllocationCount,
        'warnings' => $warnings,
        'chartData' => ['nodes' => [], 'links' => []]
    ];

    if ($invalidAllocationData) {
        $base['state'] = 'invalid-data';
        return $base;
    }
    if ($allocatedCents > $budgetCents) {
        $base['state'] = 'overallocated';
        $base['warnings'][] = 'Approved/finalized allocations exceed the period budget by ' .
            ubms_dashboard_sankey_format_cents($allocatedCents - $budgetCents) .
            '. No misleading flow is shown.';
        return $base;
    }
    if ($budgetCents === 0) {
        $base['state'] = 'zero-budget';
        $base['unallocatedCents'] = 0;
        $base['warnings'][] = 'This budget period has a zero budget; there is no positive-value flow to display.';
        return $base;
    }

    $unallocatedCents = $budgetCents - $allocatedCents;
    $nodes = [];
    $links = [];
    ubms_dashboard_sankey_add_node($nodes, 'university-budget', 'University Budget', 'root', 0);
    if ($allocatedCents > 0) {
        ubms_dashboard_sankey_add_node($nodes, 'allocated-budget', 'Allocated Budget', 'allocated', 1);
        ubms_dashboard_sankey_add_link($links, 'university-budget', 'allocated-budget', $allocatedCents);

        foreach ($departments as $departmentKey => $department) {
            $departmentNode = 'department-' . $departmentKey;
            $allocationNode = 'allocation-group-' . $departmentKey;
            ubms_dashboard_sankey_add_node(
                $nodes,
                $departmentNode,
                $department['name'],
                'department',
                2,
                ['departmentId' => $department['id'], 'departmentKey' => $departmentKey]
            );
            ubms_dashboard_sankey_add_node(
                $nodes,
                $allocationNode,
                'Approved / Finalized',
                'allocation-group',
                3,
                [
                    'departmentId' => $department['id'],
                    'departmentKey' => $departmentKey,
                    'departmentName' => $department['name']
                ]
            );
            ubms_dashboard_sankey_add_link(
                $links,
                'allocated-budget',
                $departmentNode,
                $department['amountCents'],
                ['departmentId' => $department['id']]
            );
            ubms_dashboard_sankey_add_link(
                $links,
                $departmentNode,
                $allocationNode,
                $department['amountCents'],
                ['departmentId' => $department['id']]
            );

            foreach ($department['requests'] as $request) {
                ubms_dashboard_sankey_add_node(
                    $nodes,
                    $request['nodeName'],
                    $request['label'],
                    'request',
                    4,
                    [
                        'requestId' => $request['requestId'],
                        'departmentId' => $department['id'],
                        'departmentKey' => $departmentKey,
                        'departmentName' => $request['departmentName'],
                        'requestCode' => $request['requestCode'],
                        'requestTitle' => $request['requestTitle'],
                        'requestStatus' => $request['requestStatus'],
                        'requestedAmount' => $request['requestedAmount'],
                        'allocatedCents' => $request['amountCents'],
                        'allocationStatuses' => array_keys($request['allocationStatuses'])
                    ]
                );
                ubms_dashboard_sankey_add_link(
                    $links,
                    $allocationNode,
                    $request['nodeName'],
                    $request['amountCents'],
                    [
                        'requestId' => $request['requestId'],
                        'departmentId' => $department['id']
                    ]
                );
            }
        }
    }
    if ($unallocatedCents > 0) {
        ubms_dashboard_sankey_add_node($nodes, 'unallocated-budget', 'Unallocated Budget', 'unallocated', 1);
        ubms_dashboard_sankey_add_link($links, 'university-budget', 'unallocated-budget', $unallocatedCents);
    }

    if ($eligibleAllocationCount === 0) {
        $base['warnings'][] = 'No positive approved or finalized allocation amounts are recorded for this period.';
    }
    $chartData = ['nodes' => array_values($nodes), 'links' => $links];
    $nodeKinds = [];
    foreach ($chartData['nodes'] as $node) {
        $nodeKinds[$node['name']] = $node['kind'];
    }
    $rootFlowCents = 0;
    $allocatedDepartmentFlowCents = 0;
    $requestFlowCents = 0;
    foreach ($links as $link) {
        if ($link['source'] === 'university-budget') {
            $rootFlowCents += $link['value'];
        }
        if ($link['source'] === 'allocated-budget') {
            $allocatedDepartmentFlowCents += $link['value'];
        }
        if (($nodeKinds[$link['target']] ?? '') === 'request') {
            $requestFlowCents += $link['value'];
        }
    }
    if (
        !ubms_dashboard_sankey_chart_is_valid($chartData) ||
        $rootFlowCents !== $budgetCents ||
        $allocatedDepartmentFlowCents !== $allocatedCents ||
        $requestFlowCents !== $allocatedCents
    ) {
        $base['state'] = 'invalid-data';
        $base['warnings'][] = 'Generated budget flows failed validation or financial reconciliation. The flow is not shown.';
        return $base;
    }
    $base['state'] = 'ready';
    $base['unallocatedCents'] = $unallocatedCents;
    $base['chartData'] = $chartData;
    return $base;
}

function ubms_dashboard_sankey_user_flow(PDO $conn, int $departmentId, int $budgetPeriodId): array
{
    $requestQuery = $conn->prepare(
        'SELECT br.request_id, br.request_code, br.request_title, br.request_status,
                br.requested_amount, a.allocation_id, a.allocated_amount, a.allocation_status
         FROM budget_requests AS br
         LEFT JOIN allocations AS a ON a.request_id = br.request_id
         WHERE br.department_id = :department_id
           AND br.budget_period_id = :budget_period_id
         ORDER BY br.request_status ASC, br.request_id ASC'
    );
    $requestQuery->execute([
        'department_id' => $departmentId,
        'budget_period_id' => $budgetPeriodId
    ]);
    $requests = $requestQuery->fetchAll(PDO::FETCH_ASSOC);

    return ubms_dashboard_sankey_build_user_flow($requests);
}

function ubms_dashboard_sankey_build_user_flow(array $requests): array
{
    $statusLabels = [
        'submitted' => 'Submitted',
        'under_review' => 'Under Review',
        'approved' => 'Approved',
        'partially_approved' => 'Partially Approved',
        'rejected' => 'Rejected',
        'draft' => 'Draft',
        'cancelled' => 'Cancelled'
    ];
    $statusOrder = array_keys($statusLabels);
    $statusTotals = [];
    $statusOutcomes = [];
    $totalRequestedCents = 0;
    $recordedFundedCents = 0;
    $fundedCents = 0;
    $overfundedCents = 0;
    $ineligibleAllocationCents = 0;
    $ineligibleAllocationCount = 0;
    $invalidData = false;
    $uniqueRequestStatuses = [];

    foreach ($requests as $request) {
        $requestId = filter_var(
            $request['request_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($requestId !== false) {
            $uniqueRequestStatuses[(string) $requestId] = (string) ($request['request_status'] ?? '');
        }
    }

    $requestStatusCounts = [
        'total' => count($uniqueRequestStatuses),
        'submitted' => 0,
        'under_review' => 0,
        'approved' => 0,
        'rejected' => 0
    ];
    foreach ($uniqueRequestStatuses as $status) {
        if (array_key_exists($status, $requestStatusCounts) && $status !== 'total') {
            $requestStatusCounts[$status]++;
        }
    }
    $requestStatusCounts['pending'] =
        $requestStatusCounts['submitted'] + $requestStatusCounts['under_review'];

    foreach ($requests as $request) {
        $requestedCents = ubms_dashboard_sankey_to_cents($request['requested_amount'] ?? null);
        if ($requestedCents === null || $requestedCents < 0) {
            $invalidData = true;
            continue;
        }

        $status = (string) ($request['request_status'] ?? '');
        if (!array_key_exists($status, $statusLabels)) {
            $status = 'other';
            $statusLabels['other'] = 'Other status';
        }
        $statusTotals[$status] = ($statusTotals[$status] ?? 0) + $requestedCents;
        $totalRequestedCents += $requestedCents;

        $requestFundedCents = 0;
        if (!empty($request['allocation_id'])) {
            $allocationStatus = (string) ($request['allocation_status'] ?? '');
            $allocationCents = ubms_dashboard_sankey_to_cents($request['allocated_amount'] ?? null);
            if ($allocationCents === null || $allocationCents < 0) {
                $invalidData = true;
            } elseif (in_array($allocationStatus, ['approved', 'finalized'], true)) {
                if (in_array($status, ['approved', 'partially_approved'], true)) {
                    $recordedFundedCents += $allocationCents;
                    $requestFundedCents = min($requestedCents, $allocationCents);
                    $fundedCents += $requestFundedCents;
                    $overfundedCents += max(0, $allocationCents - $requestedCents);
                } else {
                    $ineligibleAllocationCount++;
                    $ineligibleAllocationCents += $allocationCents;
                }
            }
        }

        $statusOutcomes[$status]['fundedCents'] =
            ($statusOutcomes[$status]['fundedCents'] ?? 0) + $requestFundedCents;
    }

    $statusSumCents = array_sum($statusTotals);
    $warnings = [];
    if ($statusSumCents !== $totalRequestedCents) {
        $invalidData = true;
        $warnings[] = 'Request totals do not reconcile with the status branches.';
    }
    if ($invalidData) {
        $warnings[] = 'One or more request or allocation amounts are invalid. The flow is not shown.';
    }
    if ($ineligibleAllocationCount > 0) {
        $warnings[] = $ineligibleAllocationCount . ' approved/finalized allocation(s) totaling ' .
            ubms_dashboard_sankey_format_cents($ineligibleAllocationCents) .
            ' belong to requests that are not approved or partially approved and were excluded from funding.';
    }
    if ($overfundedCents > 0) {
        $warnings[] = 'Recorded approved/finalized funding exceeds request value by ' .
            ubms_dashboard_sankey_format_cents($overfundedCents) .
            '. Funded flow widths are capped at request values; verify these records.';
    }

    $base = [
        'state' => 'ready',
        'requestCount' => count($requests),
        'requestStatusCounts' => $requestStatusCounts,
        'totalRequestedCents' => $totalRequestedCents,
        'recordedFundedCents' => $recordedFundedCents,
        'fundedCents' => $fundedCents,
        'warnings' => $warnings,
        'chartData' => ['nodes' => [], 'links' => []]
    ];
    if ($invalidData) {
        $base['state'] = 'invalid-data';
        return $base;
    }
    if (!$requests) {
        $base['state'] = 'no-requests';
        return $base;
    }
    if ($totalRequestedCents === 0) {
        $base['state'] = 'zero-request-value';
        return $base;
    }

    $nodes = [];
    $links = [];
    ubms_dashboard_sankey_add_node($nodes, 'department-request-value', 'Department Request Value', 'root', 0);
    foreach ($statusOrder as $status) {
        $requestedCents = $statusTotals[$status] ?? 0;
        if ($requestedCents <= 0) {
            continue;
        }

        $statusNode = 'status-' . $status;
        ubms_dashboard_sankey_add_node(
            $nodes,
            $statusNode,
            $statusLabels[$status],
            'status',
            1,
            ['status' => $status]
        );
        ubms_dashboard_sankey_add_link($links, 'department-request-value', $statusNode, $requestedCents);

        $fundedForStatus = $statusOutcomes[$status]['fundedCents'] ?? 0;
        if (in_array($status, ['approved', 'partially_approved'], true)) {
            $unfundedForStatus = $requestedCents - $fundedForStatus;
            if ($fundedForStatus > 0) {
                $fundedNode = 'outcome-funded-' . $status;
                ubms_dashboard_sankey_add_node(
                    $nodes,
                    $fundedNode,
                    'Actually funded',
                    'funded',
                    2,
                    ['status' => $status]
                );
                ubms_dashboard_sankey_add_link($links, $statusNode, $fundedNode, $fundedForStatus);
            }
            if ($unfundedForStatus > 0) {
                $unfundedNode = 'outcome-unfunded-' . $status;
                ubms_dashboard_sankey_add_node(
                    $nodes,
                    $unfundedNode,
                    $status === 'approved' ? 'Approved, not funded' : 'Remaining unfunded',
                    'unfunded',
                    2,
                    ['status' => $status]
                );
                ubms_dashboard_sankey_add_link($links, $statusNode, $unfundedNode, $unfundedForStatus);
            }
        } else {
            $unfundedNode = 'outcome-unfunded-' . $status;
            ubms_dashboard_sankey_add_node(
                $nodes,
                $unfundedNode,
                'Not funded · ' . $statusLabels[$status],
                'unfunded',
                2,
                ['status' => $status]
            );
            ubms_dashboard_sankey_add_link($links, $statusNode, $unfundedNode, $requestedCents);
        }
    }

    if (isset($statusTotals['other']) && $statusTotals['other'] > 0) {
        $otherNode = 'status-other';
        ubms_dashboard_sankey_add_node(
            $nodes,
            $otherNode,
            $statusLabels['other'],
            'status',
            1,
            ['status' => 'other']
        );
        ubms_dashboard_sankey_add_link(
            $links,
            'department-request-value',
            $otherNode,
            $statusTotals['other']
        );
        $otherOutcome = 'outcome-unfunded-other';
        ubms_dashboard_sankey_add_node(
            $nodes,
            $otherOutcome,
            'Not funded · Other status',
            'unfunded',
            2,
            ['status' => 'other']
        );
        ubms_dashboard_sankey_add_link(
            $links,
            $otherNode,
            $otherOutcome,
            $statusTotals['other']
        );
        $warnings[] = 'Requests with unrecognized statuses are shown under Other status.';
    }

    $chartData = ['nodes' => array_values($nodes), 'links' => $links];
    $statusFlowCents = 0;
    $outcomeFlowCents = 0;
    foreach ($links as $link) {
        if ($link['source'] === 'department-request-value') {
            $statusFlowCents += $link['value'];
        }
        if (strpos($link['target'], 'outcome-') === 0) {
            $outcomeFlowCents += $link['value'];
        }
    }
    if (
        !ubms_dashboard_sankey_chart_is_valid($chartData) ||
        $statusFlowCents !== $totalRequestedCents ||
        $outcomeFlowCents !== $totalRequestedCents
    ) {
        $base['state'] = 'invalid-data';
        $base['warnings'][] = 'Generated request flows failed validation or financial reconciliation. The flow is not shown.';
        return $base;
    }

    $base['chartData'] = $chartData;
    return $base;
}

function ubms_dashboard_sankey_json(array $data): string
{
    return json_encode(
        $data,
        JSON_THROW_ON_ERROR |
        JSON_HEX_TAG |
        JSON_HEX_AMP |
        JSON_HEX_APOS |
        JSON_HEX_QUOT |
        JSON_INVALID_UTF8_SUBSTITUTE
    );
}
