<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'receptionist']);

$user = currentUser();

$errors = [];
$success = '';
$editingPatient = null;

$formData = [
    'first_name' => '',
    'middle_name' => '',
    'last_name' => '',
    'birth_date' => '',
    'sex' => '',
    'contact_number' => '',
    'address' => '',
    'emergency_contact_name' => '',
    'emergency_contact_number' => ''
];

/*
|--------------------------------------------------------------------------
| PATIENT CODE GENERATOR
|--------------------------------------------------------------------------
*/

function generatePatientCode(PDO $pdo): string
{
    do {
        $code = 'PAT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM patients
            WHERE patient_code = :code
        ");

        $stmt->execute(['code' => $code]);

    } while ((int) $stmt->fetchColumn() > 0);

    return $code;
}

/*
|--------------------------------------------------------------------------
| AUDIT LOG
|--------------------------------------------------------------------------
*/

function logPatientActivity(
    PDO $pdo,
    int $userId,
    string $action,
    int $patientId,
    string $description
): void {
    $stmt = $pdo->prepare("
        INSERT INTO audit_logs (
            user_id,
            action,
            table_name,
            record_id,
            description,
            ip_address
        )
        VALUES (
            :user_id,
            :action,
            'patients',
            :record_id,
            :description,
            :ip_address
        )
    ");

    $stmt->execute([
        'user_id' => $userId,
        'action' => $action,
        'record_id' => $patientId,
        'description' => $description,
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
    ]);
}

/*
|--------------------------------------------------------------------------
| LOAD PATIENT FOR EDITING
|--------------------------------------------------------------------------
*/

if (isset($_GET['edit']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $editId = filter_var($_GET['edit'], FILTER_VALIDATE_INT);

    if (!$editId || $editId < 1) {
        $errors[] = 'Invalid patient record.';
    } else {
        $stmt = $pdo->prepare("
            SELECT *
            FROM patients
            WHERE patient_id = :id
        ");

        $stmt->execute(['id' => $editId]);
        $editingPatient = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($editingPatient) {
            foreach ($formData as $key => $value) {
                $formData[$key] = (string) ($editingPatient[$key] ?? '');
            }
        } else {
            $errors[] = 'Patient record was not found.';
        }
    }
}

/*
|--------------------------------------------------------------------------
| PROCESS FORM
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verifyCsrf();

    $rawPatientId = trim((string) ($_POST['patient_id'] ?? ''));

    $patientId = $rawPatientId === ''
        ? null
        : filter_var($rawPatientId, FILTER_VALIDATE_INT);

    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $middleName = trim((string) ($_POST['middle_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $birthDate = trim((string) ($_POST['birth_date'] ?? ''));
    $sex = trim((string) ($_POST['sex'] ?? ''));
    $contactNumber = trim((string) ($_POST['contact_number'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));
    $emergencyName = trim((string) ($_POST['emergency_contact_name'] ?? ''));
    $emergencyNumber = trim((string) ($_POST['emergency_contact_number'] ?? ''));

    $formData = [
        'first_name' => $firstName,
        'middle_name' => $middleName,
        'last_name' => $lastName,
        'birth_date' => $birthDate,
        'sex' => $sex,
        'contact_number' => $contactNumber,
        'address' => $address,
        'emergency_contact_name' => $emergencyName,
        'emergency_contact_number' => $emergencyNumber
    ];

    /*
    |--------------------------------------------------------------------------
    | VALIDATION
    |--------------------------------------------------------------------------
    */

    if (
        $rawPatientId !== '' &&
        ($patientId === false || $patientId < 1)
    ) {
        $errors[] = 'Invalid patient record.';
    }

    if ($firstName === '') {
        $errors[] = 'First name is required.';
    }

    if ($lastName === '') {
        $errors[] = 'Last name is required.';
    }

    if ($birthDate === '') {
        $errors[] = 'Date of birth is required.';
    } else {
        $date = DateTime::createFromFormat('!Y-m-d', $birthDate);

        if (!$date || $date->format('Y-m-d') !== $birthDate) {
            $errors[] = 'Please enter a valid date of birth.';
        } elseif ($birthDate > date('Y-m-d')) {
            $errors[] = 'Date of birth cannot be in the future.';
        }
    }

    if (!in_array($sex, ['Male', 'Female', 'Other'], true)) {
        $errors[] = 'Please select a valid sex.';
    }

    if (
        mb_strlen($firstName) > 100 ||
        mb_strlen($middleName) > 100 ||
        mb_strlen($lastName) > 100 ||
        mb_strlen($emergencyName) > 100
    ) {
        $errors[] = 'Names must not exceed 100 characters.';
    }

    if (
        mb_strlen($contactNumber) > 50 ||
        mb_strlen($emergencyNumber) > 50
    ) {
        $errors[] = 'Contact numbers must not exceed 50 characters.';
    }

    if (mb_strlen($address) > 1000) {
        $errors[] = 'Address must not exceed 1,000 characters.';
    }

    /*
    |--------------------------------------------------------------------------
    | SAVE RECORD
    |--------------------------------------------------------------------------
    */

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            if ($patientId !== null) {

                // Confirm the patient exists before updating.
                $check = $pdo->prepare("
                    SELECT patient_id
                    FROM patients
                    WHERE patient_id = :id
                    FOR UPDATE
                ");

                $check->execute(['id' => $patientId]);

                if (!$check->fetchColumn()) {
                    throw new RuntimeException('Patient record was not found.');
                }

                $stmt = $pdo->prepare("
                    UPDATE patients
                    SET
                        first_name = :first_name,
                        middle_name = :middle_name,
                        last_name = :last_name,
                        birth_date = :birth_date,
                        sex = :sex,
                        contact_number = :contact_number,
                        address = :address,
                        emergency_contact_name = :emergency_name,
                        emergency_contact_number = :emergency_number,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE patient_id = :patient_id
                ");

                $stmt->execute([
                    'first_name' => $firstName,
                    'middle_name' => $middleName ?: null,
                    'last_name' => $lastName,
                    'birth_date' => $birthDate,
                    'sex' => $sex,
                    'contact_number' => $contactNumber ?: null,
                    'address' => $address ?: null,
                    'emergency_name' => $emergencyName ?: null,
                    'emergency_number' => $emergencyNumber ?: null,
                    'patient_id' => $patientId
                ]);

                logPatientActivity(
                    $pdo,
                    (int) $user['user_id'],
                    'UPDATE',
                    $patientId,
                    'Updated patient information for ' . $firstName . ' ' . $lastName
                );

                $message = 'Patient information updated successfully.';

            } else {

                $patientCode = generatePatientCode($pdo);

                $stmt = $pdo->prepare("
                    INSERT INTO patients (
                        patient_code,
                        first_name,
                        middle_name,
                        last_name,
                        birth_date,
                        sex,
                        contact_number,
                        address,
                        emergency_contact_name,
                        emergency_contact_number,
                        created_by
                    )
                    VALUES (
                        :patient_code,
                        :first_name,
                        :middle_name,
                        :last_name,
                        :birth_date,
                        :sex,
                        :contact_number,
                        :address,
                        :emergency_name,
                        :emergency_number,
                        :created_by
                    )
                    RETURNING patient_id
                ");

                $stmt->execute([
                    'patient_code' => $patientCode,
                    'first_name' => $firstName,
                    'middle_name' => $middleName ?: null,
                    'last_name' => $lastName,
                    'birth_date' => $birthDate,
                    'sex' => $sex,
                    'contact_number' => $contactNumber ?: null,
                    'address' => $address ?: null,
                    'emergency_name' => $emergencyName ?: null,
                    'emergency_number' => $emergencyNumber ?: null,
                    'created_by' => (int) $user['user_id']
                ]);

                $newPatientId = (int) $stmt->fetchColumn();

                logPatientActivity(
                    $pdo,
                    (int) $user['user_id'],
                    'CREATE',
                    $newPatientId,
                    'Registered new patient ' . $patientCode
                );

                $message = 'Patient registered successfully. Patient Code: ' . $patientCode;
            }

            $pdo->commit();

            header(
                'Location: register-patient.php?success=' . urlencode($message)
            );
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('ClinicQ patient registration: ' . $e->getMessage());

            if (
                $e instanceof PDOException &&
                $e->getCode() === '23505'
            ) {
                $errors[] = 'A duplicate patient code was detected. Please try again.';
            } elseif ($e instanceof RuntimeException) {
                $errors[] = $e->getMessage();
            } else {
                $errors[] = 'Unable to save the patient record. Please try again.';
            }
        }
    }

    if ($patientId !== null && $patientId !== false) {
        $editingPatient = ['patient_id' => $patientId];
    }
}

/*
|--------------------------------------------------------------------------
| SUCCESS MESSAGE
|--------------------------------------------------------------------------
*/

if (isset($_GET['success'])) {
    $success = trim((string) $_GET['success']);
}

/*
|--------------------------------------------------------------------------
| PATIENT SEARCH
|--------------------------------------------------------------------------
*/

$search = trim((string) ($_GET['search'] ?? ''));

$sql = "
    SELECT
        patient_id,
        patient_code,
        first_name,
        middle_name,
        last_name,
        birth_date,
        sex,
        contact_number,
        created_at
    FROM patients
";

$params = [];

if ($search !== '') {
    $sql .= "
        WHERE
            patient_code ILIKE :search
            OR first_name ILIKE :search
            OR middle_name ILIKE :search
            OR last_name ILIKE :search
            OR CONCAT(first_name, ' ', last_name) ILIKE :search
    ";

    $params['search'] = '%' . $search . '%';
}

$sql .= "
    ORDER BY created_at DESC, patient_id DESC
    LIMIT 100
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$patients = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| PATIENT STATISTICS
|--------------------------------------------------------------------------
*/

$totalPatients = (int) $pdo->query("
    SELECT COUNT(*) FROM patients
")->fetchColumn();

$todayPatients = (int) $pdo->query("
    SELECT COUNT(*)
    FROM patients
    WHERE created_at::date = CURRENT_DATE
")->fetchColumn();

$malePatients = (int) $pdo->query("
    SELECT COUNT(*)
    FROM patients
    WHERE sex = 'Male'
")->fetchColumn();

$femalePatients = (int) $pdo->query("
    SELECT COUNT(*)
    FROM patients
    WHERE sex = 'Female'
")->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Register Patient | ClinicQ</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --navy: #263b50;
            --navy-dark: #1d3043;
            --blue: #526f8a;
            --blue-soft: #eaf1f7;
            --background: #f5f7fa;
            --surface: #ffffff;
            --text: #303c49;
            --muted: #657383;
            --border: #dce3eb;
            --green: #28633d;
            --red: #a13f3f;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        html,
        body {
            width: 100%;
            min-height: 100%;
            margin: 0;
            padding: 0;
        }

        body {
            overflow-x: hidden;
            background: var(--background);
            color: var(--text);
            font-family: 'Inter', sans-serif;
            font-size: 15px;
        }

        button,
        input,
        select,
        textarea {
            font: inherit;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 3px solid #315f91 !important;
            outline-offset: 3px;
        }

        /* MAIN LAYOUT */

        .app-layout {
            display: flex !important;
            flex-direction: row !important;
            flex-wrap: nowrap !important;
            align-items: stretch !important;
            width: 100% !important;
            min-height: 100vh;
            margin: 0 !important;
            padding: 0 !important;
            gap: 0 !important;
        }

        .app-layout > aside.sidebar {
            flex: 0 0 255px !important;
            width: 255px !important;
            min-width: 255px !important;
            max-width: 255px !important;
            height: 100vh;
            position: sticky !important;
            top: 0 !important;
            align-self: flex-start;
            margin: 0 !important;
            z-index: 20;
        }

        .app-layout > main.main-content {
            display: block !important;
            flex: 1 1 0% !important;
            width: 0 !important;
            min-width: 0 !important;
            max-width: none !important;
            min-height: 100vh;
            margin: 0 !important;
            padding: 30px !important;
            overflow-x: hidden;
            background: var(--background);
        }

        /* PAGE HEADER */

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .page-heading h2 {
            margin: 0;
            color: var(--navy);
            font-size: 25px;
            font-weight: 750;
            letter-spacing: -.5px;
        }

        .page-heading p {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        /* BUTTONS */

        .btn-primary-custom,
        .btn-light-custom,
        .voice-toggle {
            min-height: 44px;
            padding: 10px 16px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 650;
        }

        .btn-primary-custom {
            border: 1px solid var(--navy);
            background: var(--navy);
            color: #ffffff;
        }

        .btn-primary-custom:hover {
            border-color: var(--navy-dark);
            background: var(--navy-dark);
            color: #ffffff;
        }

        .btn-light-custom {
            border: 1px solid var(--border);
            background: #ffffff;
            color: var(--text);
        }

        .btn-light-custom:hover {
            background: var(--blue-soft);
            color: var(--navy);
        }

        .voice-toggle {
            border: 1px solid var(--blue);
            background: #ffffff;
            color: var(--navy);
        }

        .voice-toggle[aria-pressed="true"] {
            background: var(--blue-soft);
            border-color: var(--navy);
        }

        /* STATISTICS */

        .stat-card,
        .content-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: 0 2px 10px rgba(35, 59, 83, .035);
        }

        .stat-card {
            height: 100%;
            padding: 20px;
        }

        .stat-icon {
            width: 44px;
            height: 44px;
            display: grid;
            place-items: center;
            border-radius: 10px;
            background: var(--blue-soft);
            color: var(--blue);
            font-size: 20px;
        }

        .stat-label {
            margin-top: 14px;
            color: var(--muted);
            font-size: 14px;
            font-weight: 600;
        }

        .stat-number {
            margin-top: 4px;
            color: var(--navy);
            font-size: 27px;
            font-weight: 750;
            font-variant-numeric: tabular-nums;
        }

        /* CONTENT PANELS */

        .content-card {
            margin-top: 22px;
            padding: 24px;
        }

        .section-title {
            color: var(--navy);
            font-size: 17px;
            font-weight: 750;
        }

        .section-subtitle {
            margin-top: 5px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .form-section-heading {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 27px 0 17px;
            padding-bottom: 12px;
            border-bottom: 1px solid var(--border);
            color: var(--navy);
            font-size: 15px;
            font-weight: 750;
        }

        .form-section-heading i {
            font-size: 18px;
        }

        /* FORM */

        .form-label {
            display: inline-block;
            margin-bottom: 8px;
            color: #344657;
            font-size: 14px;
            font-weight: 650;
        }

        .form-control,
        .form-select {
            min-height: 48px;
            padding: 11px 13px;
            border: 1px solid #cbd5df;
            border-radius: 8px;
            background-color: #ffffff;
            color: var(--text);
            font-size: 15px;
        }

        textarea.form-control {
            min-height: 100px;
            resize: vertical;
        }

        .form-control::placeholder {
            color: #748190;
            opacity: 1;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(82, 111, 138, .15);
        }

        .form-hint {
            margin-top: 6px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.5;
        }

        .required-note {
            color: var(--red);
            font-size: 13px;
        }

        /* ALERTS */

        .alert {
            border-radius: 9px;
            font-size: 14px;
            line-height: 1.6;
        }

        /* TABLE */

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .patient-table {
            width: 100%;
            margin: 15px 0 0;
            white-space: nowrap;
            vertical-align: middle;
        }

        .patient-table thead th {
            padding: 14px;
            border-bottom: 1px solid var(--border);
            background: #f5f8fb;
            color: #526171;
            font-size: 12px;
            font-weight: 750;
            letter-spacing: .3px;
            text-transform: uppercase;
        }

        .patient-table tbody td {
            padding: 15px 14px;
            border-color: var(--border);
            color: var(--text);
            font-size: 14px;
        }

        .patient-table tbody tr:hover {
            background: #f9fbfd;
        }

        .patient-code {
            color: var(--blue);
            font-weight: 750;
        }

        .patient-name {
            color: var(--navy);
            font-weight: 650;
        }

        .gender-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            background: var(--blue-soft);
            color: var(--navy);
            font-size: 13px;
            font-weight: 650;
        }

        .action-btn {
            display: inline-grid;
            width: 40px;
            height: 40px;
            place-items: center;
            border: 1px solid #d7e2ed;
            border-radius: 8px;
            background: var(--blue-soft);
            color: var(--navy);
            text-decoration: none;
            font-size: 17px;
        }

        .action-btn:hover {
            background: var(--navy);
            color: #ffffff;
        }

        .empty-state {
            padding: 40px 15px;
            color: var(--muted);
            text-align: center;
            white-space: normal;
        }

        .empty-state i {
            display: block;
            margin-bottom: 12px;
            font-size: 30px;
        }

        /* SEARCH */

        .search-form {
            display: flex;
            gap: 8px;
            width: 100%;
            max-width: 420px;
        }

        .search-form .form-control {
            min-width: 0;
        }

        .search-form button,
        .search-form a {
            min-width: 45px;
        }

        /* VOICE GUIDANCE */

        .voice-status {
            color: var(--muted);
            font-size: 12px;
        }

        /* RESPONSIVE */

        @media (max-width: 992px) {
            .app-layout > main.main-content {
                padding: 23px !important;
            }
        }

        @media (max-width: 768px) {
            .app-layout > main.main-content {
                padding: 18px 14px !important;
            }

            .content-card {
                padding: 18px;
            }

            .page-heading h2 {
                font-size: 22px;
            }

            .stat-card {
                padding: 16px;
            }
        }

        @media (max-width: 600px) {
            .app-layout {
                flex-direction: column !important;
            }

            .app-layout > aside.sidebar {
                position: relative !important;
                width: 100% !important;
                min-width: 100% !important;
                max-width: 100% !important;
                height: auto !important;
                flex: 0 0 auto !important;
            }

            .app-layout > main.main-content {
                width: 100% !important;
                min-width: 0 !important;
                flex: 1 1 auto !important;
            }

            .search-form {
                max-width: none;
            }

            .page-heading {
                align-items: flex-start;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                animation-duration: .01ms !important;
                transition-duration: .01ms !important;
            }
        }
    </style>
</head>

<body>

<div class="app-layout">

    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="main-content">

        <!-- PAGE HEADING -->

        <div class="page-heading">

            <div>
                <h2>Patient Registration</h2>
                <p>Register new patients and manage existing patient records.</p>
            </div>

            <div class="d-flex flex-wrap gap-2">

                <button
                    type="button"
                    class="voice-toggle"
                    id="patientVoiceToggle"
                    aria-pressed="false"
                    aria-label="Turn voice guidance on"
                >
                    <i class="bi bi-volume-up me-1"></i>
                    Voice Guidance: Off
                </button>

                <button
                    type="button"
                    class="btn btn-primary-custom"
                    id="registerPatientButton"
                >
                    <i class="bi bi-person-plus me-2"></i>
                    Register Patient
                </button>

            </div>

        </div>

        <p class="voice-status mb-3" id="patientVoiceStatus" aria-live="polite">
            Voice guidance is off. Turn it on to hear form labels when you focus on a field.
        </p>

        <!-- ALERTS -->

        <?php if ($success): ?>
            <div class="alert alert-success" role="status">
                <i class="bi bi-check-circle me-2"></i>
                <?= e($success) ?>
            </div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="alert alert-danger" role="alert">
                <strong>Please check the following:</strong>
                <ul class="mb-0 mt-2">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- STATISTICS -->

        <div class="row g-3">

            <div class="col-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-icon">
                        <i class="bi bi-people-fill"></i>
                    </div>
                    <div class="stat-label">Total Patients</div>
                    <div class="stat-number"><?= number_format($totalPatients) ?></div>
                </div>
            </div>

            <div class="col-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-icon">
                        <i class="bi bi-person-plus-fill"></i>
                    </div>
                    <div class="stat-label">Registered Today</div>
                    <div class="stat-number"><?= number_format($todayPatients) ?></div>
                </div>
            </div>

            <div class="col-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-icon">
                        <i class="bi bi-gender-male"></i>
                    </div>
                    <div class="stat-label">Male Patients</div>
                    <div class="stat-number"><?= number_format($malePatients) ?></div>
                </div>
            </div>

            <div class="col-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-icon">
                        <i class="bi bi-gender-female"></i>
                    </div>
                    <div class="stat-label">Female Patients</div>
                    <div class="stat-number"><?= number_format($femalePatients) ?></div>
                </div>
            </div>

        </div>

        <!-- PATIENT FORM -->

        <section class="content-card" id="patientForm" aria-labelledby="patientFormTitle">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">

                <div>
                    <div class="section-title" id="patientFormTitle">
                        <?= $editingPatient ? 'Update Patient Information' : 'New Patient Information' ?>
                    </div>

                    <div class="section-subtitle">
                        Enter the patient's personal and contact information.
                        Fields marked with <span class="required-note">*</span> are required.
                    </div>
                </div>

                <?php if ($editingPatient): ?>
                    <a href="register-patient.php" class="btn btn-light-custom">
                        <i class="bi bi-x-lg me-1"></i>
                        Cancel Editing
                    </a>
                <?php endif; ?>

            </div>

            <form
                method="POST"
                action="register-patient.php<?= $editingPatient ? '?edit=' . (int) $editingPatient['patient_id'] : '' ?>"
                class="mt-3"
                id="patientRegistrationForm"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrfToken()) ?>"
                >

                <?php if ($editingPatient): ?>
                    <input
                        type="hidden"
                        name="patient_id"
                        value="<?= (int) $editingPatient['patient_id'] ?>"
                    >
                <?php endif; ?>

                <!-- PERSONAL INFORMATION -->

                <div class="form-section-heading">
                    <i class="bi bi-person"></i>
                    Personal Information
                </div>

                <div class="row g-3">

                    <div class="col-md-4">
                        <label for="first_name" class="form-label">
                            First Name <span class="text-danger">*</span>
                        </label>
                        <input
                            type="text"
                            id="first_name"
                            name="first_name"
                            class="form-control"
                            value="<?= e($formData['first_name']) ?>"
                            maxlength="100"
                            autocomplete="given-name"
                            required
                        >
                    </div>

                    <div class="col-md-4">
                        <label for="middle_name" class="form-label">
                            Middle Name
                        </label>
                        <input
                            type="text"
                            id="middle_name"
                            name="middle_name"
                            class="form-control"
                            value="<?= e($formData['middle_name']) ?>"
                            maxlength="100"
                            autocomplete="additional-name"
                        >
                    </div>

                    <div class="col-md-4">
                        <label for="last_name" class="form-label">
                            Last Name <span class="text-danger">*</span>
                        </label>
                        <input
                            type="text"
                            id="last_name"
                            name="last_name"
                            class="form-control"
                            value="<?= e($formData['last_name']) ?>"
                            maxlength="100"
                            autocomplete="family-name"
                            required
                        >
                    </div>

                    <div class="col-md-4">
                        <label for="birth_date" class="form-label">
                            Date of Birth <span class="text-danger">*</span>
                        </label>
                        <input
                            type="date"
                            id="birth_date"
                            name="birth_date"
                            class="form-control"
                            value="<?= e($formData['birth_date']) ?>"
                            max="<?= date('Y-m-d') ?>"
                            autocomplete="bday"
                            required
                        >
                        <div class="form-hint">Use the patient's actual date of birth.</div>
                    </div>

                    <div class="col-md-4">
                        <label for="sex" class="form-label">
                            Sex <span class="text-danger">*</span>
                        </label>
                        <select
                            name="sex"
                            id="sex"
                            class="form-select"
                            required
                        >
                            <option value="">Select sex</option>
                            <option value="Male" <?= $formData['sex'] === 'Male' ? 'selected' : '' ?>>Male</option>
                            <option value="Female" <?= $formData['sex'] === 'Female' ? 'selected' : '' ?>>Female</option>
                            <option value="Other" <?= $formData['sex'] === 'Other' ? 'selected' : '' ?>>Other</option>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label for="contact_number" class="form-label">
                            Contact Number
                        </label>
                        <input
                            type="tel"
                            id="contact_number"
                            name="contact_number"
                            class="form-control"
                            value="<?= e($formData['contact_number']) ?>"
                            maxlength="50"
                            placeholder="e.g. 09XXXXXXXXX"
                            autocomplete="tel"
                        >
                    </div>

                    <div class="col-12">
                        <label for="address" class="form-label">
                            Complete Address
                        </label>
                        <textarea
                            id="address"
                            name="address"
                            class="form-control"
                            rows="3"
                            maxlength="1000"
                            placeholder="House number, street, barangay, city"
                            autocomplete="street-address"
                        ><?= e($formData['address']) ?></textarea>
                    </div>

                </div>

                <!-- EMERGENCY CONTACT -->

                <div class="form-section-heading">
                    <i class="bi bi-person-hearts"></i>
                    Emergency Contact
                </div>

                <div class="row g-3">

                    <div class="col-md-6">
                        <label for="emergency_contact_name" class="form-label">
                            Emergency Contact Name
                        </label>
                        <input
                            type="text"
                            id="emergency_contact_name"
                            name="emergency_contact_name"
                            class="form-control"
                            value="<?= e($formData['emergency_contact_name']) ?>"
                            maxlength="100"
                            placeholder="Full name"
                        >
                    </div>

                    <div class="col-md-6">
                        <label for="emergency_contact_number" class="form-label">
                            Emergency Contact Number
                        </label>
                        <input
                            type="tel"
                            id="emergency_contact_number"
                            name="emergency_contact_number"
                            class="form-control"
                            value="<?= e($formData['emergency_contact_number']) ?>"
                            maxlength="50"
                            placeholder="Contact number"
                        >
                    </div>

                </div>

                <!-- FORM ACTIONS -->

                <div class="d-flex justify-content-end flex-wrap gap-2 mt-4">

                    <?php if ($editingPatient): ?>

                        <a href="register-patient.php" class="btn btn-light-custom">
                            Cancel
                        </a>

                        <button type="submit" class="btn btn-primary-custom">
                            <i class="bi bi-save me-2"></i>
                            Update Patient
                        </button>

                    <?php else: ?>

                        <button type="reset" class="btn btn-light-custom">
                            <i class="bi bi-arrow-counterclockwise me-1"></i>
                            Clear Form
                        </button>

                        <button type="submit" class="btn btn-primary-custom">
                            <i class="bi bi-person-check me-2"></i>
                            Save Patient
                        </button>

                    <?php endif; ?>

                </div>

            </form>

        </section>

        <!-- REGISTERED PATIENTS -->

        <section class="content-card" aria-labelledby="registeredPatientsTitle">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">

                <div>
                    <div class="section-title" id="registeredPatientsTitle">
                        Registered Patients
                    </div>
                    <div class="section-subtitle">
                        Showing up to 100 of the most recently registered patient records.
                    </div>
                </div>

                <form
                    method="GET"
                    action="register-patient.php"
                    class="search-form"
                    role="search"
                >

                    <label for="patientSearch" class="visually-hidden">
                        Search patients
                    </label>

                    <input
                        type="search"
                        id="patientSearch"
                        name="search"
                        class="form-control"
                        placeholder="Search patient..."
                        value="<?= e($search) ?>"
                    >

                    <button
                        type="submit"
                        class="btn btn-primary-custom"
                        aria-label="Search patients"
                    >
                        <i class="bi bi-search" aria-hidden="true"></i>
                    </button>

                    <?php if ($search !== ''): ?>
                        <a
                            href="register-patient.php"
                            class="btn btn-light-custom d-flex align-items-center justify-content-center"
                            aria-label="Clear patient search"
                        >
                            <i class="bi bi-x-lg" aria-hidden="true"></i>
                        </a>
                    <?php endif; ?>

                </form>

            </div>

            <div class="table-responsive">

                <table class="table patient-table">

                    <caption class="visually-hidden">
                        Registered patient records with patient code, name, date of birth, sex, contact number, registration date, and edit action.
                    </caption>

                    <thead>
                        <tr>
                            <th scope="col">Patient Code</th>
                            <th scope="col">Patient Name</th>
                            <th scope="col">Date of Birth</th>
                            <th scope="col">Sex</th>
                            <th scope="col">Contact Number</th>
                            <th scope="col">Registered</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$patients): ?>

                        <tr>
                            <td colspan="7">
                                <div class="empty-state">
                                    <i class="bi bi-person-x" aria-hidden="true"></i>
                                    <strong class="d-block">No patient records found.</strong>
                                    <span>Register a patient or try another search.</span>
                                </div>
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($patients as $patient): ?>

                            <?php
                                $patientName = trim(
                                    $patient['first_name'] . ' ' .
                                    ($patient['middle_name']
                                        ? $patient['middle_name'] . ' '
                                        : '') .
                                    $patient['last_name']
                                );

                                $birthDateDisplay = '—';
                                if (!empty($patient['birth_date'])) {
                                    $birthTimestamp = strtotime((string) $patient['birth_date']);
                                    if ($birthTimestamp !== false) {
                                        $birthDateDisplay = date('M d, Y', $birthTimestamp);
                                    }
                                }

                                $registeredDisplay = '—';
                                if (!empty($patient['created_at'])) {
                                    $registeredTimestamp = strtotime((string) $patient['created_at']);
                                    if ($registeredTimestamp !== false) {
                                        $registeredDisplay = date('M d, Y', $registeredTimestamp);
                                    }
                                }
                            ?>

                            <tr>

                                <td class="patient-code">
                                    <?= e($patient['patient_code']) ?>
                                </td>

                                <td>
                                    <div class="patient-name">
                                        <?= e($patientName) ?>
                                    </div>
                                </td>

                                <td>
                                    <?= e($birthDateDisplay) ?>
                                </td>

                                <td>
                                    <span class="gender-badge">
                                        <?= e($patient['sex']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e($patient['contact_number'] ?: '—') ?>
                                </td>

                                <td>
                                    <?= e($registeredDisplay) ?>
                                </td>

                                <td>
                                    <a
                                        href="register-patient.php?edit=<?= (int) $patient['patient_id'] ?>"
                                        class="action-btn"
                                        aria-label="Edit patient record"
                                        title="Edit patient"
                                    >
                                        <i class="bi bi-pencil-square" aria-hidden="true"></i>
                                    </a>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

        <!-- FOOTER -->

        <footer
            class="d-flex justify-content-between flex-wrap gap-2 mt-4 pt-3"
            style="border-top:1px solid var(--border); color:var(--muted); font-size:12px;"
        >

            <span>
                <strong style="color:var(--navy)">ClinicQ</strong>
                · Patient Registration
            </span>

            <span>
                © <?= date('Y') ?> · Santo Tomas, Batangas
            </span>

        </footer>

    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function () {

    /*
    |--------------------------------------------------------------------------
    | SCROLL TO REGISTRATION FORM
    |--------------------------------------------------------------------------
    */

    const registerButton = document.getElementById('registerPatientButton');
    const patientForm = document.getElementById('patientForm');

    if (registerButton && patientForm) {
        registerButton.addEventListener('click', function () {
            patientForm.scrollIntoView({
                behavior: 'smooth',
                block: 'start'
            });

            const firstField = document.getElementById('first_name');

            if (firstField) {
                firstField.focus({ preventScroll: true });
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | OPTIONAL VOICE GUIDANCE
    |--------------------------------------------------------------------------
    | Reads field labels and control names only.
    | Does not read patient input values or private patient information.
    |--------------------------------------------------------------------------
    */

    const voiceToggle = document.getElementById('patientVoiceToggle');
    const voiceStatus = document.getElementById('patientVoiceStatus');

    if (!voiceToggle || !voiceStatus) {
        return;
    }

    let voiceEnabled = false;

    function stopSpeech() {
        if ('speechSynthesis' in window) {
            window.speechSynthesis.cancel();
        }
    }

    function speakLabel(text) {
        if (
            !voiceEnabled ||
            !text ||
            !('speechSynthesis' in window)
        ) {
            return;
        }

        stopSpeech();

        const utterance = new SpeechSynthesisUtterance(text);
        utterance.lang = 'en-PH';
        utterance.rate = 0.9;
        utterance.pitch = 1;

        window.speechSynthesis.speak(utterance);
    }

    voiceToggle.addEventListener('click', function () {

        voiceEnabled = !voiceEnabled;

        voiceToggle.setAttribute(
            'aria-pressed',
            voiceEnabled ? 'true' : 'false'
        );

        if (voiceEnabled) {
            voiceToggle.innerHTML =
                '<i class="bi bi-volume-up-fill me-1" aria-hidden="true"></i> Voice Guidance: On';

            voiceToggle.setAttribute(
                'aria-label',
                'Turn voice guidance off'
            );

            voiceStatus.textContent =
                'Voice guidance is on. Focus on a form field to hear its label.';

            speakLabel('Voice guidance is now on.');

        } else {
            stopSpeech();

            voiceToggle.innerHTML =
                '<i class="bi bi-volume-up me-1" aria-hidden="true"></i> Voice Guidance: Off';

            voiceToggle.setAttribute(
                'aria-label',
                'Turn voice guidance on'
            );

            voiceStatus.textContent =
                'Voice guidance is off.';
        }
    });

    document.addEventListener('focusin', function (event) {

        if (!voiceEnabled) {
            return;
        }

        const target = event.target;

        if (!(target instanceof HTMLElement)) {
            return;
        }

        if (
            !target.matches(
                'input:not([type="hidden"]), select, textarea, button, a'
            )
        ) {
            return;
        }

        // Do not read entered values or patient details.
        let labelText = '';

        if (target.labels && target.labels.length > 0) {
            labelText = Array.from(target.labels)
                .map(label => label.textContent.trim())
                .filter(Boolean)
                .join('. ');
        }

        if (!labelText) {
            labelText = target.getAttribute('aria-label') || '';
        }

        if (!labelText && target.id === 'patientVoiceToggle') {
            labelText = 'Voice guidance toggle';
        }

        if (!labelText && target.id === 'registerPatientButton') {
            labelText = 'Register patient button';
        }

        if (!labelText && target.id === 'patientSearch') {
            labelText = 'Search patients';
        }

        if (!labelText && target.tagName === 'BUTTON') {
            labelText = target.textContent.trim();
        }

        if (labelText) {
            speakLabel(labelText);
        }
    });

    // Stop speech when the page is being hidden.
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            stopSpeech();
        }
    });

});
</script>

</body>
</html>
