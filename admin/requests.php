<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

ubms_require_authenticated('../index.php');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed.');
}

require_once __DIR__ . '/../database/db-config.php';

try {
    ubms_require_role($conn, 'admin', '../index.php');
} catch (PDOException $e) {
    error_log('UBMS request-page access verification failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to verify request-page access. Please try again later.');
}

$pageError = '';
$summary = [
    'total' => 0,
    'submitted' => 0,
    'under_review' => 0,
    'approved' => 0,
    'partially_approved' => 0,
    'rejected' => 0
];
$departments = [];
$budgetPeriods = [];
$requests = [];
$documentsByRequest = [];
$historyByRequest = [];
$totalPages = 1;
$totalMatchingRequests = 0;
$adminName = (string) ($_SESSION['user_name'] ?? 'Admin');

$statusLabels = [
    'draft' => 'Draft',
    'submitted' => 'Submitted',
    'under_review' => 'Under Review',
    'approved' => 'Approved',
    'partially_approved' => 'Partially Approved',
    'rejected' => 'Rejected',
    'cancelled' => 'Cancelled'
];
$priorityLabels = [
    'critical' => 'Critical',
    'high' => 'High',
    'medium' => 'Medium',
    'low' => 'Low'
];
$priorities = array_keys($priorityLabels);
$statuses = array_keys($statusLabels);
$sortColumns = [
    'submitted_at' => 'br.submitted_at',
    'request_code' => 'br.request_code',
    'request_title' => 'br.request_title',
    'department' => 'd.department_name',
    'budget_period' => 'bp.period_name',
    'requested_amount' => 'br.requested_amount',
    'priority' => 'br.priority_level',
    'status' => 'br.request_status'
];
$sortLabels = [
    'submitted_at' => 'Submission Date',
    'request_code' => 'Request Code',
    'request_title' => 'Request Title',
    'department' => 'Department',
    'budget_period' => 'Budget Period',
    'requested_amount' => 'Requested Amount',
    'priority' => 'Priority',
    'status' => 'Status'
];

$search = isset($_GET['search']) && is_string($_GET['search'])
    ? trim(substr($_GET['search'], 0, 200))
    : '';
$departmentFilter = '';
$periodFilter = '';
$priorityFilter = '';
$statusFilter = '';
$sort = isset($_GET['sort']) && is_string($_GET['sort']) && isset($sortColumns[$_GET['sort']])
    ? $_GET['sort']
    : 'submitted_at';
$direction = isset($_GET['direction']) && is_string($_GET['direction'])
    && strtolower($_GET['direction']) === 'asc'
    ? 'ASC'
    : 'DESC';
