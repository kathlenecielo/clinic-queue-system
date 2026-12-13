<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'receptionist', 'nurse', 'doctor']);

$user = currentUser();

function patientRecordEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function patientRecordAge($birthDate): string
{
    if (!$birthDate) {
        return '—';
    }

    return (string)(new DateTime($birthDate))->diff(new DateTime('today'))->y;
}

function patientRecordPriorityClass($priority): string
{
    return match ($priority) {
        'Emergency' => 'priority-emergency',
        'Urgent' => 'priority-urgent',
        'Semi-Urgent' => 'priority-semi',
        'Non-Urgent' => 'priority-normal',
        default => 'priority-normal'
    };
}

function patientRecordStatusClass($status): string
{
    return match ($status) {
        'Waiting' => 'status-waiting',
        'Called' => 'status-called',
        'In Consultation' => 'status-consultation',
        'Completed' => 'status-completed',
        'Cancelled', 'No Show' => 'status-cancelled',
        default => 'status-default'
    };
}

function patientRecordDate($value, string $format = 'M d, Y'): string
{
    if (!$value) {
        return '—';
    }

    return date($format, strtotime((string)$value));
}

$search = trim($_GET['search'] ?? '');

$selectedPatientId = filter_input(
    INPUT_GET,
    'patient_id',
    FILTER_VALIDATE_INT
);

$errorMessage = '';
$patients = [];
$selectedPatient = null;
$triageHistory = [];
$queueHistory = [];
$consultationHistory = [];

$stats = [
    'total_patients' => 0,
    'registered_today' => 0,
    'male_patients' => 0,
    'female_patients' => 0
];

