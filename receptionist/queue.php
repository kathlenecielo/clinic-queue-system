<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'receptionist']);

$user = currentUser();
$isAdmin = strtolower(trim((string) ($user['role_name'] ?? ''))) === 'admin';

$errors = [];
$success = '';

$allowedStatuses = [
    'Waiting', 'Called', 'In Consultation',
    'Completed', 'Cancelled', 'No Show'
];

$receptionistStatuses = [
    'Waiting', 'Called', 'Cancelled', 'No Show'
];

$editableStatuses = $isAdmin ? $allowedStatuses : $receptionistStatuses;

$validPriorities = [
    'Emergency', 'Urgent', 'Semi-Urgent', 'Non-Urgent'
];

$perPage = 50;

/*
|--------------------------------------------------------------------------
| PAGINATION HELPERS
|--------------------------------------------------------------------------
*/

function clinicq_page(int $page, int $totalPages): int
{
    return min(max(1, $page), max(1, $totalPages));
}

function clinicq_pagination_url(array $params, string $pageKey, int $page): string
{
    $params[$pageKey] = $page;
    return 'queue.php?' . http_build_query($params);
}

/*
|--------------------------------------------------------------------------
| AUDIT LOG
|--------------------------------------------------------------------------
*/

function clinicq_queue_audit(
    PDO $pdo,
    int $userId,
    string $action,
    int $recordId,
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
            'queue_entries',
            :record_id,
            :description,
            :ip_address
        )
    ");

    $stmt->execute([
        'user_id' => $userId,
        'action' => $action,
        'record_id' => $recordId,
        'description' => $description,
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
    ]);
}

