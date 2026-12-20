<?php

$host = getenv('UBMS_DB_HOST') ?: 'localhost';
$dbname = getenv('UBMS_DB_NAME') ?: 'ubms';
$username = getenv('UBMS_DB_USER') ?: 'root';
$password = getenv('UBMS_DB_PASSWORD');
if ($password === false) {
    $password = '';
}
$charset = getenv('UBMS_DB_CHARSET') ?: 'utf8mb4';

try {
    $conn = new PDO(
        "mysql:host={$host};dbname={$dbname};charset={$charset}",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $e) {
    error_log('UBMS database connection failed: ' . $e->getMessage());
    http_response_code(500);
    die('Database connection failed. Please try again later.');
}
