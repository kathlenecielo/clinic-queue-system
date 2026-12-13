<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CLINICQ ROLE-BASED SIDEBAR
|--------------------------------------------------------------------------
*/

$currentPage = basename($_SERVER['PHP_SELF'] ?? '');

$currentRole = strtolower(
    trim((string) ($_SESSION['role_name'] ?? ''))
);

$menuGroups = [
    [
        'title' => 'MAIN MENU',
        'items' => [
            [
                'label' => 'Dashboard',
                'icon' => 'bi-grid-1x2-fill',
                'url' => '/admin/dashboard.php',
                'pages' => ['dashboard.php'],
                'permission' => 'dashboard'
            ],
            [
                'label' => 'Register Patient',
                'icon' => 'bi-person-plus-fill',
                'url' => '/receptionist/register-patient.php',
                'pages' => ['register-patient.php'],
                'permission' => 'register_patient'
            ],
            [
                'label' => 'Queue Management',
                'icon' => 'bi-list-ol',
                'url' => '/receptionist/queue.php',
                'pages' => ['queue.php'],
                'permission' => 'queue_management'
            ],
            [
                'label' => 'Patient Triage',
                'icon' => 'bi-clipboard2-pulse-fill',
                'url' => '/nurse/triage.php',
                'pages' => ['triage.php'],
                'permission' => 'patient_triage'
            ],
            [
                'label' => 'Consultations',
                'icon' => 'bi-hospital',
                'url' => '/doctor/consultation.php',
                'pages' => ['consultation.php'],
                'permission' => 'consultations'
            ],
        ],
    ],
    [
        'title' => 'MANAGEMENT',
        'items' => [
            [
                'label' => 'Patient Records',
                'icon' => 'bi-people-fill',
                'url' => '/admin/patients.php',
                'pages' => ['patients.php'],
                'permission' => 'patient_records'
            ],
            [
                'label' => 'User Accounts',
                'icon' => 'bi-person-gear',
                'url' => '/admin/users.php',
                'pages' => ['users.php'],
                'permission' => 'user_accounts'
            ],
            [
                'label' => 'Reports & Analytics',
                'icon' => 'bi-file-earmark-bar-graph-fill',
                'url' => '/admin/reports.php',
                'pages' => ['reports.php'],
                'permission' => 'reports'
            ],
            [
                'label' => 'Queue Display',
                'icon' => 'bi-display',
                'url' => '/display/queue-display.php',
                'pages' => ['queue-display.php'],
                'permission' => 'queue_display'
            ],
        ],
    ],
];

/*
|--------------------------------------------------------------------------
| FILTER MENU ITEMS BY ROLE
|--------------------------------------------------------------------------
*/

$visibleMenuGroups = [];

foreach ($menuGroups as $group) {
    $visibleItems = [];

    foreach ($group['items'] as $item) {
        if (clinicq_has_permission($item['permission'])) {
            $visibleItems[] = $item;
        }
    }

    if (!empty($visibleItems)) {
        $group['items'] = $visibleItems;
        $visibleMenuGroups[] = $group;
    }
}

/*
|--------------------------------------------------------------------------
| USER PROFILE INFORMATION
|--------------------------------------------------------------------------
*/

$userFullName = $_SESSION['full_name'] ?? 'User';
$userRole = $_SESSION['role_name'] ?? '';

$firstInitial = mb_strtoupper(
    mb_substr(trim((string) $userFullName), 0, 1)
);

if ($firstInitial === '') {
    $firstInitial = 'U';
}
?>

<style>
/* =========================================
   CLINICQ ACCESSIBLE SIDEBAR
========================================= */

.sidebar {
    flex: 0 0 270px;
    width: 270px;
    min-width: 270px;
    max-width: 270px;

    height: 100vh;
    min-height: 100vh;

    position: sticky;
    top: 0;
    align-self: flex-start;

    display: flex;
    flex-direction: column;

    padding: 25px 16px 20px;

    background: #263b50;
    color: #ffffff;

    z-index: 1000;

    overflow-y: auto;
    overflow-x: hidden;

    box-sizing: border-box;

    scrollbar-width: thin;
    scrollbar-color: #8296a9 transparent;
}

.sidebar * {
    box-sizing: border-box;
}

/* BRAND */

.sidebar-brand {
    display: flex;
    align-items: center;
    gap: 13px;

    padding: 5px 9px 25px;

    border-bottom: 1px solid rgba(255,255,255,.18);
}

.brand-icon {
    width: 48px;
    height: 48px;
    min-width: 48px;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 12px;

    background: #f0f5fa;
    color: #263b50;

    font-size: 24px;
}

.sidebar-brand h5 {
    margin: 0;

    color: #ffffff;

    font-size: 22px;
    font-weight: 750;
    letter-spacing: -.4px;
}

.sidebar-brand small {
    display: block;
    margin-top: 5px;

    color: #d1dce6;

    font-size: 12px;
    line-height: 1.4;
}

/* SECTION LABELS */

.sidebar-section {
    margin: 27px 10px 12px;

    color: #d1dce6;

    font-size: 12px;
    font-weight: 700;
    letter-spacing: 1px;
}

/* NAVIGATION */

