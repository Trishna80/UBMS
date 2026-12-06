<?php

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');

    $isHttps = isset($_SERVER['HTTPS'])
        && $_SERVER['HTTPS'] !== ''
        && strtolower((string) $_SERVER['HTTPS']) !== 'off';

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

function ubms_start_session(): void
{
    if (session_status() === PHP_SESSION_NONE && !session_start()) {
        throw new RuntimeException('Unable to start the session.');
    }
}

ubms_start_session();

function ubms_delete_session_cookie(): void
{
    if (!ini_get('session.use_cookies')) {
        return;
    }

    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax'
    ]);
}

function ubms_destroy_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_unset();
        ubms_delete_session_cookie();
        session_destroy();
    }
}

function ubms_restart_session_with_message(string $message): void
{
    ubms_destroy_session();

    ubms_start_session();

    $_SESSION['auth_message'] = $message;
}

if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user_id'])) {
    $lastActivity = $_SESSION['last_activity'] ?? null;

    if (!is_numeric($lastActivity) || time() - (int) $lastActivity >= 1800) {
        ubms_restart_session_with_message(
            'Your session expired due to inactivity. Please sign in again.'
        );
    } else {
        $_SESSION['last_activity'] = time();
    }
}
