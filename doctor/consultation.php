<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'doctor']);

$user = currentUser();
$currentRole = strtolower(trim((string) ($user['role_name'] ?? '')));

$successMessage = '';
$errorMessage = '';

function consultationEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function consultationDate($value): string
{
    if (!$value) {
        return '—';
    }

    try {
        return (new DateTime((string) $value))->format('M d, Y h:i A');
    } catch (Throwable $e) {
        return '—';
    }
}

function consultationAge($birthDate): string
{
    if (!$birthDate) {
        return 'Age not available';
    }

    try {
        return (new DateTime((string) $birthDate))
            ->diff(new DateTime('today'))->y . ' years old';
    } catch (Throwable $e) {
        return 'Age not available';
    }
}

/*
|--------------------------------------------------------------------------
| HANDLE CONSULTATION SUBMISSION
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verifyCsrf();

        if ($currentRole !== 'doctor') {
            throw new RuntimeException(
                'Only Doctors are authorized to submit consultation records.'
            );
        }

        $queueId = filter_input(INPUT_POST, 'queue_id', FILTER_VALIDATE_INT);

        $diagnosis = trim((string) ($_POST['diagnosis'] ?? ''));
        $treatmentPlan = trim((string) ($_POST['treatment_plan'] ?? ''));
        $prescription = trim((string) ($_POST['prescription'] ?? ''));
        $consultationNotes = trim((string) ($_POST['consultation_notes'] ?? ''));

        if (!$queueId || $queueId <= 0) {
            throw new RuntimeException('Please select a valid patient.');
        }

        if ($diagnosis === '') {
            throw new RuntimeException('Please enter the diagnosis.');
        }

        if ($treatmentPlan === '') {
            throw new RuntimeException('Please enter the treatment plan.');
        }

        $pdo->beginTransaction();

        /*
         * Lock the selected queue entry to prevent simultaneous
         * consultation submissions for the same queue record.
         */
        $queueStmt = $pdo->prepare("
            SELECT
                q.queue_id,
                q.patient_id,
                q.queue_number,
                q.queue_status,
                q.assigned_doctor,
                p.first_name,
                p.last_name
            FROM queue_entries q
            INNER JOIN patients p
                ON p.patient_id = q.patient_id
            WHERE q.queue_id = :queue_id
            FOR UPDATE OF q
        ");

        $queueStmt->execute([
            ':queue_id' => $queueId
        ]);

        $queue = $queueStmt->fetch(PDO::FETCH_ASSOC);

        if (!$queue) {
            throw new RuntimeException(
                'The selected queue record was not found.'
            );
        }

        if ($queue['queue_status'] !== 'In Consultation') {
            throw new RuntimeException(
                'This patient is not currently marked as In Consultation.'
            );
        }

        if (
            $queue['assigned_doctor'] !== null &&
            (int) $queue['assigned_doctor'] !== (int) $user['user_id']
        ) {
            throw new RuntimeException(
                'This patient is assigned to another doctor.'
            );
        }

        /*
         * Prevent duplicate consultation records.
         */
        $existingStmt = $pdo->prepare("
            SELECT consultation_id
            FROM consultations
            WHERE queue_id = :queue_id
            LIMIT 1
        ");

        $existingStmt->execute([
            ':queue_id' => $queueId
        ]);

        if ($existingStmt->fetchColumn()) {
            throw new RuntimeException(
                'A consultation record already exists for this queue entry.'
            );
        }

        /*
         * Save consultation details.
         */
        $insertStmt = $pdo->prepare("
            INSERT INTO consultations (
                queue_id,
                patient_id,
                doctor_id,
                diagnosis,
                treatment_plan,
                prescription,
                consultation_notes,
                consultation_date,
                completed_at
            )
            VALUES (
                :queue_id,
                :patient_id,
                :doctor_id,
                :diagnosis,
                :treatment_plan,
                :prescription,
                :consultation_notes,
                CURRENT_TIMESTAMP,
                CURRENT_TIMESTAMP
            )
            RETURNING consultation_id
        ");

        $insertStmt->execute([
            ':queue_id' => $queueId,
            ':patient_id' => $queue['patient_id'],
            ':doctor_id' => $user['user_id'],
            ':diagnosis' => $diagnosis,
            ':treatment_plan' => $treatmentPlan,
            ':prescription' => $prescription !== '' ? $prescription : null,
            ':consultation_notes' => $consultationNotes !== ''
                ? $consultationNotes
                : null
        ]);

        $consultationId = (int) $insertStmt->fetchColumn();

        /*
         * Update queue status after saving the consultation.
         */
        $updateQueue = $pdo->prepare("
            UPDATE queue_entries
            SET
                queue_status = 'Completed',
                completed_at = CURRENT_TIMESTAMP
            WHERE queue_id = :queue_id
        ");

        $updateQueue->execute([
            ':queue_id' => $queueId
        ]);

        /*
         * Record the action in audit logs.
         */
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
                'consultations',
                :record_id,
                :description,
                :ip_address,
                CURRENT_TIMESTAMP
            )
        ");

        $auditStmt->execute([
            ':user_id' => $user['user_id'],
            ':record_id' => $consultationId,
            ':description' => 'Completed consultation for queue ' .
                $queue['queue_number'] . ' - ' .
                $queue['first_name'] . ' ' . $queue['last_name'],
            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
        ]);

        $pdo->commit();

        $successMessage =
            'Consultation saved successfully. The patient queue status is now Completed.';

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof PDOException) {
            error_log('ClinicQ consultation error: ' . $e->getMessage());

            $errorMessage =
                'Unable to save the consultation. Please check the database or try again.';
        } else {
            $errorMessage = $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| FETCH PATIENTS CURRENTLY IN CONSULTATION
|--------------------------------------------------------------------------
*/

$queueSql = "
    SELECT
        q.queue_id,
        q.queue_number,
        q.priority_level,
        q.arrival_time,
        q.consultation_started_at,
        q.assigned_doctor,
        p.patient_code,
        p.first_name,
        p.middle_name,
        p.last_name,
        p.birth_date,
        p.sex
    FROM queue_entries q
    INNER JOIN patients p
        ON p.patient_id = q.patient_id
    WHERE q.queue_status = 'In Consultation'
";

if ($currentRole === 'doctor') {
    $queueSql .= "
        AND (
            q.assigned_doctor = :doctor_id
            OR q.assigned_doctor IS NULL
        )
    ";
}

$queueSql .= "
    ORDER BY
        CASE q.priority_level
            WHEN 'Emergency' THEN 1
            WHEN 'Urgent' THEN 2
            WHEN 'Semi-Urgent' THEN 3
            WHEN 'Non-Urgent' THEN 4
            ELSE 5
        END,
        q.consultation_started_at ASC NULLS LAST
";

$queueStmt = $pdo->prepare($queueSql);

if ($currentRole === 'doctor') {
    $queueStmt->execute([
        ':doctor_id' => $user['user_id']
    ]);
} else {
    $queueStmt->execute();
}

$patientsInConsultation = $queueStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| FETCH RECENT CONSULTATIONS
|--------------------------------------------------------------------------
*/

$historyStmt = $pdo->query("
    SELECT
        c.consultation_id,
        c.diagnosis,
        c.treatment_plan,
        c.prescription,
        c.consultation_date,
        c.completed_at,
        q.queue_number,
        p.patient_code,
        p.first_name,
        p.last_name,
        u.full_name AS doctor_name
    FROM consultations c
    INNER JOIN queue_entries q
        ON q.queue_id = c.queue_id
    INNER JOIN patients p
        ON p.patient_id = c.patient_id
    INNER JOIN users u
        ON u.user_id = c.doctor_id
    ORDER BY c.consultation_date DESC
    LIMIT 15
");

$recentConsultations = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| CONSULTATION STATISTICS
|--------------------------------------------------------------------------
*/

$statsStmt = $pdo->query("
    SELECT
        COUNT(*) AS total_consultations,
        COUNT(*) FILTER (
            WHERE DATE(consultation_date) = CURRENT_DATE
        ) AS today_consultations
    FROM consultations
");

$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$totalConsultations = (int) ($stats['total_consultations'] ?? 0);
$todayConsultations = (int) ($stats['today_consultations'] ?? 0);
$waitingCount = count($patientsInConsultation);

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Consultations | ClinicQ</title>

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
            --clinicq-muted: #718297;
            --clinicq-green: #39734d;
        }

        * {
            box-sizing: border-box;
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
            font-family: 'Inter', sans-serif !important;
        }

        body *:not(i) {
            font-family: 'Inter', sans-serif !important;
        }

        button,
        input,
        textarea,
        select {
            font: inherit;
        }

        button:focus-visible,
        a:focus-visible,
        input:focus-visible,
        textarea:focus-visible,
        select:focus-visible {
            outline: 3px solid #80acd0 !important;
            outline-offset: 3px;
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

        .consultation-page {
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
            gap: 14px;
            margin-bottom: 23px;
        }

        .page-heading h2 {
            color: var(--clinicq-navy);
            font-size: 26px;
            font-weight: 700;
            margin: 0 0 6px;
        }

        .page-heading p {
            color: var(--clinicq-muted);
            font-size: 14px;
            line-height: 1.6;
            margin: 0;
        }

        .today-date {
            color: #617489;
            font-size: 13px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 9px;
            padding: 10px 14px;
        }

        /* STATISTICS */

        .stat-card {
            display: flex;
            align-items: center;
            gap: 15px;
            height: 100%;
            min-height: 88px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 12px;
            padding: 18px;
            box-shadow: 0 2px 8px rgba(38, 59, 80, .025);
        }

        .stat-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            width: 46px;
            height: 46px;
            border-radius: 11px;
            background: var(--clinicq-blue-light);
            color: var(--clinicq-blue);
            font-size: 20px;
        }

        .stat-card small {
            display: block;
            color: var(--clinicq-muted);
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 5px;
        }

        .stat-card h3 {
            color: var(--clinicq-navy);
            font-size: 25px;
            font-weight: 700;
            line-height: 1.2;
            margin: 0;
        }

        /* CONTENT CARDS */

        .content-card {
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 13px;
            padding: 23px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(38, 59, 80, .025);
        }

        .section-title {
            display: flex;
            align-items: center;
            gap: 9px;
            color: var(--clinicq-navy);
            font-size: 16px;
            font-weight: 700;
            margin: 0 0 6px;
        }

        .section-title i {
            color: var(--clinicq-blue);
            font-size: 18px;
        }

        .section-description {
            color: var(--clinicq-muted);
            font-size: 13px;
            line-height: 1.6;
            margin-bottom: 19px;
        }

        /* TABLE */

        .table-responsive {
            width: 100%;
        }

        .table {
            width: 100%;
            margin-bottom: 0;
            vertical-align: middle;
            font-size: 13px;
        }

        .table thead th {
            padding: 13px 12px;
            background: #f7f9fc;
            color: #64798e;
            border-bottom: 1px solid var(--clinicq-border);
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        .table tbody td {
            padding: 14px 12px;
            color: #53677b;
            border-color: #edf1f5;
        }

        .table tbody tr:last-child td {
            border-bottom: 0;
        }

        .table tbody tr:hover {
            background: #fafcfe;
        }

        .patient-name {
            color: var(--clinicq-navy);
            font-size: 13px;
            font-weight: 600;
        }

        .patient-meta {
            color: #8292a2;
            font-size: 12px;
            margin-top: 4px;
        }

        /* PRIORITY BADGES */

        .priority {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .priority-emergency {
            background: #fdebea;
            color: #a92f2c;
        }

        .priority-urgent {
            background: #fff0df;
            color: #925315;
        }

        .priority-semi-urgent {
            background: #fff7dc;
            color: #806914;
        }

        .priority-non-urgent {
            background: #eaf5ee;
            color: #356b46;
        }

        /* FORM */

        .form-label {
            display: block;
            color: #465d72;
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 8px;
        }

        .form-control,
        .form-select {
            min-height: 46px;
            border: 1px solid #d5e0e9;
            border-radius: 8px;
            padding: 11px 13px;
            color: var(--clinicq-text);
            font-size: 14px;
            background-color: #fff;
        }

        .form-control::placeholder {
            color: #8999a8;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #83a9c9;
            box-shadow: 0 0 0 3px rgba(77, 127, 168, .13);
        }

        textarea.form-control {
            min-height: 115px;
            resize: vertical;
            line-height: 1.6;
        }

        .form-hint {
            color: var(--clinicq-muted);
            font-size: 12px;
            line-height: 1.5;
            margin-top: 6px;
        }

        .required-mark {
            color: #b43d3a;
        }

        .patient-option {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 16px;
            background: #f6f9fc;
            border: 1px solid #e2ebf3;
            border-radius: 9px;
            color: #536b80;
            font-size: 13px;
            line-height: 1.7;
        }

        .patient-option > i {
            color: var(--clinicq-blue);
            font-size: 19px;
            margin-top: 1px;
        }

        .patient-option strong {
            color: var(--clinicq-navy);
        }

        .selected-patient {
            border-color: #a9c8df;
            background: #eff6fb;
        }

        /* BUTTONS */

        .btn-clinicq,
        .btn-outline-clinicq {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 44px;
            padding: 10px 17px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            transition: background .15s ease, border-color .15s ease;
        }

        .btn-clinicq {
            background: var(--clinicq-navy);
            border: 1px solid var(--clinicq-navy);
            color: #fff;
        }

        .btn-clinicq:hover {
            background: var(--clinicq-navy-dark);
            border-color: var(--clinicq-navy-dark);
            color: #fff;
        }

        .btn-clinicq:disabled {
            background: #9aa9b7;
            border-color: #9aa9b7;
            cursor: not-allowed;
        }

        .btn-outline-clinicq {
            background: #fff;
            border: 1px solid #d5e0e9;
            color: #536b80;
        }

        .btn-outline-clinicq:hover {
            background: #f4f7fa;
            border-color: #c8d5e0;
            color: var(--clinicq-navy);
        }

        /* EMPTY STATE */

        .empty-state {
            padding: 40px 15px;
            text-align: center;
            color: #8292a2;
        }

        .empty-state > i {
            display: block;
            font-size: 34px;
            margin-bottom: 12px;
            color: #a9bac9;
        }

        .empty-state strong {
            display: block;
            color: #526a80;
            font-size: 14px;
            margin-bottom: 6px;
        }

        .empty-state p {
            color: #8292a2;
            font-size: 13px;
            line-height: 1.6;
        }

        .record-count {
            padding: 7px 11px;
            background: #f0f4f8;
            color: #617489;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .alert {
            border: 0;
            border-radius: 9px;
            font-size: 13px;
            line-height: 1.6;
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
                padding: 19px 14px !important;
            }

            .content-card {
                padding: 17px;
            }

            .page-heading h2 {
                font-size: 23px;
            }

            .stat-card {
                padding: 15px;
            }

            .table {
                min-width: 650px;
            }
        }

        @media (max-width: 480px) {
            .today-date {
                display: none;
            }

            .content-card {
                padding: 14px;
            }

            .stat-card {
                gap: 11px;
            }

            .stat-icon {
                width: 38px;
                height: 38px;
                font-size: 17px;
            }

            .stat-card h3 {
                font-size: 22px;
            }

            .page-heading p {
                font-size: 13px;
            }

            .form-label {
                font-size: 13px;
            }

            .form-control {
                font-size: 14px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                transition-duration: .01ms !important;
                animation-duration: .01ms !important;
            }
        }
    </style>
</head>

<body>

<div class="app-layout">

    <?php require_once __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="main-content">

        <div class="consultation-page">

            <div class="page-heading">
                <div>
                    <h2>Consultations</h2>
                    <p>Manage patient consultations and medical records.</p>
                </div>

                <div class="today-date">
                    <i class="bi bi-calendar3 me-1" aria-hidden="true"></i>
                    <?= date('F d, Y'); ?>
                </div>
            </div>

            <?php if ($successMessage): ?>
                <div class="alert alert-success" role="status">
                    <i class="bi bi-check-circle-fill me-2" aria-hidden="true"></i>
                    <?= consultationEscape($successMessage); ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="alert alert-danger" role="alert">
                    <i class="bi bi-exclamation-circle-fill me-2" aria-hidden="true"></i>
                    <?= consultationEscape($errorMessage); ?>
                </div>
            <?php endif; ?>

            <!-- STATISTICS -->

            <div class="row g-3 mb-4">

                <div class="col-lg-4 col-md-4 col-12">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-clipboard2-pulse" aria-hidden="true"></i>
                        </div>

                        <div>
                            <small>Total Consultations</small>
                            <h3><?= number_format($totalConsultations); ?></h3>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4 col-md-4 col-12">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-calendar-check" aria-hidden="true"></i>
                        </div>

                        <div>
                            <small>Today's Consultations</small>
                            <h3><?= number_format($todayConsultations); ?></h3>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4 col-md-4 col-12">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-person-lines-fill" aria-hidden="true"></i>
                        </div>

                        <div>
                            <small>Patients In Consultation</small>
                            <h3><?= number_format($waitingCount); ?></h3>
                        </div>
                    </div>
                </div>

            </div>

            <!-- PATIENTS CURRENTLY IN CONSULTATION -->

            <section class="content-card" aria-labelledby="patientsHeading">

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h5 class="section-title" id="patientsHeading">
                            <i class="bi bi-person-workspace" aria-hidden="true"></i>
                            Patients In Consultation
                        </h5>

                        <p class="section-description mb-0">
                            Select a patient who is currently marked as In Consultation.
                        </p>
                    </div>

                    <span class="record-count">
                        <?= count($patientsInConsultation); ?> patient(s)
                    </span>
                </div>

                <?php if (empty($patientsInConsultation)): ?>

                    <div class="empty-state">
                        <i class="bi bi-clipboard2-check" aria-hidden="true"></i>
                        <strong>No patients currently in consultation</strong>
                        <p class="mb-0">
                            Patients will appear here once their queue status is updated.
                        </p>
                    </div>

                <?php else: ?>

                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th scope="col">Queue No.</th>
                                    <th scope="col">Patient</th>
                                    <th scope="col">Patient Code</th>
                                    <th scope="col">Priority</th>
                                    <th scope="col">Sex</th>

                                    <?php if ($currentRole === 'doctor'): ?>
                                        <th scope="col">Action</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($patientsInConsultation as $patient): ?>

                                    <?php
                                    $priority = strtolower(
                                        trim((string) ($patient['priority_level'] ?? ''))
                                    );

                                    $priorityClass = match ($priority) {
                                        'emergency' => 'priority-emergency',
                                        'urgent' => 'priority-urgent',
                                        'semi-urgent' => 'priority-semi-urgent',
                                        default => 'priority-non-urgent'
                                    };

                                    $middleName = trim(
                                        (string) ($patient['middle_name'] ?? '')
                                    );

                                    $patientName = trim(
                                        (string) $patient['first_name'] . ' ' .
                                        ($middleName !== '' ? $middleName . ' ' : '') .
                                        (string) $patient['last_name']
                                    );
                                    ?>

                                    <tr>
                                        <td>
                                            <strong>
                                                <?= consultationEscape($patient['queue_number']); ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <div class="patient-name">
                                                <?= consultationEscape($patientName); ?>
                                            </div>

                                            <div class="patient-meta">
                                                <?= consultationEscape(
                                                    consultationAge($patient['birth_date'] ?? null)
                                                ); ?>
                                            </div>
                                        </td>

                                        <td>
                                            <?= consultationEscape($patient['patient_code']); ?>
                                        </td>

                                        <td>
                                            <span class="priority <?= $priorityClass; ?>">
                                                <?= consultationEscape($patient['priority_level']); ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= consultationEscape($patient['sex']); ?>
                                        </td>

                                        <?php if ($currentRole === 'doctor'): ?>
                                            <td>
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-clinicq"
                                                    data-queue-id="<?= (int) $patient['queue_id']; ?>"
                                                    data-patient-name="<?= consultationEscape($patientName); ?>"
                                                    data-queue-number="<?= consultationEscape($patient['queue_number']); ?>"
                                                    onclick="selectPatientFromButton(this)"
                                                >
                                                    <i class="bi bi-pencil-square" aria-hidden="true"></i>
                                                    Consult
                                                </button>
                                            </td>
                                        <?php endif; ?>
                                    </tr>

                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </section>

            <!-- DOCTOR CONSULTATION FORM -->

            <?php if ($currentRole === 'doctor'): ?>

                <section class="content-card" id="consultationForm" aria-labelledby="consultationHeading">

                    <h5 class="section-title" id="consultationHeading">
                        <i class="bi bi-journal-medical" aria-hidden="true"></i>
                        Consultation Form
                    </h5>

                    <p class="section-description">
                        Record the doctor's findings and treatment for the selected patient.
                    </p>

                    <div
                        class="patient-option mb-4"
                        id="selectedPatientInfo"
                        aria-live="polite"
                    >
                        <i class="bi bi-info-circle" aria-hidden="true"></i>

                        <div>
                            <span id="selectedPatientText">
                                Select a patient from the table above to begin.
                            </span>
                        </div>
                    </div>

                    <form method="POST" action="" id="consultationFormElement">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= consultationEscape(csrfToken()); ?>"
                        >

                        <input
                            type="hidden"
                            name="queue_id"
                            id="queue_id"
                            value="<?= consultationEscape($_POST['queue_id'] ?? ''); ?>"
                            required
                        >

                        <div class="row g-3">

                            <div class="col-12">
                                <label for="diagnosis" class="form-label">
                                    Diagnosis <span class="required-mark">*</span>
                                </label>

                                <textarea
                                    name="diagnosis"
                                    id="diagnosis"
                                    class="form-control"
                                    placeholder="Enter the patient's diagnosis..."
                                    aria-describedby="diagnosisHint"
                                    required
                                ><?= consultationEscape($_POST['diagnosis'] ?? ''); ?></textarea>

                                <div class="form-hint" id="diagnosisHint">
                                    Required. Enter the diagnosis recorded by the doctor.
                                </div>
                            </div>

                            <div class="col-12">
                                <label for="treatment_plan" class="form-label">
                                    Treatment Plan <span class="required-mark">*</span>
                                </label>

                                <textarea
                                    name="treatment_plan"
                                    id="treatment_plan"
                                    class="form-control"
                                    placeholder="Enter the recommended treatment or medical instructions..."
                                    aria-describedby="treatmentHint"
                                    required
                                ><?= consultationEscape($_POST['treatment_plan'] ?? ''); ?></textarea>

                                <div class="form-hint" id="treatmentHint">
                                    Required. Include the treatment and instructions provided by the doctor.
                                </div>
                            </div>

                            <div class="col-12">
                                <label for="prescription" class="form-label">
                                    Prescription
                                </label>

                                <textarea
                                    name="prescription"
                                    id="prescription"
                                    class="form-control"
                                    placeholder="Enter prescribed medication and instructions, if applicable..."
                                ><?= consultationEscape($_POST['prescription'] ?? ''); ?></textarea>
                            </div>

                            <div class="col-12">
                                <label for="consultation_notes" class="form-label">
                                    Consultation Notes
                                </label>

                                <textarea
                                    name="consultation_notes"
                                    id="consultation_notes"
                                    class="form-control"
                                    placeholder="Enter additional observations or notes..."
                                ><?= consultationEscape($_POST['consultation_notes'] ?? ''); ?></textarea>
                            </div>

                        </div>

                        <div class="d-flex justify-content-end flex-wrap gap-2 mt-4">

                            <button
                                type="reset"
                                class="btn-outline-clinicq"
                                id="clearConsultationButton"
                            >
                                <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                                Clear Form
                            </button>

                            <button
                                type="submit"
                                class="btn-clinicq"
                                id="saveConsultationButton"
                                <?= empty($patientsInConsultation) ? 'disabled' : ''; ?>
                            >
                                <i class="bi bi-check-circle" aria-hidden="true"></i>
                                Save Consultation
                            </button>

                        </div>

                    </form>

                </section>

            <?php else: ?>

                <section class="content-card">
                    <div class="patient-option">
                        <i class="bi bi-shield-lock" aria-hidden="true"></i>

                        <div>
                            <strong>View-only access</strong>
                            <p class="mb-0">
                                Administrators can monitor consultation records,
                                but only authorized Doctors can submit consultations.
                            </p>
                        </div>
                    </div>
                </section>

            <?php endif; ?>

            <!-- RECENT CONSULTATIONS -->

            <section class="content-card" aria-labelledby="historyHeading">

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h5 class="section-title" id="historyHeading">
                            <i class="bi bi-clock-history" aria-hidden="true"></i>
                            Recent Consultations
                        </h5>

                        <p class="section-description mb-0">
                            Latest consultation records saved in ClinicQ.
                        </p>
                    </div>

                    <span class="record-count">
                        <?= count($recentConsultations); ?> record(s)
                    </span>
                </div>

                <?php if (empty($recentConsultations)): ?>

                    <div class="empty-state">
                        <i class="bi bi-journal-medical" aria-hidden="true"></i>
                        <strong>No consultation records yet</strong>
                        <p class="mb-0">
                            Completed consultations will appear here.
                        </p>
                    </div>

                <?php else: ?>

                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th scope="col">Queue No.</th>
                                    <th scope="col">Patient</th>
                                    <th scope="col">Diagnosis</th>
                                    <th scope="col">Doctor</th>
                                    <th scope="col">Date</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($recentConsultations as $record): ?>

                                    <tr>
                                        <td>
                                            <strong>
                                                <?= consultationEscape($record['queue_number']); ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <div class="patient-name">
                                                <?= consultationEscape(
                                                    $record['first_name'] . ' ' .
                                                    $record['last_name']
                                                ); ?>
                                            </div>

                                            <div class="patient-meta">
                                                <?= consultationEscape($record['patient_code']); ?>
                                            </div>
                                        </td>

                                        <td>
                                            <?= consultationEscape($record['diagnosis']); ?>
                                        </td>

                                        <td>
                                            <?= consultationEscape($record['doctor_name']); ?>
                                        </td>

                                        <td class="text-nowrap">
                                            <?= consultationEscape(
                                                consultationDate($record['consultation_date'])
                                            ); ?>
                                        </td>
                                    </tr>

                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </section>

        </div>

    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
(function () {
    'use strict';

    const queueInput = document.getElementById('queue_id');
    const patientInfo = document.getElementById('selectedPatientInfo');
    const patientText = document.getElementById('selectedPatientText');
    const saveButton = document.getElementById('saveConsultationButton');
    const consultationForm = document.getElementById('consultationForm');
    const formElement = document.getElementById('consultationFormElement');
    const clearButton = document.getElementById('clearConsultationButton');

    function escapeHTML(value) {
        const element = document.createElement('div');
        element.textContent = String(value ?? '');
        return element.innerHTML;
    }

    window.selectPatientFromButton = function (button) {
        if (!queueInput || !patientInfo || !patientText || !saveButton) {
            return;
        }

        const queueId = button.dataset.queueId || '';
        const patientName = button.dataset.patientName || '';
        const queueNumber = button.dataset.queueNumber || '';

        if (!queueId) {
            return;
        }

        queueInput.value = queueId;

        patientText.innerHTML =
            '<strong>Selected Patient:</strong> ' +
            escapeHTML(patientName) +
            '<br>' +
            '<span>Queue Number: ' +
            escapeHTML(queueNumber) +
            '</span>' +
            '<br>' +
            '<span class="text-success">' +
            '<i class="bi bi-check-circle-fill me-1" aria-hidden="true"></i>' +
            'Ready for consultation' +
            '</span>';

        patientInfo.classList.add('selected-patient');
        saveButton.disabled = false;

        if (consultationForm) {
            consultationForm.scrollIntoView({
                behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches
                    ? 'auto'
                    : 'smooth',
                block: 'start'
            });
        }
    };

    function clearSelectedPatient() {
        if (queueInput) {
            queueInput.value = '';
        }

        if (patientText) {
            patientText.textContent =
                'Select a patient from the table above to begin.';
        }

        if (patientInfo) {
            patientInfo.classList.remove('selected-patient');
        }

        if (saveButton) {
            saveButton.disabled = true;
        }
    }

    if (clearButton && formElement) {
        clearButton.addEventListener('click', function () {
            window.setTimeout(clearSelectedPatient, 0);
        });
    }

    if (formElement) {
        formElement.addEventListener('submit', function (event) {
            const queueId = queueInput ? queueInput.value.trim() : '';

            if (!queueId) {
                event.preventDefault();
                alert('Please select a patient from the consultation list first.');

                if (consultationForm) {
                    consultationForm.scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                }

                return;
            }

            const confirmed = window.confirm(
                'Save this consultation and mark the patient as Completed?'
            );

            if (!confirmed) {
                event.preventDefault();
            }
        });
    }

    /*
     * Restore selected-patient information if the form was submitted
     * but validation or database processing returned an error.
     */
    if (queueInput && queueInput.value && patientText && patientInfo && saveButton) {
        patientText.textContent =
            'A patient was selected for this submission. Please verify the patient in the table above.';

        patientInfo.classList.add('selected-patient');
        saveButton.disabled = false;
    }

})();
</script>

</body>
</html>
