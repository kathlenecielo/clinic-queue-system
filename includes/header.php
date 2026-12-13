<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CLINICQ ACCESSIBLE HEADER
|--------------------------------------------------------------------------
*/

$pageTitle = $pageTitle ?? 'Dashboard';

// Retrieve authenticated user information.
$user = currentUser();

$userName = $user['full_name'] ?? 'User';
$userRole = $user['role_name'] ?? 'Staff';

// Generate user initials.
$userInitials = clinicq_initials($userName);

// Set application timezone.
$today = (new DateTimeImmutable(
    'now',
    new DateTimeZone('Asia/Manila')
))->format('F d, Y');
?>

<header class="topbar">

    <!-- PAGE INFORMATION -->

    <div class="topbar-left">

        <div class="topbar-heading">

            <h1><?= e($pageTitle) ?></h1>

            <p>Welcome to ClinicQ Management System</p>

        </div>

    </div>

    <!-- DATE AND USER INFORMATION -->

    <div class="topbar-right">

        <div class="topbar-date">

            <i class="bi bi-calendar3" aria-hidden="true"></i>

            <span><?= e($today) ?></span>

        </div>

        <div class="topbar-user">

            <div class="topbar-avatar" aria-hidden="true">
                <?= e($userInitials) ?>
            </div>

            <div class="topbar-user-info">

                <strong><?= e($userName) ?></strong>

                <small>
                    <?= e(ucwords(str_replace('_', ' ', (string) $userRole))) ?>
                </small>

            </div>

        </div>

    </div>

</header>

<style>

/* =========================================
   CLINICQ ACCESSIBLE TOPBAR
========================================= */

.topbar {
    width: 100%;
    min-height: 90px;

    display: flex;
    align-items: center;
    justify-content: space-between;

    gap: 24px;

    padding: 16px 32px;

    background: #ffffff;

    border-bottom: 1px solid #dce4ec;

    box-sizing: border-box;
}

/* =========================================
   LEFT SECTION
========================================= */

.topbar-left {
    flex: 1;
    min-width: 0;
}

.topbar-heading h1 {
    margin: 0;

    color: #263b50;

    font-size: 24px;
    font-weight: 750;
    line-height: 1.3;

    overflow-wrap: anywhere;
}

.topbar-heading p {
    margin: 6px 0 0;

    color: #526477;

    font-size: 15px;
    line-height: 1.5;
}

/* =========================================
   RIGHT SECTION
========================================= */

.topbar-right {
    display: flex;
    align-items: center;

    gap: 25px;

    flex-shrink: 0;
}

/* =========================================
   DATE
========================================= */

.topbar-date {
    display: flex;
    align-items: center;

    gap: 10px;

    color: #40556a;

    font-size: 15px;
    font-weight: 600;

    white-space: nowrap;
}

.topbar-date i {
    color: #526b82;
    font-size: 19px;
}

/* =========================================
   USER PROFILE
========================================= */

.topbar-user {
    display: flex;
    align-items: center;

    gap: 12px;

    min-width: 0;

    padding-left: 20px;

    border-left: 1px solid #dce4ec;
}

.topbar-avatar {
    width: 48px;
    height: 48px;

    flex-shrink: 0;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 50%;

    background: #eaf1f7;
    color: #263b50;

    font-size: 17px;
    font-weight: 750;
}

.topbar-user-info {
    display: flex;
    flex-direction: column;

    gap: 5px;

    min-width: 0;
}

.topbar-user-info strong {
    color: #263b50;

    font-size: 15px;
    font-weight: 700;

    line-height: 1.4;

    overflow-wrap: anywhere;
}

.topbar-user-info small {
    color: #526477;

    font-size: 13px;
    font-weight: 500;

    line-height: 1.4;

    text-transform: capitalize;
}

/* =========================================
   RESPONSIVE DESIGN
========================================= */

@media (max-width: 900px) {

    .topbar {
        padding: 15px 22px;
        gap: 16px;
    }

    .topbar-right {
        gap: 16px;
    }

    .topbar-date {
        font-size: 14px;
    }

    .topbar-user {
        padding-left: 14px;
    }
}

@media (max-width: 600px) {

    .topbar {
        min-height: 80px;

        align-items: flex-start;

        padding: 15px 17px;

        gap: 12px;
    }

    .topbar-heading h1 {
        font-size: 20px;
    }

    .topbar-heading p {
        font-size: 13px;
    }

    .topbar-right {
        gap: 0;
    }

    .topbar-date {
        display: none;
    }

    .topbar-user {
        padding-left: 0;
        border-left: none;
    }

    .topbar-avatar {
        width: 43px;
        height: 43px;

        font-size: 16px;
    }

    .topbar-user-info strong {
        max-width: 115px;
        font-size: 13px;
    }

    .topbar-user-info small {
        font-size: 12px;
    }
}

@media (max-width: 380px) {

    .topbar {
        padding: 13px 12px;
    }

    .topbar-heading h1 {
        font-size: 18px;
    }

    .topbar-heading p {
        font-size: 12px;
    }

    .topbar-avatar {
        width: 38px;
        height: 38px;
    }

    .topbar-user-info strong {
        max-width: 90px;
        font-size: 12px;
    }
}

/* =========================================
   REDUCED MOTION
========================================= */

@media (prefers-reduced-motion: reduce) {

    .topbar *,
    .topbar *::before,
    .topbar *::after {
        transition: none !important;
        animation: none !important;
    }

}

</style>
