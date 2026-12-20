
<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/dashboard-sankey.php';

ubms_require_authenticated('../index.php');

require_once __DIR__ . '/../database/db-config.php';
try {
    ubms_require_role($conn, 'admin', '../index.php');
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    exit('Unable to verify dashboard access. Please try again later.');
}

if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$userName = $_SESSION['user_name'] ?? 'User';
$userRole = $_SESSION['user_role'] ?? 'Admin';

function displayRole($role) {
    return ucwords(str_replace('_', ' ', $role));
}

function formatDashboardCurrency($amount) {
    return 'Rs. ' . number_format((float) $amount, 2);
}

function ubms_dashboard_default_state(): array
{
    return [
        'budgetPeriodQuerySucceeded' => true,
        'allocationQuerySucceeded' => true,
        'requestCountsQuerySucceeded' => true,
        'recentRequestsQuerySucceeded' => true,
        'departmentOverviewQuerySucceeded' => true,
        'activeBudgetPeriod' => null,
        'totalBudget' => null,
        'allocatedBudget' => null,
        'remainingBudget' => null,
        'overallocatedAmount' => 0.0,
        'allocationPercentage' => null,
        'progressWidth' => 0.0,
        'requestCounts' => [
            'submitted' => 0,
            'under_review' => 0,
            'approved' => 0,
            'rejected' => 0
        ],
        'additionalRequestStatuses' => [],
        'pendingRequestCount' => 0,
        'recentRequests' => [],
        'departmentOverview' => []
    ];
}

$dashboardState = ubms_dashboard_default_state();
extract($dashboardState);

try {
    $activeBudgetPeriodQuery = $conn->query(
        "SELECT budget_period_id, period_name, total_budget
         FROM budget_periods
         WHERE period_status = 'active'
         ORDER BY start_date DESC, budget_period_id DESC
         LIMIT 1"
    );
    $activeBudgetPeriod = $activeBudgetPeriodQuery->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($activeBudgetPeriod) {
        $totalBudget = (float) $activeBudgetPeriod['total_budget'];
    }
} catch (PDOException $e) {
    error_log('UBMS admin dashboard budget period query failed: ' . $e->getMessage());
    $budgetPeriodQuerySucceeded = false;
}

if ($budgetPeriodQuerySucceeded && $activeBudgetPeriod) {
    try {
        $allocationQuery = $conn->prepare(
            "SELECT COALESCE(SUM(a.allocated_amount), 0)
             FROM allocations AS a
             INNER JOIN budget_requests AS br ON br.request_id = a.request_id
             WHERE br.budget_period_id = :budget_period_id
               AND a.allocation_status IN ('approved', 'finalized')"
        );
        $allocationQuery->execute([
            'budget_period_id' => $activeBudgetPeriod['budget_period_id']
        ]);
        $allocatedBudget = (float) $allocationQuery->fetchColumn();

        $remainingBudget = max(0, $totalBudget - $allocatedBudget);
        $overallocatedAmount = max(0, $allocatedBudget - $totalBudget);
        $allocationPercentage = $totalBudget > 0
            ? ($allocatedBudget / $totalBudget) * 100
            : 0;
        $progressWidth = min(100, max(0, $allocationPercentage));
    } catch (PDOException $e) {
        error_log('UBMS admin dashboard allocation query failed: ' . $e->getMessage());
        $allocationQuerySucceeded = false;
    }
}

