<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

/*
|--------------------------------------------------------------------------
| REDIRECT AUTHENTICATED USERS
|--------------------------------------------------------------------------
*/

if (!empty($_SESSION['user_id'])) {
    requireLogin();

    $user = currentUser();

    header(
        'Location: ' . clinicq_role_destination($user['role_name'])
    );
    exit;
}

$error = '';

/*
|--------------------------------------------------------------------------
| LOGIN PROCESS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verifyCsrf();

    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';

    if (!is_string($username) || !is_string($password)) {

        $error = 'Invalid username or password.';

    } else {

        $username = trim($username);

        if ($username === '' || $password === '') {

            $error = 'Please enter your username and password.';

        } else {

            try {

                /*
                |--------------------------------------------------------------------------
                | RETRIEVE USER THROUGH DATABASE FUNCTION
                |--------------------------------------------------------------------------
                */

                $stmt = $pdo->prepare("
                    SELECT *
                    FROM public.fn_get_user_for_login(:username)
                ");

                $stmt->execute([
                    'username' => $username
                ]);

                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                /*
                |--------------------------------------------------------------------------
                | VALIDATE ACCOUNT STATUS
                |--------------------------------------------------------------------------
                */

                $activeValue = $user['is_active'] ?? false;

                $activeNormalized = is_string($activeValue)
                    ? strtolower(trim($activeValue))
                    : $activeValue;

                $isActive = in_array(
                    $activeNormalized,
                    [true, 1, '1', 't', 'true', 'yes'],
                    true
                );

                /*
                |--------------------------------------------------------------------------
                | VERIFY PASSWORD
                |--------------------------------------------------------------------------
                */

                $passwordVerified = false;

                if (
                    $user &&
                    isset($user['password_hash']) &&
                    is_string($user['password_hash'])
                ) {
                    $passwordVerified = password_verify(
                        $password,
                        $user['password_hash']
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | TEMPORARY LOGIN DIAGNOSTICS
                |--------------------------------------------------------------------------
                */

                if (!$user || !$isActive || !$passwordVerified) {

                    try {

                        $connectionInfo = $pdo->query("
                            SELECT
                                current_database() AS db_name,
                                current_user AS db_user,
                                inet_server_addr()::text AS server_address,
                                inet_server_port() AS server_port
                        ")->fetch(PDO::FETCH_ASSOC);

                    } catch (PDOException $diagnosticError) {

                        $connectionInfo = [
                            'diagnostic_query' => 'failed'
                        ];
                    }

                    error_log(
                        'CLINICQ LOGIN DEBUG: ' .
                        json_encode([
                            'database' => $connectionInfo['db_name'] ?? null,
                            'database_user' => $connectionInfo['db_user'] ?? null,
                            'server_address' => $connectionInfo['server_address'] ?? null,
                            'server_port' => $connectionInfo['server_port'] ?? null,
                            'user_found' => (bool) $user,
                            'username_returned' => $user['username'] ?? null,
                            'is_active_raw' => $activeValue,
                            'is_active_type' => gettype($activeValue),
                            'is_active_accepted' => $isActive,
                            'password_verified' => $passwordVerified
                        ], JSON_UNESCAPED_SLASHES)
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | VERIFY CREDENTIALS
                |--------------------------------------------------------------------------
                */

                if ($user && $isActive && $passwordVerified) {

                    $destination = clinicq_role_destination(
                        $user['role_name']
                    );

                    if ($destination === 'login.php') {

                        $error = 'Your account has an unrecognized role. Please contact the administrator.';

                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | REGENERATE SESSION ID
                        |--------------------------------------------------------------------------
                        */

                        session_regenerate_id(true);

                        /*
                        |--------------------------------------------------------------------------
                        | STORE AUTHENTICATED USER INFORMATION
                        |--------------------------------------------------------------------------
                        */

                        $_SESSION['user_id'] = $user['user_id'];
                        $_SESSION['full_name'] = $user['full_name'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['role_name'] = $user['role_name'];

                        /*
                        |--------------------------------------------------------------------------
                        | GENERATE NEW CSRF TOKEN
                        |--------------------------------------------------------------------------
                        */

                        $_SESSION['csrf_token'] = bin2hex(
                            random_bytes(32)
                        );

                        /*
                        |--------------------------------------------------------------------------
                        | UPDATE LAST LOGIN
                        |--------------------------------------------------------------------------
                        */

                        try {

                            $update = $pdo->prepare("
                                SELECT public.fn_update_last_login(
                                    CAST(:user_id AS integer)
                                )
                            ");

                            $update->execute([
                                'user_id' => $user['user_id']
                            ]);

                        } catch (PDOException $e) {

                            error_log(
                                'ClinicQ last login update error: ' .
                                $e->getMessage()
                            );
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | RECORD LOGIN ACTIVITY
                        |--------------------------------------------------------------------------
                        */

                        try {

                            $log = $pdo->prepare("
                                SELECT public.fn_log_user_activity(
                                    CAST(:user_id AS integer),
                                    CAST(:action AS varchar),
                                    CAST(:table_name AS varchar),
                                    CAST(:record_id AS integer),
                                    CAST(:description AS text),
                                    CAST(:ip_address AS varchar)
                                )
                            ");

                            $log->execute([
                                'user_id' => $user['user_id'],
                                'action' => 'LOGIN',
                                'table_name' => null,
                                'record_id' => null,
                                'description' => 'User logged in',
                                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
                            ]);

                        } catch (PDOException $e) {

                            error_log(
                                'ClinicQ login audit error: ' .
                                $e->getMessage()
                            );
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | REDIRECT ACCORDING TO ROLE
                        |--------------------------------------------------------------------------
                        */

                        header('Location: ' . $destination);
                        exit;
                    }

                } else {

                    $error = 'Invalid username or password.';

                }

            } catch (PDOException $e) {

                error_log(
                    'ClinicQ login database error: ' .
                    $e->getMessage()
                );

                $error = 'Unable to process your login right now. Please try again later.';
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>ClinicQ | Secure Login</title>

    <!-- Bootstrap -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <!-- Bootstrap Icons -->
    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    >

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <style>

        :root {
            --espresso: #393329;
            --espresso-dark: #29241e;
            --taupe: #927653;
            --taupe-dark: #70583c;
            --beige: #e9ddc9;
            --beige-light: #f1e8da;
            --ivory: #f7f4ee;
            --cream: #fffefa;
            --text: #393329;
            --muted: #938879;
            --border: #e9e1d5;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            font-family: 'DM Sans', sans-serif;
            background: var(--ivory);
            color: var(--text);
        }

        .login-layout {
            min-height: 100vh;
            display: grid;
            grid-template-columns: 1.08fr .92fr;
        }

        /* BRANDING PANEL */

        .visual-panel {
            position: relative;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 48px 7%;
            color: var(--cream);

            background:
                radial-gradient(
                    circle at 80% 15%,
                    rgba(201,177,142,.17),
                    transparent 30%
                ),
                linear-gradient(
                    145deg,
                    #514536 0%,
                    #393329 55%,
                    #29241e 100%
                );
        }

        .visual-panel::before,
        .visual-panel::after {
            content: "";
            position: absolute;
            border: 1px solid rgba(255,255,255,.09);
            border-radius: 50%;
            pointer-events: none;
        }

        .visual-panel::before {
            width: 530px;
            height: 530px;
            right: -210px;
            top: 12%;
        }

        .visual-panel::after {
            width: 390px;
            height: 390px;
            right: -140px;
            top: 22%;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 13px;
            position: relative;
            z-index: 2;
        }

        .brand-mark {
            width: 46px;
            height: 46px;
            display: grid;
            place-items: center;
            background: var(--beige);
            color: var(--taupe-dark);
            border-radius: 14px;
            font-size: 23px;
        }

        .brand-name {
            font-family: 'Manrope', sans-serif;
            font-size: 23px;
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .brand-subtitle {
            color: #d5c7b3;
            font-size: 11px;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .visual-content {
            max-width: 580px;
            position: relative;
            z-index: 2;
            margin: 55px 0;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            background: rgba(255,255,255,.09);
            border: 1px solid rgba(255,255,255,.13);
            border-radius: 30px;
            padding: 9px 15px;
            font-size: 12px;
            color: #e9ddc9;
            margin-bottom: 25px;
        }

        .eyebrow i {
            color: #d6b98f;
        }

        .visual-content h1 {
            font-family: 'Manrope', sans-serif;
            font-size: clamp(36px, 4.3vw, 58px);
            line-height: 1.16;
            font-weight: 800;
            letter-spacing: -2.5px;
            margin-bottom: 23px;
        }

        .visual-content h1 span {
            color: #d9c09b;
        }

        .visual-content p {
            max-width: 460px;
            color: #d2c8b9;
            line-height: 1.9;
            font-size: 15px;
        }

        .feature-list {
            display: grid;
            gap: 17px;
            margin-top: 36px;
        }

        .feature {
            display: flex;
            align-items: center;
            gap: 13px;
            color: #eee7dc;
            font-size: 13px;
        }

        .feature-icon {
            width: 35px;
            height: 35px;
            display: grid;
            place-items: center;
            border-radius: 11px;
            background: rgba(255,255,255,.10);
            color: #e5cda8;
        }

        .visual-footer {
            position: relative;
            z-index: 2;
            color: #b9aa96;
            font-size: 11px;
            letter-spacing: .3px;
        }

        /* LOGIN PANEL */

        .form-panel {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 55px 9%;
            background: var(--ivory);
        }

        .login-container {
            width: 100%;
            max-width: 420px;
        }

        .mobile-brand {
            display: none;
        }

        .welcome-label {
            color: var(--taupe);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 13px;
        }

        .login-heading {
            font-family: 'Manrope', sans-serif;
            font-size: 33px;
            font-weight: 800;
            letter-spacing: -1.2px;
            color: var(--espresso);
            margin-bottom: 10px;
        }

        .login-description {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.7;
            margin-bottom: 35px;
        }

        .form-label {
            color: #514536;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 9px;
        }

        .input-group-custom {
            position: relative;
            margin-bottom: 23px;
        }

        .input-icon {
            position: absolute;
            top: 50%;
            left: 17px;
            transform: translateY(-50%);
            color: #a2937f;
            font-size: 17px;
            z-index: 5;
        }

        .form-control {
            height: 55px;
            padding: 12px 48px;
            background: var(--cream);
            border: 1px solid var(--border);
            border-radius: 11px !important;
            font-size: 13px;
            color: var(--espresso);
            box-shadow: 0 2px 5px rgba(68,54,35,.02);
            transition: .2s ease;
        }

        .form-control::placeholder {
            color: #b4a999;
        }

        .form-control:focus {
            border-color: #b49a76;
            box-shadow: 0 0 0 4px rgba(146,118,83,.12);
            background: var(--cream);
        }

        .password-toggle {
            position: absolute;
            top: 50%;
            right: 15px;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            color: #968875;
            cursor: pointer;
            z-index: 6;
            font-size: 17px;
        }

        .password-toggle:hover {
            color: var(--taupe-dark);
        }

        .btn-login {
            height: 55px;
            border: none;
            border-radius: 11px;
            width: 100%;
            color: var(--cream);
            background: linear-gradient(110deg, #514536, #927653);
            font-size: 14px;
            font-weight: 700;
            letter-spacing: .3px;
            box-shadow: 0 9px 20px rgba(68,54,35,.15);
            transition: .25s ease;
        }

        .btn-login:hover {
            color: var(--cream);
            transform: translateY(-2px);
            background: linear-gradient(110deg, #393329, #806647);
            box-shadow: 0 12px 24px rgba(68,54,35,.21);
        }

        .btn-login i {
            margin-left: 8px;
        }

        .security-note {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-top: 25px;
            color: #9b907f;
            font-size: 11px;
        }

        .security-note i {
            color: #78876c;
        }

        .location-label {
            text-align: center;
            margin-top: 38px;
            padding-top: 22px;
            border-top: 1px solid var(--border);
            color: #a39786;
            font-size: 11px;
            line-height: 1.8;
        }

        .alert {
            border-radius: 11px;
            font-size: 13px;
            margin-bottom: 23px;
        }

        .alert-danger {
            background: #f7e8e4;
            border-color: #ead0ca;
            color: #984b42;
        }

        /* RESPONSIVE */

        @media (max-width: 900px) {

            .login-layout {
                grid-template-columns: 1fr;
            }

            .visual-panel {
                display: none;
            }

            .form-panel {
                min-height: 100vh;
                padding: 35px 25px;
            }

            .mobile-brand {
                display: flex;
                justify-content: center;
                align-items: center;
                gap: 11px;
                margin-bottom: 48px;
                color: var(--espresso);
            }

            .mobile-brand .brand-mark {
                background: var(--espresso);
                color: var(--beige);
            }

            .mobile-brand .brand-name {
                font-size: 24px;
            }

            .login-container {
                max-width: 440px;
            }
        }

        @media (max-width: 480px) {

            .login-heading {
                font-size: 29px;
            }

            .form-panel {
                padding: 28px 22px;
            }

            .mobile-brand {
                margin-bottom: 40px;
            }
        }

    </style>

</head>

<body>

<div class="login-layout">

    <!-- LEFT BRANDING PANEL -->

    <section class="visual-panel">

        <div class="brand">

            <div class="brand-mark">
                <i class="bi bi-heart-pulse-fill"></i>
            </div>

            <div>
                <div class="brand-name">ClinicQ</div>
                <div class="brand-subtitle">
                    Healthcare Management
                </div>
            </div>

        </div>

        <div class="visual-content">

            <div class="eyebrow">
                <i class="bi bi-shield-check"></i>
                SMARTER PATIENT CARE
            </div>

            <h1>
                Better Care.<br>
                <span>Organized.</span><br>
                Every Patient.
            </h1>

            <p>
                A centralized patient triage and queue management
                platform designed to help healthcare personnel
                organize patient flow and prioritize timely care.
            </p>

            <div class="feature-list">

                <div class="feature">
                    <div class="feature-icon">
                        <i class="bi bi-people-fill"></i>
                    </div>
                    Efficient Patient Management
                </div>

                <div class="feature">
                    <div class="feature-icon">
                        <i class="bi bi-activity"></i>
                    </div>
                    Organized Triage Prioritization
                </div>

                <div class="feature">
                    <div class="feature-icon">
                        <i class="bi bi-clock-history"></i>
                    </div>
                    Streamlined Patient Queues
                </div>

            </div>

        </div>

        <div class="visual-footer">
            © <?= date('Y') ?> ClinicQ · Santo Tomas, Batangas
        </div>

    </section>

    <!-- LOGIN PANEL -->

    <main class="form-panel">

        <div class="login-container">

            <div class="mobile-brand">

                <div class="brand-mark">
                    <i class="bi bi-heart-pulse-fill"></i>
                </div>

                <div class="brand-name">
                    ClinicQ
                </div>

            </div>

            <div class="welcome-label">
                WELCOME BACK
            </div>

            <h2 class="login-heading">
                Sign in to your account
            </h2>

            <p class="login-description">
                Enter your credentials to access your ClinicQ
                workspace.
            </p>

            <?php if ($error !== ''): ?>

                <div
                    class="alert alert-danger d-flex align-items-center gap-2"
                    role="alert"
                >
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <?= e($error) ?>
                </div>

            <?php endif; ?>

            <form method="POST" autocomplete="on">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrfToken()) ?>"
                >

                <!-- USERNAME -->

                <div class="mb-3">

                    <label
                        for="username"
                        class="form-label"
                    >
                        Username
                    </label>

                    <div class="input-group-custom">

                        <i class="bi bi-person input-icon"></i>

                        <input
                            type="text"
                            id="username"
                            name="username"
                            class="form-control"
                            placeholder="Enter your username"
                            autocomplete="username"
                            value="<?= e(
                                is_string($_POST['username'] ?? null)
                                    ? $_POST['username']
                                    : ''
                            ) ?>"
                            required
                            autofocus
                        >

                    </div>

                </div>

                <!-- PASSWORD -->

                <div class="mb-3">

                    <label
                        for="password"
                        class="form-label"
                    >
                        Password
                    </label>

                    <div class="input-group-custom">

                        <i class="bi bi-lock input-icon"></i>

                        <input
                            type="password"
                            id="password"
                            name="password"
                            class="form-control"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="password-toggle"
                            id="togglePassword"
                            aria-label="Show password"
                        >
                            <i
                                class="bi bi-eye"
                                id="passwordIcon"
                            ></i>
                        </button>

                    </div>

                </div>

                <!-- SIGN IN BUTTON -->

                <button
                    type="submit"
                    class="btn btn-login"
                >
                    Sign In
                    <i class="bi bi-arrow-right"></i>
                </button>

            </form>

            <div class="security-note">
                <i class="bi bi-shield-lock-fill"></i>
                Secure access for authorized clinic personnel
            </div>

            <div class="location-label">
                ClinicQ · Dynamic Queue & Patient Triage Management
                <br>
                Santo Tomas, Batangas
            </div>

        </div>

    </main>

</div>

<script>

    const togglePassword = document.getElementById('togglePassword');
    const passwordInput = document.getElementById('password');
    const passwordIcon = document.getElementById('passwordIcon');

    togglePassword.addEventListener('click', function () {

        const isPassword = passwordInput.type === 'password';

        passwordInput.type = isPassword ? 'text' : 'password';

        passwordIcon.classList.toggle('bi-eye', !isPassword);
        passwordIcon.classList.toggle('bi-eye-slash', isPassword);

        togglePassword.setAttribute(
            'aria-label',
            isPassword ? 'Hide password' : 'Show password'
        );

    });

</script>

</body>
</html>
