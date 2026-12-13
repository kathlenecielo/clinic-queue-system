<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin']);

$user = currentUser();

$successMessage = '';
$errorMessage = '';
$search = trim($_GET['search'] ?? '');

/*
|--------------------------------------------------------------------------
| HELPER FUNCTIONS
|--------------------------------------------------------------------------
*/

function clinicUserEscape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function clinicUserIsActive($value): bool
{
    return in_array($value, [true, 1, '1', 't', 'true'], true);
}

function clinicUserStatusClass($active): string
{
    return clinicUserIsActive($active)
        ? 'status-active'
        : 'status-inactive';
}

function clinicUserInitials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $initials = '';

    foreach (array_slice($parts, 0, 2) as $part) {
        $initials .= strtoupper(substr($part, 0, 1));
    }

    return $initials !== '' ? $initials : 'U';
}

/*
|--------------------------------------------------------------------------
| HANDLE FORM SUBMISSIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verifyCsrf();

        $action = $_POST['action'] ?? '';

        /*
        |--------------------------------------------------------------------------
        | CREATE USER
        |--------------------------------------------------------------------------
        */

        if ($action === 'create') {
            $fullName = trim($_POST['full_name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            $roleId = filter_var(
                $_POST['role_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (
                $fullName === '' ||
                $username === '' ||
                $email === '' ||
                $password === '' ||
                !$roleId
            ) {
                throw new RuntimeException(
                    'Please complete all required fields.'
                );
            }

            if (strlen($fullName) > 150) {
                throw new RuntimeException(
                    'Full name must not exceed 150 characters.'
                );
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException(
                    'Please enter a valid email address.'
                );
            }

            if (!preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $username)) {
                throw new RuntimeException(
                    'Username must be 3–30 characters and may contain letters, numbers, dots, underscores, or hyphens.'
                );
            }

            if (strlen($email) > 150) {
                throw new RuntimeException(
                    'Email address must not exceed 150 characters.'
                );
            }

            if (strlen($password) < 8) {
                throw new RuntimeException(
                    'Password must contain at least 8 characters.'
                );
            }

            if (strlen($password) > 72) {
                throw new RuntimeException(
                    'Password must not exceed 72 characters.'
                );
            }

            $roleStmt = $pdo->prepare("
                SELECT role_id, role_name
                FROM roles
                WHERE role_id = :role_id
            ");

            $roleStmt->execute([
                ':role_id' => $roleId
            ]);

            $role = $roleStmt->fetch();

            if (!$role) {
                throw new RuntimeException(
                    'The selected role does not exist.'
                );
            }

            $pdo->beginTransaction();

            $insertStmt = $pdo->prepare("
                INSERT INTO users (
                    role_id,
                    full_name,
                    username,
                    email,
                    password_hash,
                    is_active,
                    created_at,
                    updated_at
                )
                VALUES (
                    :role_id,
                    :full_name,
                    :username,
                    :email,
                    :password_hash,
                    TRUE,
                    CURRENT_TIMESTAMP,
                    CURRENT_TIMESTAMP
                )
                RETURNING user_id
            ");

            $insertStmt->execute([
                ':role_id' => $roleId,
                ':full_name' => $fullName,
                ':username' => $username,
                ':email' => $email,
                ':password_hash' => password_hash(
                    $password,
                    PASSWORD_DEFAULT
                )
            ]);

            $newUserId = (int)$insertStmt->fetchColumn();

            $auditStmt = $pdo->prepare("
                INSERT INTO audit_logs (
                    user_id,
                    action,
                    table_name,
                    record_id,
                    description,
                    ip_address,
                    created_at
                )
                VALUES (
                    :user_id,
                    'CREATE',
                    'users',
                    :record_id,
                    :description,
                    :ip_address,
                    CURRENT_TIMESTAMP
                )
            ");

            $auditStmt->execute([
                ':user_id' => $user['user_id'],
                ':record_id' => $newUserId,
                ':description' => 'Created user account for ' .
                    $fullName . ' with role ' . $role['role_name'],
                ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
            ]);

            $pdo->commit();

            $successMessage = 'User account created successfully.';
        }

        /*
        |--------------------------------------------------------------------------
        | ACTIVATE / DEACTIVATE USER
        |--------------------------------------------------------------------------
        */

        elseif ($action === 'toggle_status') {
            $targetUserId = filter_var(
                $_POST['user_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$targetUserId) {
                throw new RuntimeException(
                    'Invalid user account.'
                );
            }

            if ((int)$targetUserId === (int)$user['user_id']) {
                throw new RuntimeException(
                    'You cannot deactivate your own account.'
                );
            }

            $pdo->beginTransaction();

            $targetStmt = $pdo->prepare("
                SELECT
                    user_id,
                    full_name,
                    is_active
                FROM users
                WHERE user_id = :user_id
                FOR UPDATE
            ");

            $targetStmt->execute([
                ':user_id' => $targetUserId
            ]);

            $targetUser = $targetStmt->fetch();

            if (!$targetUser) {
                throw new RuntimeException(
                    'User account not found.'
                );
            }

            $currentStatus = clinicUserIsActive(
                $targetUser['is_active']
            );

            $newStatus = !$currentStatus;

            $updateStmt = $pdo->prepare("
                UPDATE users
                SET
                    is_active = :is_active,
                    updated_at = CURRENT_TIMESTAMP
                WHERE user_id = :user_id
            ");

            $updateStmt->execute([
                ':is_active' => $newStatus,
                ':user_id' => $targetUserId
            ]);

            $auditStmt = $pdo->prepare("
                INSERT INTO audit_logs (
                    user_id,
                    action,
                    table_name,
                    record_id,
                    description,
                    ip_address,
                    created_at
                )
                VALUES (
                    :user_id,
                    'UPDATE',
                    'users',
                    :record_id,
                    :description,
                    :ip_address,
                    CURRENT_TIMESTAMP
                )
            ");

            $auditStmt->execute([
                ':user_id' => $user['user_id'],
                ':record_id' => $targetUserId,
                ':description' => (
                    $newStatus ? 'Activated' : 'Deactivated'
                ) . ' user account: ' . $targetUser['full_name'],
                ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
            ]);

            $pdo->commit();

            $successMessage = $newStatus
                ? 'User account activated successfully.'
                : 'User account deactivated successfully.';
        }

        else {
            throw new RuntimeException('Invalid request.');
        }

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof PDOException) {
            error_log(
                'ClinicQ user management error: ' . $e->getMessage()
            );

            if ($e->getCode() === '23505') {
                $errorMessage =
                    'The username or email address is already registered.';
            } else {
                $errorMessage =
                    'Unable to process the user account. Please check the database and try again.';
            }
        } else {
            $errorMessage = $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| FETCH ROLES
|--------------------------------------------------------------------------
*/

$rolesStmt = $pdo->query("
    SELECT role_id, role_name
    FROM roles
    ORDER BY role_id ASC
");

$roles = $rolesStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| FETCH USER ACCOUNTS
|--------------------------------------------------------------------------
*/

$userSql = "
    SELECT
        u.user_id,
        u.full_name,
        u.username,
        u.email,
        u.is_active,
        u.last_login,
        u.created_at,
        r.role_name
    FROM users u
    INNER JOIN roles r
        ON r.role_id = u.role_id
";

$params = [];

if ($search !== '') {
    $userSql .= "
        WHERE
            u.full_name ILIKE :search
            OR u.username ILIKE :search
            OR u.email ILIKE :search
            OR r.role_name ILIKE :search
    ";

    $params[':search'] = '%' . $search . '%';
}

$userSql .= "
    ORDER BY u.created_at DESC, u.user_id DESC
";

$userStmt = $pdo->prepare($userSql);
$userStmt->execute($params);
$users = $userStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| USER STATISTICS
|--------------------------------------------------------------------------
*/

$statsStmt = $pdo->query("
    SELECT
        COUNT(*) AS total_users,

        COUNT(*) FILTER (
            WHERE is_active = TRUE
        ) AS active_users,

        COUNT(*) FILTER (
            WHERE is_active = FALSE
        ) AS inactive_users,

        COUNT(*) FILTER (
            WHERE DATE(created_at) = CURRENT_DATE
        ) AS created_today

    FROM users
");

$stats = $statsStmt->fetch();

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>User Accounts | ClinicQ</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    >

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>
        /* =====================================================
           CLINICQ USER ACCOUNTS
        ===================================================== */

        :root {
            --user-navy: #263b50;
            --user-navy-dark: #1d3043;
            --user-blue: #557fa5;
            --user-blue-light: #eaf2f8;
            --user-bg: #f5f8fb;
            --user-border: #e5ebf1;
            --user-text: #34465a;
            --user-muted: #8290a0;
            --user-white: #ffffff;
        }

        * {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont,
                'Segoe UI', sans-serif !important;
        }

        body {
            background: var(--user-bg) !important;
            color: var(--user-text);
            margin: 0;
        }

        /* =====================================================
           PAGE LAYOUT
        ===================================================== */

        .app-layout {
            display: grid !important;
            grid-template-columns: 265px minmax(0, 1fr) !important;
            align-items: start;
            width: 100%;
            min-height: 100vh;
            margin: 0;
            padding: 0;
            gap: 0;
        }

        .app-layout > aside.sidebar,
        .app-layout > .sidebar {
            grid-column: 1 !important;
            grid-row: 1 !important;
            position: sticky !important;
            top: 0 !important;
            left: auto !important;
            right: auto !important;
            float: none !important;
            transform: none !important;
            width: 265px !important;
            min-width: 265px !important;
            max-width: 265px !important;
            height: 100vh;
            min-height: 100vh;
            margin: 0 !important;
            z-index: 10;
        }

        .app-layout > main.main-content {
            grid-column: 2 !important;
            grid-row: 1 !important;
            display: block;
            position: relative !important;
            width: 100% !important;
            min-width: 0 !important;
            max-width: none !important;
            min-height: 100vh;
            margin: 0 !important;
            padding: 30px !important;
            overflow: visible;
        }

        .users-page {
            width: 100%;
            max-width: 1500px;
            margin: 0 auto;
        }

        /* =====================================================
           PAGE HEADER
        ===================================================== */

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .page-heading h2 {
            color: var(--user-navy);
            font-size: 25px;
            font-weight: 750;
            letter-spacing: -0.7px;
            margin-bottom: 6px;
        }

        .page-heading p {
            color: var(--user-muted);
            font-size: 13px;
            margin: 0;
        }

        .page-date {
            display: flex;
            align-items: center;
            gap: 8px;
            color: var(--user-muted);
            font-size: 12px;
            font-weight: 500;
        }

        .page-date i {
            color: var(--user-blue);
            font-size: 15px;
        }

        /* =====================================================
           STATISTICS
        ===================================================== */

        .stat-card {
            display: flex;
            align-items: center;
            gap: 15px;
            height: 100%;
            min-height: 105px;
            padding: 20px;
            background: var(--user-white);
            border: 1px solid var(--user-border);
            border-radius: 13px;
            box-shadow: 0 3px 12px rgba(34, 55, 75, 0.035);
        }

        .stat-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 47px;
            height: 47px;
            flex-shrink: 0;
            border-radius: 12px;
            background: var(--user-blue-light);
            color: var(--user-blue);
            font-size: 21px;
        }

        .stat-card small {
            display: block;
            color: var(--user-muted);
            font-size: 11px;
            font-weight: 600;
            margin-bottom: 5px;
        }

        .stat-card h3 {
            color: var(--user-navy);
            font-size: 25px;
            font-weight: 750;
            margin: 0;
            line-height: 1.1;
        }

        /* =====================================================
           CONTENT CARDS
        ===================================================== */

        .content-card {
            background: var(--user-white);
            border: 1px solid var(--user-border);
            border-radius: 13px;
            padding: 24px;
            margin-bottom: 23px;
            box-shadow: 0 3px 12px rgba(34, 55, 75, 0.035);
        }

        .section-title {
            color: var(--user-navy);
            font-size: 16px;
            font-weight: 750;
            margin-bottom: 5px;
        }

        .section-description {
            color: var(--user-muted);
            font-size: 12px;
            margin-bottom: 20px;
        }

        /* =====================================================
           FORM ELEMENTS
        ===================================================== */

        .form-label {
            color: var(--user-text);
            font-size: 12px;
            font-weight: 650;
            margin-bottom: 7px;
        }

        .form-control,
        .form-select {
            min-height: 43px;
            border: 1px solid #dce5ed;
            border-radius: 8px;
            padding: 10px 12px;
            background-color: #fff;
            color: var(--user-text);
            font-size: 12px;
            box-shadow: none;
        }

        .form-control::placeholder {
            color: #a2adba;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: var(--user-blue);
            box-shadow: 0 0 0 3px rgba(85, 127, 165, 0.12);
        }

        .password-hint {
            color: var(--user-muted);
            font-size: 10px;
            line-height: 1.5;
            margin-top: 6px;
        }

        /* =====================================================
           BUTTONS
        ===================================================== */

        .btn-clinicq {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-height: 40px;
            padding: 9px 16px;
            background: var(--user-navy);
            border: 1px solid var(--user-navy);
            border-radius: 8px;
            color: #fff;
            font-size: 12px;
            font-weight: 650;
            transition: background 0.2s ease, border-color 0.2s ease;
        }

        .btn-clinicq:hover,
        .btn-clinicq:focus {
            background: var(--user-navy-dark);
            border-color: var(--user-navy-dark);
            color: #fff;
        }

        .btn-soft {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            min-height: 40px;
            padding: 9px 14px;
            background: var(--user-blue-light);
            border: 1px solid #dce8f1;
            border-radius: 8px;
            color: var(--user-navy);
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
        }

        .btn-soft:hover {
            background: #dce9f3;
            color: var(--user-navy);
        }

        .btn-outline-danger,
        .btn-outline-success {
            border-radius: 7px;
            font-size: 11px;
            font-weight: 650;
            padding: 7px 10px;
            white-space: nowrap;
        }

        /* =====================================================
           SEARCH
        ===================================================== */

        .search-form {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .search-form .form-control {
            width: 280px;
            min-width: 200px;
        }

        /* =====================================================
           USER TABLE
        ===================================================== */

        .table-responsive {
            border: 1px solid var(--user-border);
            border-radius: 9px;
        }

        .table {
            width: 100%;
            margin-bottom: 0;
            vertical-align: middle;
        }

        .table thead th {
            padding: 14px 13px;
            background: #f3f7fa;
            color: #687b8e;
            border-bottom: 1px solid var(--user-border);
            font-size: 10px;
            font-weight: 750;
            letter-spacing: 0.35px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .table tbody td {
            padding: 13px;
            color: var(--user-text);
            border-bottom: 1px solid #edf1f5;
            font-size: 11px;
        }

        .table tbody tr:last-child td {
            border-bottom: none;
        }

        .table tbody tr:hover {
            background: #f9fbfd;
        }

        .user-name {
            display: flex;
            align-items: center;
            min-width: 175px;
        }

        .user-avatar {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 37px;
            height: 37px;
            flex-shrink: 0;
            margin-right: 10px;
            border-radius: 50%;
            background: #e8f0f6;
            color: var(--user-navy);
            font-size: 11px;
            font-weight: 750;
        }

        .user-name strong {
            color: var(--user-navy);
            font-size: 11px;
            font-weight: 700;
        }

        .user-name .text-muted {
            font-size: 10px;
        }

        /* =====================================================
           STATUS AND ROLE BADGES
        ===================================================== */

        .status,
        .role-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .status-active {
            background: #e7f4ed;
            color: #347653;
        }

        .status-inactive {
            background: #eef1f4;
            color: #718091;
        }

        .role-badge {
            background: #eaf2f8;
            color: #496e90;
        }

        /* =====================================================
           ALERTS
        ===================================================== */

        .alert {
            display: flex;
            align-items: center;
            border-radius: 9px;
            padding: 12px 15px;
            font-size: 12px;
        }

        .alert-success {
            background: #eaf5ee;
            border: 1px solid #d6eadc;
            color: #347653;
        }

        .alert-danger {
            background: #fbebeb;
            border: 1px solid #f1dada;
            color: #a34d4d;
        }

        .alert-warning {
            background: #fff7e8;
            border: 1px solid #f2e5c9;
            color: #92713b;
        }

        /* =====================================================
           EMPTY STATE
        ===================================================== */

        .empty-state {
            padding: 45px 15px;
            text-align: center;
            color: var(--user-muted);
        }

        .empty-state i {
            display: block;
            margin-bottom: 12px;
            color: #9aafc0;
            font-size: 36px;
        }

        .empty-state strong {
            display: block;
            color: var(--user-navy);
            font-size: 13px;
            margin-bottom: 5px;
        }

        .empty-state p {
            font-size: 11px;
        }

        .results-count {
            color: var(--user-muted);
            font-size: 11px;
        }

        /* =====================================================
           RESPONSIVE
        ===================================================== */

        @media (max-width: 1100px) {
            .app-layout {
                grid-template-columns: 230px minmax(0, 1fr) !important;
            }

            .app-layout > aside.sidebar,
            .app-layout > .sidebar {
                width: 230px !important;
                min-width: 230px !important;
                max-width: 230px !important;
            }

            .app-layout > main.main-content {
                padding: 22px !important;
            }
        }

        @media (max-width: 900px) {
            .app-layout {
                display: block !important;
            }

            .app-layout > aside.sidebar,
            .app-layout > .sidebar {
                display: none !important;
            }

            .app-layout > main.main-content {
                width: 100% !important;
                padding: 18px !important;
            }
        }

        @media (max-width: 576px) {
            .content-card {
                padding: 17px;
            }

            .page-heading h2 {
                font-size: 22px;
            }

            .search-form {
                width: 100%;
            }

            .search-form .form-control {
                width: 100%;
                flex: 1 1 100%;
            }

            .search-form button,
            .search-form a {
                flex: 1;
            }

            .stat-card {
                min-height: 90px;
                padding: 15px;
            }

            .stat-card h3 {
                font-size: 22px;
            }
        }
    </style>
</head>

<body>

<div class="app-layout">

    <?php require_once __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="main-content">

        <div class="users-page">

            <!-- PAGE HEADER -->

            <div class="page-heading">

                <div>
                    <h2>User Accounts</h2>
                    <p>
                        Manage system users, roles, and account access.
                    </p>
                </div>

                <div class="page-date">
                    <i class="bi bi-calendar3"></i>
                    <?= date('F d, Y'); ?>
                </div>

            </div>

            <!-- FEEDBACK MESSAGES -->

            <?php if ($successMessage): ?>
                <div class="alert alert-success mb-4">
                    <i class="bi bi-check-circle-fill me-2"></i>
                    <?= clinicUserEscape($successMessage); ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="alert alert-danger mb-4">
                    <i class="bi bi-exclamation-circle-fill me-2"></i>
                    <?= clinicUserEscape($errorMessage); ?>
                </div>
            <?php endif; ?>

            <!-- STATISTICS -->

            <div class="row g-3 mb-4">

                <div class="col-6 col-xl-3">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-people"></i>
                        </div>

                        <div>
                            <small>Total Users</small>
                            <h3>
                                <?= (int)$stats['total_users']; ?>
                            </h3>
                        </div>
                    </div>
                </div>

                <div class="col-6 col-xl-3">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-person-check"></i>
                        </div>

                        <div>
                            <small>Active Accounts</small>
                            <h3>
                                <?= (int)$stats['active_users']; ?>
                            </h3>
                        </div>
                    </div>
                </div>

                <div class="col-6 col-xl-3">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-person-x"></i>
                        </div>

                        <div>
                            <small>Inactive Accounts</small>
                            <h3>
                                <?= (int)$stats['inactive_users']; ?>
                            </h3>
                        </div>
                    </div>
                </div>

                <div class="col-6 col-xl-3">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-person-plus"></i>
                        </div>

                        <div>
                            <small>Created Today</small>
                            <h3>
                                <?= (int)$stats['created_today']; ?>
                            </h3>
                        </div>
                    </div>
                </div>

            </div>

            <!-- CREATE USER ACCOUNT -->

            <div class="content-card">

                <div class="mb-4">
                    <h5 class="section-title">
                        <i class="bi bi-person-plus me-2"></i>
                        Create User Account
                    </h5>

                    <p class="section-description mb-0">
                        Register a new staff member and assign their system role.
                    </p>
                </div>

                <?php if (empty($roles)): ?>

                    <div class="alert alert-warning mb-0">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        No roles are available in the database.
                        Please check the roles table.
                    </div>

                <?php else: ?>

                    <form method="POST" action="">

                        <input
                            type="hidden"
                            name="action"
                            value="create"
                        >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= clinicUserEscape(csrfToken()); ?>"
                        >

                        <div class="row g-3">

                            <div class="col-md-6">
                                <label class="form-label">
                                    Full Name
                                    <span class="text-danger">*</span>
                                </label>

                                <input
                                    type="text"
                                    name="full_name"
                                    class="form-control"
                                    placeholder="Enter full name"
                                    maxlength="150"
                                    autocomplete="name"
                                    required
                                >
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">
                                    Username
                                    <span class="text-danger">*</span>
                                </label>

                                <input
                                    type="text"
                                    name="username"
                                    class="form-control"
                                    placeholder="Enter username"
                                    minlength="3"
                                    maxlength="30"
                                    pattern="[a-zA-Z0-9_.-]+"
                                    autocomplete="username"
                                    required
                                >
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">
                                    Email Address
                                    <span class="text-danger">*</span>
                                </label>

                                <input
                                    type="email"
                                    name="email"
                                    class="form-control"
                                    placeholder="Enter email address"
                                    maxlength="150"
                                    autocomplete="email"
                                    required
                                >
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">
                                    System Role
                                    <span class="text-danger">*</span>
                                </label>

                                <select
                                    name="role_id"
                                    class="form-select"
                                    required
                                >
                                    <option value="">
                                        Select a role
                                    </option>

                                    <?php foreach ($roles as $role): ?>
                                        <option value="<?= (int)$role['role_id']; ?>">
                                            <?= clinicUserEscape(
                                                ucwords($role['role_name'])
                                            ); ?>
                                        </option>
                                    <?php endforeach; ?>

                                </select>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">
                                    Initial Password
                                    <span class="text-danger">*</span>
                                </label>

                                <input
                                    type="password"
                                    name="password"
                                    class="form-control"
                                    placeholder="Create an initial password"
                                    minlength="8"
                                    maxlength="72"
                                    autocomplete="new-password"
                                    required
                                >

                                <div class="password-hint">
                                    Use at least 8 characters.
                                    The password will be securely hashed before storage.
                                </div>
                            </div>

                        </div>

                        <div class="d-flex justify-content-end mt-4">

                            <button
                                type="submit"
                                class="btn btn-clinicq"
                            >
                                <i class="bi bi-person-plus"></i>
                                Create Account
                            </button>

                        </div>

                    </form>

                <?php endif; ?>

            </div>

            <!-- REGISTERED USERS -->

            <div class="content-card">

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

                    <div>
                        <h5 class="section-title">
                            <i class="bi bi-people me-2"></i>
                            Registered Users
                        </h5>

                        <p class="section-description mb-0">
                            View and manage existing system accounts.
                        </p>
                    </div>

                    <!-- SEARCH -->

                    <form
                        method="GET"
                        action=""
                        class="search-form"
                    >

                        <input
                            type="text"
                            name="search"
                            class="form-control"
                            placeholder="Search users or roles..."
                            value="<?= clinicUserEscape($search); ?>"
                        >

                        <button
                            type="submit"
                            class="btn btn-clinicq"
                        >
                            <i class="bi bi-search"></i>
                            Search
                        </button>

                        <?php if ($search !== ''): ?>
                            <a
                                href="users.php"
                                class="btn-soft"
                            >
                                <i class="bi bi-x-circle"></i>
                                Clear
                            </a>
                        <?php endif; ?>

                    </form>

                </div>

                <div class="results-count mb-3">
                    Showing
                    <strong><?= count($users); ?></strong>
                    user account(s)
                    <?php if ($search !== ''): ?>
                        for
                        <strong>"<?= clinicUserEscape($search); ?>"</strong>
                    <?php endif; ?>
                </div>

                <?php if (empty($users)): ?>

                    <div class="empty-state">
                        <i class="bi bi-people"></i>

                        <strong>No user accounts found</strong>

                        <p class="mb-0">
                            Create a new account or try another search.
                        </p>
                    </div>

                <?php else: ?>

                    <div class="table-responsive">

                        <table class="table">

                            <thead>
                                <tr>
                                    <th>User</th>
                                    <th>Username</th>
                                    <th>Email Address</th>
                                    <th>Role</th>
                                    <th>Status</th>
                                    <th>Last Login</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php foreach ($users as $account): ?>

                                    <?php
                                    $isCurrentUser =
                                        (int)$account['user_id'] ===
                                        (int)$user['user_id'];

                                    $isActive = clinicUserIsActive(
                                        $account['is_active']
                                    );

                                    $initials = clinicUserInitials(
                                        $account['full_name']
                                    );
                                    ?>

                                    <tr>

                                        <!-- USER -->

                                        <td>
                                            <div class="user-name">

                                                <span class="user-avatar">
                                                    <?= clinicUserEscape($initials); ?>
                                                </span>

                                                <div>
                                                    <strong>
                                                        <?= clinicUserEscape(
                                                            $account['full_name']
                                                        ); ?>
                                                    </strong>

                                                    <?php if ($isCurrentUser): ?>
                                                        <div class="text-muted">
                                                            Your account
                                                        </div>
                                                    <?php endif; ?>
                                                </div>

                                            </div>
                                        </td>

                                        <!-- USERNAME -->

                                        <td>
                                            <?= clinicUserEscape(
                                                $account['username']
                                            ); ?>
                                        </td>

                                        <!-- EMAIL -->

                                        <td>
                                            <?= clinicUserEscape(
                                                $account['email']
                                            ); ?>
                                        </td>

                                        <!-- ROLE -->

                                        <td>
                                            <span class="role-badge">
                                                <?= clinicUserEscape(
                                                    ucwords($account['role_name'])
                                                ); ?>
                                            </span>
                                        </td>

                                        <!-- STATUS -->

                                        <td>
                                            <span class="status <?= clinicUserStatusClass(
                                                $account['is_active']
                                            ); ?>">
                                                <?= $isActive ? 'Active' : 'Inactive'; ?>
                                            </span>
                                        </td>

                                        <!-- LAST LOGIN -->

                                        <td>
                                            <?php if ($account['last_login']): ?>

                                                <?= clinicUserEscape(
                                                    date(
                                                        'M d, Y h:i A',
                                                        strtotime($account['last_login'])
                                                    )
                                                ); ?>

                                            <?php else: ?>

                                                <span class="text-muted">
                                                    Never logged in
                                                </span>

                                            <?php endif; ?>
                                        </td>

                                        <!-- ACTION -->

                                        <td>

                                            <?php if ($isCurrentUser): ?>

                                                <span class="text-muted small">
                                                    Current account
                                                </span>

                                            <?php else: ?>

                                                <form
                                                    method="POST"
                                                    action=""
                                                    onsubmit="return confirm('Are you sure you want to <?= $isActive ? 'deactivate' : 'activate'; ?> this account?');"
                                                >

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= clinicUserEscape(csrfToken()); ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="action"
                                                        value="toggle_status"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="user_id"
                                                        value="<?= (int)$account['user_id']; ?>"
                                                    >

                                                    <?php if ($isActive): ?>

                                                        <button
                                                            type="submit"
                                                            class="btn btn-sm btn-outline-danger"
                                                        >
                                                            <i class="bi bi-person-x me-1"></i>
                                                            Deactivate
                                                        </button>

                                                    <?php else: ?>

                                                        <button
                                                            type="submit"
                                                            class="btn btn-sm btn-outline-success"
                                                        >
                                                            <i class="bi bi-person-check me-1"></i>
                                                            Activate
                                                        </button>

                                                    <?php endif; ?>

                                                </form>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php endif; ?>

            </div>

        </div>

    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
