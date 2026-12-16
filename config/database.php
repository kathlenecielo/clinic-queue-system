<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ClinicQ Database Configuration
|--------------------------------------------------------------------------
*/

date_default_timezone_set('Asia/Manila');

$host = '100.84.247.69';
$port = '5432';
$dbname = 'clinic_queue_db';
$username = 'clinicq_app';
$password = 'app';

try {
    // Establish database connection.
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

    // Synchronize PostgreSQL session timezone.
    $pdo->exec("SET TIME ZONE 'Asia/Manila'");

    // Temporary connection diagnostic.
    $check = $pdo->query("
        SELECT
            current_database() AS database_name,
            current_user AS connected_user,
            inet_server_addr() AS server_address,
            inet_server_port() AS server_port
    ")->fetch(PDO::FETCH_ASSOC);

    error_log(
        'ClinicQ actual DB connection: ' . json_encode($check)
    );

} catch (PDOException $e) {
    error_log('ClinicQ database error: ' . $e->getMessage());

    http_response_code(500);
    exit(
        'Unable to connect to the ClinicQ database. '
        . 'Please check the database configuration.'
    );
}
