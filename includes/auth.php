<?php

require_once __DIR__ . '/session.php';

function ubms_dummy_password_hash(): string
{
    return password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
}

function ubms_start_authenticated_session(array $user): bool
{
    $validRoles = ['admin', 'budget_officer', 'department_head', 'reviewer', 'user'];

    if (
        !isset($user['id'], $user['name'], $user['email'], $user['role']) ||
        !in_array($user['role'], $validRoles, true)
    ) {
        return false;
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Unable to regenerate the authenticated session ID.');
    }

    $_SESSION = [
        'csrf_token' => bin2hex(random_bytes(32)),
        'user_id' => $user['id'],
        'user_name' => $user['name'],
        'user_email' => $user['email'],
        'user_role' => $user['role'],
        'department_id' => $user['department_id'] ?? null,
        'authenticated_at' => time(),
        'last_activity' => time()
    ];

    return true;
}

function ubms_require_authenticated(string $loginUrl = 'index.php'): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    if (!isset($_SESSION['user_id'])) {
        header('Location: ' . $loginUrl);
        exit;
    }
}

function ubms_require_authenticated_user(PDO $conn, string $loginUrl = 'index.php'): array
{
    ubms_require_authenticated($loginUrl);

    $stmt = $conn->prepare(
        'SELECT user_id, user_name, user_email, user_role, user_status, department_id
         FROM users
         WHERE user_id = :id
         LIMIT 1'
    );
    $stmt->execute(['id' => $_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $validRoles = ['admin', 'budget_officer', 'department_head', 'reviewer', 'user'];

    if (
        !$user ||
        !isset($user['user_id'], $user['user_name'], $user['user_email'], $user['user_role'], $user['user_status']) ||
        !in_array($user['user_role'], $validRoles, true) ||
        $user['user_status'] !== 'active'
    ) {
        ubms_restart_session_with_message(
            'Your account could not be verified. Please sign in again.'
        );
        header('Location: ' . $loginUrl);
        exit;
    }

    $user['id'] = $user['user_id'];
    $user['name'] = $user['user_name'];
    $user['email'] = $user['user_email'];
    $user['role'] = $user['user_role'];

    $_SESSION['user_id'] = $user['user_id'];
    $_SESSION['user_name'] = $user['user_name'];
    $_SESSION['user_email'] = $user['user_email'];
    $_SESSION['user_role'] = $user['user_role'];
    $_SESSION['department_id'] = $user['department_id'] ?? null;

    return $user;
}

function ubms_login_throttle(string $action = 'check'): int
{
    if (!in_array($action, ['check', 'failure', 'success'], true)) {
        throw new InvalidArgumentException('Invalid login throttle action.');
    }

    $remoteAddress = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!is_string($remoteAddress) || $remoteAddress === '') {
        $remoteAddress = 'unknown';
    }

    $addressKey = hash('sha256', $remoteAddress);
    $throttleFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ubms-login-throttle.json';
    $handle = @fopen($throttleFile, 'c+');

    if ($handle === false) {
        error_log('UBMS login throttle storage could not be opened.');
        return 0;
    }

    @chmod($throttleFile, 0600);

    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        error_log('UBMS login throttle storage could not be locked.');
        return 0;
    }

    try {
        rewind($handle);
        $contents = @stream_get_contents($handle);
        if ($contents === false) {
            error_log('UBMS login throttle storage could not be read.');
            $state = [];
        } else {
            $state = $contents === '' ? [] : json_decode($contents, true);
            if (!is_array($state) || json_last_error() !== JSON_ERROR_NONE) {
                error_log('UBMS login throttle storage was invalid and has been reset.');
                $state = [];
            }
        }

        $now = time();
        $validState = [];
        foreach ($state as $key => $entry) {
            if (
                !is_string($key) ||
                preg_match('/^[a-f0-9]{64}$/', $key) !== 1 ||
                !is_array($entry) ||
                !isset($entry['failures'], $entry['locked_until']) ||
                !is_array($entry['failures']) ||
                !is_numeric($entry['locked_until'])
            ) {
                continue;
            }

            foreach ($entry['failures'] as $timestamp) {
                if (!is_numeric($timestamp)) {
                    continue 2;
                }
            }

            $failures = $entry['failures'];
            $failures = array_values(array_filter(
                $failures,
                static function ($timestamp) use ($now): bool {
                    return is_numeric($timestamp) && (int) $timestamp > $now - 300;
                }
            ));

            $lockedUntil = isset($entry['locked_until']) && is_numeric($entry['locked_until'])
                ? (int) $entry['locked_until']
                : 0;

            if ($lockedUntil <= $now && !$failures) {
                continue;
            } else {
                $validState[$key] = [
                    'failures' => $failures,
                    'locked_until' => $lockedUntil
                ];
            }
        }
        $state = $validState;

        $entry = $state[$addressKey] ?? [
            'failures' => [],
            'locked_until' => 0
        ];
        $remaining = max(0, (int) $entry['locked_until'] - $now);

        if ($action === 'success') {
            unset($state[$addressKey]);
            $remaining = 0;
        } elseif ($remaining === 0 && $action === 'failure') {
            $entry['failures'][] = $now;

            if (count($entry['failures']) >= 5) {
                $entry = [
                    'failures' => [],
                    'locked_until' => $now + 60
                ];
                error_log('UBMS login rate limit activated. Address hash: ' . $addressKey);
                $remaining = 60;
            }

            $state[$addressKey] = $entry;
        }

        $encodedState = json_encode($state);
        if ($encodedState === false) {
            throw new RuntimeException('Unable to encode login throttle state.');
        }

        rewind($handle);
        $truncated = @ftruncate($handle, 0);
        $written = $truncated ? @fwrite($handle, $encodedState) : false;
        $flushed = $written === strlen($encodedState) ? @fflush($handle) : false;

        if (!$truncated || $written !== strlen($encodedState) || !$flushed) {
            throw new RuntimeException('Unable to write login throttle storage.');
        }

        return $remaining;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function ubms_role_dashboard(string $role): ?string
{
    $routes = [
        'admin' => 'admin/admin-dash.php',
        'user' => 'user/user-dashboard.php'
    ];

    return $routes[$role] ?? null;
}

function ubms_require_role(PDO $conn, string $requiredRole, string $loginUrl = 'index.php'): void
{
    $user = ubms_require_authenticated_user($conn, $loginUrl);

    if ($user['role'] !== $requiredRole) {
        $_SESSION['auth_message'] = 'You are not authorized to access that page.';
        header('Location: ' . $loginUrl);
        exit;
    }
}
