<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

$check = $pdo->prepare("
    SELECT COUNT(*)
    FROM users u
    JOIN roles r ON r.role_id = u.role_id
    WHERE r.role_name = 'admin'
");

$check->execute();
$adminExists = (int)$check->fetchColumn() > 0;

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$adminExists) {
    verifyCsrf();

    $name = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($name === '' || $username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please provide valid account information.';
    } elseif (strlen($username) > 80 || strlen($name) > 150) {
        $error = 'Some account details exceed the allowed length.';
    } elseif (strlen($password) < 12) {
        $error = 'Password must contain at least 12 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        try {
            $role = $pdo->prepare("
                SELECT role_id FROM roles WHERE role_name = 'admin'
            ");
            $role->execute();
            $roleId = $role->fetchColumn();

            if (!$roleId) {
                throw new RuntimeException('Admin role is missing.');
            }

            $stmt = $pdo->prepare("
                INSERT INTO users (
                    role_id, full_name, username,
                    email, password_hash
                )
                VALUES (?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $roleId,
                $name,
                $username,
                $email,
                password_hash($password, PASSWORD_DEFAULT)
            ]);

            $adminExists = true;
            $message = 'Administrator account created successfully. You may now log in.';

        } catch (PDOException $ex) {
            $error = 'Unable to create account. Username or email may already exist.';
        } catch (RuntimeException $ex) {
            $error = $ex->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ClinicQ | Administrator Setup</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body class="bg-light">
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-6 col-lg-5">
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-body p-4">
                    <h3 class="fw-bold text-success mb-1">ClinicQ</h3>
                    <p class="text-secondary mb-4">Administrator account setup</p>

                    <?php if ($message): ?>
                        <div class="alert alert-success">
                            <?= e($message) ?>
                            <a href="login.php" class="d-block mt-2">Go to login</a>
                        </div>
                    <?php elseif ($adminExists): ?>
                        <div class="alert alert-info">
                            An administrator account already exists.
                        </div>
                        <a href="login.php" class="btn btn-success w-100">Go to login</a>
                    <?php else: ?>

                        <?php if ($error): ?>
                            <div class="alert alert-danger"><?= e($error) ?></div>
                        <?php endif; ?>

                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">

                            <div class="mb-3">
                                <label class="form-label">Full Name</label>
                                <input type="text" name="full_name" class="form-control" required maxlength="150">
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Username</label>
                                <input type="text" name="username" class="form-control" required maxlength="80">
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Email</label>
                                <input type="email" name="email" class="form-control" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Password</label>
                                <input type="password" name="password" class="form-control" required minlength="12">
                            </div>

                            <div class="mb-4">
                                <label class="form-label">Confirm Password</label>
                                <input type="password" name="confirm_password" class="form-control" required>
                            </div>

                            <button class="btn btn-success w-100 py-2">
                                Create Administrator
                            </button>
                        </form>

                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
