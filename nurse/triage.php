<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'nurse']);

$user = currentUser();

$errors = [];
$success = '';

$priorities = [
    'Emergency',
    'Urgent',
    'Semi-Urgent',
    'Non-Urgent'
];

$stats = [
    'total' => 0,
    'emergency' => 0,
    'urgent' => 0,
    'semi_urgent' => 0,
    'non_urgent' => 0
];

$patients = [];
$recentAssessments = [];

$patientSearch = '';

if (isset($_GET['patient_search']) && is_scalar($_GET['patient_search'])) {
    $patientSearch = trim((string) $_GET['patient_search']);
}

/*
|--------------------------------------------------------------------------
| FORM VALUE HELPER
|--------------------------------------------------------------------------
*/

$old = static function (string $field, string $default = ''): string {
    $value = $_POST[$field] ?? $default;

    return is_scalar($value) ? (string) $value : $default;
};

/*
|--------------------------------------------------------------------------
| NUMERIC INPUT VALIDATION
|--------------------------------------------------------------------------
*/

$triageNumericValue = static function (
    string $field,
    string $label,
    array &$errors,
    ?float $minimum = null,
    ?float $maximum = null
): ?float {
    $rawValue = $_POST[$field] ?? '';

    if (!is_scalar($rawValue)) {
        $errors[] = $label . ' must be a valid number.';
        return null;
    }

    $value = trim((string) $rawValue);

    if ($value === '') {
        return null;
    }

    if (!is_numeric($value)) {
        $errors[] = $label . ' must be a valid number.';
        return null;
    }

    $number = (float) $value;

    if (!is_finite($number)) {
        $errors[] = $label . ' must be a valid number.';
        return null;
    }

    if ($minimum !== null && $number < $minimum) {
        $errors[] = $label . ' is below the allowed input range.';
    }

    if ($maximum !== null && $number > $maximum) {
        $errors[] = $label . ' is above the allowed input range.';
    }

    return $number;
};

/*
|--------------------------------------------------------------------------
| DISPLAY HELPERS
|--------------------------------------------------------------------------
*/

$priorityClass = static function (string $priority): string {
    return match (strtolower($priority)) {
        'emergency' => 'priority-emergency',
        'urgent' => 'priority-urgent',
        'semi-urgent' => 'priority-semi',
        'non-urgent' => 'priority-non',
        default => 'priority-default'
    };
};

$formatDate = static function (?string $date): string {
    if (!$date) {
        return '—';
    }

    $timestamp = strtotime($date);

    return $timestamp !== false
        ? date('M d, Y h:i A', $timestamp)
        : '—';
};

$calculateAge = static function (?string $birthDate): ?int {
    if (!$birthDate) {
        return null;
    }

    try {
        $date = new DateTimeImmutable($birthDate);
        $today = new DateTimeImmutable('today');

        if ($date > $today) {
            return null;
        }

        return $date->diff($today)->y;

    } catch (Throwable $e) {
        return null;
    }
};

/*
|--------------------------------------------------------------------------
| SAVE TRIAGE ASSESSMENT
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {

        $errors[] = 'Your session has expired. Please refresh the page and try again.';

    } else {

        $patientId = filter_var(
            $_POST['patient_id'] ?? '',
            FILTER_VALIDATE_INT
        );

        $chiefComplaint = trim($old('chief_complaint'));
        $symptoms = trim($old('symptoms'));
        $bloodPressure = trim($old('blood_pressure'));
        $priorityLevel = trim($old('priority_level'));
        $triageNotes = trim($old('triage_notes'));

        $temperature = $triageNumericValue(
            'temperature',
            'Temperature',
            $errors,
            20,
            50
        );

        $heartRate = $triageNumericValue(
            'heart_rate',
            'Heart rate',
            $errors,
            1,
            300
        );

        $respiratoryRate = $triageNumericValue(
            'respiratory_rate',
            'Respiratory rate',
            $errors,
            1,
            100
        );

        $oxygenSaturation = $triageNumericValue(
            'oxygen_saturation',
            'Oxygen saturation',
            $errors,
            0,
            100
        );

        $weight = $triageNumericValue(
            'weight',
            'Weight',
            $errors,
            0.1,
            500
        );

        if (!$patientId || $patientId < 1) {
            $errors[] = 'Please select a registered patient.';
        }

        if ($chiefComplaint === '') {
            $errors[] = 'Chief complaint is required.';
        }

        if (strlen($chiefComplaint) > 2000) {
            $errors[] = 'Chief complaint must not exceed 2,000 characters.';
        }

        if (strlen($symptoms) > 2000) {
            $errors[] = 'Symptoms must not exceed 2,000 characters.';
        }

        if (!in_array($priorityLevel, $priorities, true)) {
            $errors[] = 'Please select a valid priority level.';
        }

        if (strlen($bloodPressure) > 50) {
            $errors[] = 'Blood pressure entry is too long.';
        }

        if (
            $bloodPressure !== ''
            && !preg_match('/^\d{1,3}\s*\/\s*\d{1,3}$/', $bloodPressure)
        ) {
            $errors[] = 'Enter blood pressure in the format 120/80.';
        }

        if (strlen($triageNotes) > 5000) {
            $errors[] = 'Triage notes must not exceed 5,000 characters.';
        }

        if (!$errors) {

            try {

                $insert = $pdo->prepare("
                    SELECT public.fn_create_triage_assessment(
                        CAST(:patient_id AS integer),
                        CAST(:assessed_by AS integer),
                        CAST(:chief_complaint AS text),
                        CAST(:symptoms AS text),
                        CAST(:temperature AS numeric),
                        CAST(:blood_pressure AS character varying),
                        CAST(:heart_rate AS integer),
                        CAST(:respiratory_rate AS integer),
                        CAST(:oxygen_saturation AS numeric),
                        CAST(:weight AS numeric),
                        CAST(:priority_level AS character varying),
                        CAST(:triage_notes AS text),
                        CAST(:ip_address AS character varying)
                    )
                ");

                $insert->execute([
                    ':patient_id' => (int) $patientId,
                    ':assessed_by' => (int) $user['user_id'],
                    ':chief_complaint' => $chiefComplaint,
                    ':symptoms' => $symptoms !== '' ? $symptoms : null,
                    ':temperature' => $temperature,
                    ':blood_pressure' => $bloodPressure !== '' ? $bloodPressure : null,
                    ':heart_rate' => $heartRate !== null ? (int) $heartRate : null,
                    ':respiratory_rate' => $respiratoryRate !== null ? (int) $respiratoryRate : null,
                    ':oxygen_saturation' => $oxygenSaturation,
                    ':weight' => $weight,
                    ':priority_level' => $priorityLevel,
                    ':triage_notes' => $triageNotes !== '' ? $triageNotes : null,
                    ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
                ]);

                $triageId = $insert->fetchColumn();

                if (!$triageId) {
                    throw new RuntimeException(
                        'The triage assessment function did not return an ID.'
                    );
                }

                header('Location: triage.php?saved=1');
                exit;

            } catch (Throwable $e) {

                error_log(
                    'ClinicQ triage function error: ' . $e->getMessage()
                );

                $errors[] = 'Unable to save the assessment. Please check the information and try again.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| SUCCESS MESSAGE
|--------------------------------------------------------------------------
*/

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $success = 'Patient triage assessment successfully saved.';
}