try {
    $requestCountQuery = $conn->query(
        "SELECT request_status, COUNT(*) AS status_count
         FROM budget_requests
         GROUP BY request_status"
    );

    while ($requestCount = $requestCountQuery->fetch(PDO::FETCH_ASSOC)) {
        $status = is_string($requestCount['request_status'])
            ? $requestCount['request_status']
            : '';
        $count = (int) $requestCount['status_count'];

        if (array_key_exists($status, $requestCounts)) {
            $requestCounts[$status] = $count;
        } else {
            $statusKey = $status !== '' ? $status : 'unspecified';
            $additionalRequestStatuses[$statusKey] = $count;
        }
    }

    $pendingRequestCount = $requestCounts['submitted'] + $requestCounts['under_review'];
} catch (PDOException $e) {
    error_log('UBMS admin dashboard request count query failed: ' . $e->getMessage());
    $requestCountsQuerySucceeded = false;
    $requestCounts = [
        'submitted' => 0,
        'under_review' => 0,
        'approved' => 0,
        'rejected' => 0
    ];
    $additionalRequestStatuses = [];
    $pendingRequestCount = 0;
}

try {
    $recentRequestsQuery = $conn->query(
        "SELECT br.request_id AS id, br.request_code,
                br.request_title AS title, br.requested_amount,
                br.submitted_at, br.request_status AS status, d.department_name
         FROM budget_requests AS br
         LEFT JOIN departments AS d ON d.department_id = br.department_id
         ORDER BY br.submitted_at DESC, br.request_id DESC
         LIMIT 5"
    );
    $recentRequests = $recentRequestsQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('UBMS admin dashboard recent requests query failed: ' . $e->getMessage());
    $recentRequestsQuerySucceeded = false;
    $recentRequests = [];
}

try {
    $departmentOverviewQuery = $conn->query(
        "SELECT d.department_id,
                d.department_name,
                COUNT(br.request_id) AS total_requests,
                COUNT(CASE WHEN br.request_status = 'submitted' THEN br.request_id END) AS submitted_requests,
                COUNT(CASE WHEN br.request_status = 'approved' THEN br.request_id END) AS approved_requests,
                COALESCE(SUM(br.requested_amount), 0) AS total_requested_amount
         FROM departments AS d
         LEFT JOIN budget_requests AS br ON br.department_id = d.department_id
         GROUP BY d.department_id, d.department_name
         ORDER BY total_requested_amount DESC, d.department_name ASC"
    );
    $departmentOverview = $departmentOverviewQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('UBMS admin dashboard department overview query failed: ' . $e->getMessage());
    $departmentOverviewQuerySucceeded = false;
    $departmentOverview = [];
}

$sankeyPeriods = [];
$selectedSankeyPeriodId = null;
$sankeyPeriodQuerySucceeded = true;
$sankeyResult = [
    'state' => 'no-active-period',
    'warnings' => ['No active budget period is configured. Select a period to view its budget flow.'],
    'chartData' => ['nodes' => [], 'links' => []]
];
$sankeyJson = '';

