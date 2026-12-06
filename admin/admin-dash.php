
<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/auth.php';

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

$dashboardDataAvailable = true;
$activeBudgetPeriod = null;
$totalBudget = null;
$allocatedBudget = null;
$remainingBudget = null;
$overallocatedAmount = 0.0;
$allocationPercentage = null;
$progressWidth = 0.0;
$requestCounts = [
    'submitted' => 0,
    'under_review' => 0,
    'approved' => 0,
    'rejected' => 0
];
$additionalRequestStatuses = [];
$pendingRequestCount = 0;
$recentRequests = [];
$departmentOverview = [];

try {
    $activeBudgetPeriodQuery = $conn->query(
        "SELECT id, period_name, fiscal_year, total_budget
         FROM budget_periods
         WHERE status = 'active'
         ORDER BY start_date DESC, id DESC
         LIMIT 1"
    );
    $activeBudgetPeriod = $activeBudgetPeriodQuery->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($activeBudgetPeriod) {
        $totalBudget = (float) $activeBudgetPeriod['total_budget'];

        $allocationQuery = $conn->prepare(
            "SELECT COALESCE(SUM(allocated_amount), 0)
             FROM allocations
             WHERE budget_period_id = :budget_period_id
               AND status IN ('approved', 'finalized')"
        );
        $allocationQuery->execute([
            'budget_period_id' => $activeBudgetPeriod['id']
        ]);
        $allocatedBudget = (float) $allocationQuery->fetchColumn();

        $remainingBudget = max(0, $totalBudget - $allocatedBudget);
        $overallocatedAmount = max(0, $allocatedBudget - $totalBudget);
        $allocationPercentage = $totalBudget > 0
            ? ($allocatedBudget / $totalBudget) * 100
            : 0;
        $progressWidth = min(100, max(0, $allocationPercentage));
    }

    $requestCountQuery = $conn->query(
        "SELECT status, COUNT(*) AS status_count
         FROM budget_requests
         GROUP BY status"
    );

    while ($requestCount = $requestCountQuery->fetch(PDO::FETCH_ASSOC)) {
        $status = $requestCount['status'];
        $count = (int) $requestCount['status_count'];

        if ($status === 'allocated') {
            $requestCounts['approved'] += $count;
        } elseif (array_key_exists($status, $requestCounts)) {
            $requestCounts[$status] = $count;
        } else {
            $statusKey = is_string($status) && $status !== '' ? $status : 'unspecified';
            $additionalRequestStatuses[$statusKey] = $count;
        }
    }

    $pendingRequestCount = $requestCounts['submitted'] + $requestCounts['under_review'];

    $recentRequestsQuery = $conn->query(
        "SELECT br.id, br.request_code, br.title, br.requested_amount,
                br.submitted_at, br.status, d.department_name
         FROM budget_requests AS br
         LEFT JOIN departments AS d ON d.id = br.department_id
         ORDER BY br.submitted_at DESC, br.id DESC
         LIMIT 5"
    );
    $recentRequests = $recentRequestsQuery->fetchAll(PDO::FETCH_ASSOC);

    $departmentOverviewQuery = $conn->query(
        "SELECT d.id,
                d.department_name,
                COUNT(br.id) AS total_requests,
                COUNT(CASE WHEN br.status = 'submitted' THEN br.id END) AS submitted_requests,
                COUNT(CASE WHEN br.status IN ('approved', 'allocated') THEN br.id END) AS approved_requests,
                COALESCE(SUM(br.requested_amount), 0) AS total_requested_amount
         FROM departments AS d
         LEFT JOIN budget_requests AS br ON br.department_id = d.id
         GROUP BY d.id, d.department_name
         ORDER BY total_requested_amount DESC, d.department_name ASC"
    );
    $departmentOverview = $departmentOverviewQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log($e->getMessage());
    $dashboardDataAvailable = false;
    $activeBudgetPeriod = null;
    $totalBudget = null;
    $allocatedBudget = null;
    $remainingBudget = null;
    $overallocatedAmount = 0.0;
    $allocationPercentage = null;
    $progressWidth = 0.0;
    $requestCounts = [
        'submitted' => 0,
        'under_review' => 0,
        'approved' => 0,
        'rejected' => 0
    ];
    $additionalRequestStatuses = [];
    $pendingRequestCount = 0;
    $recentRequests = [];
    $departmentOverview = [];
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>UBMS | Dashboard</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            background: #FDF5F7;
            color: #333;
            min-height: 100vh;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        button {
            font-family: inherit;
        }

        .dashboard-layout {
            display: flex;
            min-height: 100vh;
        }

        /* SIDEBAR */

        .sidebar {
            width: 250px;
            background: #5A1A32;
            color: #FFFFFF;
            display: flex;
            flex-direction: column;
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            z-index: 100;
            transition: transform 0.3s ease;
        }

        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 25px 22px;
            border-bottom: 1px solid rgba(255,255,255,0.12);
        }

        .sidebar-brand img {
            width: 43px;
            height: 43px;
            object-fit: contain;
        }

        .brand-name h2 {
            font-size: 20px;
            font-weight: 700;
            letter-spacing: 0.5px;
        }

        .brand-name p {
            font-size: 10px;
            color: #E8C9D2;
            margin-top: 3px;
        }

        .sidebar-section {
            padding: 25px 20px 10px;
            color: #D8B3BF;
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 1.2px;
            text-transform: uppercase;
        }

        .sidebar-menu {
            list-style: none;
            padding: 0 12px;
        }

        .sidebar-menu li {
            margin-bottom: 5px;
        }

        .sidebar-menu a {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 12px 14px;
            border-radius: 8px;
            color: #F1DDE3;
            font-size: 13px;
            transition: 0.2s ease;
        }

        .sidebar-menu a .icon-svg,
        .sidebar-bottom a .icon-svg {
            width: 18px;
            height: 18px;
        }

        .sidebar-bottom form {
            margin: 0;
        }

        .sidebar-bottom button {
            display: flex;
            align-items: center;
            gap: 13px;
            width: 100%;
            padding: 12px 14px;
            border: none;
            border-radius: 8px;
            background: transparent;
            color: #F1DDE3;
            font-size: 13px;
            text-align: left;
            cursor: pointer;
        }

        .sidebar-bottom button:hover {
            background: rgba(255,255,255,0.10);
        }

        .sidebar-bottom button .icon-svg {
            width: 18px;
            height: 18px;
        }

        .icon-svg {
            display: inline-block;
            width: 1em;
            height: 1em;
            flex: none;
            vertical-align: -0.15em;
        }

        .icon-library {
            position: absolute;
            width: 0;
            height: 0;
            overflow: hidden;
        }

        .menu-toggle .icon-svg {
            width: 20px;
            height: 20px;
        }

        .sidebar-menu a:hover {
            background: rgba(255,255,255,0.10);
            color: #FFFFFF;
        }

        .sidebar-menu a.active {
            background: #FFFFFF;
            color: #5A1A32;
            font-weight: 600;
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 15px 12px 20px;
            border-top: 1px solid rgba(255,255,255,0.12);
        }

        .sidebar-bottom a {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 12px 14px;
            color: #F1DDE3;
            font-size: 13px;
            border-radius: 8px;
        }

        .sidebar-bottom a:hover {
            background: rgba(255,255,255,0.10);
        }

        /* MAIN CONTENT */

        .main-content {
            flex: 1;
            margin-left: 250px;
            min-width: 0;
        }

        /* TOPBAR */

        .topbar {
            height: 75px;
            background: #FFFFFF;
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0 35px;
            border-bottom: 1px solid #F0E5E9;
            position: sticky;
            top: 0;
            z-index: 50;
        }

        .topbar-left {
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .menu-toggle {
            display: none;
            border: none;
            background: transparent;
            color: #5A1A32;
            font-size: 20px;
            cursor: pointer;
        }

        .page-heading h1 {
            font-size: 19px;
            color: #3E1728;
            font-weight: 700;
        }

        .page-heading p {
            font-size: 11px;
            color: #92909A;
            margin-top: 4px;
        }

        .topbar-right {
            display: flex;
            align-items: center;
            gap: 22px;
        }

        .notification-button {
            position: relative;
            border: none;
            background: transparent;
            font-size: 18px;
            color: #77717A;
            cursor: pointer;
        }

        .notification-dot {
            position: absolute;
            width: 7px;
            height: 7px;
            background: #B24C63;
            border-radius: 50%;
            top: 0;
            right: -2px;
        }

        .profile {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .profile-avatar {
            width: 37px;
            height: 37px;
            border-radius: 50%;
            background: #F5E1E8;
            color: #5A1A32;
            display: flex;
            justify-content: center;
            align-items: center;
            font-weight: 700;
            font-size: 14px;
        }

        .profile-info h4 {
            font-size: 12px;
            font-weight: 600;
            color: #3E1728;
        }

        .profile-info p {
            font-size: 10px;
            color: #999;
            margin-top: 3px;
        }

        /* DASHBOARD CONTENT */

        .content-wrapper {
            padding: 30px 35px;
            max-width: 1600px;
            margin: auto;
        }

        .welcome-section {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 28px;
        }

        .welcome-section h2 {
            font-size: 22px;
            color: #3E1728;
            font-weight: 700;
        }

        .welcome-section p {
            color: #88838C;
            font-size: 12px;
            margin-top: 7px;
        }

        .welcome-date {
            background: #FFFFFF;
            border: 1px solid #F0E5E9;
            border-radius: 8px;
            padding: 10px 15px;
            color: #77717A;
            font-size: 11px;
            white-space: nowrap;
        }

        /* STATISTICS CARDS */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #FFFFFF;
            border: 1px solid #F0E5E9;
            border-radius: 12px;
            padding: 20px;
            min-width: 0;
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 18px;
        }

        .stat-icon {
            width: 40px;
            height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
            font-size: 17px;
        }

        .icon-burgundy {
            background: #F6E7EC;
            color: #5A1A32;
        }

        .icon-rose {
            background: #FCE9EE;
            color: #B24C63;
        }

        .icon-green {
            background: #E7F5EC;
            color: #27834B;
        }

        .icon-orange {
            background: #FFF1E3;
            color: #D17A28;
        }

        .stat-label {
            font-size: 11px;
            color: #89838C;
            font-weight: 500;
        }

        .stat-value {
            font-size: 23px;
            font-weight: 700;
            color: #3E1728;
            margin-bottom: 7px;
        }

        .stat-description {
            font-size: 10px;
            color: #99939C;
        }

        .stat-description span {
            color: #27834B;
            font-weight: 600;
        }

        /* CONTENT GRID */

        .dashboard-grid {
            display: grid;
            grid-template-columns: 1.6fr 1fr;
            gap: 20px;
            margin-bottom: 25px;
        }

        .panel {
            background: #FFFFFF;
            border: 1px solid #F0E5E9;
            border-radius: 12px;
            padding: 22px;
            min-width: 0;
        }

        .panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 22px;
        }

        .panel-header h3 {
            font-size: 14px;
            color: #3E1728;
            font-weight: 700;
        }

        .panel-header p {
            font-size: 10px;
            color: #99939C;
            margin-top: 5px;
        }

        .view-link {
            font-size: 11px;
            color: #B24C63;
            font-weight: 600;
            white-space: nowrap;
        }

        /* BUDGET OVERVIEW */

        .budget-total {
            margin-bottom: 20px;
        }

        .budget-total p {
            font-size: 11px;
            color: #92909A;
            margin-bottom: 6px;
        }

        .budget-total h2 {
            font-size: 27px;
            color: #3E1728;
        }

        .budget-progress {
            height: 10px;
            background: #F3E9ED;
            border-radius: 20px;
            overflow: hidden;
            margin: 15px 0 10px;
        }

        .budget-progress-fill {
            width: 0;
            height: 100%;
            background: #B24C63;
            border-radius: 20px;
        }

        .budget-progress-info {
            display: flex;
            justify-content: space-between;
            font-size: 10px;
            color: #8C8790;
        }

        .budget-breakdown {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
            margin-top: 25px;
        }

        .breakdown-item {
            border-left: 3px solid #B24C63;
            padding-left: 12px;
        }

        .breakdown-item.remaining {
            border-left-color: #D8C4CB;
        }

        .breakdown-item p {
            font-size: 10px;
            color: #92909A;
            margin-bottom: 6px;
        }

        .breakdown-item h4 {
            font-size: 17px;
            color: #3E1728;
        }

        /* REQUEST SUMMARY */

        .request-summary {
            display: flex;
            flex-direction: column;
            gap: 17px;
        }

        .request-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .request-item-left {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .request-item-icon {
            width: 37px;
            height: 37px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
            background: #F8EDF1;
            color: #8D3451;
            font-size: 14px;
        }

        .request-item-info h4 {
            font-size: 12px;
            color: #3E1728;
            font-weight: 600;
        }

        .request-item-info p {
            font-size: 10px;
            color: #99939C;
            margin-top: 4px;
        }

        .request-count {
            font-size: 17px;
            color: #5A1A32;
            font-weight: 700;
        }

        /* RECENT REQUESTS TABLE */

        .table-panel {
            background: #FFFFFF;
            border: 1px solid #F0E5E9;
            border-radius: 12px;
            padding: 22px;
            overflow: hidden;
        }

        .table-container {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 650px;
        }

        thead {
            background: #FCF5F7;
        }

        th {
            text-align: left;
            padding: 13px 12px;
            font-size: 10px;
            color: #807680;
            font-weight: 600;
            white-space: nowrap;
        }

        td {
            padding: 15px 12px;
            border-bottom: 1px solid #F3EDF0;
            font-size: 11px;
            color: #625D65;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .request-name {
            font-weight: 600;
            color: #3E1728;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 600;
            white-space: nowrap;
        }

        .status-pending {
            background: #FFF4DF;
            color: #A66A13;
        }

        .status-approved {
            background: #E7F5EC;
            color: #27834B;
        }

        .status-review {
            background: #EDEBFA;
            color: #6554A5;
        }

        .status-rejected {
            background: #FCE9E9;
            color: #B42318;
        }

        .status-other {
            background: #F1EFF2;
            color: #625D65;
        }

        /* RESPONSIVE DESIGN */

        @media (max-width: 1100px) {

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .dashboard-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 700px) {

            .sidebar {
                transform: translateX(-100%);
            }

            .sidebar.open {
                transform: translateX(0);
            }

            .main-content {
                margin-left: 0;
            }

            .topbar {
                padding: 0 18px;
                height: 68px;
            }

            .menu-toggle {
                display: block;
            }

            .profile-info {
                display: none;
            }

            .content-wrapper {
                padding: 23px 17px;
            }

            .welcome-section {
                align-items: flex-start;
                flex-direction: column;
            }

            .welcome-section h2 {
                font-size: 19px;
            }

            .stats-grid {
                gap: 12px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-value {
                font-size: 19px;
            }

            .panel,
            .table-panel {
                padding: 17px;
            }

        }

        @media (max-width: 400px) {

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .budget-breakdown {
                grid-template-columns: 1fr;
            }
        }

    </style>
</head>

<body>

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
                <a href="categories.php">
                    <svg class="icon-svg" aria-hidden="true">
                        <path d="M4 5h16v14H4zM8 9h8M8 13h5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    Manage Categories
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
                        Welcome back, <?php echo htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>!
                    </h2>

                </div>

                <div class="welcome-date">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-calendar"></use></svg>
                    <span id="currentDate"></span>
                </div>

            </section>

            <?php if (!$dashboardDataAvailable): ?>
                <div class="panel" role="status" style="margin-bottom: 20px;">
                    Dashboard data is temporarily unavailable. Please try again later.
                </div>
            <?php endif; ?>

            <section class="stats-grid">

                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Total Budget</span>

                        <div class="stat-icon icon-burgundy">
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-wallet"></use></svg>
                    /div>
                    </div>

                    <h2 class="stat-value">
                        <?php if (!$dashboardDataAvailable): ?>
                            Unavailable
                        <?php elseif ($activeBudgetPeriod): ?>
                            <?php echo htmlspecialchars(formatDashboardCurrency($totalBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                        <?php else: ?>
                            N/A
                        <?php endif; ?>
                    </h2>

                    <p class="stat-description">
                        <?php if (!$dashboardDataAvailable): ?>
                            Data unavailable
                        <?php elseif ($activeBudgetPeriod): ?>
                            <?php echo htmlspecialchars($activeBudgetPeriod['period_name'] . ' (' . $activeBudgetPeriod['fiscal_year'] . ')', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                        <?php else: ?>
                            No active budget period
                        <?php endif; ?>
                    </p>

                </div>

                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Allocated Budget</span>

                        <div class="stat-icon icon-green">
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-trend"></use></svg>
                        </div>
                    </div>

                    <h2 class="stat-value">
                        <?php if (!$dashboardDataAvailable): ?>
                            Unavailable
                        <?php elseif ($activeBudgetPeriod): ?>
                            <?php echo htmlspecialchars(formatDashboardCurrency($allocatedBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                        <?php else: ?>
                            N/A
                        <?php endif; ?>
                    </h2>

                    <p class="stat-description">
                        <?php if (!$dashboardDataAvailable): ?>
                            Data unavailable
                        <?php elseif ($activeBudgetPeriod): ?>
                            Approved or finalized allocations
                        <?php else: ?>
                            No active budget period
                        <?php endif; ?>
                    </p>

                </div>

                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Pending Requests</span>

                        <div class="stat-icon icon-orange">
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-clock"></use></svg>
                        </div>
                    </div>

                    <h2 class="stat-value">
                        <?php echo $dashboardDataAvailable ? $pendingRequestCount : 'Unavailable'; ?>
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
                        <?php echo $dashboardDataAvailable ? $requestCounts['approved'] : 'Unavailable'; ?>
                    </h2>

                    <p class="stat-description">
                        Approved or allocated requests
                    </p>

                </div>

            </section>

            <section class="dashboard-grid">

                <div class="panel">

                    <div class="panel-header">

                        <div>
                            <h3>Budget Overview</h3>
                            <p>
                                <?php if (!$dashboardDataAvailable): ?>
                                    Budget information unavailable
                                <?php elseif ($activeBudgetPeriod): ?>
                                    <?php echo htmlspecialchars($activeBudgetPeriod['period_name'] . ' (' . $activeBudgetPeriod['fiscal_year'] . ')', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                <?php else: ?>
                                    No active budget period
                                <?php endif; ?>
                            </p>
                        </div>

                        <a href="allocations.php" class="view-link">
                            View Details
                        </a>

                    </div>

                    <div class="budget-total">

                        <p>Active Period Budget</p>

                        <h2>
                            <?php if (!$dashboardDataAvailable): ?>
                                Unavailable
                            <?php elseif ($activeBudgetPeriod): ?>
                                <?php echo htmlspecialchars(formatDashboardCurrency($totalBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                            <?php else: ?>
                                N/A
                            <?php endif; ?>
                        </h2>

                    </div>

                    <div class="budget-progress">
                        <div
                            class="budget-progress-fill"
                            style="width: <?php echo htmlspecialchars((string)$progressWidth); ?>%;"
                        ></div>
                    </div>

                    <div class="budget-progress-info">
                        <?php if (!$dashboardDataAvailable): ?>
                            <span>Budget figures unavailable</span>
                        <?php elseif ($activeBudgetPeriod): ?>
                            <span><?php echo number_format($allocationPercentage, 1); ?>% Allocated</span>
                            <span><?php echo number_format(max(0, 100 - $allocationPercentage), 1); ?>% Unallocated</span>
                        <?php else: ?>
                            <span>No active budget period</span>
                        <?php endif; ?>
                    </div>

                    <div class="budget-breakdown">

                        <div class="breakdown-item">

                            <p>Allocated Amount</p>
                            <h4>
                                <?php if (!$dashboardDataAvailable): ?>
                                    Unavailable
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
                                <?php if (!$dashboardDataAvailable): ?>
                                    Unavailable
                                <?php elseif ($activeBudgetPeriod): ?>
                                    <?php echo htmlspecialchars(formatDashboardCurrency($remainingBudget), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                <?php else: ?>
                                    N/A
                                <?php endif; ?>
                            </h4>

                            <?php if ($dashboardDataAvailable && $activeBudgetPeriod && $overallocatedAmount > 0): ?>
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

                            <span class="request-count"><?php echo $dashboardDataAvailable ? $requestCounts['submitted'] : 'Unavailable'; ?></span>

                        </div>

                        <div class="request-item">

                            <div class="request-item-left">

                                <div class="request-item-icon">
                                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-check"></use></svg>
                                </div>

                                <div class="request-item-info">
                                    <h4>Approved Requests</h4>
                                    <p>Approved or allocated</p>
                                </div>

                            </div>

                            <span class="request-count"><?php echo $dashboardDataAvailable ? $requestCounts['approved'] : 'Unavailable'; ?></span>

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

                            <span class="request-count"><?php echo $dashboardDataAvailable ? $requestCounts['under_review'] : 'Unavailable'; ?></span>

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

                            <span class="request-count"><?php echo $dashboardDataAvailable ? $requestCounts['rejected'] : 'Unavailable'; ?></span>

                        </div>

                        <?php if ($dashboardDataAvailable): ?>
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
                                <th>Requested Amount</th>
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
                                        'allocated' => 'status-approved',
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
                                        <td><?php echo htmlspecialchars(formatDashboardCurrency($request['requested_amount']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars($submissionDate, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                        <td>
                                            <span class="status <?php echo htmlspecialchars($statusClass, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                                                <?php echo htmlspecialchars($statusLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php elseif (!$dashboardDataAvailable): ?>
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

            <section class="table-panel" style="margin-top: 25px;">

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
                                <th>Approved / Allocated</th>
                                <th>Total Requested</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (!$dashboardDataAvailable): ?>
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