/*
|--------------------------------------------------------------------------
| REGISTERED PATIENTS - MEMORY-SAFE SEARCH
|--------------------------------------------------------------------------
| Never fetch all 250,000 patients into PHP memory.
| Search requires at least two characters.
| A maximum of 50 matching patients is returned.
|--------------------------------------------------------------------------
*/

$selectedPatientId = filter_var(
    $_POST['patient_id'] ?? '',
    FILTER_VALIDATE_INT
);

$searchTerm = $patientSearch;

if (
    $searchTerm === ''
    && $selectedPatientId
    && $selectedPatientId > 0
) {
    // Preserve the selected patient after a validation error.
    $selectedStatement = $pdo->prepare("
        SELECT
            patient_id,
            patient_code,
            first_name,
            middle_name,
            last_name,
            birth_date,
            sex
        FROM patients
        WHERE patient_id = :patient_id
        LIMIT 1
    ");

    $selectedStatement->execute([
        ':patient_id' => (int) $selectedPatientId
    ]);

    $selectedPatient = $selectedStatement->fetch(PDO::FETCH_ASSOC);

    if ($selectedPatient) {
        $patients[] = $selectedPatient;
    }

} elseif (strlen($searchTerm) >= 2) {

    $patientsStatement = $pdo->prepare("
        SELECT
            patient_id,
            patient_code,
            first_name,
            middle_name,
            last_name,
            birth_date,
            sex
        FROM patients
        WHERE
            patient_code ILIKE :code_search
            OR first_name ILIKE :first_search
            OR middle_name ILIKE :middle_search
            OR last_name ILIKE :last_search
        ORDER BY last_name ASC, first_name ASC
        LIMIT 50
    ");

    $likeTerm = '%' . $searchTerm . '%';

    $patientsStatement->execute([
        ':code_search' => $likeTerm,
        ':first_search' => $likeTerm,
        ':middle_search' => $likeTerm,
        ':last_search' => $likeTerm
    ]);

    $patients = $patientsStatement->fetchAll(PDO::FETCH_ASSOC);

    // If validation failed, make sure the selected patient remains available.
    if ($selectedPatientId && $selectedPatientId > 0) {

        $foundSelectedPatient = false;

        foreach ($patients as $patient) {
            if ((int) $patient['patient_id'] === (int) $selectedPatientId) {
                $foundSelectedPatient = true;
                break;
            }
        }

        if (!$foundSelectedPatient) {

            $selectedStatement = $pdo->prepare("
                SELECT
                    patient_id,
                    patient_code,
                    first_name,
                    middle_name,
                    last_name,
                    birth_date,
                    sex
                FROM patients
                WHERE patient_id = :patient_id
                LIMIT 1
            ");

            $selectedStatement->execute([
                ':patient_id' => (int) $selectedPatientId
            ]);

            $selectedPatient = $selectedStatement->fetch(PDO::FETCH_ASSOC);

            if ($selectedPatient) {
                array_unshift($patients, $selectedPatient);
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| TODAY'S TRIAGE STATISTICS
|--------------------------------------------------------------------------
*/

$statsStatement = $pdo->query("
    SELECT
        COUNT(*) AS total,

        COUNT(*) FILTER (
            WHERE priority_level = 'Emergency'
        ) AS emergency,

        COUNT(*) FILTER (
            WHERE priority_level = 'Urgent'
        ) AS urgent,

        COUNT(*) FILTER (
            WHERE priority_level = 'Semi-Urgent'
        ) AS semi_urgent,

        COUNT(*) FILTER (
            WHERE priority_level = 'Non-Urgent'
        ) AS non_urgent

    FROM triage_assessments
    WHERE assessed_at >= CURRENT_DATE
      AND assessed_at < CURRENT_DATE + INTERVAL '1 day'
");

$stats = array_merge(
    $stats,
    $statsStatement->fetch(PDO::FETCH_ASSOC) ?: []
);

/*
|--------------------------------------------------------------------------
| RECENT ASSESSMENTS
|--------------------------------------------------------------------------
*/

$recentStatement = $pdo->query("
    SELECT
        t.triage_id,
        t.chief_complaint,
        t.priority_level,
        t.assessment_status,
        t.assessed_at,

        p.patient_code,
        p.first_name,
        p.middle_name,
        p.last_name,

        u.full_name AS nurse_name

    FROM triage_assessments t

    INNER JOIN patients p
        ON t.patient_id = p.patient_id

    INNER JOIN users u
        ON t.assessed_by = u.user_id

    ORDER BY t.assessed_at DESC, t.triage_id DESC

    LIMIT 20
");

$recentAssessments = $recentStatement->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Patient Triage | ClinicQ</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet"
    >

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <link href="../assets/css/style.css" rel="stylesheet">

    <style>
        :root {
            --clinicq-navy: #263b50;
            --clinicq-navy-dark: #1d3043;
            --clinicq-blue: #4d7fa8;
            --clinicq-blue-light: #edf4fa;
            --clinicq-bg: #f4f7fb;
            --clinicq-border: #e3eaf1;
            --clinicq-text: #34475a;
            --clinicq-muted: #687d91;
        }

        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            min-height: 100%;
            width: 100%;
            overflow-x: hidden;
        }

        body {
            background: var(--clinicq-bg);
            color: var(--clinicq-text);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            font-size: 16px;
        }

        button,
        input,
        select,
        textarea {
            font: inherit;
        }

        .app-layout {
            display: grid !important;
            grid-template-columns: 270px minmax(0, 1fr) !important;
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
            float: none !important;
            transform: none !important;
            width: 270px !important;
            min-width: 270px !important;
            max-width: 270px !important;
            height: 100vh;
            min-height: 100vh;
            margin: 0 !important;
            z-index: 10;
        }

        .app-layout > main.main-content {
            grid-column: 2 !important;
            grid-row: 1 !important;
            position: relative !important;
            display: block;
            width: 100% !important;
            min-width: 0 !important;
            max-width: none !important;
            min-height: 100vh;
            margin: 0 !important;
            padding: 28px 30px !important;
            overflow: visible;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
            margin-bottom: 22px;
        }

        .page-heading h2 {
            color: var(--clinicq-navy);
            font-size: 28px;
            font-weight: 700;
            margin: 0 0 6px;
        }

        .page-heading p {
            color: var(--clinicq-muted);
            font-size: 16px;
            margin: 0;
        }

        .today-date {
            color: #536b80;
            font-size: 14px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 9px;
            padding: 10px 14px;
        }

        .accessibility-bar {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 9px;
            padding: 13px 15px;
            margin-bottom: 20px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 11px;
        }

        .accessibility-label {
            color: var(--clinicq-navy);
            font-size: 15px;
            font-weight: 700;
            margin-right: 5px;
        }

        .accessibility-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-height: 44px;
            padding: 9px 13px;
            color: #405970;
            background: #fff;
            border: 1px solid #d6e0e9;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }

        .accessibility-button:hover,
        .accessibility-button[aria-pressed="true"] {
            color: var(--clinicq-navy);
            background: var(--clinicq-blue-light);
            border-color: #8eacc6;
        }

        .accessibility-button:disabled {
            opacity: .6;
            cursor: not-allowed;
        }

        .accessibility-button:focus-visible,
        button:focus-visible,
        a:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 3px solid #e2a83e !important;
            outline-offset: 3px;
        }

        .accessibility-status {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border: 0;
        }

        .stat-card {
            height: 100%;
            padding: 19px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(38, 59, 80, .025);
        }

        .stat-label {
            color: var(--clinicq-muted);
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 7px;
        }

        .stat-value {
            color: var(--clinicq-navy);
            font-size: 29px;
            line-height: 1.2;
            font-weight: 700;
        }

        .stat-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 46px;
            height: 46px;
            border-radius: 10px;
            background: var(--clinicq-blue-light);
            color: var(--clinicq-blue);
            font-size: 21px;
            flex-shrink: 0;
        }

        .stat-emergency .stat-icon {
            background: #fff0ef;
            color: #a83232;
        }

        .stat-urgent .stat-icon {
            background: #fff4e5;
            color: #98530e;
        }

        .stat-semi .stat-icon {
            background: #fff8df;
            color: #806516;
        }

        .stat-non .stat-icon {
            background: #eaf5ee;
            color: #326c45;
        }

        .content-card {
            padding: 25px;
            margin-bottom: 20px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 13px;
            box-shadow: 0 2px 8px rgba(38, 59, 80, .025);
        }

        .section-heading {
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--clinicq-navy);
            font-size: 18px;
            font-weight: 700;
            margin-bottom: 6px;
        }

        .section-heading i {
            color: var(--clinicq-blue);
            font-size: 20px;
        }

        .section-subtitle {
            color: var(--clinicq-muted);
            font-size: 15px;
            line-height: 1.6;
            margin-bottom: 20px;
        }

        .form-section-title {
            display: flex;
            align-items: center;
            gap: 9px;
            color: var(--clinicq-navy);
            font-size: 17px;
            font-weight: 700;
            margin-bottom: 16px;
        }

        .form-section-title i {
            color: var(--clinicq-blue);
            font-size: 19px;
        }

        .form-label {
            display: block;
            color: #40576d;
            font-size: 16px;
            font-weight: 600;
            margin-bottom: 8px;
        }

        .form-control,
        .form-select {
            min-height: 50px;
            padding: 11px 14px;
            color: var(--clinicq-text);
            background-color: #fff;
            border: 1px solid #d3dee8;
            border-radius: 8px;
            font-size: 16px;
        }

        .form-control::placeholder {
            color: #718396;
            opacity: 1;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #83a9c9;
            box-shadow: 0 0 0 3px rgba(77, 127, 168, .13);
        }

        textarea.form-control {
            min-height: 110px;
            resize: vertical;
        }

        .form-hint {
            color: var(--clinicq-muted);
            font-size: 14px;
            line-height: 1.5;
            margin-top: 7px;
        }

        .section-divider {
            border: 0;
            border-top: 1px solid #e9eef3;
            margin: 27px 0;
        }

        .assessed-by-field {
            background: #f3f6f9 !important;
            color: #52677b !important;
        }

        .priority-option {
            display: flex;
            align-items: center;
            gap: 11px;
            min-height: 62px;
            height: 100%;
            padding: 13px;
            background: #fff;
            border: 1px solid var(--clinicq-border);
            border-radius: 9px;
            cursor: pointer;
        }

        .priority-option:hover {
            background: #f8fbfd;
            border-color: #a9bfd2;
        }

        .priority-option:has(input:checked) {
            background: #f0f6fb;
            border-color: #6f9bbd;
            box-shadow: 0 0 0 2px rgba(77, 127, 168, .08);
        }

        .priority-option input {
            width: 20px;
            height: 20px;
            accent-color: var(--clinicq-blue);
            flex-shrink: 0;
        }

        .priority-option-text {
            color: #40576d;
            font-size: 15px;
            font-weight: 600;
        }

        .priority-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 7px 11px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: 700;
            white-space: nowrap;
        }

        .priority-emergency {
            background: #fdebea;
            color: #a83232;
        }

        .priority-urgent {
            background: #fff0df;
            color: #925014;
        }

        .priority-semi {
            background: #fff7dc;
            color: #806516;
        }

        .priority-non {
            background: #eaf5ee;
            color: #326c45;
        }

        .priority-default {
            background: #edf1f5;
            color: #52677b;
        }

        .priority-guidance {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 15px;
            color: #435d73;
            background: #f2f7fb;
            border: 1px solid #dce8f1;
            border-radius: 9px;
            font-size: 15px;
            line-height: 1.7;
        }

        .priority-guidance i {
            color: var(--clinicq-blue);
            font-size: 19px;
            margin-top: 1px;
        }

        .btn-clinicq,
        .btn-outline-clinicq {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 48px;
            padding: 11px 18px;
            border-radius: 8px;
            font-size: 15px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }

        .btn-clinicq {
            color: #fff;
            background: var(--clinicq-navy);
            border: 1px solid var(--clinicq-navy);
        }

        .btn-clinicq:hover {
            color: #fff;
            background: var(--clinicq-navy-dark);
            border-color: var(--clinicq-navy-dark);
        }

        .btn-clinicq:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .btn-outline-clinicq {
            color: #405970;
            background: #fff;
            border: 1px solid #d3dee8;
        }

        .btn-outline-clinicq:hover {
            color: var(--clinicq-navy);
            background: #f4f7fa;
            border-color: #c3d1de;
        }

        .table-responsive {
            width: 100%;
        }

        .table {
            width: 100%;
            margin-bottom: 0;
            font-size: 15px;
            vertical-align: middle;
        }

        .table thead th {
            padding: 14px 12px;
            color: #52677b;
            background: #f5f8fb;
            border-bottom: 1px solid var(--clinicq-border);
            font-size: 14px;
            font-weight: 700;
            white-space: nowrap;
        }

        .table tbody td {
            padding: 15px 12px;
            color: #40576d;
            border-color: #e9eef3;
        }

        .table tbody tr:last-child td {
            border-bottom: 0;
        }

        .table tbody tr:hover {
            background: #fafcfe;
        }

        .patient-name {
            color: var(--clinicq-navy);
            font-weight: 600;
            font-size: 15px;
        }

        .patient-code {
            color: #687d91;
            font-size: 13px;
            margin-top: 4px;
        }

        .assessment-status {
            display: inline-block;
            padding: 7px 11px;
            color: #326c45;
            background: #eaf5ee;
            border-radius: 20px;
            font-size: 13px;
            font-weight: 700;
            white-space: nowrap;
        }

        .empty-state {
            padding: 35px 15px;
            color: #687d91;
            text-align: center;
        }

        .empty-state i {
            display: block;
            color: #91a5b7;
            font-size: 35px;
            margin-bottom: 12px;
        }

        .record-count {
            padding: 8px 12px;
            color: #52677b;
            background: #f0f4f8;
            border-radius: 20px;
            font-size: 14px;
            font-weight: 600;
        }

        .alert {
            border-radius: 9px;
            font-size: 15px;
            line-height: 1.6;
        }

        .alert ul {
            padding-left: 21px;
        }

        body.cq-high-contrast {
            color: #111;
            background: #fff;
        }

        body.cq-high-contrast .content-card,
        body.cq-high-contrast .stat-card,
        body.cq-high-contrast .accessibility-bar {
            color: #111;
            background: #fff;
            border: 2px solid #333;
        }

        body.cq-high-contrast .page-heading h2,
        body.cq-high-contrast .section-heading,
        body.cq-high-contrast .form-section-title,
        body.cq-high-contrast .stat-value,
        body.cq-high-contrast .patient-name {
            color: #000;
        }

        body.cq-high-contrast .form-label,
        body.cq-high-contrast .section-subtitle,
        body.cq-high-contrast .stat-label,
        body.cq-high-contrast .table tbody td {
            color: #222;
        }

        body.cq-high-contrast .form-control,
        body.cq-high-contrast .form-select {
            color: #000;
            background: #fff;
            border: 2px solid #333;
        }

        body.cq-high-contrast .btn-clinicq {
            color: #fff;
            background: #000;
            border-color: #000;
        }

        body.cq-high-contrast .priority-guidance {
            color: #111;
            background: #fff;
            border: 2px solid #333;
        }

        body.cq-large-text {
            font-size: 18px;
        }

        body.cq-large-text .page-heading h2 {
            font-size: 32px;
        }

        body.cq-large-text .page-heading p,
        body.cq-large-text .section-subtitle,
        body.cq-large-text .form-label,
        body.cq-large-text .form-control,
        body.cq-large-text .form-select,
        body.cq-large-text .table,
        body.cq-large-text .stat-label,
        body.cq-large-text .priority-guidance {
            font-size: 18px;
        }

        body.cq-large-text .form-control,
        body.cq-large-text .form-select {
            min-height: 56px;
        }

        body.cq-large-text textarea.form-control {
            min-height: 125px;
        }

        @media (max-width: 1100px) {
            .app-layout {
                grid-template-columns: 245px minmax(0, 1fr) !important;
            }

            .app-layout > aside.sidebar,
            .app-layout > .sidebar {
                width: 245px !important;
                min-width: 245px !important;
                max-width: 245px !important;
            }

            .app-layout > main.main-content {
                padding: 23px 20px !important;
            }
        }

        @media (max-width: 768px) {
            .app-layout {
                grid-template-columns: 220px minmax(0, 1fr) !important;
            }

            .app-layout > aside.sidebar,
            .app-layout > .sidebar {
                width: 220px !important;
                min-width: 220px !important;
                max-width: 220px !important;
            }

            .app-layout > main.main-content {
                padding: 18px 13px !important;
            }

            .content-card {
                padding: 18px;
            }

            .page-heading h2 {
                font-size: 25px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-value {
                font-size: 25px;
            }

            .accessibility-label {
                width: 100%;
            }
        }

        @media (max-width: 480px) {
            .app-layout {
                grid-template-columns: 1fr !important;
            }

            .app-layout > aside.sidebar,
            .app-layout > .sidebar {
                position: relative !important;
                width: 100% !important;
                min-width: 0 !important;
                max-width: none !important;
                height: auto;
                min-height: 0;
            }

            .app-layout > main.main-content {
                grid-column: 1 !important;
                grid-row: 2 !important;
                padding: 16px 12px !important;
            }

            .today-date {
                display: none;
            }

            .content-card {
                padding: 15px;
            }

            .stat-label {
                font-size: 13px;
            }

            .stat-icon {
                width: 37px;
                height: 37px;
                font-size: 17px;
            }

            .accessibility-button {
                flex: 1 1 auto;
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

    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="main-content">

        <div class="page-heading">
            <div>
                <h2>Patient Triage</h2>
                <p>
                    Assess patient complaints, record vital signs, and assign clinical priority.
                </p>
            </div>

            <div class="today-date">
                <i class="bi bi-calendar3 me-1"></i>
                <?= e(date('F d, Y')) ?>
            </div>
        </div>

        <!-- ACCESSIBILITY CONTROLS -->

        <section class="accessibility-bar" aria-label="Accessibility settings">

            <span class="accessibility-label">
                <i class="bi bi-universal-access me-1"></i>
                Accessibility
            </span>

            <button
                type="button"
                class="accessibility-button"
                id="voiceToggle"
                aria-pressed="false"
            >
                <i class="bi bi-volume-up"></i>
                <span id="voiceToggleText">Voice Guidance: Off</span>
            </button>

            <button
                type="button"
                class="accessibility-button"
                id="decreaseText"
                aria-label="Decrease text size"
            >
                <i class="bi bi-dash-lg"></i>
                A-
            </button>

            <button
                type="button"
                class="accessibility-button"
                id="increaseText"
                aria-label="Increase text size"
            >
                <i class="bi bi-plus-lg"></i>
                A+
            </button>

            <button
                type="button"
                class="accessibility-button"
                id="contrastToggle"
                aria-pressed="false"
            >
                <i class="bi bi-circle-half"></i>
                High Contrast
            </button>

            <button
                type="button"
                class="accessibility-button"
                id="repeatSpeech"
            >
                <i class="bi bi-arrow-repeat"></i>
                Repeat
            </button>

            <button
                type="button"
                class="accessibility-button"
                id="resetAccessibility"
            >
                <i class="bi bi-arrow-counterclockwise"></i>
                Reset
            </button>

            <span
                id="voiceAnnouncement"
                class="accessibility-status"
                aria-live="polite"
                aria-atomic="true"
            ></span>

        </section>

        <!-- SUCCESS MESSAGE -->

        <?php if ($success): ?>
            <div class="alert alert-success border-0" role="status">
                <i class="bi bi-check-circle-fill me-2"></i>
                <?= e($success) ?>
            </div>
        <?php endif; ?>

        <!-- ERROR MESSAGE -->

        <?php if ($errors): ?>
            <div class="alert alert-danger border-0" role="alert">

                <strong>
                    <i class="bi bi-exclamation-circle me-1"></i>
                    Please check the following:
                </strong>

                <ul class="mb-0 mt-2">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>

            </div>
        <?php endif; ?>

        <!-- STATISTICS -->

        <div class="row g-3 mb-4">

            <div class="col-xl col-md-4 col-6">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Assessed Today</div>
                            <div class="stat-value">
                                <?= number_format((int) $stats['total']) ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-clipboard2-pulse"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl col-md-4 col-6">
                <div class="stat-card stat-emergency">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Emergency</div>
                            <div class="stat-value">
                                <?= number_format((int) $stats['emergency']) ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-exclamation-octagon"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl col-md-4 col-6">
                <div class="stat-card stat-urgent">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Urgent</div>
                            <div class="stat-value">
                                <?= number_format((int) $stats['urgent']) ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-exclamation-triangle"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl col-md-4 col-6">
                <div class="stat-card stat-semi">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Semi-Urgent</div>
                            <div class="stat-value">
                                <?= number_format((int) $stats['semi_urgent']) ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-clock-history"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl col-md-4 col-6">
                <div class="stat-card stat-non">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Non-Urgent</div>
                            <div class="stat-value">
                                <?= number_format((int) $stats['non_urgent']) ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-check-circle"></i>
                        </div>
                    </div>
                </div>
            </div>

        </div>

        <!-- NEW TRIAGE ASSESSMENT -->

        <section class="content-card">

            <div class="section-heading">
                <i class="bi bi-clipboard2-plus"></i>
                New Triage Assessment
            </div>

            <div class="section-subtitle">
                Enter the patient's information and assessment details.
                Fields marked with <span class="text-danger">*</span> are required.
            </div>

            <!-- PATIENT SEARCH -->

            <form method="GET" action="triage.php" class="mb-4">

                <label for="patient_search" class="form-label">
                    Search Registered Patient
                </label>

                <div class="input-group">
                    <input
                        type="search"
                        name="patient_search"
                        id="patient_search"
                        class="form-control"
                        placeholder="Enter patient code or name..."
                        value="<?= e($patientSearch) ?>"
                        minlength="2"
                    >

                    <button type="submit" class="btn-clinicq">
                        <i class="bi bi-search"></i>
                        Search
                    </button>

                    <a href="triage.php" class="btn-outline-clinicq">
                        Clear
                    </a>
                </div>

                <div class="form-hint">
                    Enter at least two characters. Search results are limited to 50 patients.
                </div>

            </form>

            <!-- TRIAGE FORM -->

            <form
                method="POST"
                action="triage.php<?= $patientSearch !== '' ? '?patient_search=' . urlencode($patientSearch) : '' ?>"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrfToken()) ?>"
                >

                <!-- PATIENT INFORMATION -->

                <div class="form-section-title">
                    <i class="bi bi-person-vcard"></i>
                    Patient Information
                </div>

                <div class="row g-3">

                    <div class="col-lg-8">

                        <label for="patient_id" class="form-label">
                            Select Patient <span class="text-danger">*</span>
                        </label>

                        <select
                            name="patient_id"
                            id="patient_id"
                            class="form-select"
                            required
                        >

                            <option value="">Choose a registered patient</option>

                            <?php foreach ($patients as $patient): ?>

                                <?php
                                $middle = !empty($patient['middle_name'])
                                    ? ' ' . $patient['middle_name']
                                    : '';

                                $fullName = $patient['last_name']
                                    . ', ' . $patient['first_name']
                                    . $middle;

                                $age = $calculateAge($patient['birth_date'] ?? null);
                                ?>

                                <option
                                    value="<?= (int) $patient['patient_id'] ?>"
                                    <?= $old('patient_id') === (string) $patient['patient_id'] ? 'selected' : '' ?>
                                >
                                    <?= e($patient['patient_code']) ?>
                                    — <?= e($fullName) ?>
                                    <?php if ($age !== null): ?>
                                        (<?= $age ?> years old)
                                    <?php endif; ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <?php if ($patientSearch === ''): ?>

                            <div class="form-hint">
                                Search for a patient above using their patient code or name.
                            </div>

                        <?php elseif (strlen($patientSearch) < 2): ?>

                            <div class="form-hint">
                                Enter at least two characters to search.
                            </div>

                        <?php elseif (!$patients): ?>

                            <div class="form-hint">
                                No matching patients found. Check the patient code or name.
                            </div>

                        <?php else: ?>

                            <div class="form-hint">
                                Showing up to 50 matching patients. Select the correct patient.
                            </div>

                        <?php endif; ?>

                    </div>

                    <div class="col-lg-4">

                        <label for="assessed_by" class="form-label">
                            Assessed By
                        </label>

                        <input
                            type="text"
                            id="assessed_by"
                            class="form-control assessed-by-field"
                            value="<?= e($user['full_name'] ?? 'User') ?>"
                            readonly
                        >

                    </div>

                </div>

                <hr class="section-divider">

                <!-- CHIEF COMPLAINT AND SYMPTOMS -->

                <div class="form-section-title">
                    <i class="bi bi-chat-square-text"></i>
                    Chief Complaint and Symptoms
                </div>

                <div class="row g-3">

                    <div class="col-12">

                        <label for="chief_complaint" class="form-label">
                            Chief Complaint <span class="text-danger">*</span>
                        </label>

                        <textarea
                            name="chief_complaint"
                            id="chief_complaint"
                            class="form-control"
                            rows="2"
                            maxlength="2000"
                            placeholder="Enter the patient's main complaint..."
                            required
                        ><?= e($old('chief_complaint')) ?></textarea>

                    </div>

                    <div class="col-12">

                        <label for="symptoms" class="form-label">
                            Symptoms
                        </label>

                        <textarea
                            name="symptoms"
                            id="symptoms"
                            class="form-control"
                            rows="2"
                            maxlength="2000"
                            placeholder="Describe the symptoms reported or observed..."
                        ><?= e($old('symptoms')) ?></textarea>

                    </div>

                </div>

                <hr class="section-divider">

                <!-- VITAL SIGNS -->

                <div class="form-section-title">
                    <i class="bi bi-heart-pulse"></i>
                    Vital Signs
                </div>

                <div class="section-subtitle">
                    Enter the available measurements recorded during assessment.
                    Leave a field blank if the measurement was not taken.
                </div>

                <div class="row g-3">

                    <div class="col-lg-3 col-md-4 col-6">
                        <label for="temperature" class="form-label">
                            Temperature (°C)
                        </label>

                        <input
                            type="number"
                            step="0.1"
                            min="20"
                            max="50"
                            name="temperature"
                            id="temperature"
                            class="form-control"
                            placeholder="Example: 36.5"
                            value="<?= e($old('temperature')) ?>"
                        >
                    </div>

                    <div class="col-lg-3 col-md-4 col-6">
                        <label for="blood_pressure" class="form-label">
                            Blood Pressure (mmHg)
                        </label>

                        <input
                            type="text"
                            name="blood_pressure"
                            id="blood_pressure"
                            class="form-control"
                            maxlength="50"
                            placeholder="Example: 120/80"
                            value="<?= e($old('blood_pressure')) ?>"
                        >
                    </div>

                    <div class="col-lg-3 col-md-4 col-6">
                        <label for="heart_rate" class="form-label">
                            Heart Rate (bpm)
                        </label>

                        <input
                            type="number"
                            min="1"
                            max="300"
                            name="heart_rate"
                            id="heart_rate"
                            class="form-control"
                            placeholder="Example: 80"
                            value="<?= e($old('heart_rate')) ?>"
                        >
                    </div>

                    <div class="col-lg-3 col-md-4 col-6">
                        <label for="respiratory_rate" class="form-label">
                            Respiratory Rate (/min)
                        </label>

                        <input
                            type="number"
                            min="1"
                            max="100"
                            name="respiratory_rate"
                            id="respiratory_rate"
                            class="form-control"
                            placeholder="Example: 18"
                            value="<?= e($old('respiratory_rate')) ?>"
                        >
                    </div>

                    <div class="col-lg-3 col-md-4 col-6">
                        <label for="oxygen_saturation" class="form-label">
                            Oxygen Saturation (%)
                        </label>

                        <input
                            type="number"
                            step="0.1"
                            min="0"
                            max="100"
                            name="oxygen_saturation"
                            id="oxygen_saturation"
                            class="form-control"
                            placeholder="Example: 98"
                            value="<?= e($old('oxygen_saturation')) ?>"
                        >
                    </div>

                    <div class="col-lg-3 col-md-4 col-6">
                        <label for="weight" class="form-label">
                            Weight (kg)
                        </label>

                        <input
                            type="number"
                            step="0.1"
                            min="0.1"
                            max="500"
                            name="weight"
                            id="weight"
                            class="form-control"
                            placeholder="Example: 60"
                            value="<?= e($old('weight')) ?>"
                        >
                    </div>

                </div>

                <hr class="section-divider">

                <!-- PRIORITY LEVEL -->

                <div class="form-section-title">
                    <i class="bi bi-flag"></i>
                    Priority Level <span class="text-danger">*</span>
                </div>

                <div class="section-subtitle">
                    Select the priority level determined by the assessing nurse.
                </div>

                <div class="row g-3">

                    <?php foreach ($priorities as $priority): ?>

                        <?php
                        $radioId = 'priority_' . strtolower(
                            str_replace('-', '_', $priority)
                        );
                        ?>

                        <div class="col-xl-3 col-md-6">

                            <label
                                for="<?= e($radioId) ?>"
                                class="priority-option"
                            >

                                <input
                                    type="radio"
                                    name="priority_level"
                                    id="<?= e($radioId) ?>"
                                    value="<?= e($priority) ?>"
                                    required
                                    <?= $old('priority_level') === $priority ? 'checked' : '' ?>
                                >

                                <span class="priority-badge <?= e($priorityClass($priority)) ?>">
                                    <?= e($priority) ?>
                                </span>

                            </label>

                        </div>

                    <?php endforeach; ?>

                </div>

                <div class="priority-guidance mt-3">
                    <i class="bi bi-info-circle"></i>

                    <div>
                        <strong>Clinical reminder:</strong>
                        Emergency cases require immediate clinical attention.
                        Priority assignment must follow the clinic's approved
                        triage protocol and the nurse's clinical assessment.
                        This system records the nurse's assessment; it does not
                        independently determine a patient's clinical priority.
                    </div>
                </div>

                <hr class="section-divider">

                <!-- TRIAGE NOTES -->

                <div class="form-section-title">
                    <i class="bi bi-journal-text"></i>
                    Triage Notes
                </div>

                <div class="mb-4">

                    <label for="triage_notes" class="form-label">
                        Additional Notes
                    </label>

                    <textarea
                        name="triage_notes"
                        id="triage_notes"
                        class="form-control"
                        rows="3"
                        maxlength="5000"
                        placeholder="Enter additional observations or assessment notes..."
                    ><?= e($old('triage_notes')) ?></textarea>

                </div>

                <!-- FORM ACTIONS -->

                <div class="d-flex justify-content-end flex-wrap gap-2">

                    <a href="triage.php" class="btn-outline-clinicq">
                        <i class="bi bi-arrow-counterclockwise"></i>
                        Clear Form
                    </a>

                    <button
                        type="submit"
                        class="btn-clinicq"
                        <?= !$patients ? 'disabled' : '' ?>
                    >
                        <i class="bi bi-check-circle"></i>
                        Save Assessment
                    </button>

                </div>

            </form>

        </section>

        <!-- RECENT ASSESSMENTS -->

        <section class="content-card">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

                <div>
                    <div class="section-heading">
                        <i class="bi bi-clock-history"></i>
                        Recent Triage Assessments
                    </div>

                    <div class="section-subtitle mb-0">
                        Latest 20 patient triage records.
                    </div>
                </div>

                <span class="record-count">
                    <?= count($recentAssessments) ?> record(s)
                </span>

            </div>

            <div class="table-responsive">

                <table class="table">

                    <caption class="visually-hidden">
                        Recent patient triage assessments, including priority and assessment details.
                    </caption>

                    <thead>
                        <tr>
                            <th scope="col">Patient</th>
                            <th scope="col">Chief Complaint</th>
                            <th scope="col">Priority</th>
                            <th scope="col">Assessment Status</th>
                            <th scope="col">Assessed By</th>
                            <th scope="col">Date and Time</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if (!$recentAssessments): ?>

                            <tr>
                                <td colspan="6">
                                    <div class="empty-state">
                                        <i class="bi bi-clipboard2"></i>
                                        <strong>No triage assessments yet.</strong>

                                        <div class="small mt-2">
                                            Saved assessments will appear here.
                                        </div>
                                    </div>
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($recentAssessments as $assessment): ?>

                                <?php
                                $middle = !empty($assessment['middle_name'])
                                    ? ' ' . $assessment['middle_name']
                                    : '';

                                $patientName = $assessment['first_name']
                                    . $middle . ' '
                                    . $assessment['last_name'];
                                ?>

                                <tr>

                                    <td>
                                        <div class="patient-name">
                                            <?= e($patientName) ?>
                                        </div>

                                        <div class="patient-code">
                                            <?= e($assessment['patient_code']) ?>
                                        </div>
                                    </td>

                                    <td>
                                        <?= e($assessment['chief_complaint']) ?>
                                    </td>

                                    <td>
                                        <span class="priority-badge <?= e($priorityClass($assessment['priority_level'])) ?>">
                                            <?= e($assessment['priority_level']) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="assessment-status">
                                            <?= e($assessment['assessment_status']) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= e($assessment['nurse_name']) ?>
                                    </td>

                                    <td class="text-nowrap">
                                        <?= e($formatDate($assessment['assessed_at'])) ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
(function () {
    'use strict';

    function initClinicQAccessibility() {

        const voiceToggle = document.getElementById('voiceToggle');
        const voiceToggleText = document.getElementById('voiceToggleText');
        const decreaseText = document.getElementById('decreaseText');
        const increaseText = document.getElementById('increaseText');
        const contrastToggle = document.getElementById('contrastToggle');
        const repeatSpeech = document.getElementById('repeatSpeech');
        const resetAccessibility = document.getElementById('resetAccessibility');
        const announcement = document.getElementById('voiceAnnouncement');

        if (
            !voiceToggle ||
            !voiceToggleText ||
            !decreaseText ||
            !increaseText ||
            !contrastToggle ||
            !repeatSpeech ||
            !resetAccessibility ||
            !announcement
        ) {
            return;
        }

        let voiceEnabled = false;
        let textScale = 0;
        let lastAnnouncement = '';

        const speechAvailable =
            'speechSynthesis' in window &&
            'SpeechSynthesisUtterance' in window;

        function announce(message) {

            announcement.textContent = message;
            lastAnnouncement = message;

            if (!voiceEnabled || !speechAvailable || !message) {
                return;
            }

            try {

                window.speechSynthesis.cancel();

                const utterance = new SpeechSynthesisUtterance(message);

                utterance.lang = 'en-US';
                utterance.rate = 0.9;
                utterance.pitch = 1;
                utterance.volume = 1;

                window.speechSynthesis.speak(utterance);

            } catch (error) {
                console.error('ClinicQ voice guidance error:', error);
            }
        }

        function getFieldLabel(element) {

            if (!element) {
                return '';
            }

            let label = '';

            if (element.getAttribute('aria-label')) {
                label = element.getAttribute('aria-label');
            }

            if (!label && element.labels && element.labels.length > 0) {
                label = Array.from(element.labels)
                    .map(item => item.textContent.trim())
                    .filter(Boolean)
                    .join(', ');
            }

            if (!label) {
                const parentLabel = element.closest('label');

                if (parentLabel) {
                    label = parentLabel.textContent.trim();
                }
            }

            if (!label && element.getAttribute('placeholder')) {
                label = element.getAttribute('placeholder');
            }

            return label.replace(/\s+/g, ' ').trim();
        }

        function getFieldAnnouncement(element) {

            const label = getFieldLabel(element);

            if (!label) {
                return '';
            }

            const type = (element.type || '').toLowerCase();

            if (type === 'checkbox' || type === 'radio') {
                const state = element.checked
                    ? 'selected'
                    : 'not selected';

                return label + '. ' + state + '.';
            }

            if (element.required) {
                return label + '. Required field.';
            }

            return label + '.';
        }

        voiceToggle.addEventListener('click', function () {

            if (!speechAvailable) {

                voiceToggle.disabled = true;

                voiceToggleText.textContent =
                    'Voice Guidance Unavailable';

                announcement.textContent =
                    'Voice guidance is not supported by this browser.';

                return;
            }

            voiceEnabled = !voiceEnabled;

            voiceToggle.setAttribute(
                'aria-pressed',
                voiceEnabled ? 'true' : 'false'
            );

            voiceToggleText.textContent = voiceEnabled
                ? 'Voice Guidance: On'
                : 'Voice Guidance: Off';

            if (voiceEnabled) {

                announce(
                    'Voice guidance is now on. Focus on a form field to hear its label.'
                );

            } else {

                window.speechSynthesis.cancel();

                announcement.textContent = 'Voice guidance is off.';
            }
        });

        document.addEventListener('focusin', function (event) {

            if (!voiceEnabled) {
                return;
            }

            const element = event.target;

            if (!(element instanceof HTMLElement)) {
                return;
            }

            const isFormField = element.matches(
                'input:not([type="hidden"]), select, textarea'
            );

            const isButtonOrLink = element.matches('button, a');

            if (!isFormField && !isButtonOrLink) {
                return;
            }

            let message = '';

            if (isFormField) {
                message = getFieldAnnouncement(element);
            } else {
                message = element.textContent.trim();
            }

            if (message) {
                announce(message);
            }
        });

        increaseText.addEventListener('click', function () {

            textScale = Math.min(textScale + 1, 2);

            document.body.classList.toggle(
                'cq-large-text',
                textScale > 0
            );

            announce(
                textScale === 2
                    ? 'Largest text size selected.'
                    : 'Text size increased.'
            );
        });

        decreaseText.addEventListener('click', function () {

            textScale = Math.max(textScale - 1, 0);

            document.body.classList.toggle(
                'cq-large-text',
                textScale > 0
            );

            announce(
                textScale === 0
                    ? 'Default text size restored.'
                    : 'Text size decreased.'
            );
        });

        contrastToggle.addEventListener('click', function () {

            const enabled = document.body.classList.toggle(
                'cq-high-contrast'
            );

            contrastToggle.setAttribute(
                'aria-pressed',
                enabled ? 'true' : 'false'
            );

            announce(
                enabled
                    ? 'High contrast mode enabled.'
                    : 'High contrast mode disabled.'
            );
        });

        repeatSpeech.addEventListener('click', function () {

            if (!voiceEnabled) {
                announcement.textContent =
                    'Turn on voice guidance first.';
                return;
            }

            if (lastAnnouncement) {
                announce(lastAnnouncement);
            }
        });

        resetAccessibility.addEventListener('click', function () {

            textScale = 0;

            document.body.classList.remove(
                'cq-large-text',
                'cq-high-contrast'
            );

            contrastToggle.setAttribute(
                'aria-pressed',
                'false'
            );

            announce(
                'Accessibility display settings have been reset.'
            );
        });

        if (!speechAvailable) {

            voiceToggle.disabled = true;

            voiceToggleText.textContent =
                'Voice Guidance Unavailable';

            voiceToggle.title =
                'Your browser does not support speech synthesis.';
        }
    }

    if (document.readyState === 'loading') {

        document.addEventListener(
            'DOMContentLoaded',
            initClinicQAccessibility,
            { once: true }
        );

    } else {

        initClinicQAccessibility();
    }

})();
</script>

</body>
</html>
