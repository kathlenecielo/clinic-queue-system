<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ClinicQ Database Configuration
|--------------------------------------------------------------------------
*/

date_default_timezone_set('Asia/Manila');

$host = '127.0.0.1';
$port = '5432';
$dbname = 'clinic_queue_db';
$username = 'app_user';
$password = 'loki'; // Keep your actual PostgreSQL password here.

try {
    $pdo = new PDO(
        "pgsql:host={$host};port={$port};dbname={$dbname}",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

    // Synchronize PostgreSQL's session timezone with PHP.
    $pdo->exec("SET TIME ZONE 'Asia/Manila'");

} catch (PDOException $e) {
    error_log('ClinicQ database error: ' . $e->getMessage());

    http_response_code(500);
    exit(
        'Unable to connect to the ClinicQ database. '
        . 'Please check the database configuration.'
    );
}
