<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

// Only allow POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

// Validate CSRF token.
verifyCsrf();

// Record logout activity.
if (!empty($_SESSION['user_id'])) {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (
                user_id,
                action,
                description,
                ip_address
            )
            VALUES (
                :user_id,
                'LOGOUT',
                'User logged out',
                :ip_address
            )
        ");

        $stmt->execute([
            ':user_id' => $_SESSION['user_id'],
            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
        ]);

    } catch (PDOException $e) {
        error_log('ClinicQ logout audit error: ' . $e->getMessage());
    }
}

// Clear session data.
$_SESSION = [];

// Remove session cookie.
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax'
        ]
    );
}

// Destroy session.
session_destroy();

// Redirect to login.
header('Location: login.php');
exit;
