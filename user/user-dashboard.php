<?php
require_once __DIR__ . '/../includes/auth.php';

ubms_require_authenticated('../index.php');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed.');
}

require_once __DIR__ . '/../database/db-config.php';

try {
    ubms_require_role($conn, 'user', '../index.php');
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    exit('Unable to verify dashboard access. Please try again later.');
}

require_once __DIR__ . '/../includes/dashboard-sankey.php';

if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];
$userName = (string) ($_SESSION['user_name'] ?? 'User');
$userEmail = (string) ($_SESSION['user_email'] ?? '');
$departmentId = filter_var(
    $_SESSION['department_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$departmentId = $departmentId === false ? null : (int) $departmentId;
$activeSankeyPeriod = null;
$sankeyResult = [
    'state' => $departmentId === null ? 'no-department' : 'query-error',
    'warnings' => [
        $departmentId === null
            ? 'Your account has no assigned department. Contact an administrator to view department budget information.'
            : 'Department budget flow information is temporarily unavailable. Please try again later.'
    ],
    'chartData' => ['nodes' => [], 'links' => []]
];
$sankeyJson = '';

if ($departmentId !== null) {
    try {
        $activeSankeyPeriod = ubms_dashboard_sankey_get_active_period($conn);
        if ($activeSankeyPeriod) {
            $sankeyResult = ubms_dashboard_sankey_user_flow(
                $conn,
                $departmentId,
                (int) $activeSankeyPeriod['budget_period_id']
            );
            $sankeyResult['periodName'] = (string) $activeSankeyPeriod['period_name'];
            $sankeyJson = ubms_dashboard_sankey_json($sankeyResult['chartData']);
        } else {
            $sankeyResult = [
                'state' => 'no-active-period',
                'warnings' => ['No active budget period is configured. Department request flows will appear when one is available.'],
                'chartData' => ['nodes' => [], 'links' => []]
            ];
        }
    } catch (PDOException $e) {
        error_log('UBMS user dashboard Sankey query failed: ' . $e->getMessage());
        $sankeyResult = [
            'state' => 'query-error',
            'warnings' => ['Department budget flow information is temporarily unavailable. Please try again later.'],
            'chartData' => ['nodes' => [], 'links' => []]
        ];
    } catch (JsonException $e) {
        error_log('UBMS user dashboard Sankey data encoding failed: ' . $e->getMessage());
        $sankeyResult = [
            'state' => 'query-error',
            'warnings' => ['Department budget flow information could not be prepared. Please try again later.'],
            'chartData' => ['nodes' => [], 'links' => []]
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>UBMS | User Dashboard</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: #FCF8F9;
            color: #33232A;
            font-family: Roboto, Arial, Helvetica, sans-serif;
        }
        a { color: inherit; text-decoration: none; }
        button { font: inherit; }
        .dashboard-layout { min-height: 100vh; }
        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            display: flex;
            width: 250px;
            flex-direction: column;
            background: #5A1A32;
            color: #fff;
        }
        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 22px;
            border-bottom: 1px solid rgba(255,255,255,.12);
        }
        .sidebar-brand img { width: 43px; height: 43px; object-fit: contain; }
        .brand-name h2 { margin: 0; font-size: 20px; }
        .brand-name p { margin: 4px 0 0; color: #E8C9D2; font-size: 10px; }
        .sidebar-section {
            margin: 22px 20px 8px;
            color: #D8B3BF;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1px;
            text-transform: uppercase;
        }
        .sidebar-menu { margin: 0; padding: 0 12px; list-style: none; }
        .sidebar-menu a, .sidebar-bottom button {
            display: block;
            width: 100%;
            padding: 12px 14px;
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: #F1DDE3;
            cursor: pointer;
            font-size: 13px;
            text-align: left;
        }
        .sidebar-menu a:hover, .sidebar-bottom button:hover { background: rgba(255,255,255,.1); }
        .sidebar-menu a[aria-current="page"] { background: #fff; color: #5A1A32; font-weight: 700; }
        .sidebar-bottom { margin-top: auto; padding: 15px 12px 20px; border-top: 1px solid rgba(255,255,255,.12); }
        .sidebar-bottom form { margin: 0; }
        .main-content { min-height: 100vh; margin-left: 250px; }
        .topbar {
            display: flex;
            min-height: 75px;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 12px 30px;
            background: #fff;
            border-bottom: 1px solid #F0E5E9;
        }
        .page-heading h1 { margin: 0; color: #5A1A32; font-size: 20px; }
        .page-heading p { margin: 5px 0 0; color: #756871; font-size: 12px; }
        .profile { display: flex; align-items: center; gap: 10px; color: #5A1A32; font-size: 13px; font-weight: 700; }
        .profile-avatar {
            display: grid;
            width: 36px;
            height: 36px;
            place-items: center;
            border-radius: 50%;
            background: #F4E5EA;
        }
        .content-wrapper { max-width: 1440px; margin: 0 auto; padding: 24px 30px; }
        .section { margin-bottom: 24px; scroll-margin-top: 20px; }
        .section-heading { margin: 0 0 14px; color: #5A1A32; font-size: 18px; }
        .summary-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 15px; }
        .summary-card, .panel {
            border: 1px solid #EADCE1;
            border-radius: 10px;
            background: #fff;
        }
        .summary-card { padding: 18px; }
        .summary-card span { display: block; color: #756871; font-size: 12px; }
        .summary-card strong { display: block; margin-top: 9px; color: #5A1A32; font-size: 20px; }
        .panel { padding: 20px; }
        .notice {
            margin: 0 0 16px;
            padding: 13px 15px;
            border: 1px solid #EAD1DA;
            border-radius: 8px;
            background: #F8E9EE;
            color: #5A1A32;
            font-size: 13px;
            line-height: 1.5;
        }
        .empty-state { margin: 0; color: #756871; font-size: 13px; line-height: 1.6; }
        .profile-note { margin-top: 12px; }
        .profile-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .profile-item span { display: block; color: #756871; font-size: 12px; }
        .profile-item strong { display: block; margin-top: 5px; overflow-wrap: anywhere; color: #33232A; font-size: 14px; }
        a:focus-visible, button:focus-visible { outline: 2px solid #B24C63; outline-offset: 3px; }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
            }
        }
        @media (max-width: 900px) {
            .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 700px) {
            .sidebar { position: static; width: auto; }
            .sidebar-section { margin-top: 16px; }
            .sidebar-menu { display: flex; flex-wrap: wrap; gap: 4px; }
            .sidebar-menu a { padding: 10px; }
            .sidebar-bottom { margin-top: 8px; padding-top: 8px; }
            .main-content { min-height: auto; margin-left: 0; }
            .topbar { padding: 14px 18px; }
            .content-wrapper { padding: 20px 14px; }
        }
        @media (max-width: 430px) {
            .summary-grid, .profile-grid { grid-template-columns: 1fr; }
            .topbar { align-items: flex-start; flex-direction: column; }
        }
    </style>
    <link rel="stylesheet" href="../assets/css/ubms-theme.css">
    <link rel="stylesheet" href="../assets/css/ubms-layout.css">
    <link rel="stylesheet" href="../assets/css/ubms-typography.css">
    <link rel="stylesheet" href="../assets/css/dashboard-sankey.css">
    <script defer src="../assets/vendor/echarts/echarts.min.js"></script>
    <script defer src="../assets/js/dashboard-sankey.js"></script>
</head>
<body class="ubms-app-layout ubms-user-workspace">
<div class="dashboard-layout">
    <aside class="sidebar" aria-label="User navigation">
        <div class="sidebar-brand">
            <img src="../assets/images/ku-logo.png" alt="Kathmandu University Logo">
            <div class="brand-name"><h2>UBMS</h2><p>KU Budget Management</p></div>
        </div>
        <p class="sidebar-section">My Workspace</p>
        <nav aria-label="Main navigation">
            <ul class="sidebar-menu">
                <li><a href="#overview" aria-current="page">Dashboard</a></li>
                <li><a href="#my-requests">My Budget Requests</a></li>
                <li><a href="#submit-request">Submit Budget Request</a></li>
                <li><a href="#my-profile">My Profile</a></li>
                <li><a href="#settings">Settings</a></li>
            </ul>
        </nav>
        <div class="sidebar-bottom">
            <form method="post" action="../logout.php">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                <button type="submit">Sign Out</button>
            </form>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="page-heading">
                <h1>My Dashboard</h1>
                <p>University Budget Management System</p>
            </div>
            <div class="profile">
                <span class="profile-avatar" aria-hidden="true"><?php echo htmlspecialchars(strtoupper(substr($userName, 0, 1)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                <span><?php echo htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
            </div>
        </header>

        <div class="content-wrapper">
            <section id="overview" class="section" aria-labelledby="overviewHeading">
                <h2 class="section-heading" id="overviewHeading">Request Overview</h2>
                <p class="notice" role="status">
                    Request overview counters are not available in this workspace. The department-only flow below uses verified request and allocation records for the active budget period.
                </p>
                <div class="summary-grid" aria-label="Personal budget request totals unavailable">
                    <article class="summary-card"><span>Total Requests</span><strong>Unavailable</strong></article>
                    <article class="summary-card"><span>Pending Requests</span><strong>Unavailable</strong></article>
                    <article class="summary-card"><span>Approved Requests</span><strong>Unavailable</strong></article>
                    <article class="summary-card"><span>Rejected Requests</span><strong>Unavailable</strong></article>
                </div>
            </section>

            <section id="department-budget-flow" class="section dashboard-sankey-section panel" aria-labelledby="departmentBudgetFlowHeading">
                <div class="dashboard-sankey-header">
                    <div>
                        <h2 id="departmentBudgetFlowHeading">My Department's Budget Flow</h2>
                        <p>See how requests in your assigned department move from requested value to actual funding.</p>
                    </div>
                </div>

                <?php if (
                    isset($activeSankeyPeriod) &&
                    $activeSankeyPeriod &&
                    isset($sankeyResult['totalRequestedCents']) &&
                    in_array($sankeyResult['state'] ?? '', ['ready', 'no-requests', 'zero-request-value'], true)
                ): ?>
                    <p class="dashboard-sankey-summary">
                        Active period: <?php echo htmlspecialchars((string) $activeSankeyPeriod['period_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                        · Total requested value: <?php echo ubms_dashboard_sankey_format_cents((int) $sankeyResult['totalRequestedCents']); ?>
                        · Recorded approved/finalized funding: <?php echo ubms_dashboard_sankey_format_cents((int) ($sankeyResult['recordedFundedCents'] ?? 0)); ?>
                    </p>
                <?php endif; ?>

                <?php if (($sankeyResult['state'] ?? '') === 'no-requests'): ?>
                    <p class="dashboard-sankey-message" role="status">No budget requests were found for your department in the active budget period.</p>
                <?php elseif (($sankeyResult['state'] ?? '') === 'zero-request-value'): ?>
                    <p class="dashboard-sankey-message" role="status">Requests exist, but there is no positive requested value to visualize.</p>
                <?php endif; ?>

                <?php foreach (($sankeyResult['warnings'] ?? []) as $warning): ?>
                    <?php
                    $warningClass = in_array($sankeyResult['state'] ?? '', ['query-error', 'invalid-data'], true)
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
                            id="departmentBudgetFlowChart"
                            class="dashboard-sankey-canvas"
                            data-sankey-chart
                            data-chart-data-id="departmentBudgetFlowData"
                            role="img"
                            aria-label="Interactive request and funding flow for your department"
                        ><span class="dashboard-sankey-fallback">Interactive chart loading. If it does not appear, reload the page or contact support.</span></div>
                    </div>
                    <script id="departmentBudgetFlowData" type="application/json"><?php echo $sankeyJson; ?></script>
                    <p class="dashboard-sankey-help">Hover over a flow to compare requested value with actual approved or finalized funding.</p>
                <?php endif; ?>
            </section>

            <section id="my-requests" class="section" aria-labelledby="requestsHeading">
                <h2 class="section-heading" id="requestsHeading">My Budget Requests</h2>
                <div class="panel">
                    <p class="empty-state">The flow above summarizes request values and funding outcomes for the active period. Individual request records and their decision histories are not listed on this dashboard.</p>
                </div>
            </section>

            <section id="submit-request" class="section" aria-labelledby="submitHeading">
                <h2 class="section-heading" id="submitHeading">Submit Budget Request</h2>
                <div class="panel">
                    <p class="empty-state">Request submission is not implemented in this workspace. This dashboard does not accept or store request data.</p>
                </div>
            </section>

            <section id="my-profile" class="section" aria-labelledby="profileHeading">
                <h2 class="section-heading" id="profileHeading">My Profile</h2>
                <div class="panel profile-grid">
                    <div class="profile-item"><span>Full Name</span><strong><?php echo htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong></div>
                    <div class="profile-item"><span>Email Address</span><strong><?php echo htmlspecialchars($userEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong></div>
                    <div class="profile-item"><span>Department ID</span><strong><?php echo $departmentId === null ? 'Not assigned' : htmlspecialchars((string) $departmentId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong></div>
                    <div class="profile-item"><span>Account Role</span><strong>User</strong></div>
                    <div class="profile-item"><span>Account Status</span><strong>Active</strong></div>
                </div>
                <p class="empty-state profile-note">Profile is read-only. Department name, category, and registration date are not included because the local database schema could not be verified.</p>
            </section>

            <section id="settings" class="section" aria-labelledby="settingsHeading">
                <h2 class="section-heading" id="settingsHeading">Settings</h2>
                <div class="panel">
                    <p class="empty-state">User settings are not implemented in this workspace.</p>
                </div>
            </section>
        </div>
    </main>
</div>
</body>
</html>
