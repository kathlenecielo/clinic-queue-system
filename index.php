<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (!empty($_SESSION['user_id'])) {
    requireLogin();

    $user = currentUser();

    header('Location: ' . clinicq_role_destination($user['role_name']));
    exit;
}

header('Location: login.php');
exit;