/*
|--------------------------------------------------------------------------
| PROCESS QUEUE ACTIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
     * IMPORTANT:
     * verifyCsrf() validates the token internally.
     * Do not use it inside an if condition.
     */
    verifyCsrf();

    $action = is_string($_POST['action'] ?? null)
        ? trim($_POST['action'])
        : '';

    /*
    |--------------------------------------------------------------------------
    | ADD PATIENT TO QUEUE
    |--------------------------------------------------------------------------
    */

    if ($action === 'add_queue') {

        $patientId = filter_var(
            $_POST['patient_id'] ?? '',
            FILTER_VALIDATE_INT
        );

        if (!$patientId || $patientId < 1) {
            $errors[] = 'Please select a valid patient.';
        }

        if (!$errors) {
            try {
                $pdo->beginTransaction();

                $pdo->query("
                    SELECT pg_advisory_xact_lock(
                        hashtext(CURRENT_DATE::text)
                    )
                ");

                $triageQuery = $pdo->prepare("
                    SELECT triage_id, priority_level
                    FROM triage_assessments
                    WHERE patient_id = :patient_id
                      AND assessment_status = 'Completed'
                    ORDER BY assessed_at DESC, triage_id DESC
                    LIMIT 1
                    FOR SHARE
                ");

                $triageQuery->execute([
                    'patient_id' => $patientId
                ]);

                $triage = $triageQuery->fetch(PDO::FETCH_ASSOC);

                if (!$triage) {
                    throw new RuntimeException(
                        'This patient does not have a completed triage assessment.'
                    );
                }

                $duplicateQuery = $pdo->prepare("
                    SELECT queue_id
                    FROM queue_entries
                    WHERE patient_id = :patient_id
                      AND queue_date = CURRENT_DATE
                      AND queue_status NOT IN ('Cancelled', 'No Show')
                    LIMIT 1
                ");

                $duplicateQuery->execute([
                    'patient_id' => $patientId
                ]);

                if ($duplicateQuery->fetch()) {
                    throw new RuntimeException(
                        'This patient is already in today\'s active queue.'
                    );
                }

                $numberQuery = $pdo->query("
                    SELECT COALESCE(
                        MAX(
                            CAST(
                                SUBSTRING(queue_number FROM 3)
                                AS INTEGER
                            )
                        ),
                        0
                    ) + 1
                    FROM queue_entries
                    WHERE queue_date = CURRENT_DATE
                      AND queue_number ~ '^Q-[0-9]+$'
                ");

                $nextNumber = (int) $numberQuery->fetchColumn();

                $queueNumber = 'Q-' . str_pad(
                    (string) $nextNumber,
                    3,
                    '0',
                    STR_PAD_LEFT
                );

                $insert = $pdo->prepare("
                    INSERT INTO queue_entries (
                        patient_id,
                        triage_id,
                        queue_number,
                        queue_date,
                        priority_level,
                        queue_status,
                        arrival_time,
                        created_by
                    )
                    VALUES (
                        :patient_id,
                        :triage_id,
                        :queue_number,
                        CURRENT_DATE,
                        :priority_level,
                        'Waiting',
                        CURRENT_TIMESTAMP,
                        :created_by
                    )
                    RETURNING queue_id
                ");

                $insert->execute([
                    'patient_id' => $patientId,
                    'triage_id' => $triage['triage_id'],
                    'queue_number' => $queueNumber,
                    'priority_level' => $triage['priority_level'],
                    'created_by' => $user['user_id']
                ]);

                $queueId = (int) $insert->fetchColumn();

                clinicq_queue_audit(
                    $pdo,
                    (int) $user['user_id'],
                    'CREATE',
                    $queueId,
                    'Added patient ID ' . $patientId
                        . ' to the queue as ' . $queueNumber
                        . ' with priority ' . $triage['priority_level']
                );

                $pdo->commit();

                header('Location: queue.php?added=1');
                exit;

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($e instanceof RuntimeException) {
                    $errors[] = $e->getMessage();
                } else {
                    error_log('ClinicQ queue creation error: ' . $e->getMessage());
                    $errors[] = 'Unable to add the patient to the queue. Please try again.';
                }
            }
        }

    /*
    |--------------------------------------------------------------------------
    | UPDATE QUEUE STATUS
    |--------------------------------------------------------------------------
    */

    } elseif ($action === 'update_status') {

        $queueId = filter_var(
            $_POST['queue_id'] ?? '',
            FILTER_VALIDATE_INT
        );

        $newStatus = is_string($_POST['queue_status'] ?? null)
            ? trim($_POST['queue_status'])
            : '';

        if (!$queueId || $queueId < 1) {
            $errors[] = 'Invalid queue record.';
        }

        if (!in_array($newStatus, $editableStatuses, true)) {
            $errors[] = 'You are not authorized to assign this queue status.';
        }

        if (!$errors) {
            try {
                $pdo->beginTransaction();

                $currentQuery = $pdo->prepare("
                    SELECT queue_id, queue_status, queue_number
                    FROM queue_entries
                    WHERE queue_id = :queue_id
                      AND queue_date = CURRENT_DATE
                    FOR UPDATE
                ");

                $currentQuery->execute([
                    'queue_id' => $queueId
                ]);

                $currentQueue = $currentQuery->fetch(PDO::FETCH_ASSOC);

                if (!$currentQueue) {
                    throw new RuntimeException(
                        'Queue record not found for today.'
                    );
                }

                $oldStatus = $currentQueue['queue_status'];

                if (in_array($oldStatus, ['Completed', 'Cancelled', 'No Show'], true)) {
                    throw new RuntimeException(
                        'This queue record is already closed and cannot be updated.'
                    );
                }

                if (!$isAdmin && $oldStatus === 'In Consultation') {
                    throw new RuntimeException(
                        'This patient is already in consultation. Only the doctor or administrator can manage this status.'
                    );
                }

                if ($oldStatus === $newStatus) {
                    throw new RuntimeException(
                        'The selected status is already assigned.'
                    );
                }

                $update = $pdo->prepare("
                    UPDATE queue_entries
                    SET
                        queue_status = :new_status,

                        called_at = CASE
                            WHEN :called_status = 'Called'
                            THEN COALESCE(called_at, CURRENT_TIMESTAMP)
                            ELSE called_at
                        END,

                        consultation_started_at = CASE
                            WHEN :consultation_status = 'In Consultation'
                            THEN COALESCE(
                                consultation_started_at,
                                CURRENT_TIMESTAMP
                            )
                            ELSE consultation_started_at
                        END,

                        completed_at = CASE
                            WHEN :completed_status = 'Completed'
                            THEN COALESCE(completed_at, CURRENT_TIMESTAMP)
                            ELSE completed_at
                        END

                    WHERE queue_id = :queue_id
                ");

                $update->execute([
                    'new_status' => $newStatus,
                    'called_status' => $newStatus,
                    'consultation_status' => $newStatus,
                    'completed_status' => $newStatus,
                    'queue_id' => $queueId
                ]);

                clinicq_queue_audit(
                    $pdo,
                    (int) $user['user_id'],
                    'UPDATE',
                    (int) $queueId,
                    'Queue ' . $currentQueue['queue_number']
                        . ' status changed from '
                        . $oldStatus . ' to ' . $newStatus
                );

                $pdo->commit();

                header('Location: queue.php?updated=1');
                exit;

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($e instanceof RuntimeException) {
                    $errors[] = $e->getMessage();
                } else {
                    error_log('ClinicQ queue update error: ' . $e->getMessage());
                    $errors[] = 'Unable to update the queue status. Please try again.';
                }
            }
        }

    } else {
        $errors[] = 'Invalid queue action.';
    }
}

/*
|--------------------------------------------------------------------------
| SUCCESS MESSAGES
|--------------------------------------------------------------------------
*/

if (isset($_GET['added'])) {
    $success = 'Patient successfully added to the queue.';
}

if (isset($_GET['updated'])) {
    $success = 'Queue status successfully updated.';
}

/*
|--------------------------------------------------------------------------
| SEARCH AND FILTERS
|--------------------------------------------------------------------------
*/

$search = is_string($_GET['search'] ?? null)
    ? trim($_GET['search'])
    : '';

$search = mb_substr($search, 0, 100);

$queueScope = is_string($_GET['scope'] ?? null)
    ? trim($_GET['scope'])
    : 'today';

if (!in_array($queueScope, ['today', 'all'], true)) {
    $queueScope = 'today';
}

$statusFilter = is_string($_GET['status'] ?? null)
    ? trim($_GET['status'])
    : '';

$priorityFilter = is_string($_GET['priority'] ?? null)
    ? trim($_GET['priority'])
    : '';

if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

if (!in_array($priorityFilter, $validPriorities, true)) {
    $priorityFilter = '';
}

$queuePage = max(1, (int) ($_GET['page'] ?? 1));
$eligiblePage = max(1, (int) ($_GET['eligible_page'] ?? 1));

/*
|--------------------------------------------------------------------------
| QUEUE FILTER CONDITIONS
|--------------------------------------------------------------------------
*/

$queueWhere = "
    FROM queue_entries q
    INNER JOIN patients p
        ON q.patient_id = p.patient_id
    LEFT JOIN triage_assessments t
        ON q.triage_id = t.triage_id
    LEFT JOIN users doctor
        ON q.assigned_doctor = doctor.user_id
";

if ($queueScope === 'today') {
    $queueWhere .= ' WHERE q.queue_date = CURRENT_DATE ';
} else {
    $queueWhere .= ' WHERE 1 = 1 ';
}

$queueParams = [];

if ($search !== '') {
    $queueWhere .= "
        AND (
            q.queue_number ILIKE :search_queue
            OR p.patient_code ILIKE :search_code
            OR p.first_name ILIKE :search_first
            OR p.last_name ILIKE :search_last
            OR CONCAT_WS(
                ' ',
                p.first_name,
                p.middle_name,
                p.last_name
            ) ILIKE :search_full
        )
    ";

    $searchValue = '%' . $search . '%';

    $queueParams = [
        'search_queue' => $searchValue,
        'search_code' => $searchValue,
        'search_first' => $searchValue,
        'search_last' => $searchValue,
        'search_full' => $searchValue
    ];
}

if ($statusFilter !== '') {
    $queueWhere .= " AND q.queue_status = :status ";
    $queueParams['status'] = $statusFilter;
}

if ($priorityFilter !== '') {
    $queueWhere .= " AND q.priority_level = :priority ";
    $queueParams['priority'] = $priorityFilter;
}

/*
|--------------------------------------------------------------------------
| COUNT QUEUE RECORDS
|--------------------------------------------------------------------------
*/

$queueCountStatement = $pdo->prepare("
    SELECT COUNT(*)
    " . $queueWhere
);

$queueCountStatement->execute($queueParams);

$totalQueueRecords = (int) $queueCountStatement->fetchColumn();

$totalQueuePages = max(
    1,
    (int) ceil($totalQueueRecords / $perPage)
);

$queuePage = clinicq_page($queuePage, $totalQueuePages);
$queueOffset = ($queuePage - 1) * $perPage;

/*
|--------------------------------------------------------------------------
| FETCH CURRENT QUEUE PAGE ONLY
|--------------------------------------------------------------------------
*/

$queueSql = "
    SELECT
        q.queue_id,
        q.queue_date,
        q.queue_number,
        q.priority_level,
        q.queue_status,
        q.arrival_time,
        q.called_at,
        q.consultation_started_at,
        q.completed_at,
        p.patient_id,
        p.patient_code,
        p.first_name,
        p.middle_name,
        p.last_name,
        t.chief_complaint,
        doctor.full_name AS doctor_name
    " . $queueWhere . "
    ORDER BY
        CASE q.priority_level
            WHEN 'Emergency' THEN 1
            WHEN 'Urgent' THEN 2
            WHEN 'Semi-Urgent' THEN 3
            WHEN 'Non-Urgent' THEN 4
            ELSE 5
        END,
        q.arrival_time ASC,
        q.queue_id ASC
    LIMIT :limit OFFSET :offset
";

$queueStatement = $pdo->prepare($queueSql);

foreach ($queueParams as $key => $value) {
    $queueStatement->bindValue(':' . $key, $value, PDO::PARAM_STR);
}

$queueStatement->bindValue(':limit', $perPage, PDO::PARAM_INT);
$queueStatement->bindValue(':offset', $queueOffset, PDO::PARAM_INT);

$queueStatement->execute();

$queueEntries = $queueStatement->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| PATIENTS ELIGIBLE FOR QUEUE
|--------------------------------------------------------------------------
*/

$eligibleBaseSql = "
    FROM patients p
    INNER JOIN LATERAL (
        SELECT
            t.triage_id,
            t.priority_level,
            t.assessed_at
        FROM triage_assessments t
        WHERE t.patient_id = p.patient_id
          AND t.assessment_status = 'Completed'
        ORDER BY t.assessed_at DESC, t.triage_id DESC
        LIMIT 1
    ) latest ON TRUE
    WHERE NOT EXISTS (
        SELECT 1
        FROM queue_entries q
        WHERE q.patient_id = p.patient_id
          AND q.queue_date = CURRENT_DATE
          AND q.queue_status NOT IN ('Cancelled', 'No Show')
    )
";

/*
|--------------------------------------------------------------------------
| COUNT ELIGIBLE PATIENTS
|--------------------------------------------------------------------------
*/

$eligibleCountStatement = $pdo->query("
    SELECT COUNT(*)
    " . $eligibleBaseSql
);

$totalEligiblePatients = (int) $eligibleCountStatement->fetchColumn();

$totalEligiblePages = max(
    1,
    (int) ceil($totalEligiblePatients / $perPage)
);

$eligiblePage = clinicq_page($eligiblePage, $totalEligiblePages);
$eligibleOffset = ($eligiblePage - 1) * $perPage;

/*
|--------------------------------------------------------------------------
| FETCH CURRENT ELIGIBLE PATIENT PAGE ONLY
|--------------------------------------------------------------------------
*/

$eligibleSql = "
    SELECT
        p.patient_id,
        p.patient_code,
        p.first_name,
        p.middle_name,
        p.last_name,
        latest.triage_id,
        latest.priority_level,
        latest.assessed_at
    " . $eligibleBaseSql . "
    ORDER BY
        CASE latest.priority_level
            WHEN 'Emergency' THEN 1
            WHEN 'Urgent' THEN 2
            WHEN 'Semi-Urgent' THEN 3
            WHEN 'Non-Urgent' THEN 4
            ELSE 5
        END,
        latest.assessed_at ASC,
        p.patient_id ASC
    LIMIT :limit OFFSET :offset
";

$eligibleStatement = $pdo->prepare($eligibleSql);

$eligibleStatement->bindValue(':limit', $perPage, PDO::PARAM_INT);
$eligibleStatement->bindValue(':offset', $eligibleOffset, PDO::PARAM_INT);

$eligibleStatement->execute();

$eligiblePatients = $eligibleStatement->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| QUEUE STATISTICS
|--------------------------------------------------------------------------
*/

$statsStatement = $pdo->query("
    SELECT
        COUNT(*) AS total,
        COUNT(*) FILTER (
            WHERE queue_status = 'Waiting'
        ) AS waiting,
        COUNT(*) FILTER (
            WHERE queue_status = 'Called'
        ) AS called,
        COUNT(*) FILTER (
            WHERE queue_status = 'In Consultation'
        ) AS in_consultation,
        COUNT(*) FILTER (
            WHERE queue_status = 'Completed'
        ) AS completed,
        COUNT(*) FILTER (
            WHERE priority_level = 'Emergency'
              AND queue_status NOT IN ('Completed', 'Cancelled', 'No Show')
        ) AS emergency
    FROM queue_entries
    WHERE queue_date = CURRENT_DATE
");

$stats = $statsStatement->fetch(PDO::FETCH_ASSOC) ?: [];

/*
|--------------------------------------------------------------------------
| DISPLAY HELPERS
|--------------------------------------------------------------------------
*/

function queuePriorityClass(string $priority): string
{
    return match ($priority) {
        'Emergency' => 'priority-emergency',
        'Urgent' => 'priority-urgent',
        'Semi-Urgent' => 'priority-semi-urgent',
        'Non-Urgent' => 'priority-non-urgent',
        default => 'priority-default'
    };
}

function queueStatusClass(string $status): string
{
    return match ($status) {
        'Waiting' => 'status-waiting',
        'Called' => 'status-called',
        'In Consultation' => 'status-consultation',
        'Completed' => 'status-completed',
        'Cancelled' => 'status-cancelled',
        'No Show' => 'status-noshow',
        default => 'status-default'
    };
}

function queueFormatTime(?string $date): string
{
    if (!$date) {
        return '—';
    }

    $timestamp = strtotime($date);

    return $timestamp === false
        ? '—'
        : date('h:i A', $timestamp);
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Queue Management | ClinicQ</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">

    <style>
        :root {
            --cq-navy: #263b50;
            --cq-navy-dark: #1d3043;
            --cq-blue: #526f8a;
            --cq-blue-soft: #eaf1f7;
            --cq-bg: #f5f7fa;
            --cq-text: #303c49;
            --cq-muted: #657384;
            --cq-border: #dce3eb;
        }

        *, *::before, *::after {
            box-sizing: border-box;
        }

        html, body {
            width: 100%;
            min-height: 100%;
            margin: 0;
        }

        body {
            overflow-x: hidden;
            background: var(--cq-bg);
            color: var(--cq-text);
            font-family: 'Inter', sans-serif;
            font-size: 14px;
        }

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

        .app-layout > aside.sidebar,
        .app-layout > .sidebar {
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
            background: var(--cq-bg);
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 24px;
        }

        .page-heading h2 {
            margin: 0;
            color: var(--cq-navy);
            font-size: 26px;
            font-weight: 750;
            letter-spacing: -.5px;
        }

        .page-heading p {
            margin: 7px 0 0;
            color: var(--cq-muted);
            font-size: 14px;
            line-height: 1.5;
        }

        .today-label,
        .voice-toggle {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            min-height: 42px;
            padding: 9px 13px;
            border: 1px solid var(--cq-border);
            border-radius: 8px;
            background: #fff;
            color: var(--cq-navy);
            font-size: 13px;
            font-weight: 600;
        }

        .voice-toggle:hover,
        .voice-toggle[aria-pressed="true"] {
            border-color: var(--cq-blue);
            background: var(--cq-blue-soft);
        }

        .stat-card,
        .content-card {
            background: #fff;
            border: 1px solid var(--cq-border);
            border-radius: 12px;
            box-shadow: 0 2px 10px rgba(35, 59, 83, .035);
        }

        .stat-card {
            height: 100%;
            padding: 18px;
        }

        .stat-label {
            color: var(--cq-muted);
            font-size: 13px;
            font-weight: 600;
        }

        .stat-value {
            margin-top: 6px;
            color: var(--cq-navy);
            font-size: 28px;
            font-weight: 750;
            font-variant-numeric: tabular-nums;
        }

        .stat-icon {
            display: grid;
            width: 44px;
            height: 44px;
            flex-shrink: 0;
            place-items: center;
            border-radius: 10px;
            background: var(--cq-blue-soft);
            color: var(--cq-blue);
            font-size: 19px;
        }

        .emergency-stat .stat-icon {
            background: #fbe9e7;
            color: #a94442;
        }

        .emergency-stat .stat-value {
            color: #a94442;
        }

        .content-card {
            margin-bottom: 22px;
            padding: 23px;
        }

        .section-title {
            color: var(--cq-navy);
            font-size: 17px;
            font-weight: 700;
        }

        .section-subtitle {
            margin-top: 5px;
            color: var(--cq-muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .queue-count {
            padding: 7px 11px;
            border-radius: 20px;
            background: var(--cq-blue-soft);
            color: var(--cq-blue);
            font-size: 12px;
            font-weight: 700;
        }

        .form-label {
            margin-bottom: 8px;
            color: #425365;
            font-size: 14px;
            font-weight: 650;
        }

        .form-control,
        .form-select {
            min-height: 46px;
            padding: 10px 13px;
            border: 1px solid #cbd5df;
            border-radius: 8px;
            background-color: #fff;
            color: var(--cq-text);
            font-size: 14px;
        }

        .form-control::placeholder {
            color: #68798a;
            opacity: 1;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: var(--cq-blue);
            box-shadow: 0 0 0 3px rgba(82, 111, 138, .16);
        }

        .status-form {
            min-width: 155px;
        }

        .form-text {
            margin-top: 7px;
            color: var(--cq-muted);
            font-size: 13px;
        }

        .btn-clinicq {
            min-height: 46px;
            padding: 10px 16px;
            border: 1px solid var(--cq-navy);
            border-radius: 8px;
            background: var(--cq-navy);
            color: #fff;
            font-size: 14px;
            font-weight: 650;
        }

        .btn-clinicq:hover {
            border-color: var(--cq-navy-dark);
            background: var(--cq-navy-dark);
            color: #fff;
        }

        .btn-outline-clinicq {
            min-height: 42px;
            padding: 9px 13px;
            border: 1px solid #cbd5df;
            border-radius: 8px;
            background: #fff;
            color: var(--cq-navy);
            font-size: 13px;
            font-weight: 600;
        }

        .btn-outline-clinicq:hover {
            border-color: var(--cq-blue);
            background: var(--cq-blue-soft);
            color: var(--cq-navy);
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
            border-radius: 8px;
        }

        .queue-table {
            width: 100%;
            min-width: 900px;
            margin: 0;
            vertical-align: middle;
        }

        .queue-table thead th {
            padding: 14px 12px;
            border-bottom: 1px solid var(--cq-border);
            background: #f3f6f9;
            color: #526273;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: .25px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .queue-table tbody td {
            padding: 15px 12px;
            border-color: var(--cq-border);
            color: var(--cq-text);
            font-size: 13px;
        }

        .queue-table tbody tr:hover {
            background: #f9fbfd;
        }

        .queue-number {
            color: var(--cq-navy);
            font-size: 15px;
            font-weight: 750;
        }

        .patient-name {
            color: var(--cq-navy);
            font-size: 14px;
            font-weight: 650;
        }

        .patient-code {
            margin-top: 4px;
            color: var(--cq-muted);
            font-size: 12px;
        }

        .priority-badge,
        .status-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        .priority-emergency { background: #fbe9e7; color: #913b39; }
        .priority-urgent { background: #fff0df; color: #8c4b10; }
        .priority-semi-urgent { background: #fff7d9; color: #705b13; }
        .priority-non-urgent { background: #e8f2e9; color: #35613d; }
        .priority-default, .status-default { background: #eef1f4; color: #526171; }

        .status-waiting { background: #fff3dc; color: #795617; }
        .status-called { background: #e8eff8; color: #35577e; }
        .status-consultation { background: #e8eafa; color: #454b89; }
        .status-completed { background: #e8f2e9; color: #35613d; }
        .status-cancelled, .status-noshow { background: #fbe9e7; color: #913b39; }

        .empty-state {
            padding: 40px 15px;
            color: var(--cq-muted);
            text-align: center;
            font-size: 14px;
        }

        .empty-state i {
            display: block;
            margin-bottom: 12px;
            font-size: 30px;
        }

        .alert {
            border-radius: 9px;
            font-size: 14px;
        }

        .alert ul {
            padding-left: 22px;
        }

        .queue-note {
            padding: 16px 18px;
            border: 1px solid var(--cq-border);
            border-radius: 9px;
            background: #fff;
            color: #526273;
            font-size: 13px;
            line-height: 1.7;
        }

        .pagination-summary {
            color: var(--cq-muted);
            font-size: 13px;
        }

        .pagination {
            margin-bottom: 0;
            gap: 4px;
        }

        .pagination .page-link {
            min-width: 38px;
            min-height: 38px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid var(--cq-border);
            border-radius: 7px !important;
            color: var(--cq-navy);
            font-size: 13px;
            font-weight: 600;
        }

        .pagination .page-item.active .page-link {
            border-color: var(--cq-navy);
            background: var(--cq-navy);
            color: #fff;
        }

        .pagination .page-item.disabled .page-link {
            background: #f3f5f7;
            color: #9aa5b1;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible {
            outline: 3px solid #2d6fa3 !important;
            outline-offset: 3px !important;
        }

        @media (max-width: 1100px) {
            .app-layout > main.main-content {
                padding: 23px !important;
            }
        }

        @media (max-width: 768px) {
            .app-layout > main.main-content {
                padding: 18px 14px !important;
            }

            .content-card {
                padding: 17px;
            }

            .page-heading h2 {
                font-size: 23px;
            }
        }

        @media (max-width: 600px) {
            .app-layout {
                flex-direction: column !important;
            }

            .app-layout > aside.sidebar,
            .app-layout > .sidebar {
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

            .page-heading {
                align-items: flex-start;
            }

            .today-label {
                width: 100%;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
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

    <main class="main-content" id="main-content">

        <div class="page-heading">
            <div>
                <h2>Queue Management</h2>
                <p>Manage patient queues and monitor service progress.</p>
            </div>

            <div class="d-flex align-items-center flex-wrap gap-2">
                <button
                    type="button"
                    class="voice-toggle"
                    id="voiceToggle"
                    aria-pressed="false"
                    aria-label="Enable voice guidance"
                >
                    <i class="bi bi-volume-up" aria-hidden="true"></i>
                    <span id="voiceToggleText">Enable Voice Guidance</span>
                </button>

                <div class="today-label">
                    <i class="bi bi-calendar3 me-1" aria-hidden="true"></i>
                    <?= e(date('F d, Y')) ?>
                </div>
            </div>
        </div>

        <div id="voiceAnnouncement" class="visually-hidden" aria-live="polite" aria-atomic="true"></div>

        <?php if ($success): ?>
            <div class="alert alert-success" role="status" aria-live="polite">
                <i class="bi bi-check-circle me-2" aria-hidden="true"></i>
                <?= e($success) ?>
            </div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="alert alert-danger" role="alert" aria-live="assertive">
                <strong>Please check the following:</strong>
                <ul class="mb-0 mt-2">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- QUEUE STATISTICS -->

        <div class="row g-3 mb-4">

            <div class="col-6 col-xl">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Total Today</div>
                            <div class="stat-value"><?= number_format((int) ($stats['total'] ?? 0)) ?></div>
                        </div>
                        <div class="stat-icon"><i class="bi bi-people" aria-hidden="true"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-xl">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Waiting</div>
                            <div class="stat-value"><?= number_format((int) ($stats['waiting'] ?? 0)) ?></div>
                        </div>
                        <div class="stat-icon"><i class="bi bi-hourglass-split" aria-hidden="true"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-xl">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Called</div>
                            <div class="stat-value"><?= number_format((int) ($stats['called'] ?? 0)) ?></div>
                        </div>
                        <div class="stat-icon"><i class="bi bi-megaphone" aria-hidden="true"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-xl">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">In Consultation</div>
                            <div class="stat-value"><?= number_format((int) ($stats['in_consultation'] ?? 0)) ?></div>
                        </div>
                        <div class="stat-icon"><i class="bi bi-hospital" aria-hidden="true"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-xl">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Completed</div>
                            <div class="stat-value"><?= number_format((int) ($stats['completed'] ?? 0)) ?></div>
                        </div>
                        <div class="stat-icon"><i class="bi bi-check-circle" aria-hidden="true"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-xl">
                <div class="stat-card emergency-stat">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="stat-label">Emergency</div>
                            <div class="stat-value"><?= number_format((int) ($stats['emergency'] ?? 0)) ?></div>
                        </div>
                        <div class="stat-icon"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i></div>
                    </div>
                </div>
            </div>

        </div>

        <!-- ADD PATIENT TO QUEUE -->

        <section class="content-card" aria-labelledby="add-queue-heading">

            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4">
                <div>
                    <div class="section-title" id="add-queue-heading">
                        <i class="bi bi-person-plus me-2" aria-hidden="true"></i>
                        Add Patient to Queue
                    </div>
                    <div class="section-subtitle">
                        Select a patient with a completed triage assessment.
                    </div>
                </div>

                <span class="queue-count">
                    <?= number_format($totalEligiblePatients) ?> eligible patient(s)
                </span>
            </div>

            <form method="POST" action="queue.php" class="row g-3 align-items-end">

                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="add_queue">

                <div class="col-lg-9">
                    <label for="patient_id" class="form-label">Patient</label>

                    <select
                        class="form-select"
                        name="patient_id"
                        id="patient_id"
                        aria-describedby="patient-help"
                        required
                    >
                        <option value="">Select an assessed patient</option>

                        <?php foreach ($eligiblePatients as $patient): ?>
                            <?php
                            $middle = !empty($patient['middle_name'])
                                ? ' ' . $patient['middle_name']
                                : '';

                            $fullName = $patient['last_name'] . ', '
                                . $patient['first_name'] . $middle;
                            ?>

                            <option value="<?= (int) $patient['patient_id'] ?>">
                                <?= e($patient['patient_code']) ?>
                                — <?= e($fullName) ?>
                                (<?= e($patient['priority_level']) ?>)
                            </option>
                        <?php endforeach; ?>

                    </select>

                    <div class="form-text" id="patient-help">
                        Only patients with completed triage assessments appear here.
                    </div>

                    <?php if ($totalEligiblePatients === 0): ?>
                        <div class="form-text">
                            No eligible patients are currently available. Complete a triage assessment first.
                        </div>
                    <?php endif; ?>
                </div>

                <div class="col-lg-3">
                    <button
                        type="submit"
                        class="btn btn-clinicq w-100"
                        <?= $totalEligiblePatients === 0 ? 'disabled' : '' ?>
                    >
                        <i class="bi bi-plus-circle me-1" aria-hidden="true"></i>
                        Add to Queue
                    </button>
                </div>

            </form>

            <?php if ($totalEligiblePages > 1): ?>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mt-4">

                    <div class="pagination-summary">
                        Showing
                        <?= number_format($eligibleOffset + 1) ?>–<?= number_format(min($eligibleOffset + $perPage, $totalEligiblePatients)) ?>
                        of <?= number_format($totalEligiblePatients) ?> eligible patients
                    </div>

                    <nav aria-label="Eligible patients pagination">
                        <ul class="pagination">

                            <li class="page-item <?= $eligiblePage <= 1 ? 'disabled' : '' ?>">
                                <a
                                    class="page-link"
                                    href="<?= e(clinicq_pagination_url($_GET, 'eligible_page', max(1, $eligiblePage - 1))) ?>"
                                    aria-label="Previous eligible patients page"
                                >
                                    <i class="bi bi-chevron-left" aria-hidden="true"></i>
                                </a>
                            </li>

                            <?php
                            $eligibleStart = max(1, $eligiblePage - 2);
                            $eligibleEnd = min($totalEligiblePages, $eligiblePage + 2);
                            ?>

                            <?php for ($page = $eligibleStart; $page <= $eligibleEnd; $page++): ?>
                                <li class="page-item <?= $page === $eligiblePage ? 'active' : '' ?>">
                                    <a
                                        class="page-link"
                                        href="<?= e(clinicq_pagination_url($_GET, 'eligible_page', $page)) ?>"
                                        <?= $page === $eligiblePage ? 'aria-current="page"' : '' ?>
                                    >
                                        <?= $page ?>
                                    </a>
                                </li>
                            <?php endfor; ?>

                            <li class="page-item <?= $eligiblePage >= $totalEligiblePages ? 'disabled' : '' ?>">
                                <a
                                    class="page-link"
                                    href="<?= e(clinicq_pagination_url($_GET, 'eligible_page', min($totalEligiblePages, $eligiblePage + 1))) ?>"
                                    aria-label="Next eligible patients page"
                                >
                                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                                </a>
                            </li>

                        </ul>
                    </nav>

                </div>
            <?php endif; ?>

        </section>

        <!-- TODAY'S QUEUE -->

        <section class="content-card" aria-labelledby="today-queue-heading">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
                <div>
                    <div class="section-title" id="today-queue-heading">
                        <i class="bi bi-list-ol me-2" aria-hidden="true"></i>
                        <?= $queueScope === 'today' ? "Today's Queue" : 'All Queue Records' ?>
                    </div>
                    <div class="section-subtitle">
                        <?= $queueScope === 'today'
                            ? 'Today’s queue, arranged by priority level and arrival time.'
                            : 'Historical and current queue records. Past records are view-only.' ?>
                    </div>
                </div>

                <span class="queue-count">
                    <?= number_format($totalQueueRecords) ?> record(s)
                </span>
            </div>

            <!-- SEARCH AND FILTER -->

            <form method="GET" action="queue.php" class="row g-3 mb-4">

                <div class="col-lg-3 col-md-6">
                    <label for="queue-scope" class="form-label">Queue Records</label>
                    <select name="scope" id="queue-scope" class="form-select">
                        <option value="today" <?= $queueScope === 'today' ? 'selected' : '' ?>>Today’s Queue</option>
                        <option value="all" <?= $queueScope === 'all' ? 'selected' : '' ?>>All Queue Records</option>
                    </select>
                </div>

                <div class="col-lg-4 col-md-6">
                    <label for="queue-search" class="form-label">Search Queue</label>
                    <input
                        type="search"
                        name="search"
                        id="queue-search"
                        class="form-control"
                        placeholder="Queue number or patient name"
                        value="<?= e($search) ?>"
                    >
                </div>

                <div class="col-lg-2 col-md-4">
                    <label for="priority-filter" class="form-label">Priority</label>
                    <select name="priority" id="priority-filter" class="form-select">
                        <option value="">All Priorities</option>

                        <?php foreach ($validPriorities as $priority): ?>
                            <option
                                value="<?= e($priority) ?>"
                                <?= $priorityFilter === $priority ? 'selected' : '' ?>
                            >
                                <?= e($priority) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-lg-2 col-md-4">
                    <label for="status-filter" class="form-label">Status</label>
                    <select name="status" id="status-filter" class="form-select">
                        <option value="">All Statuses</option>

                        <?php foreach ($allowedStatuses as $status): ?>
                            <option
                                value="<?= e($status) ?>"
                                <?= $statusFilter === $status ? 'selected' : '' ?>
                            >
                                <?= e($status) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-lg-1 col-md-4 d-flex align-items-end gap-2">
                    <button type="submit" class="btn btn-clinicq flex-fill">
                        <i class="bi bi-funnel me-1" aria-hidden="true"></i>
                        Filter
                    </button>

                    <a
                        href="queue.php?scope=<?= e($queueScope) ?>"
                        class="btn btn-outline-clinicq"
                        aria-label="Clear all queue filters"
                        title="Clear filters"
                    >
                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                    </a>
                </div>

            </form>

            <!-- QUEUE TABLE -->

            <div class="table-responsive">

                <table class="table queue-table">
                    <caption class="visually-hidden">
                        Patient queue records, including queue number, patient,
                        priority, arrival time, assigned doctor, and queue status.
                    </caption>

                    <thead>
                        <tr>
                            <th scope="col">Queue No.</th>
                            <th scope="col">Patient</th>
                            <th scope="col">Priority</th>
                            <th scope="col">Arrival</th>
                            <th scope="col">Assigned Doctor</th>
                            <th scope="col">Status</th>
                            <th scope="col">Update Status</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$queueEntries): ?>

                        <tr>
                            <td colspan="7">
                                <div class="empty-state">
                                    <i class="bi bi-inbox" aria-hidden="true"></i>
                                    <strong>No queue records found.</strong>
                                    <div class="mt-2">
                                        Add an assessed patient or adjust your search filters.
                                    </div>
                                </div>
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($queueEntries as $entry): ?>

                            <?php
                            $middle = !empty($entry['middle_name'])
                                ? ' ' . $entry['middle_name']
                                : '';

                            $fullName = $entry['first_name']
                                . $middle . ' ' . $entry['last_name'];

                            $isToday = (string) $entry['queue_date'] === date('Y-m-d');

                            $isFinal = in_array(
                                $entry['queue_status'],
                                ['Completed', 'Cancelled', 'No Show'],
                                true
                            );
                            ?>

                            <tr>

                                <td>
                                    <span class="queue-number">
                                        <?= e($entry['queue_number']) ?>
                                    </span>
                                </td>

                                <td>
                                    <div class="patient-name">
                                        <?= e($fullName) ?>
                                    </div>
                                    <div class="patient-code">
                                        <?= e($entry['patient_code']) ?>
                                    </div>
                                </td>

                                <td>
                                    <span class="priority-badge <?= e(queuePriorityClass($entry['priority_level'])) ?>">
                                        <?= e($entry['priority_level']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e(queueFormatTime($entry['arrival_time'])) ?>
                                </td>

                                <td>
                                    <?php if (!empty($entry['doctor_name'])): ?>
                                        <?= e($entry['doctor_name']) ?>
                                    <?php else: ?>
                                        <span class="text-muted">Not assigned</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="status-badge <?= e(queueStatusClass($entry['queue_status'])) ?>">
                                        <?= e($entry['queue_status']) ?>
                                    </span>
                                </td>

                                <td>

                                    <?php if (
                                        !$isToday ||
                                        $isFinal ||
                                        (!$isAdmin && $entry['queue_status'] === 'In Consultation')
                                    ): ?>

                                        <span class="text-muted"><?= !$isToday ? 'Historical record' : 'No further updates' ?></span>

                                    <?php else: ?>

                                        <form
                                            method="POST"
                                            action="queue.php"
                                            class="d-flex gap-2 align-items-center"
                                        >

                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="update_status">
                                            <input type="hidden" name="queue_id" value="<?= (int) $entry['queue_id'] ?>">

                                            <label
                                                for="queue-status-<?= (int) $entry['queue_id'] ?>"
                                                class="visually-hidden"
                                            >
                                                Update status for queue <?= e($entry['queue_number']) ?>
                                            </label>

                                            <select
                                                name="queue_status"
                                                id="queue-status-<?= (int) $entry['queue_id'] ?>"
                                                class="form-select status-form"
                                                aria-label="Update status for queue <?= e($entry['queue_number']) ?>"
                                                required
                                            >

                                                <?php foreach ($editableStatuses as $status): ?>
                                                    <option
                                                        value="<?= e($status) ?>"
                                                        <?= $entry['queue_status'] === $status ? 'selected' : '' ?>
                                                    >
                                                        <?= e($status) ?>
                                                    </option>
                                                <?php endforeach; ?>

                                            </select>

                                            <button
                                                type="submit"
                                                class="btn btn-outline-clinicq"
                                                aria-label="Save status for queue <?= e($entry['queue_number']) ?>"
                                                title="Save status"
                                            >
                                                <i class="bi bi-check-lg" aria-hidden="true"></i>
                                            </button>

                                        </form>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>
                </table>

            </div>

            <!-- QUEUE PAGINATION -->

            <?php if ($totalQueuePages > 1): ?>

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mt-4">

                    <div class="pagination-summary">
                        Showing
                        <?= number_format($queueOffset + 1) ?>–<?= number_format(min($queueOffset + $perPage, $totalQueueRecords)) ?>
                        of <?= number_format($totalQueueRecords) ?> queue records
                    </div>

                    <nav aria-label="Queue records pagination">
                        <ul class="pagination">

                            <li class="page-item <?= $queuePage <= 1 ? 'disabled' : '' ?>">
                                <a
                                    class="page-link"
                                    href="<?= e(clinicq_pagination_url($_GET, 'page', max(1, $queuePage - 1))) ?>"
                                    aria-label="Previous queue page"
                                >
                                    <i class="bi bi-chevron-left" aria-hidden="true"></i>
                                </a>
                            </li>

                            <?php
                            $queueStart = max(1, $queuePage - 2);
                            $queueEnd = min($totalQueuePages, $queuePage + 2);
                            ?>

                            <?php for ($page = $queueStart; $page <= $queueEnd; $page++): ?>
                                <li class="page-item <?= $page === $queuePage ? 'active' : '' ?>">
                                    <a
                                        class="page-link"
                                        href="<?= e(clinicq_pagination_url($_GET, 'page', $page)) ?>"
                                        <?= $page === $queuePage ? 'aria-current="page"' : '' ?>
                                    >
                                        <?= $page ?>
                                    </a>
                                </li>
                            <?php endfor; ?>

                            <li class="page-item <?= $queuePage >= $totalQueuePages ? 'disabled' : '' ?>">
                                <a
                                    class="page-link"
                                    href="<?= e(clinicq_pagination_url($_GET, 'page', min($totalQueuePages, $queuePage + 1))) ?>"
                                    aria-label="Next queue page"
                                >
                                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                                </a>
                            </li>

                        </ul>
                    </nav>

                </div>

            <?php endif; ?>

        </section>

        <div class="queue-note mb-4">
            <i class="bi bi-info-circle me-2" aria-hidden="true"></i>
            Queue ordering follows the priority level recorded during triage.
            Emergency cases require immediate clinical attention and must not
            be left waiting in the routine queue.
        </div>

        <footer
            class="d-flex justify-content-between flex-wrap gap-2 mt-4 pt-3"
            style="border-top:1px solid var(--cq-border); color:var(--cq-muted); font-size:12px;"
        >
            <span>
                <strong style="color:var(--cq-navy)">ClinicQ</strong>
                · Queue Management
            </span>
            <span>© <?= date('Y') ?> · Santo Tomas, Batangas</span>
        </footer>

    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const voiceToggle = document.getElementById('voiceToggle');
    const voiceToggleText = document.getElementById('voiceToggleText');
    const voiceAnnouncement = document.getElementById('voiceAnnouncement');

    let voiceGuidanceEnabled = false;

    function announce(message) {
        if (!voiceGuidanceEnabled || !('speechSynthesis' in window)) {
            return;
        }

        window.speechSynthesis.cancel();

        const utterance = new SpeechSynthesisUtterance(message);
        utterance.lang = 'en-PH';
        utterance.rate = 0.9;
        utterance.pitch = 1;

        window.speechSynthesis.speak(utterance);
    }

    function getFieldLabel(element) {

        if (element.getAttribute('aria-label')) {
            return element.getAttribute('aria-label');
        }

        if (element.id) {
            const label = document.querySelector(
                'label[for="' + CSS.escape(element.id) + '"]'
            );

            if (label) {
                return label.textContent.trim();
            }
        }

        return element.getAttribute('name') || 'Form field';
    }

    if (voiceToggle) {

        voiceToggle.addEventListener('click', function () {

            if (!('speechSynthesis' in window)) {
                voiceAnnouncement.textContent =
                    'Voice guidance is not supported by this browser.';
                return;
            }

            voiceGuidanceEnabled = !voiceGuidanceEnabled;

            voiceToggle.setAttribute(
                'aria-pressed',
                voiceGuidanceEnabled ? 'true' : 'false'
            );

            if (voiceGuidanceEnabled) {

                voiceToggleText.textContent = 'Disable Voice Guidance';

                const message =
                    'Voice guidance enabled. Focus on a form field to hear its label.';

                voiceAnnouncement.textContent = message;

                const utterance = new SpeechSynthesisUtterance(message);
                utterance.lang = 'en-PH';
                utterance.rate = 0.9;

                window.speechSynthesis.cancel();
                window.speechSynthesis.speak(utterance);

            } else {

                voiceToggleText.textContent = 'Enable Voice Guidance';

                window.speechSynthesis.cancel();

                voiceAnnouncement.textContent = 'Voice guidance disabled.';
            }
        });
    }

    document.addEventListener('focusin', function (event) {

        if (!voiceGuidanceEnabled) {
            return;
        }

        const element = event.target;

        if (!element.matches('input, select, textarea, button, a')) {
            return;
        }

        announce(getFieldLabel(element));
    });

    window.addEventListener('pagehide', function () {
        if ('speechSynthesis' in window) {
            window.speechSynthesis.cancel();
        }
    });

});
</script>

</body>
</html>
