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
    <link rel="stylesheet" href="../assets/css/ubms-theme.css">
    <link rel="stylesheet" href="../assets/css/ubms-layout.css?v=<?php echo (int) filemtime(__DIR__ . '/../assets/css/ubms-layout.css'); ?>">
    <link rel="stylesheet" href="../assets/css/ubms-typography.css">
    <link rel="stylesheet" href="../assets/css/dashboard-sankey.css?v=<?php echo (int) filemtime(__DIR__ . '/../assets/css/dashboard-sankey.css'); ?>">
    <script defer src="../assets/vendor/echarts/echarts.min.js"></script>
    <script defer src="../assets/js/dashboard-sankey.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/dashboard-sankey.js'); ?>"></script>
</head>
<body class="ubms-app-layout ubms-user-workspace">
<svg class="icon-library" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
    <symbol id="icon-home" viewBox="0 0 24 24">
        <path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-file" viewBox="0 0 24 24">
        <path d="M5 3h10l4 4v14H5zM15 3v5h4M8 12h8M8 16h8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-plus" viewBox="0 0 24 24">
        <path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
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
        <path d="M4 6h16M4 12h16M4 18h16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
    <symbol id="icon-clock" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="M12 7v5l3 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-check" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="m8 12 2.5 2.5L16 9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="icon-x" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/>
        <path d="m9 9 6 6m0-6-6 6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
</svg>
<div class="dashboard-layout">
    <aside class="sidebar" id="sidebar" aria-label="User navigation">
        <div class="sidebar-brand">
            <img src="../assets/images/ku-logo.png" alt="Kathmandu University Logo">
            <div class="brand-name"><h2>UBMS</h2><p>KU Budget Management</p></div>
        </div>
        <p class="sidebar-section">My Workspace</p>
        <nav aria-label="Main navigation">
            <ul class="sidebar-menu">
                <li><a href="#overview" aria-current="page"><svg class="icon-svg" aria-hidden="true"><use href="#icon-home"></use></svg>Dashboard</a></li>
                <li><a href="#my-requests"><svg class="icon-svg" aria-hidden="true"><use href="#icon-file"></use></svg>My Budget Requests</a></li>
                <li><a href="#submit-request"><svg class="icon-svg" aria-hidden="true"><use href="#icon-plus"></use></svg>Submit Budget Request</a></li>
            </ul>
            <p class="sidebar-section">Account</p>
            <ul class="sidebar-menu">
                <li><a href="#my-profile"><svg class="icon-svg" aria-hidden="true"><use href="#icon-user"></use></svg>My Profile</a></li>
                <li><a href="#settings"><svg class="icon-svg" aria-hidden="true"><use href="#icon-gear"></use></svg>Settings</a></li>
            </ul>
        </nav>
        <div class="sidebar-bottom">
            <form method="post" action="../logout.php">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                <button type="submit"><svg class="icon-svg" aria-hidden="true"><use href="#icon-logout"></use></svg>Sign Out</button>
            </form>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
        <div class="topbar-left">
            <button
                class="menu-toggle"
                id="menuToggle"
                type="button"
                aria-label="Toggle navigation"
                aria-controls="sidebar"
                aria-expanded="false"
            >
                <svg class="icon-svg" aria-hidden="true"><use href="#icon-menu"></use></svg>
            </button>
            <div class="page-heading">
                <h1>My Dashboard</h1>
                <p>University Budget Management System</p>
            </div>
            </div>
        <div class="topbar-right">
            <div class="profile">
                <span class="profile-avatar" aria-hidden="true"><?php echo htmlspecialchars(strtoupper(substr($userName, 0, 1)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                <div class="profile-info">
                    <h4><?php echo htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h4>
                    <p>User</p>
                </div>
                </div>
            </div>
        </header>

        <div class="content-wrapper">
            <section id="department-budget-flow" class="section dashboard-sankey-section panel" aria-labelledby="departmentBudgetFlowHeading">
                <div class="dashboard-sankey-header">
                    <h2 id="departmentBudgetFlowHeading">My Department's Budget Flow</h2>
                </div>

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
                <?php endif; ?>
            </section>

            <section id="overview" class="section" aria-labelledby="overviewHeading">
                <h2 class="section-heading" id="overviewHeading">Request Overview</h2>
                <?php if (isset($sankeyResult['requestStatusCounts']) && is_array($sankeyResult['requestStatusCounts'])): ?>
                    <?php $requestStatusCounts = $sankeyResult['requestStatusCounts']; ?>
                    <div class="stats-grid" aria-label="Department request totals">
                        <article class="stat-card">
                            <div class="stat-top">
                                <span class="stat-label">Total Requests</span>
                                <div class="stat-icon icon-burgundy"><svg class="icon-svg" aria-hidden="true"><use href="#icon-file"></use></svg></div>
                            </div>
                            <h3 class="stat-value"><?php echo (int) $requestStatusCounts['total']; ?></h3>
                            <p class="stat-description">In the active budget period</p>
                        </article>
                        <article class="stat-card">
                            <div class="stat-top">
                                <span class="stat-label">Pending Requests</span>
                                <div class="stat-icon icon-orange"><svg class="icon-svg" aria-hidden="true"><use href="#icon-clock"></use></svg></div>
                            </div>
                            <h3 class="stat-value"><?php echo (int) $requestStatusCounts['pending']; ?></h3>
                            <p class="stat-description">Submitted or under review</p>
                        </article>
                        <article class="stat-card">
                            <div class="stat-top">
                                <span class="stat-label">Approved Requests</span>
                                <div class="stat-icon icon-green"><svg class="icon-svg" aria-hidden="true"><use href="#icon-check"></use></svg></div>
                            </div>
                            <h3 class="stat-value"><?php echo (int) $requestStatusCounts['approved']; ?></h3>
                            <p class="stat-description">Approved requests</p>
                        </article>
                        <article class="stat-card">
                            <div class="stat-top">
                                <span class="stat-label">Rejected Requests</span>
                                <div class="stat-icon icon-rose"><svg class="icon-svg" aria-hidden="true"><use href="#icon-x"></use></svg></div>
                            </div>
                            <h3 class="stat-value"><?php echo (int) $requestStatusCounts['rejected']; ?></h3>
                            <p class="stat-description">Rejected requests</p>
                        </article>
                    </div>
                <?php else: ?>
                    <div class="panel">
                        <p class="empty-state" role="status">
                            <?php if ($departmentId === null): ?>
                                Request totals will be available when your account is assigned to a department.
                            <?php elseif (!$activeSankeyPeriod): ?>
                                Request totals will be available when an active budget period is configured.
                            <?php else: ?>
                                Request totals are temporarily unavailable.
                            <?php endif; ?>
                        </p>
                    </div>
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
<script>
    const menuToggle = document.getElementById('menuToggle');
    const sidebar = document.getElementById('sidebar');

    function setSidebarOpen(isOpen) {
        sidebar.classList.toggle('open', isOpen);
        menuToggle.setAttribute('aria-expanded', String(isOpen));
    }

    menuToggle.addEventListener('click', function () {
        setSidebarOpen(!sidebar.classList.contains('open'));
    });

    document.addEventListener('click', function (event) {
        if (
            window.innerWidth <= 700 &&
            !sidebar.contains(event.target) &&
            !menuToggle.contains(event.target)
        ) {
            setSidebarOpen(false);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setSidebarOpen(false);
        }
    });

    document.querySelectorAll('.sidebar-menu a').forEach(function (link) {
        link.addEventListener('click', function () {
            if (window.innerWidth <= 700) {
                setSidebarOpen(false);
            }
        });
    });
</script>
</body>
</html>