$requestedRequestId = isset($_GET['request_id']) && is_string($_GET['request_id'])
    ? filter_var($_GET['request_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$requestedRequestId = $requestedRequestId === false ? null : (int) $requestedRequestId;
$pageNumber = isset($_GET['page']) && is_string($_GET['page'])
    ? filter_var($_GET['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : 1;
$pageNumber = $pageNumber === false ? 1 : (int) $pageNumber;
$pageSize = 10;

try {
    $departments = $conn->query(
        'SELECT department_id, department_name
         FROM departments
         ORDER BY department_name ASC, department_id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
    $budgetPeriods = $conn->query(
        'SELECT budget_period_id, period_name, start_date, end_date
         FROM budget_periods
         ORDER BY start_date DESC, budget_period_id DESC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $departmentIds = array_map('intval', array_column($departments, 'department_id'));
    $periodIds = array_map('intval', array_column($budgetPeriods, 'budget_period_id'));
    $rawDepartmentFilter = isset($_GET['department_id']) && is_string($_GET['department_id'])
        ? filter_var($_GET['department_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    $rawPeriodFilter = isset($_GET['budget_period_id']) && is_string($_GET['budget_period_id'])
        ? filter_var($_GET['budget_period_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    if ($rawDepartmentFilter !== false && in_array((int) $rawDepartmentFilter, $departmentIds, true)) {
        $departmentFilter = (string) (int) $rawDepartmentFilter;
    }
    if ($rawPeriodFilter !== false && in_array((int) $rawPeriodFilter, $periodIds, true)) {
        $periodFilter = (string) (int) $rawPeriodFilter;
    }
    if (isset($_GET['priority']) && is_string($_GET['priority']) && in_array($_GET['priority'], $priorities, true)) {
        $priorityFilter = $_GET['priority'];
    }
    if (isset($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], $statuses, true)) {
        $statusFilter = $_GET['status'];
    }

    $conditions = [];
    $parameters = [];
    if ($search !== '') {
        $conditions[] = '(br.request_code LIKE :search_code OR br.request_title LIKE :search_title)';
        $searchTerm = '%' . $search . '%';
        $parameters['search_code'] = $searchTerm;
        $parameters['search_title'] = $searchTerm;
    }
    if ($departmentFilter !== '') {
        $conditions[] = 'br.department_id = :department_id';
        $parameters['department_id'] = (int) $departmentFilter;
    }
    if ($periodFilter !== '') {
        $conditions[] = 'br.budget_period_id = :budget_period_id';
        $parameters['budget_period_id'] = (int) $periodFilter;
    }
    if ($priorityFilter !== '') {
        $conditions[] = 'br.priority_level = :priority';
        $parameters['priority'] = $priorityFilter;
    }
    if ($statusFilter !== '') {
        $conditions[] = 'br.request_status = :status';
        $parameters['status'] = $statusFilter;
    }
    if ($requestedRequestId !== null) {
        $conditions[] = 'br.request_id = :request_id';
        $parameters['request_id'] = $requestedRequestId;
    }
    $whereSql = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';

    $summaryQuery = $conn->query(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(request_status = 'submitted'), 0) AS submitted,
                COALESCE(SUM(request_status = 'under_review'), 0) AS under_review,
                COALESCE(SUM(request_status = 'approved'), 0) AS approved,
                COALESCE(SUM(request_status = 'partially_approved'), 0) AS partially_approved,
                COALESCE(SUM(request_status = 'rejected'), 0) AS rejected
         FROM budget_requests"
    );
    $summaryRow = $summaryQuery->fetch(PDO::FETCH_ASSOC);
    if ($summaryRow) {
        foreach ($summary as $key => $unusedCount) {
            $summary[$key] = (int) $summaryRow[$key];
        }
    }

    $countQuery = $conn->prepare('SELECT COUNT(*) FROM budget_requests AS br' . $whereSql);
    $countQuery->execute($parameters);
    $totalMatchingRequests = (int) $countQuery->fetchColumn();
    $totalPages = max(1, (int) ceil($totalMatchingRequests / $pageSize));
    $pageNumber = min($pageNumber, $totalPages);
    $offset = ($pageNumber - 1) * $pageSize;

    $requestQuery = $conn->prepare(
        'SELECT br.request_id, br.request_code, br.request_title, br.request_description,
                br.request_justification, br.requested_amount, br.minimum_amount,
                br.funding_type, br.priority_level, br.request_status,
                br.submitted_at, br.created_at, br.updated_at,
                d.department_name, bp.period_name,
                submitter.user_name AS submitter_name
         FROM budget_requests AS br
         LEFT JOIN departments AS d ON d.department_id = br.department_id
         LEFT JOIN budget_periods AS bp ON bp.budget_period_id = br.budget_period_id
         LEFT JOIN users AS submitter ON submitter.user_id = br.submitted_by'
         . $whereSql .
        ' ORDER BY ' . $sortColumns[$sort] . ' ' . $direction . ', br.request_id DESC
         LIMIT :page_size OFFSET :offset'
    );
    foreach ($parameters as $name => $value) {
        $requestQuery->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $requestQuery->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
    $requestQuery->bindValue(':offset', $offset, PDO::PARAM_INT);
    $requestQuery->execute();
    $requests = $requestQuery->fetchAll(PDO::FETCH_ASSOC);

    if ($requests) {
        $requestIds = array_map('intval', array_column($requests, 'request_id'));
        $placeholders = implode(', ', array_fill(0, count($requestIds), '?'));

        $documentQuery = $conn->prepare(
            'SELECT rd.request_id, rd.document_name, rd.document_type, rd.uploaded_at,
                    uploader.user_name AS uploader_name
             FROM request_documents AS rd
             LEFT JOIN users AS uploader ON uploader.user_id = rd.uploaded_by
             WHERE rd.request_id IN (' . $placeholders . ')
             ORDER BY rd.uploaded_at DESC, rd.document_id DESC'
        );
        $documentQuery->execute($requestIds);
        foreach ($documentQuery->fetchAll(PDO::FETCH_ASSOC) as $document) {
            $documentsByRequest[(int) $document['request_id']][] = $document;
        }

        $historyQuery = $conn->prepare(
            'SELECT ah.request_id, ah.action_taken, ah.previous_status, ah.new_status,
                    ah.decision_comments, ah.action_at, actor.user_name AS actor_name
             FROM approval_history AS ah
             LEFT JOIN users AS actor ON actor.user_id = ah.action_by
             WHERE ah.request_id IN (' . $placeholders . ')
             ORDER BY ah.action_at DESC, ah.approval_id DESC'
        );
        $historyQuery->execute($requestIds);
        foreach ($historyQuery->fetchAll(PDO::FETCH_ASSOC) as $history) {
            $historyByRequest[(int) $history['request_id']][] = $history;
        }
    }
} catch (PDOException $e) {
    error_log('UBMS admin budget requests query failed: ' . $e->getMessage());
    $pageError = 'Request information is temporarily unavailable. Please try again later.';
    $summary = array_fill_keys(array_keys($summary), 0);
    $requests = [];
    $totalMatchingRequests = 0;
    $totalPages = 1;
    $documentsByRequest = [];
    $historyByRequest = [];
}

$queryState = [
    'search' => $search,
    'department_id' => $departmentFilter,
    'budget_period_id' => $periodFilter,
    'priority' => $priorityFilter,
    'status' => $statusFilter,
    'sort' => $sort,
    'direction' => strtolower($direction)
];
$pageUrl = static function (int $targetPage) use ($queryState): string {
    return 'requests.php?' . http_build_query(array_merge($queryState, ['page' => max(1, $targetPage)]));
};
$currency = static function ($amount): string {
    return 'Rs. ' . number_format((float) $amount, 2);
};
$statusClass = [
    'draft' => 'status-draft',
    'submitted' => 'status-submitted',
    'under_review' => 'status-under-review',
    'approved' => 'status-approved',
    'partially_approved' => 'status-partially-approved',
    'rejected' => 'status-rejected',
    'cancelled' => 'status-cancelled'
];
$priorityClass = [
    'critical' => 'priority-critical',
    'high' => 'priority-high',
    'medium' => 'priority-medium',
    'low' => 'priority-low'
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>UBMS | Budget Requests</title>
    <link rel="stylesheet" href="../assets/css/ubms-theme.css">
    <link rel="stylesheet" href="../assets/css/ubms-layout.css">
    <link rel="stylesheet" href="../assets/css/ubms-typography.css">
    <link rel="stylesheet" href="../assets/css/requests.css">
</head>
<body class="admin-dashboard">
<div class="dashboard-layout">
    <aside class="sidebar" id="sidebar" aria-label="Admin navigation">
        <div class="sidebar-brand">
            <img src="../assets/images/ku-logo.png" alt="Kathmandu University Logo">
            <div class="brand-name"><h2>UBMS</h2><p>KU Budget Management</p></div>
        </div>
        <p class="sidebar-section">Main Menu</p>
        <nav aria-label="Main navigation">
            <ul class="sidebar-menu">
                <li><a href="admin-dash.php"><svg class="icon-svg" aria-hidden="true" viewBox="0 0 24 24"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>Dashboard</a></li>
                <li><a href="requests.php" class="active" aria-current="page"><svg class="icon-svg" aria-hidden="true" viewBox="0 0 24 24"><path d="M5 3h10l4 4v14H5zM15 3v5h4M8 12h8M8 16h8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>Budget Requests</a></li>
                <li><a href="allocations.php"><svg class="icon-svg" aria-hidden="true" viewBox="0 0 24 24"><path d="M11 3a9 9 0 1 0 10 10h-9zM14 3v7h7a9 9 0 0 0-7-7z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>Budget Allocations</a></li>
                <li><a href="user-management.php"><svg class="icon-svg" aria-hidden="true" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 5.2a3.4 3.4 0 0 1 0 6.6M18 14a5.5 5.5 0 0 1 3.5 5.2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>User Management</a></li>
            </ul>
        </nav>
        <p class="sidebar-section">Account</p>
        <ul class="sidebar-menu">
            <li><a href="profile.php"><svg class="icon-svg" aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M4 21a8 8 0 0 1 16 0" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>My Profile</a></li>
            <li><a href="settings.php"><svg class="icon-svg" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.8 3.1-.2-.1a1.7 1.7 0 0 0-1.9.3l-.2.2h-3.6l-.1-.2a1.7 1.7 0 0 0-1.6-1.1h-.3l-3.1-1.8.1-.2a1.7 1.7 0 0 0-.3-1.9l-.2-.2v-3.6l.2-.1a1.7 1.7 0 0 0 1.1-1.6v-.3l1.8-3.1.2.1a1.7 1.7 0 0 0 1.9-.3l.2-.2h3.6l.1.2a1.7 1.7 0 0 0 1.6 1.1h.3l3.1 1.8-.1.2a1.7 1.7 0 0 0 .3 1.9l.2.2v3.6z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Settings</a></li>
        </ul>
        <div class="sidebar-bottom">
            <form method="post" action="../logout.php">
                <input type="hidden" name="csrf_token" value="<?php echo ubms_e($_SESSION['csrf_token'] ?? ''); ?>">
                <button type="submit"><svg class="icon-svg" aria-hidden="true" viewBox="0 0 24 24"><path d="M10 17l5-5-5-5M15 12H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>Sign Out</button>
            </form>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <button class="menu-toggle" id="menuToggle" type="button" aria-label="Toggle navigation"><svg class="icon-svg" aria-hidden="true" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
                <div class="page-heading">
                    <h1>Budget Requests</h1>
                    <p>Manage and review budget requests submitted by university departments.</p>
                </div>
            </div>
            <div class="profile">
                <span class="profile-avatar" aria-hidden="true"><?php echo ubms_e(strtoupper(substr($adminName, 0, 1))); ?></span>
                <span><?php echo ubms_e($adminName); ?></span>
            </div>
        </header>

        <div class="content-wrapper requests-content">
            <?php if ($pageError !== ''): ?>
                <p class="notice notice-error" role="alert"><?php echo ubms_e($pageError); ?></p>
            <?php else: ?>
                <section class="request-summary-grid" aria-label="Budget request totals">
                    <?php
                    $summaryLabels = [
                        'total' => 'Total Requests',
                        'submitted' => 'Submitted',
                        'under_review' => 'Under Review',
                        'approved' => 'Approved',
                        'partially_approved' => 'Partially Approved',
                        'rejected' => 'Rejected'
                    ];
                    foreach ($summaryLabels as $summaryKey => $summaryLabel):
                    ?>
                        <article class="summary-card">
                            <span><?php echo ubms_e($summaryLabel); ?></span>
                            <strong><?php echo $summary[$summaryKey]; ?></strong>
                        </article>
                    <?php endforeach; ?>
                </section>

                <section class="panel request-filter-panel" aria-label="Search and filter budget requests">
                    <form method="get" action="requests.php" class="request-filter-grid">
                        <div>
                            <label for="requestSearch">Search request code or title</label>
                            <input id="requestSearch" type="search" name="search" maxlength="200"
                                value="<?php echo ubms_e($search); ?>" placeholder="Search requests">
                        </div>
                        <div>
                            <label for="departmentFilter">Department</label>
                            <select id="departmentFilter" name="department_id">
                                <option value="">All departments</option>
                                <?php foreach ($departments as $department): ?>
                                    <option value="<?php echo (int) $department['department_id']; ?>" <?php echo $departmentFilter === (string) $department['department_id'] ? 'selected' : ''; ?>>
                                        <?php echo ubms_e($department['department_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="periodFilter">Budget Period</label>
                            <select id="periodFilter" name="budget_period_id">
                                <option value="">All budget periods</option>
                                <?php foreach ($budgetPeriods as $period): ?>
                                    <option value="<?php echo (int) $period['budget_period_id']; ?>" <?php echo $periodFilter === (string) $period['budget_period_id'] ? 'selected' : ''; ?>>
                                        <?php echo ubms_e($period['period_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="priorityFilter">Priority</label>
                            <select id="priorityFilter" name="priority">
                                <option value="">All priorities</option>
                                <?php foreach ($priorityLabels as $priorityValue => $priorityLabel): ?>
                                    <option value="<?php echo ubms_e($priorityValue); ?>" <?php echo $priorityFilter === $priorityValue ? 'selected' : ''; ?>>
                                        <?php echo ubms_e($priorityLabel); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="statusFilter">Status</label>
                            <select id="statusFilter" name="status">
                                <option value="">All statuses</option>
                                <?php foreach ($statusLabels as $statusValue => $statusLabel): ?>
                                    <option value="<?php echo ubms_e($statusValue); ?>" <?php echo $statusFilter === $statusValue ? 'selected' : ''; ?>>
                                        <?php echo ubms_e($statusLabel); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="sortFilter">Sort by</label>
                            <select id="sortFilter" name="sort">
                                <?php foreach ($sortLabels as $sortValue => $sortLabel): ?>
                                    <option value="<?php echo ubms_e($sortValue); ?>" <?php echo $sort === $sortValue ? 'selected' : ''; ?>>
                                        <?php echo ubms_e($sortLabel); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="directionFilter">Order</label>
                            <select id="directionFilter" name="direction">
                                <option value="desc" <?php echo $direction === 'DESC' ? 'selected' : ''; ?>>Descending</option>
                                <option value="asc" <?php echo $direction === 'ASC' ? 'selected' : ''; ?>>Ascending</option>
                            </select>
                        </div>
                        <div class="request-filter-actions">
                            <button class="button" type="submit">Apply Filters</button>
                            <a class="button button-secondary" href="requests.php">Clear Filters</a>
                        </div>
                    </form>
                </section>

                <section class="table-panel request-list-panel" aria-label="Budget request list">
                    <div class="table-heading request-table-heading">
                        <div>
                            <h3>Department Requests</h3>
                            <p><?php echo $totalMatchingRequests; ?> matching request<?php echo $totalMatchingRequests === 1 ? '' : 's'; ?></p>
                        </div>
                    </div>
                    <div class="request-table-wrap">
                        <table class="request-table">
                            <thead>
                            <tr>
                                <th scope="col">Request Code</th>
                                <th scope="col">Request Title</th>
                                <th scope="col">Department</th>
                                <th scope="col">Budget Period</th>
                                <th scope="col">Requested Amount</th>
                                <th scope="col">Priority</th>
                                <th scope="col">Status</th>
                                <th scope="col">Submission Date</th>
                                <th scope="col">Actions</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (!$requests): ?>
                                <tr>
                                    <td class="request-empty-state" colspan="9">No budget requests match your search and filters.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($requests as $request): ?>
                                    <?php
                                    $requestId = (int) $request['request_id'];
                                    $requestStatus = (string) $request['request_status'];
                                    $requestPriority = (string) $request['priority_level'];
                                    $submittedTimestamp = !empty($request['submitted_at']) ? strtotime((string) $request['submitted_at']) : false;
                                    $submissionDate = $submittedTimestamp === false ? 'Not submitted' : date('Y-m-d', $submittedTimestamp);
                                    ?>
                                    <tr>
                                        <td class="request-code"><?php echo ubms_e($request['request_code']); ?></td>
                                        <td class="request-title-cell"><?php echo ubms_e($request['request_title']); ?></td>
                                        <td><?php echo ubms_e($request['department_name'] ?? 'Unavailable'); ?></td>
                                        <td><?php echo ubms_e($request['period_name'] ?? 'Unavailable'); ?></td>
                                        <td class="amount-cell"><?php echo ubms_e($currency($request['requested_amount'])); ?></td>
                                        <td><span class="request-badge <?php echo ubms_e($priorityClass[$requestPriority] ?? 'priority-low'); ?>"><?php echo ubms_e($priorityLabels[$requestPriority] ?? ucfirst($requestPriority)); ?></span></td>
                                        <td><span class="request-badge <?php echo ubms_e($statusClass[$requestStatus] ?? 'status-draft'); ?>"><?php echo ubms_e($statusLabels[$requestStatus] ?? ucfirst(str_replace('_', ' ', $requestStatus))); ?></span></td>
                                        <td><?php echo ubms_e($submissionDate); ?></td>
                                        <td><button class="button button-secondary request-view-button" type="button" data-dialog="requestDetails<?php echo $requestId; ?>">View Details</button></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="request-pagination">
                        <span>Page <?php echo $pageNumber; ?> of <?php echo $totalPages; ?></span>
                        <nav aria-label="Request table pages">
                            <?php if ($pageNumber > 1): ?>
                                <a class="button button-secondary" href="<?php echo ubms_e($pageUrl($pageNumber - 1)); ?>">Previous</a>
                            <?php else: ?>
                                <span class="button button-secondary pagination-disabled" aria-disabled="true">Previous</span>
                            <?php endif; ?>
                            <?php if ($pageNumber < $totalPages): ?>
                                <a class="button button-secondary" href="<?php echo ubms_e($pageUrl($pageNumber + 1)); ?>">Next</a>
                            <?php else: ?>
                                <span class="button button-secondary pagination-disabled" aria-disabled="true">Next</span>
                            <?php endif; ?>
                        </nav>
                    </div>
                </section>

                <?php foreach ($requests as $request): ?>
                    <?php
                    $requestId = (int) $request['request_id'];
                    $requestStatus = (string) $request['request_status'];
                    $requestPriority = (string) $request['priority_level'];
                    ?>
                    <dialog class="request-details-dialog" id="requestDetails<?php echo $requestId; ?>" aria-labelledby="requestDetailsTitle<?php echo $requestId; ?>">
                        <div class="dialog-header">
                            <div>
                                <h3 id="requestDetailsTitle<?php echo $requestId; ?>">Request Details</h3>
                                <p><?php echo ubms_e($request['request_code']); ?></p>
                            </div>
                            <button class="button button-secondary dialog-close" type="button">Close</button>
                        </div>
                        <div class="dialog-body request-details-body">
                            <dl class="request-detail-grid">
                                <div><dt>Request Title</dt><dd><?php echo ubms_e($request['request_title']); ?></dd></div>
                                <div><dt>Department</dt><dd><?php echo ubms_e($request['department_name'] ?? 'Unavailable'); ?></dd></div>
                                <div><dt>Budget Period</dt><dd><?php echo ubms_e($request['period_name'] ?? 'Unavailable'); ?></dd></div>
                                <div><dt>Submitter</dt><dd><?php echo ubms_e($request['submitter_name'] ?? 'Unavailable'); ?></dd></div>
                                <div><dt>Requested Amount</dt><dd><?php echo ubms_e($currency($request['requested_amount'])); ?></dd></div>
                                <div><dt>Minimum Amount</dt><dd><?php echo ubms_e($currency($request['minimum_amount'])); ?></dd></div>
                                <div><dt>Funding Type</dt><dd><?php echo ubms_e(ucwords(str_replace('_', ' ', (string) $request['funding_type']))); ?></dd></div>
                                <div><dt>Priority</dt><dd><span class="request-badge <?php echo ubms_e($priorityClass[$requestPriority] ?? 'priority-low'); ?>"><?php echo ubms_e($priorityLabels[$requestPriority] ?? ucfirst($requestPriority)); ?></span></dd></div>
                                <div><dt>Status</dt><dd><span class="request-badge <?php echo ubms_e($statusClass[$requestStatus] ?? 'status-draft'); ?>"><?php echo ubms_e($statusLabels[$requestStatus] ?? ucfirst(str_replace('_', ' ', $requestStatus))); ?></span></dd></div>
                                <div><dt>Submission Date</dt><dd><?php echo ubms_e($request['submitted_at'] ?? 'Not submitted'); ?></dd></div>
                                <div><dt>Created</dt><dd><?php echo ubms_e($request['created_at'] ?? 'Unavailable'); ?></dd></div>
                                <div><dt>Last Updated</dt><dd><?php echo ubms_e($request['updated_at'] ?? 'Unavailable'); ?></dd></div>
                                <div class="request-detail-wide"><dt>Description</dt><dd><?php echo nl2br(ubms_e($request['request_description'] ?? 'Not provided')); ?></dd></div>
                                <div class="request-detail-wide"><dt>Justification</dt><dd><?php echo nl2br(ubms_e($request['request_justification'] ?? 'Not provided')); ?></dd></div>
                            </dl>

                            <section class="request-detail-section">
                                <h4>Supporting Documents</h4>
                                <?php $requestDocuments = $documentsByRequest[$requestId] ?? []; ?>
                                <?php if ($requestDocuments): ?>
                                    <ul class="request-detail-list">
                                        <?php foreach ($requestDocuments as $document): ?>
                                            <li>
                                                <strong><?php echo ubms_e($document['document_name']); ?></strong>
                                                <span><?php echo ubms_e($document['document_type'] ?: 'File type unavailable'); ?> · Uploaded <?php echo ubms_e($document['uploaded_at'] ?? 'date unavailable'); ?> by <?php echo ubms_e($document['uploader_name'] ?? 'Unknown user'); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    <p class="empty-state">No supporting documents recorded.</p>
                                <?php endif; ?>
                            </section>

                            <section class="request-detail-section">
                                <h4>Approval History</h4>
                                <?php $requestHistory = $historyByRequest[$requestId] ?? []; ?>
                                <?php if ($requestHistory): ?>
                                    <ol class="request-detail-list request-history-list">
                                        <?php foreach ($requestHistory as $history): ?>
                                            <li>
                                                <strong><?php echo ubms_e(ucwords(str_replace('_', ' ', $history['action_taken']))); ?></strong>
                                                <span><?php echo ubms_e($history['action_at'] ?? 'Date unavailable'); ?> · <?php echo ubms_e($history['actor_name'] ?? 'Unknown user'); ?>
                                                    <?php if (!empty($history['previous_status']) || !empty($history['new_status'])): ?>
                                                        · <?php echo ubms_e($history['previous_status'] ?: '—'); ?> → <?php echo ubms_e($history['new_status'] ?: '—'); ?>
                                                    <?php endif; ?>
                                                </span>
                                                <?php if (!empty($history['decision_comments'])): ?>
                                                    <p><?php echo nl2br(ubms_e($history['decision_comments'])); ?></p>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ol>
                                <?php else: ?>
                                    <p class="empty-state">No approval history recorded.</p>
                                <?php endif; ?>
                            </section>
                        </div>
                        <div class="dialog-footer">
                            <button class="button dialog-close" type="button">Done</button>
                        </div>
                    </dialog>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </main>
</div>
<script>
    const requestMenuToggle = document.getElementById('menuToggle');
    const requestSidebar = document.getElementById('sidebar');
    requestMenuToggle.addEventListener('click', function () {
        requestSidebar.classList.toggle('open');
    });
    document.addEventListener('click', function (event) {
        if (window.innerWidth <= 700 && !requestSidebar.contains(event.target) && !requestMenuToggle.contains(event.target)) {
            requestSidebar.classList.remove('open');
        }
    });
    document.querySelectorAll('[data-dialog]').forEach(function (button) {
        button.addEventListener('click', function () {
            const detailsDialog = document.getElementById(button.dataset.dialog);
            if (detailsDialog) {
                detailsDialog.showModal();
            }
        });
    });
    document.querySelectorAll('.request-details-dialog .dialog-close').forEach(function (button) {
        button.addEventListener('click', function () {
            button.closest('dialog').close();
        });
    });

    const requestedRequestId = <?php echo json_encode($requestedRequestId); ?>;
    if (Number.isInteger(requestedRequestId) && requestedRequestId > 0) {
        const requestDialog = document.getElementById('requestDetails' + requestedRequestId);
        if (requestDialog) {
            requestDialog.showModal();
        }
    }
</script>
</body>
</html>