.sidebar-nav {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.sidebar-nav a {
    min-height: 52px;

    display: flex;
    align-items: center;
    gap: 14px;

    padding: 12px 13px;

    border: 2px solid transparent;
    border-radius: 9px;

    color: #edf2f7;
    text-decoration: none;

    font-size: 16px;
    font-weight: 500;
    line-height: 1.35;

    transition:
        background .18s ease,
        color .18s ease,
        border-color .18s ease;
}

.sidebar-nav a i {
    width: 23px;
    min-width: 23px;

    text-align: center;

    font-size: 20px;
    color: #d1dce6;
}

.sidebar-nav a span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* HOVER */

.sidebar-nav a:hover {
    background: rgba(255,255,255,.13);
    color: #ffffff;
}

.sidebar-nav a:hover i {
    color: #ffffff;
}

/* ACTIVE PAGE */

.sidebar-nav a.active {
    background: #f0f5fa;
    color: #263b50;

    border-color: #f0f5fa;

    font-weight: 700;
}

.sidebar-nav a.active i {
    color: #263b50;
}

/* KEYBOARD FOCUS */

.sidebar-nav a:focus-visible,
.logout-button:focus-visible {
    outline: 3px solid #ffd166;
    outline-offset: 3px;
}

/* USER SECTION */

.sidebar-bottom {
    margin-top: auto;
    padding-top: 20px;

    border-top: 1px solid rgba(255,255,255,.18);
}

.sidebar-user {
    display: flex;
    align-items: center;
    gap: 12px;

    min-width: 0;
    padding: 10px 5px 17px;
}

.profile-avatar {
    width: 46px;
    height: 46px;
    min-width: 46px;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 50%;

    background: #f0f5fa;
    color: #263b50;

    font-size: 18px;
    font-weight: 700;
}

.user-details {
    min-width: 0;

    display: flex;
    flex-direction: column;
    gap: 5px;
}

.user-details strong {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;

    color: #ffffff;

    font-size: 15px;
    font-weight: 650;
}

.user-details small {
    color: #d1dce6;

    font-size: 13px;
    text-transform: capitalize;
}

/* LOGOUT */

.sidebar-bottom form {
    margin: 0;
}

.logout-button {
    width: 100%;
    min-height: 50px;

    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;

    padding: 12px;

    border: 1px solid rgba(255,255,255,.3);
    border-radius: 9px;

    background: rgba(255,255,255,.08);
    color: #ffffff;

    font-family: inherit;
    font-size: 15px;
    font-weight: 650;

    cursor: pointer;

    transition:
        background .18s ease,
        color .18s ease;
}

.logout-button i {
    font-size: 19px;
}

.logout-button:hover {
    background: #f0f5fa;
    color: #263b50;
}

/* SCROLLBAR */

.sidebar::-webkit-scrollbar {
    width: 6px;
}

.sidebar::-webkit-scrollbar-thumb {
    background: #8296a9;
    border-radius: 10px;
}

/* RESPONSIVE */

@media (max-width: 768px) {
    .sidebar {
        flex: 0 0 245px;
        width: 245px;
        min-width: 245px;
        max-width: 245px;
    }

    .sidebar-nav a {
        font-size: 15px;
    }
}

/* REDUCED MOTION */

@media (prefers-reduced-motion: reduce) {
    .sidebar *,
    .sidebar *::before,
    .sidebar *::after {
        transition: none !important;
        animation: none !important;
        scroll-behavior: auto !important;
    }
}
</style>

<aside
    class="sidebar"
    id="sidebar"
    aria-label="Main navigation"
>

    <!-- BRAND -->

    <div class="sidebar-brand">

        <div class="brand-icon" aria-hidden="true">
            <i class="bi bi-heart-pulse-fill"></i>
        </div>

        <div>
            <h5>ClinicQ</h5>
            <small>Clinic Management System</small>
        </div>

    </div>

    <!-- ROLE-BASED NAVIGATION -->

    <?php foreach ($visibleMenuGroups as $group): ?>

        <div class="sidebar-section">
            <?= e($group['title']) ?>
        </div>

        <nav class="sidebar-nav" aria-label="<?= e(ucwords(strtolower($group['title']))) ?>">

            <?php foreach ($group['items'] as $item): ?>

                <?php
                $isActive = in_array(
                    $currentPage,
                    $item['pages'],
                    true
                );
                ?>

                <a
                    href="<?= e($item['url']) ?>"
                    class="<?= $isActive ? 'active' : '' ?>"
                    <?= $isActive ? 'aria-current="page"' : '' ?>
                >

                    <i
                        class="bi <?= e($item['icon']) ?>"
                        aria-hidden="true"
                    ></i>

                    <span><?= e($item['label']) ?></span>

                </a>

            <?php endforeach; ?>

        </nav>

    <?php endforeach; ?>

    <!-- USER PROFILE AND LOGOUT -->

    <div class="sidebar-bottom">

        <div class="sidebar-user">

            <div class="profile-avatar" aria-hidden="true">
                <?= e($firstInitial) ?>
            </div>

            <div class="user-details">

                <strong>
                    <?= e($userFullName) ?>
                </strong>

                <small>
                    <?= e(ucfirst((string) $userRole)) ?>
                </small>

            </div>

        </div>

        <form action="/logout.php" method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e(csrfToken()) ?>"
            >

            <button
                class="logout-button"
                type="submit"
                aria-label="Sign out of ClinicQ"
            >

                <i
                    class="bi bi-box-arrow-left"
                    aria-hidden="true"
                ></i>

                Sign Out

            </button>

        </form>

    </div>

</aside>