try {

    /*
    |--------------------------------------------------------------------------
    | PATIENT SEARCH AND LIST
    |--------------------------------------------------------------------------
    */

    $sql = "
        SELECT
            p.patient_id,
            p.patient_code,
            p.first_name,
            p.middle_name,
            p.last_name,
            p.birth_date,
            p.sex,
            p.contact_number,
            p.address,
            p.created_at,

            latest_triage.priority_level AS latest_priority,
            latest_triage.assessed_at AS latest_assessment,

            latest_queue.queue_number,
            latest_queue.queue_status,
            latest_queue.queue_date

        FROM patients p

        LEFT JOIN LATERAL (
            SELECT
                ta.priority_level,
                ta.assessed_at
            FROM triage_assessments ta
            WHERE ta.patient_id = p.patient_id
            ORDER BY ta.assessed_at DESC
            LIMIT 1
        ) latest_triage ON TRUE

        LEFT JOIN LATERAL (
            SELECT
                qe.queue_number,
                qe.queue_status,
                qe.queue_date
            FROM queue_entries qe
            WHERE qe.patient_id = p.patient_id
            ORDER BY qe.queue_date DESC, qe.queue_id DESC
            LIMIT 1
        ) latest_queue ON TRUE
    ";

    $params = [];

    if ($search !== '') {
        $sql .= "
            WHERE
                p.patient_code ILIKE :search
                OR p.first_name ILIKE :search
                OR p.middle_name ILIKE :search
                OR p.last_name ILIKE :search
                OR p.contact_number ILIKE :search
        ";

        $params[':search'] = '%' . $search . '%';
    }

    $sql .= "
        ORDER BY p.created_at DESC
        LIMIT 100
    ";

    $patientStmt = $pdo->prepare($sql);
    $patientStmt->execute($params);
    $patients = $patientStmt->fetchAll();

    /*
    |--------------------------------------------------------------------------
    | SELECTED PATIENT DETAILS
    |--------------------------------------------------------------------------
    */

    if ($selectedPatientId) {

        $detailStmt = $pdo->prepare("
            SELECT
                p.*,
                u.full_name AS registered_by
            FROM patients p
            LEFT JOIN users u
                ON u.user_id = p.created_by
            WHERE p.patient_id = :patient_id
            LIMIT 1
        ");

        $detailStmt->execute([
            ':patient_id' => $selectedPatientId
        ]);

        $selectedPatient = $detailStmt->fetch();

        if ($selectedPatient) {

            // TRIAGE HISTORY

            $triageStmt = $pdo->prepare("
                SELECT
                    ta.*,
                    u.full_name AS nurse_name
                FROM triage_assessments ta
                INNER JOIN users u
                    ON u.user_id = ta.assessed_by
                WHERE ta.patient_id = :patient_id
                ORDER BY ta.assessed_at DESC
                LIMIT 10
            ");

            $triageStmt->execute([
                ':patient_id' => $selectedPatientId
            ]);

            $triageHistory = $triageStmt->fetchAll();

            // QUEUE HISTORY

            $queueHistoryStmt = $pdo->prepare("
                SELECT
                    qe.*,
                    u.full_name AS doctor_name
                FROM queue_entries qe
                LEFT JOIN users u
                    ON u.user_id = qe.assigned_doctor
                WHERE qe.patient_id = :patient_id
                ORDER BY qe.queue_date DESC, qe.queue_id DESC
                LIMIT 10
            ");

            $queueHistoryStmt->execute([
                ':patient_id' => $selectedPatientId
            ]);

            $queueHistory = $queueHistoryStmt->fetchAll();

            // CONSULTATION HISTORY

            $consultationStmt = $pdo->prepare("
                SELECT
                    c.*,
                    qe.queue_number,
                    u.full_name AS doctor_name
                FROM consultations c
                INNER JOIN queue_entries qe
                    ON qe.queue_id = c.queue_id
                INNER JOIN users u
                    ON u.user_id = c.doctor_id
                WHERE c.patient_id = :patient_id
                ORDER BY c.consultation_date DESC
                LIMIT 10
            ");

            $consultationStmt->execute([
                ':patient_id' => $selectedPatientId
            ]);

            $consultationHistory = $consultationStmt->fetchAll();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PATIENT STATISTICS
    |--------------------------------------------------------------------------
    */

    $statsStmt = $pdo->query("
        SELECT
            COUNT(*) AS total_patients,

            COUNT(*) FILTER (
                WHERE DATE(created_at) = CURRENT_DATE
            ) AS registered_today,

            COUNT(*) FILTER (
                WHERE sex = 'Male'
            ) AS male_patients,

            COUNT(*) FILTER (
                WHERE sex = 'Female'
            ) AS female_patients

        FROM patients
    ");

    $stats = $statsStmt->fetch();

} catch (Throwable $e) {

    error_log('ClinicQ patient records error: ' . $e->getMessage());

    $errorMessage = 'Unable to load patient records. Please check the database and try again.';
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Patient Records | ClinicQ</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    >

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>
        :root {
            --clinicq-navy: #263b50;
            --clinicq-navy-dark: #1d3043;
            --clinicq-blue: #4d7fa8;
            --clinicq-blue-light: #edf4fa;
            --clinicq-bg: #f4f7fb;
            --clinicq-border: #e3eaf1;
            --clinicq-text: #34475a;
            --clinicq-muted: #8291a1;
        }

        html,
        body {
            width: 100%;
            min-height: 100%;
            margin: 0;
            overflow-x: hidden;
        }

        body {
            background: var(--clinicq-bg);
            color: var(--clinicq-text);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont,
                         'Segoe UI', sans-serif !important;
        }

        body *:not(i) {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont,
                         'Segoe UI', sans-serif !important;
        }

        /* MAIN LAYOUT */

        .app-layout {
            display: grid !important;
            grid-template-columns: 255px minmax(0, 1fr) !important;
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
            width: 255px !important;
            min-width: 255px !important;
            max-width: 255px !important;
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
            padding: 28px 30px !important;
            overflow: visible;
        }

        .records-page {
            width: 100%;
            max-width: 1500px;
            margin: 0 auto;
        }

        /* PAGE HEADER */

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 24px;
        }

        .page-heading h2 {
            color: var(--clinicq-navy);
            font-size: 25px;
            font-weight: 700;
            margin: 0 0 5px;
        }

        .page-heading p {
            color: var(--clinicq-muted);
            font-size: 13px;
            margin: 0;
        }

        .today-date {
            color: #708195;
            font-size: 12px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 9px;
            padding: 9px 13px;
        }

        /* BUTTONS */

        .btn-clinicq {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-height: 40px;
            padding: 9px 15px;
            background: var(--clinicq-navy);
            border: 1px solid var(--clinicq-navy);
            border-radius: 8px;
            color: #fff;
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
        }

        .btn-clinicq:hover {
            background: var(--clinicq-navy-dark);
            border-color: var(--clinicq-navy-dark);
            color: #fff;
        }

        .btn-outline-clinicq {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            min-height: 32px;
            padding: 6px 11px;
            background: #fff;
            border: 1px solid #dce5ed;
            border-radius: 7px;
            color: #617489;
            font-size: 11px;
            font-weight: 600;
            text-decoration: none;
            white-space: nowrap;
        }

        .btn-outline-clinicq:hover {
            background: var(--clinicq-blue-light);
            border-color: #c4d7e7;
            color: var(--clinicq-navy);
        }

        /* STATISTICS */

        .stat-card {
            display: flex;
            align-items: center;
            gap: 14px;
            height: 100%;
            padding: 17px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(38, 59, 80, .025);
        }

        .stat-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            width: 43px;
            height: 43px;
            border-radius: 10px;
            background: var(--clinicq-blue-light);
            color: var(--clinicq-blue);
            font-size: 19px;
        }

        .stat-card small {
            display: block;
            color: var(--clinicq-muted);
            font-size: 11px;
            font-weight: 600;
            margin-bottom: 5px;
        }

        .stat-card h3 {
            color: var(--clinicq-navy);
            font-size: 23px;
            font-weight: 700;
            line-height: 1.2;
            margin: 0;
        }

        /* CONTENT CARDS */

        .content-card {
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 13px;
            padding: 22px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(38, 59, 80, .025);
        }

        .section-title {
            color: var(--clinicq-navy);
            font-size: 15px;
            font-weight: 700;
            margin: 0 0 5px;
        }

        .section-description {
            color: var(--clinicq-muted);
            font-size: 12px;
            margin-bottom: 18px;
        }

        .record-count {
            display: inline-flex;
            align-items: center;
            padding: 6px 10px;
            background: #f0f4f8;
            color: #6d8094;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 600;
        }

        /* SEARCH */

        .search-form {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .search-form .form-control {
            width: 290px;
            max-width: 100%;
        }

        .form-control {
            min-height: 40px;
            border: 1px solid #dce5ed;
            border-radius: 8px;
            padding: 9px 12px;
            color: var(--clinicq-text);
            font-size: 12px;
        }

        .form-control::placeholder {
            color: #a2afbc;
        }

        .form-control:focus {
            border-color: #83a9c9;
            box-shadow: 0 0 0 3px rgba(77, 127, 168, .12);
        }

        /* TABLES */

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .table {
            width: 100%;
            vertical-align: middle;
            margin-bottom: 0;
        }

        .table thead th {
            padding: 12px 11px;
            background: #f7f9fc;
            color: #718297;
            border-bottom: 1px solid var(--clinicq-border);
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .table tbody td {
            padding: 12px 11px;
            color: #53677b;
            border-color: #edf1f5;
            font-size: 11px;
        }

        .table tbody tr:last-child td {
            border-bottom: 0;
        }

        .table tbody tr:hover {
            background: #fafcfe;
        }

        .patient-name {
            color: var(--clinicq-navy);
            font-size: 12px;
            font-weight: 600;
        }

        .patient-meta {
            color: #91a0af;
            font-size: 10px;
            margin-top: 3px;
        }

        /* PRIORITY AND STATUS */

        .priority,
        .status {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .priority-emergency {
            background: #fdebea;
            color: #b43d3a;
        }

        .priority-urgent {
            background: #fff0df;
            color: #a76420;
        }

        .priority-semi {
            background: #fff7dc;
            color: #8d751e;
        }

        .priority-normal {
            background: #eaf5ee;
            color: #417752;
        }

        .status-waiting {
            background: #fff0df;
            color: #a76420;
        }

        .status-called {
            background: #eaf1fb;
            color: #4c69a4;
        }

        .status-consultation {
            background: #eeeafb;
            color: #67549b;
        }

        .status-completed {
            background: #eaf5ee;
            color: #417752;
        }

        .status-cancelled,
        .status-default {
            background: #f0f2f4;
            color: #718091;
        }

        /* PATIENT DETAILS */

        .detail-item {
            height: 100%;
            padding: 13px;
            background: #f8fafc;
            border: 1px solid #e6edf3;
            border-radius: 9px;
        }

        .detail-label {
            color: #8291a1;
            font-size: 10px;
            font-weight: 600;
            margin-bottom: 5px;
        }

        .detail-value {
            color: var(--clinicq-navy);
            font-size: 12px;
            font-weight: 600;
            overflow-wrap: anywhere;
            line-height: 1.6;
        }

        .history-heading {
            display: flex;
            align-items: center;
            gap: 8px;
            color: var(--clinicq-navy);
            font-size: 14px;
            font-weight: 700;
            margin: 26px 0 13px;
        }

        .history-heading i {
            color: var(--clinicq-blue);
            font-size: 16px;
        }

        .consultation-record {
            padding: 16px;
            background: #f8fafc;
            border: 1px solid #e6edf3;
            border-radius: 10px;
            margin-bottom: 12px;
        }

        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            color: var(--clinicq-blue);
            text-decoration: none;
            font-size: 11px;
            font-weight: 600;
        }

        .back-link:hover {
            color: var(--clinicq-navy);
        }

        /* EMPTY STATE */

        .empty-state {
            padding: 35px 15px;
            text-align: center;
            color: #8c9bab;
        }

        .empty-state i {
            display: block;
            color: #a9bac9;
            font-size: 30px;
            margin-bottom: 10px;
        }

        .empty-state strong {
            display: block;
            color: #63778b;
            font-size: 13px;
            margin-bottom: 5px;
        }

        .empty-state p {
            color: #91a0af;
            font-size: 11px;
        }

        .alert {
            border: 0;
            border-radius: 9px;
            font-size: 12px;
        }

        /* RESPONSIVE */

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
                padding: 23px 20px !important;
            }
        }

        @media (max-width: 768px) {
            .app-layout {
                grid-template-columns: 65px minmax(0, 1fr) !important;
            }

            .app-layout > aside.sidebar,
            .app-layout > .sidebar {
                width: 65px !important;
                min-width: 65px !important;
                max-width: 65px !important;
            }

            .app-layout > main.main-content {
                padding: 18px 13px !important;
            }

            .content-card {
                padding: 16px;
            }

            .page-heading h2 {
                font-size: 21px;
            }

            .search-form {
                width: 100%;
            }

            .search-form .form-control {
                width: 100%;
                flex: 1 1 100%;
            }
        }

        @media (max-width: 480px) {
            .content-card {
                padding: 13px;
            }

            .today-date {
                display: none;
            }

            .stat-card {
                padding: 13px;
            }

            .stat-icon {
                width: 36px;
                height: 36px;
                font-size: 16px;
            }
        }
    </style>
</head>

<body>

<div class="app-layout">

    <?php require_once __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="main-content">

        <div class="records-page">

            <!-- PAGE HEADER -->

            <div class="page-heading">

                <div>
                    <h2>Patient Records</h2>
                    <p>
                        View registered patients and their medical history.
                    </p>
                </div>

                <a
                    href="/receptionist/register-patient.php"
                    class="btn btn-clinicq"
                >
                    <i class="bi bi-person-plus"></i>
                    Register Patient
                </a>

            </div>

            <?php if ($errorMessage): ?>

                <div class="alert alert-danger">
                    <i class="bi bi-exclamation-circle me-2"></i>
                    <?= patientRecordEscape($errorMessage); ?>
                </div>

            <?php endif; ?>

            <!-- STATISTICS -->

            <div class="row g-3 mb-4">

                <div class="col-xl-3 col-md-6 col-12">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-people"></i>
                        </div>

                        <div>
                            <small>Total Patients</small>
                            <h3>
                                <?= number_format((int)$stats['total_patients']); ?>
                            </h3>
                        </div>
                    </div>
                </div>

                <div class="col-xl-3 col-md-6 col-12">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-person-plus"></i>
                        </div>

                        <div>
                            <small>Registered Today</small>
                            <h3>
                                <?= number_format((int)$stats['registered_today']); ?>
                            </h3>
                        </div>
                    </div>
                </div>

                <div class="col-xl-3 col-md-6 col-12">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-gender-male"></i>
                        </div>

                        <div>
                            <small>Male Patients</small>
                            <h3>
                                <?= number_format((int)$stats['male_patients']); ?>
                            </h3>
                        </div>
                    </div>
                </div>

                <div class="col-xl-3 col-md-6 col-12">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-gender-female"></i>
                        </div>

                        <div>
                            <small>Female Patients</small>
                            <h3>
                                <?= number_format((int)$stats['female_patients']); ?>
                            </h3>
                        </div>
                    </div>
                </div>

            </div>

            <?php if ($selectedPatient): ?>

                <!-- SELECTED PATIENT DETAILS -->

                <div class="content-card">

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

                        <div>
                            <a href="/admin/patients.php" class="back-link">
                                <i class="bi bi-arrow-left"></i>
                                Back to Patient List
                            </a>

                            <h5 class="section-title mt-3">
                                Patient Information
                            </h5>

                            <p class="section-description mb-0">
                                Registered information and medical history.
                            </p>
                        </div>

                        <span class="record-count">
                            <?= patientRecordEscape($selectedPatient['patient_code']); ?>
                        </span>

                    </div>

                    <!-- PERSONAL INFORMATION -->

                    <div class="row g-3">

                        <div class="col-md-6 col-lg-4">
                            <div class="detail-item">
                                <div class="detail-label">Full Name</div>
                                <div class="detail-value">
                                    <?= patientRecordEscape(
                                        $selectedPatient['first_name'] . ' ' .
                                        ($selectedPatient['middle_name']
                                            ? $selectedPatient['middle_name'] . ' '
                                            : '') .
                                        $selectedPatient['last_name']
                                    ); ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-lg-2">
                            <div class="detail-item">
                                <div class="detail-label">Age</div>
                                <div class="detail-value">
                                    <?= patientRecordAge($selectedPatient['birth_date']); ?>
                                    years old
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-lg-2">
                            <div class="detail-item">
                                <div class="detail-label">Sex</div>
                                <div class="detail-value">
                                    <?= patientRecordEscape($selectedPatient['sex']); ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-lg-4">
                            <div class="detail-item">
                                <div class="detail-label">Birth Date</div>
                                <div class="detail-value">
                                    <?= patientRecordDate($selectedPatient['birth_date'], 'F d, Y'); ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-lg-4">
                            <div class="detail-item">
                                <div class="detail-label">Contact Number</div>
                                <div class="detail-value">
                                    <?= patientRecordEscape(
                                        $selectedPatient['contact_number'] ?: 'Not provided'
                                    ); ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-lg-8">
                            <div class="detail-item">
                                <div class="detail-label">Address</div>
                                <div class="detail-value">
                                    <?= patientRecordEscape(
                                        $selectedPatient['address'] ?: 'Not provided'
                                    ); ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="detail-item">
                                <div class="detail-label">Emergency Contact Name</div>
                                <div class="detail-value">
                                    <?= patientRecordEscape(
                                        $selectedPatient['emergency_contact_name'] ?: 'Not provided'
                                    ); ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="detail-item">
                                <div class="detail-label">Emergency Contact Number</div>
                                <div class="detail-value">
                                    <?= patientRecordEscape(
                                        $selectedPatient['emergency_contact_number'] ?: 'Not provided'
                                    ); ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="detail-item">
                                <div class="detail-label">Registered By</div>
                                <div class="detail-value">
                                    <?= patientRecordEscape(
                                        $selectedPatient['registered_by'] ?: 'System'
                                    ); ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="detail-item">
                                <div class="detail-label">Registration Date</div>
                                <div class="detail-value">
                                    <?= patientRecordDate(
                                        $selectedPatient['created_at'],
                                        'M d, Y h:i A'
                                    ); ?>
                                </div>
                            </div>
                        </div>

                    </div>

                    <!-- TRIAGE HISTORY -->

                    <h6 class="history-heading">
                        <i class="bi bi-clipboard2-pulse"></i>
                        Triage History
                    </h6>

                    <?php if (empty($triageHistory)): ?>

                        <div class="empty-state">
                            <i class="bi bi-clipboard2"></i>
                            <strong>No triage assessments recorded</strong>
                            <p class="mb-0">
                                Triage assessments will appear here.
                            </p>
                        </div>

                    <?php else: ?>

                        <div class="table-responsive">

                            <table class="table">

                                <thead>
                                    <tr>
                                        <th>Chief Complaint</th>
                                        <th>Priority</th>
                                        <th>Temperature</th>
                                        <th>Blood Pressure</th>
                                        <th>Assessed By</th>
                                        <th>Date</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($triageHistory as $triage): ?>

                                        <tr>

                                            <td>
                                                <?= patientRecordEscape($triage['chief_complaint']); ?>
                                            </td>

                                            <td>
                                                <span class="priority <?= patientRecordPriorityClass($triage['priority_level']); ?>">
                                                    <?= patientRecordEscape($triage['priority_level']); ?>
                                                </span>
                                            </td>

                                            <td>
                                                <?= $triage['temperature'] !== null
                                                    ? patientRecordEscape($triage['temperature']) . ' °C'
                                                    : '—'; ?>
                                            </td>

                                            <td>
                                                <?= patientRecordEscape(
                                                    $triage['blood_pressure'] ?: '—'
                                                ); ?>
                                            </td>

                                            <td>
                                                <?= patientRecordEscape($triage['nurse_name']); ?>
                                            </td>

                                            <td class="text-nowrap">
                                                <?= patientRecordDate($triage['assessed_at']); ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                    <!-- QUEUE HISTORY -->

                    <h6 class="history-heading">
                        <i class="bi bi-list-ol"></i>
                        Queue History
                    </h6>

                    <?php if (empty($queueHistory)): ?>

                        <div class="empty-state">
                            <i class="bi bi-list-check"></i>
                            <strong>No queue records found</strong>
                            <p class="mb-0">
                                Patient queue activity will appear here.
                            </p>
                        </div>

                    <?php else: ?>

                        <div class="table-responsive">

                            <table class="table">

                                <thead>
                                    <tr>
                                        <th>Queue Number</th>
                                        <th>Queue Date</th>
                                        <th>Priority</th>
                                        <th>Status</th>
                                        <th>Assigned Doctor</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($queueHistory as $queue): ?>

                                        <tr>

                                            <td>
                                                <strong>
                                                    <?= patientRecordEscape($queue['queue_number']); ?>
                                                </strong>
                                            </td>

                                            <td class="text-nowrap">
                                                <?= patientRecordDate($queue['queue_date']); ?>
                                            </td>

                                            <td>
                                                <span class="priority <?= patientRecordPriorityClass($queue['priority_level']); ?>">
                                                    <?= patientRecordEscape($queue['priority_level']); ?>
                                                </span>
                                            </td>

                                            <td>
                                                <span class="status <?= patientRecordStatusClass($queue['queue_status']); ?>">
                                                    <?= patientRecordEscape($queue['queue_status']); ?>
                                                </span>
                                            </td>

                                            <td>
                                                <?= patientRecordEscape(
                                                    $queue['doctor_name'] ?: 'Not assigned'
                                                ); ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                    <!-- CONSULTATION HISTORY -->

                    <h6 class="history-heading">
                        <i class="bi bi-journal-medical"></i>
                        Consultation History
                    </h6>

                    <?php if (empty($consultationHistory)): ?>

                        <div class="empty-state">
                            <i class="bi bi-file-medical"></i>
                            <strong>No consultation records found</strong>
                            <p class="mb-0">
                                Completed consultations will appear here.
                            </p>
                        </div>

                    <?php else: ?>

                        <?php foreach ($consultationHistory as $consultation): ?>

                            <div class="consultation-record">

                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

                                    <div>
                                        <div class="patient-name">
                                            Queue <?= patientRecordEscape($consultation['queue_number']); ?>
                                        </div>

                                        <div class="patient-meta">
                                            <?= patientRecordDate(
                                                $consultation['consultation_date'],
                                                'M d, Y h:i A'
                                            ); ?>
                                        </div>
                                    </div>

                                    <span class="status status-completed">
                                        Completed
                                    </span>

                                </div>

                                <div class="mb-3">
                                    <div class="detail-label">Diagnosis</div>
                                    <div class="detail-value">
                                        <?= nl2br(patientRecordEscape($consultation['diagnosis'])); ?>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <div class="detail-label">Treatment Plan</div>
                                    <div class="detail-value">
                                        <?= nl2br(patientRecordEscape($consultation['treatment_plan'])); ?>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <div class="detail-label">Prescription</div>
                                    <div class="detail-value">
                                        <?= nl2br(patientRecordEscape(
                                            $consultation['prescription'] ?: 'None recorded'
                                        )); ?>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <div class="detail-label">Consultation Notes</div>
                                    <div class="detail-value">
                                        <?= nl2br(patientRecordEscape(
                                            $consultation['consultation_notes'] ?: 'None recorded'
                                        )); ?>
                                    </div>
                                </div>

                                <div class="detail-label">
                                    Attending Doctor:
                                    <span class="detail-value">
                                        <?= patientRecordEscape($consultation['doctor_name']); ?>
                                    </span>
                                </div>

                            </div>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </div>

            <?php elseif (!$errorMessage): ?>

                <!-- PATIENT LIST -->

                <div class="content-card">

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

                        <div>
                            <h5 class="section-title">
                                Registered Patients
                            </h5>

                            <p class="section-description mb-0">
                                Search and view patient information and medical records.
                            </p>
                        </div>

                        <form method="GET" action="" class="search-form">

                            <input
                                type="text"
                                name="search"
                                class="form-control"
                                placeholder="Search name, code, or contact..."
                                value="<?= patientRecordEscape($search); ?>"
                            >

                            <button type="submit" class="btn btn-clinicq">
                                <i class="bi bi-search"></i>
                                Search
                            </button>

                            <?php if ($search !== ''): ?>

                                <a
                                    href="/admin/patients.php"
                                    class="btn-outline-clinicq"
                                >
                                    <i class="bi bi-x-circle"></i>
                                    Clear
                                </a>

                            <?php endif; ?>

                        </form>

                    </div>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

                        <span class="text-muted small">
                            Showing <?= count($patients); ?> patient record(s)
                        </span>

                        <span class="record-count">
                            Maximum 100 records displayed
                        </span>

                    </div>

                    <?php if (empty($patients)): ?>

                        <div class="empty-state">

                            <i class="bi bi-person-x"></i>

                            <strong>No patient records found</strong>

                            <p class="mb-0">
                                Try another search or register a new patient.
                            </p>

                        </div>

                    <?php else: ?>

                        <div class="table-responsive">

                            <table class="table">

                                <thead>
                                    <tr>
                                        <th>Patient Code</th>
                                        <th>Patient Name</th>
                                        <th>Age</th>
                                        <th>Sex</th>
                                        <th>Contact Number</th>
                                        <th>Latest Priority</th>
                                        <th>Latest Queue Status</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($patients as $patient): ?>

                                        <tr>

                                            <td>
                                                <strong>
                                                    <?= patientRecordEscape($patient['patient_code']); ?>
                                                </strong>
                                            </td>

                                            <td>
                                                <div class="patient-name">
                                                    <?= patientRecordEscape(
                                                        $patient['first_name'] . ' ' .
                                                        ($patient['middle_name']
                                                            ? $patient['middle_name'] . ' '
                                                            : '') .
                                                        $patient['last_name']
                                                    ); ?>
                                                </div>
                                            </td>

                                            <td>
                                                <?= patientRecordAge($patient['birth_date']); ?>
                                            </td>

                                            <td>
                                                <?= patientRecordEscape($patient['sex']); ?>
                                            </td>

                                            <td>
                                                <?= patientRecordEscape(
                                                    $patient['contact_number'] ?: '—'
                                                ); ?>
                                            </td>

                                            <td>

                                                <?php if ($patient['latest_priority']): ?>

                                                    <span class="priority <?= patientRecordPriorityClass($patient['latest_priority']); ?>">
                                                        <?= patientRecordEscape($patient['latest_priority']); ?>
                                                    </span>

                                                <?php else: ?>

                                                    <span class="text-muted">
                                                        Not assessed
                                                    </span>

                                                <?php endif; ?>

                                            </td>

                                            <td>

                                                <?php if ($patient['queue_status']): ?>

                                                    <span class="status <?= patientRecordStatusClass($patient['queue_status']); ?>">
                                                        <?= patientRecordEscape($patient['queue_status']); ?>
                                                    </span>

                                                <?php else: ?>

                                                    <span class="text-muted">
                                                        No queue record
                                                    </span>

                                                <?php endif; ?>

                                            </td>

                                            <td>
                                                <a
                                                    href="/admin/patients.php?patient_id=<?= (int)$patient['patient_id']; ?>"
                                                    class="btn-outline-clinicq"
                                                >
                                                    <i class="bi bi-eye"></i>
                                                    View
                                                </a>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </div>

            <?php endif; ?>

        </div>

    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
