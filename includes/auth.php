<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CLINICQ AUTHENTICATION AND ROLE-BASED ACCESS CONTROL
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| SESSION CONFIGURATION
|--------------------------------------------------------------------------
*/

if (session_status() !== PHP_SESSION_ACTIVE) {

    ini_set('session.use_strict_mode', '1');

    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/'
    ]);

    session_start();
}

/*
|--------------------------------------------------------------------------
| REQUIRED FILES
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

/*
|--------------------------------------------------------------------------
| ROLE PERMISSIONS
|--------------------------------------------------------------------------
*/

function clinicq_role_permissions(): array
{
    return [
        'admin' => [
            '*'
        ],

        'receptionist' => [
            'dashboard',
            'register_patient',
            'queue_management',
            'patient_records',
            'queue_display'
        ],

        'nurse' => [
            'dashboard',
            'patient_triage',
            'patient_records',
            'queue_display'
        ],

        'doctor' => [
            'dashboard',
            'consultations',
            'patient_records',
            'queue_display'
        ]
    ];
}

/*
|--------------------------------------------------------------------------
| CHECK USER PERMISSION
|--------------------------------------------------------------------------
*/

function clinicq_has_permission(string $permission): bool
{
    $role = strtolower(
        trim((string) ($_SESSION['role_name'] ?? ''))
    );

    if ($role === '') {
        return false;
    }

    $permissions = clinicq_role_permissions();

    if (!isset($permissions[$role])) {
        return false;
    }

    return in_array('*', $permissions[$role], true)
        || in_array($permission, $permissions[$role], true);
}

/*
|--------------------------------------------------------------------------
| NORMALIZE DATABASE BOOLEAN
|--------------------------------------------------------------------------
*/

function clinicq_is_active_value($value): bool
{
    if ($value === true || $value === 1 || $value === 1.0) {
        return true;
    }

    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        return false;
    }

    return in_array(
        strtolower(trim((string) $value)),
        ['1', 't', 'true', 'yes', 'on'],
        true
    );
}

/*
|--------------------------------------------------------------------------
| CLEAR AUTHENTICATION SESSION
|--------------------------------------------------------------------------
*/

function clinicq_clear_auth_session(): void
{
    $_SESSION = [];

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

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/*
|--------------------------------------------------------------------------
| REFRESH AUTHENTICATED USER
|--------------------------------------------------------------------------
| Rechecks the user's account and role against the database.
| Prevents inactive accounts and outdated role sessions
| from continuing to access protected pages.
|--------------------------------------------------------------------------
*/

function clinicq_refresh_authenticated_user(): bool
{
    global $pdo;

    if (empty($_SESSION['user_id'])) {
        return false;
    }

    if (!isset($pdo) || !($pdo instanceof PDO)) {

        http_response_code(503);

        exit(
            'ClinicQ is temporarily unavailable. Please try again later.'
        );
    }

    try {

        $stmt = $pdo->prepare("
            SELECT
                u.user_id,
                u.full_name,
                u.username,
                u.is_active,
                r.role_name
            FROM users u
            INNER JOIN roles r
                ON r.role_id = u.role_id
            WHERE u.user_id = :user_id
            LIMIT 1
        ");

        $stmt->execute([
            ':user_id' => $_SESSION['user_id']
        ]);

        $account = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$account) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | CHECK ACCOUNT STATUS
        |--------------------------------------------------------------------------
        */

        if (!clinicq_is_active_value($account['is_active'])) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | VALIDATE ROLE
        |--------------------------------------------------------------------------
        */

        $role = strtolower(
            trim((string) $account['role_name'])
        );

        if (!array_key_exists($role, clinicq_role_permissions())) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | REFRESH SESSION INFORMATION
        |--------------------------------------------------------------------------
        */

        $_SESSION['user_id'] = (int) $account['user_id'];
        $_SESSION['full_name'] = $account['full_name'];
        $_SESSION['username'] = $account['username'];
        $_SESSION['role_name'] = $role;

        return true;

    } catch (Throwable $e) {

        error_log(
            'ClinicQ authentication error: ' . $e->getMessage()
        );

        http_response_code(503);

        exit(
            'ClinicQ is temporarily unavailable. Please try again later.'
        );
    }
}

/*
|--------------------------------------------------------------------------
| REQUIRE LOGIN
|--------------------------------------------------------------------------
*/

function requireLogin(): void
{
    if (empty($_SESSION['user_id'])) {

        header('Location: /login.php');
        exit;
    }

    if (!clinicq_refresh_authenticated_user()) {

        clinicq_clear_auth_session();

        header('Location: /login.php?reason=session_expired');
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| REQUIRE SPECIFIC ROLE
|--------------------------------------------------------------------------
*/

function requireRole(array $roles): void
{
    requireLogin();

    $allowedRoles = array_map(
        static fn($role): string => strtolower(
            trim((string) $role)
        ),
        $roles
    );

    $currentRole = strtolower(
        trim((string) ($_SESSION['role_name'] ?? ''))
    );

    if (!in_array($currentRole, $allowedRoles, true)) {

        http_response_code(403);

        exit(
            'Access denied. You are not authorized to access this page.'
        );
    }
}

/*
|--------------------------------------------------------------------------
| REQUIRE SPECIFIC PERMISSION
|--------------------------------------------------------------------------
*/

function requirePermission(string $permission): void
{
    requireLogin();

    if (!clinicq_has_permission($permission)) {

        http_response_code(403);

        exit(
            'Access denied. You do not have permission to perform this action.'
        );
    }
}

/*
|--------------------------------------------------------------------------
| GET CURRENT USER
|--------------------------------------------------------------------------
*/

function currentUser(): array
{
    return [
        'user_id' => $_SESSION['user_id'] ?? null,
        'full_name' => $_SESSION['full_name'] ?? '',
        'username' => $_SESSION['username'] ?? '',
        'role_name' => $_SESSION['role_name'] ?? ''
    ];
}

/*
|--------------------------------------------------------------------------
| CSRF TOKEN GENERATION
|--------------------------------------------------------------------------
*/

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {

        $_SESSION['csrf_token'] = bin2hex(
            random_bytes(32)
        );
    }

    return $_SESSION['csrf_token'];
}

/*
|--------------------------------------------------------------------------
| CSRF TOKEN VALIDATION
|--------------------------------------------------------------------------
*/

function verifyCsrf(): void
{
    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $token)
    ) {

        http_response_code(403);

        exit(
            'Invalid security token. Please refresh and try again.'
        );
    }
}

/*
|--------------------------------------------------------------------------
| HTML OUTPUT ESCAPING
|--------------------------------------------------------------------------
*/

function e($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}