try {
    $sankeyPeriods = ubms_dashboard_sankey_get_periods($conn);
    $periodIds = array_map('intval', array_column($sankeyPeriods, 'budget_period_id'));
    $requestedSankeyPeriodId = isset($_GET['budget_period_id']) && is_string($_GET['budget_period_id'])
        ? filter_var($_GET['budget_period_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    if ($requestedSankeyPeriodId !== false && in_array((int) $requestedSankeyPeriodId, $periodIds, true)) {
        $selectedSankeyPeriodId = (int) $requestedSankeyPeriodId;
    } else {
        foreach ($sankeyPeriods as $period) {
            if (($period['period_status'] ?? null) === 'active') {
                $selectedSankeyPeriodId = (int) $period['budget_period_id'];
                break;
            }
        }
    }

    if ($selectedSankeyPeriodId !== null) {
        $sankeyResult = ubms_dashboard_sankey_admin_flow($conn, $selectedSankeyPeriodId);
        $sankeyJson = ubms_dashboard_sankey_json($sankeyResult['chartData']);
    }
} catch (PDOException $e) {
    error_log('UBMS admin dashboard Sankey query failed: ' . $e->getMessage());
    $sankeyPeriodQuerySucceeded = false;
    $sankeyResult = [
        'state' => 'query-error',
        'warnings' => ['Budget flow information is temporarily unavailable. Please try again later.'],
        'chartData' => ['nodes' => [], 'links' => []]
    ];
} catch (JsonException $e) {
    error_log('UBMS admin dashboard Sankey data encoding failed: ' . $e->getMessage());
    $sankeyResult = [
        'state' => 'query-error',
        'warnings' => ['Budget flow information could not be prepared. Please try again later.'],
        'chartData' => ['nodes' => [], 'links' => []]
    ];
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>UBMS | Dashboard</title>

    <link rel="stylesheet" href="../assets/css/ubms-theme.css">
    <link rel="stylesheet" href="../assets/css/ubms-layout.css">
    <link rel="stylesheet" href="../assets/css/ubms-typography.css">
    <link rel="stylesheet" href="../assets/css/dashboard-sankey.css">
    <script defer src="../assets/vendor/echarts/echarts.min.js"></script>
    <script defer src="../assets/js/dashboard-sankey.js"></script>
</head>

<body class="admin-dashboard">

<svg class="icon-library" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
    <symbol id="icon-home" viewBox="0 0 24 24">
        <path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-file" viewBox="0 0 24 24">
        <path d="M5 3h10l4 4v14H5zM15 3v5h4M8 12h8M8 16h8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-pie" viewBox="0 0 24 24">
        <path d="M11 3a9 9 0 1 0 10 10h-9zM14 3v7h7a9 9 0 0 0-7-7z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-user" viewBox="0 0 24 24">
        <circle cx="12" cy="8" r="4" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="M4 21a8 8 0 0 1 16 0" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
    <symbol id="icon-gear" viewBox="0 0 24 24">
        <path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.8 3.1-.2-.1a1.7 1.7 0 0 0-1.9.3l-.2.2h-3.6l-.1-.2a1.7 1.7 0 0 0-1.6-1.1h-.3l-3.1-1.8.1-.2a1.7 1.7 0 0 0-.3-1.9l-.2-.2v-3.6l.2-.1a1.7 1.7 0 0 0 1.1-1.6v-.3l1.8-3.1.2.1a1.7 1.7 0 0 0 1.9-.3l.2-.2h3.6l.1.2a1.7 1.7 0 0 0 1.6 1.1h.3l3.1 1.8-.1.2a1.7 1.7 0 0 0 .3 1.9l.2.2v3.6z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-logout" viewBox="0 0 24 24">
        <path d="M10 17l5-5-5-5M15 12H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-menu" viewBox="0 0 24 24">
        <path d="M4 6h16M4 12h16M4 18h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
    </symbol>
    <symbol id="icon-calendar" viewBox="0 0 24 24">
        <rect x="3" y="5" width="18" height="16" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="M16 3v4M8 3v4M3 10h18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
    <symbol id="icon-wallet" viewBox="0 0 24 24">
        <path d="M4 6a2 2 0 0 1 2-2h13v4M4 6v14a2 2 0 0 0 2 2h15V8H6a2 2 0 0 1-2-2zM16 13h7v5h-7a2.5 2.5 0 0 1 0-5z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
        <circle cx="17" cy="15.5" r=".7" fill="currentColor"/>
    </symbol>
    <symbol id="icon-trend" viewBox="0 0 24 24">
        <path d="m3 17 6-6 4 4 8-9M15 6h6v6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-clock" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="M12 7v5l3 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-check" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="m8 12 2.5 2.5L16 9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-hourglass" viewBox="0 0 24 24">
        <path d="M6 3h12M6 21h12M7 3c0 5 5 5 5 9s-5 4-5 9M17 3c0 5-5 5-5 9s5 4 5 9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-search" viewBox="0 0 24 24">
        <circle cx="10.5" cy="10.5" r="6.5" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="m16 16 5 5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
    <symbol id="icon-x" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="m9 9 6 6m0-6-6 6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
    <symbol id="icon-plus" viewBox="0 0 24 24">
        <path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
</svg>

<div class="dashboard-layout">

    <aside class="sidebar" id="sidebar">

        <div class="sidebar-brand">

            <img src="../assets/images/ku-logo.png"
                 alt="Kathmandu University Logo">

            <div class="brand-name">
                <h2>UBMS</h2>
                <p>KU Budget Management</p>
            </div>

        </div>

        <p class="sidebar-section">Main Menu</p>

        <ul class="sidebar-menu">

            <li>
                <a href="admin-dash.php" class="active">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-home"></use></svg>
                    Dashboard
                </a>
            </li>

            <li>
                <a href="requests.php">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-file"></use></svg>
                    Budget Requests
                </a>
            </li>

            <li>
                <a href="allocations.php">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-pie"></use></svg>
                    Budget Allocations
                </a>
            </li>

            <li>
                <a href="user-management.php">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-user"></use></svg>
                    User Management
                </a>
            </li>

        </ul>

        <p class="sidebar-section">Account</p>

        <ul class="sidebar-menu">

            <li>
                <a href="profile.php">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-user"></use></svg>
                    My Profile
                </a>
            </li>

            <li>
                <a href="settings.php">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-gear"></use></svg>
                    Settings
                </a>
            </li>

        </ul>

        <div class="sidebar-bottom">

            <form method="post" action="../logout.php">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                >
                <button type="submit">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-logout"></use></svg>
                    Sign Out
                </button>
            </form>

        </div>

    </aside>

    <main class="main-content">

        <header class="topbar">

            <div class="topbar-left">

                <button class="menu-toggle"
                        id="menuToggle"
                        type="button"
                        aria-label="Toggle navigation">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-menu"></use></svg>
                </button>

                <div class="page-heading">
                    <h1>Dashboard</h1>
                    <p>University Budget Management System</p>
                </div>

            </div>

            <div class="topbar-right">

                <div class="profile">

                    <div class="profile-avatar">
                        <?php echo htmlspecialchars(strtoupper(substr($userName, 0, 1)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                    </div>

                    <div class="profile-info">
                        <h4><?php echo htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h4>
                        <p><?php echo htmlspecialchars(displayRole($userRole), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>
                    </div>

                </div>

            </div>

        </header>

        <div class="content-wrapper">

            <section class="welcome-section">

                <div>
                    <h2>
                        Welcome back, <?php echo ubms_e($userName); ?>!
                    </h2>

                </div>

                <div class="welcome-date">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-calendar"></use></svg>
                    <span id="currentDate"></span>
                </div>

            </section>

            <section class="stats-grid">

                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Total Budget</span>

                        <div class="stat-icon icon-burgundy">
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-wallet"></use></svg>
                        </div>
                    </div>

                    <h2 class="stat-value">
                        <?php if (!$budgetPeriodQuerySucceeded): ?>
                            N/A
                        <?php elseif ($activeBudgetPeriod): ?>
                            <?php echo htmlspecialchars(formatDashboardCurrency($totalBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                        <?php else: ?>
                            N/A
                        <?php endif; ?>
                    </h2>

                    <?php if (!$budgetPeriodQuerySucceeded): ?>
                        <p class="stat-description">Data unavailable</p>
                    <?php elseif ($activeBudgetPeriod): ?>
                        <p class="stat-description"><?php echo htmlspecialchars($activeBudgetPeriod['period_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>
                    <?php endif; ?>

                </div>

                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Allocated Budget</span>

                        <div class="stat-icon icon-green">
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-trend"></use></svg>
                        </div>
                    </div>

                    <h2 class="stat-value">
                        <?php if (!$budgetPeriodQuerySucceeded || ($activeBudgetPeriod && !$allocationQuerySucceeded)): ?>
                            N/A
                        <?php elseif ($activeBudgetPeriod): ?>
                            <?php echo htmlspecialchars(formatDashboardCurrency($allocatedBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                        <?php else: ?>
                            N/A
                        <?php endif; ?>
                    </h2>

                    <?php if (!$budgetPeriodQuerySucceeded || ($activeBudgetPeriod && !$allocationQuerySucceeded)): ?>
                        <p class="stat-description">Data unavailable</p>
                    <?php elseif ($activeBudgetPeriod): ?>
                        <p class="stat-description">Approved or finalized allocations</p>
                    <?php endif; ?>

                </div>

                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Pending Requests</span>

                        <div class="stat-icon icon-orange">
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-clock"></use></svg>
                        </div>
                    </div>

                    <h2 class="stat-value">
                        <?php echo $requestCountsQuerySucceeded ? $pendingRequestCount : 'N/A'; ?>
                    </h2>

                    <p class="stat-description">
                        Awaiting review or approval
                    </p>

                </div>

                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Approved Requests</span>

                        <div class="stat-icon icon-rose">
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-check"></use></svg>
                        </div>
                    </div>

                    <h2 class="stat-value">
                        <?php echo $requestCountsQuerySucceeded ? $requestCounts['approved'] : 'N/A'; ?>
                    </h2>

                    <p class="stat-description">
                        Approved requests
                    </p>

                </div>

            </section>

            <section class="dashboard-grid">

                <div class="panel">

                    <div class="panel-header">

                        <div>
                            <h3>Budget Overview</h3>
                            <?php if (!$budgetPeriodQuerySucceeded): ?>
                                <p>Budget information unavailable</p>
                            <?php elseif ($activeBudgetPeriod): ?>
                                <p><?php echo htmlspecialchars($activeBudgetPeriod['period_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>
                            <?php endif; ?>
                        </div>

                        <a href="allocations.php" class="view-link">
                            View Details
                        </a>

                    </div>

                    <?php if (!$budgetPeriodQuerySucceeded): ?>
                        <p class="empty-budget-state" role="status">
                            Budget period information is temporarily unavailable. Please try again later.
                        </p>
                    <?php elseif ($activeBudgetPeriod && !$allocationQuerySucceeded): ?>
                        <p class="empty-budget-state" role="status">
                            Allocation information is temporarily unavailable. Please try again later.
                        </p>
                    <?php elseif (!$activeBudgetPeriod): ?>
                        <p class="empty-budget-state" role="status">
                            No active budget period is configured. Budget totals and allocation percentages will appear when an active period is available.
                        </p>
                    <?php endif; ?>

                    <div class="budget-total">

                        <p>Active Period Budget</p>

                        <h2>
                            <?php if (!$budgetPeriodQuerySucceeded): ?>
                                N/A
                            <?php elseif ($activeBudgetPeriod): ?>
                                <?php echo htmlspecialchars(formatDashboardCurrency($totalBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                            <?php else: ?>
                                N/A
                            <?php endif; ?>
                        </h2>

                    </div>

                    <?php if ($budgetPeriodQuerySucceeded && $activeBudgetPeriod && $allocationQuerySucceeded && $totalBudget > 0): ?>
                        <div class="budget-progress">
                            <div
                                class="budget-progress-fill"
                                style="width: <?php echo htmlspecialchars((string)$progressWidth); ?>%;"
                            ></div>
                        </div>

                        <div class="budget-progress-info">
                            <span><?php echo number_format($allocationPercentage, 1); ?>% Allocated</span>
                            <span><?php echo number_format(max(0, 100 - $allocationPercentage), 1); ?>% Unallocated</span>
                        </div>
                    <?php endif; ?>

                    <div class="budget-breakdown">

                        <div class="breakdown-item">

                            <p>Allocated Amount</p>
                            <h4>
                                <?php if (!$budgetPeriodQuerySucceeded || ($activeBudgetPeriod && !$allocationQuerySucceeded)): ?>
                                    N/A
                                <?php elseif ($activeBudgetPeriod): ?>
                                    <?php echo htmlspecialchars(formatDashboardCurrency($allocatedBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                <?php else: ?>
                                    N/A
                                <?php endif; ?>
                            </h4>

                        </div>

                        <div class="breakdown-item remaining">

                            <p>Remaining Budget</p>
                            <h4>
                                <?php if (!$budgetPeriodQuerySucceeded || ($activeBudgetPeriod && !$allocationQuerySucceeded)): ?>
                                    N/A
                                <?php elseif ($activeBudgetPeriod): ?>
                                    <?php echo htmlspecialchars(formatDashboardCurrency($remainingBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                <?php else: ?>
                                    N/A
                                <?php endif; ?>
                            </h4>

                            <?php if ($budgetPeriodQuerySucceeded && $allocationQuerySucceeded && $activeBudgetPeriod && $overallocatedAmount > 0): ?>
                                <p class="stat-description">
                                    Over-allocated by <?php echo htmlspecialchars(formatDashboardCurrency($overallocatedAmount), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                </p>
                            <?php endif; ?>

                        </div>

                    </div>

                </div>

                <div class="panel">

                    <div class="panel-header">

                        <div>
                            <h3>Request Summary</h3>
                            <p>Institution-wide request activity</p>
                        </div>

                        <a href="requests.php" class="view-link">
                            View All
                        </a>

                    </div>

                    <div class="request-summary">

                        <div class="request-item">

                            <div class="request-item-left">

                                <div class="request-item-icon">
                                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-hourglass"></use></svg>
                                </div>

                                <div class="request-item-info">
                                    <h4>Submitted Requests</h4>
                                    <p>Awaiting initial review</p>
                                </div>

                            </div>

                            <span class="request-count"><?php echo $requestCountsQuerySucceeded ? $requestCounts['submitted'] : 'N/A'; ?></span>

                        </div>

                        <div class="request-item">

                            <div class="request-item-left">

                                <div class="request-item-icon">
                                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-check"></use></svg>
                                </div>

                                <div class="request-item-info">
                                    <h4>Approved Requests</h4>
                                    <p>Approved requests</p>
                                </div>

                            </div>

                            <span class="request-count"><?php echo $requestCountsQuerySucceeded ? $requestCounts['approved'] : 'N/A'; ?></span>

                        </div>

                        <div class="request-item">

                            <div class="request-item-left">

                                <div class="request-item-icon">
                                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-search"></use></svg>
                                </div>

                                <div class="request-item-info">
                                    <h4>Under Review</h4>
                                    <p>Currently being evaluated</p>
                                </div>

                            </div>

                            <span class="request-count"><?php echo $requestCountsQuerySucceeded ? $requestCounts['under_review'] : 'N/A'; ?></span>

                        </div>

                        <div class="request-item">

                            <div class="request-item-left">

                                <div class="request-item-icon">
                                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-x"></use></svg>
                                </div>

                                <div class="request-item-info">
                                    <h4>Rejected Requests</h4>
                                    <p>Not approved</p>
                                </div>

                            </div>

                            <span class="request-count"><?php echo $requestCountsQuerySucceeded ? $requestCounts['rejected'] : 'N/A'; ?></span>

                        </div>

                        <?php if ($requestCountsQuerySucceeded): ?>
                            <?php foreach ($additionalRequestStatuses as $additionalStatus => $statusCount): ?>
                                <div class="request-item">
                                    <div class="request-item-left">
                                        <div class="request-item-icon">
                                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-file"></use></svg>
                                        </div>
                                        <div class="request-item-info">
                                            <h4><?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $additionalStatus)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h4>
                                            <p>Additional request status</p>
                                        </div>
                                    </div>
                                    <span class="request-count"><?php echo $statusCount; ?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>

                    </div>

                </div>

            </section>

            <section class="dashboard-sankey-section panel" aria-labelledby="universityBudgetFlowHeading">
                <div class="dashboard-sankey-header">
                    <div>
                        <h2 id="universityBudgetFlowHeading">University Budget Flow</h2>
                        <p>Follow approved and finalized allocations from the institution budget to individual requests.</p>
                    </div>
                    <form class="dashboard-sankey-period-form" method="get" action="admin-dash.php">
                        <div>
                            <label for="sankeyBudgetPeriod">Budget period</label>
                            <select id="sankeyBudgetPeriod" name="budget_period_id" <?php echo !$sankeyPeriodQuerySucceeded || !$sankeyPeriods ? 'disabled' : ''; ?>>
                                <?php if (!$sankeyPeriods): ?>
                                    <option value="">No budget periods available</option>
                                <?php else: ?>
                                    <?php if ($selectedSankeyPeriodId === null): ?>
                                        <option value="" selected>Select a budget period</option>
                                    <?php endif; ?>
                                    <?php foreach ($sankeyPeriods as $period): ?>
                                        <?php
                                        $periodId = (int) $period['budget_period_id'];
                                        $periodStatus = ucfirst((string) ($period['period_status'] ?? 'unknown'));
                                        $periodOptionLabel = (string) $period['period_name'] . ' (' . $periodStatus . ')';
                                        ?>
                                        <option value="<?php echo $periodId; ?>" <?php echo $selectedSankeyPeriodId === $periodId ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($periodOptionLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <button class="button button-secondary" type="submit" <?php echo !$sankeyPeriodQuerySucceeded || !$sankeyPeriods ? 'disabled' : ''; ?>>View period</button>
                    </form>
                </div>

                <?php if (
                    isset($sankeyResult['period']) &&
                    in_array($sankeyResult['state'] ?? '', ['ready', 'overallocated', 'zero-budget'], true)
                ): ?>
                    <p class="dashboard-sankey-summary">
                        <?php echo htmlspecialchars((string) $sankeyResult['period']['period_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                        · Budget: <?php echo ubms_dashboard_sankey_format_cents((int) ($sankeyResult['budgetCents'] ?? 0)); ?>
                        · Approved/finalized allocations: <?php echo ubms_dashboard_sankey_format_cents((int) ($sankeyResult['allocatedCents'] ?? 0)); ?>
                        · Unallocated: <?php echo isset($sankeyResult['unallocatedCents'])
                            ? ubms_dashboard_sankey_format_cents((int) $sankeyResult['unallocatedCents'])
                            : 'Not available'; ?>
                    </p>
                <?php endif; ?>

                <?php foreach (($sankeyResult['warnings'] ?? []) as $warning): ?>
                    <?php
                    $warningClass = in_array($sankeyResult['state'] ?? '', ['query-error', 'invalid-data', 'invalid-period', 'overallocated'], true)
                        ? 'dashboard-sankey-message--error'
                        : 'dashboard-sankey-message--warning';
                    ?>
                    <p class="dashboard-sankey-message <?php echo $warningClass; ?>" role="status">
                        <?php echo htmlspecialchars((string) $warning, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                    </p>
                <?php endforeach; ?>

                <?php if (!empty($sankeyResult['chartData']['links'])): ?>
                    <div class="dashboard-sankey-viewport">
                        <div
                            id="universityBudgetFlowChart"
                            class="dashboard-sankey-canvas"
                            data-sankey-chart
                            data-chart-data-id="universityBudgetFlowData"
                            data-request-details-url="requests.php"
                            role="img"
                            aria-label="Interactive university budget flow Sankey chart"
                        ><span class="dashboard-sankey-fallback">Interactive chart loading. If it does not appear, reload the page or contact support.</span></div>
                    </div>
                    <script id="universityBudgetFlowData" type="application/json"><?php echo $sankeyJson; ?></script>
                    <p class="dashboard-sankey-help">Hover for amounts. Click a department to highlight its requests, or click a request to open its details.</p>
                <?php endif; ?>
            </section>

            <section class="table-panel">

                <div class="panel-header">

                    <div>
                        <h3>Recent Budget Requests</h3>
                        <p>Latest budget requests</p>
                    </div>

                    <a href="requests.php" class="view-link">
                        View All Requests
                    </a>

                </div>

                <div class="table-container">

                    <table>

                        <thead>
                            <tr>
                                <th>Request ID</th>
                                <th>Request Title</th>
                                <th>Department</th>
                                <th class="amount-cell">Requested Amount</th>
                                <th>Submission Date</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if ($recentRequests): ?>
                                <?php foreach ($recentRequests as $request): ?>
                                    <?php
                                    $requestStatus = is_string($request['status'] ?? null)
                                        ? $request['status']
                                        : '';
                                    $statusClass = [
                                        'submitted' => 'status-pending',
                                        'approved' => 'status-approved',
                                        'partially_approved' => 'status-approved',
                                        'under_review' => 'status-review',
                                        'rejected' => 'status-rejected'
                                    ][$requestStatus] ?? 'status-other';
                                    $statusLabel = $requestStatus === ''
                                        ? 'Unspecified'
                                        : ucwords(str_replace('_', ' ', $requestStatus));
                                    $submittedTimestamp = !empty($request['submitted_at'])
                                        ? strtotime((string) $request['submitted_at'])
                                        : false;
                                    $submissionDate = $submittedTimestamp === false
                                        ? 'Date unavailable'
                                        : date('Y-m-d', $submittedTimestamp);
                                    $requestIdentifier = !empty($request['request_code'])
                                        ? $request['request_code']
                                        : '#' . $request['id'];
                                    ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars((string) $requestIdentifier, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                        <td class="request-name"><?php echo htmlspecialchars((string) $request['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars((string) ($request['department_name'] ?? 'Unknown department'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                        <td class="amount-cell"><?php echo htmlspecialchars(formatDashboardCurrency($request['requested_amount']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars($submissionDate, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                        <td>
                                            <span class="status <?php echo htmlspecialchars($statusClass, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                                                <?php echo htmlspecialchars($statusLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php elseif (!$recentRequestsQuerySucceeded): ?>
                                <tr>
                                    <td colspan="6">Request data is unavailable.</td>
                                </tr>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6">No budget requests found.</td>
                                </tr>
                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

            <section class="table-panel">

                <div class="panel-header">

                    <div>
                        <h3>Department Overview</h3>
                        <p>Institution-wide request distribution</p>
                    </div>

                </div>

                <div class="table-container">

                    <table>

                        <thead>
                            <tr>
                                <th>Department</th>
                                <th>Total Requests</th>
                                <th>Submitted</th>
                                <th>Approved</th>
                                <th>Total Requested</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (!$departmentOverviewQuerySucceeded): ?>
                                <tr>
                                    <td colspan="5">Department data is unavailable.</td>
                                </tr>
                            <?php elseif ($departmentOverview): ?>
                                <?php foreach ($departmentOverview as $department): ?>
                                    <tr>
                                        <td class="request-name"><?php echo htmlspecialchars((string) $department['department_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                        <td><?php echo (int) $department['total_requests']; ?></td>
                                        <td><?php echo (int) $department['submitted_requests']; ?></td>
                                        <td><?php echo (int) $department['approved_requests']; ?></td>
                                        <td><?php echo htmlspecialchars(formatDashboardCurrency($department['total_requested_amount']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5">No departments found.</td>
                                </tr>
                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

        </div>

    </main>

</div>

<script>

    // Display current date

    const dateElement = document.getElementById('currentDate');

    dateElement.textContent = new Date().toLocaleDateString('en-GB', {
        day: '2-digit',
        month: 'short',
        year: 'numeric'
    });

    // Mobile sidebar toggle

    const menuToggle = document.getElementById('menuToggle');
    const sidebar = document.getElementById('sidebar');

    menuToggle.addEventListener('click', function () {
        sidebar.classList.toggle('open');
    });

    // Close sidebar when clicking outside on mobile

    document.addEventListener('click', function (event) {

        if (
            window.innerWidth <= 700 &&
            !sidebar.contains(event.target) &&
            !menuToggle.contains(event.target)
        ) {
            sidebar.classList.remove('open');
        }

    });

</script>

</body>
</html>
