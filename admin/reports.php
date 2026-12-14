<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin']);

$user = currentUser();

/*
|--------------------------------------------------------------------------
| DATE FILTER
|--------------------------------------------------------------------------
*/

$today = date('Y-m-d');
$defaultStart = date('Y-m-d', strtotime('-6 days'));

$startDate = $_GET['start_date'] ?? $defaultStart;
$endDate = $_GET['end_date'] ?? $today;

$datePattern = '/^\d{4}-\d{2}-\d{2}$/';

if (
    !is_string($startDate) ||
    !is_string($endDate) ||
    !preg_match($datePattern, $startDate) ||
    !preg_match($datePattern, $endDate) ||
    strtotime($startDate) === false ||
    strtotime($endDate) === false ||
    date('Y-m-d', strtotime($startDate)) !== $startDate ||
    date('Y-m-d', strtotime($endDate)) !== $endDate ||
    $startDate > $endDate
) {
    $startDate = $defaultStart;
    $endDate = $today;
}

/*
|--------------------------------------------------------------------------
| LIMIT REPORT RANGE TO 90 DAYS
|--------------------------------------------------------------------------
*/

if ((strtotime($endDate) - strtotime($startDate)) / 86400 > 90) {
    $startDate = date(
        'Y-m-d',
        strtotime($endDate . ' -90 days')
    );
}

/*
|--------------------------------------------------------------------------
| FORMAT REPORT NUMBERS
|--------------------------------------------------------------------------
*/

function reportNumber($value): string
{
    return number_format((int) $value);
}

/*
|--------------------------------------------------------------------------
| DEFAULT REPORT DATA
|--------------------------------------------------------------------------
*/

$totalPatients = 0;
$registeredPatients = 0;
$totalQueue = 0;
$totalConsultations = 0;

$statusCounts = [
    'Waiting' => 0,
    'Called' => 0,
    'In Consultation' => 0,
    'Completed' => 0,
    'Cancelled' => 0,
    'No Show' => 0
];

$priorityCounts = [
    'Emergency' => 0,
    'Urgent' => 0,
    'Semi-Urgent' => 0,
    'Non-Urgent' => 0
];

$dailyPatients = [];
$dailyQueue = [];
$recentQueue = [];

$patientLabels = [];
$patientData = [];

$queueLabels = [];
$queueData = [];

/*
|--------------------------------------------------------------------------
| RETRIEVE REPORT DATA THROUGH POSTGRESQL FUNCTION
|--------------------------------------------------------------------------
*/

try {

    $stmt = $pdo->prepare("
    SELECT public.fn_get_report_analytics(
        CAST(:start_date AS date),
        CAST(:end_date AS date)
    ) AS report_data
");

    $stmt->execute([
        'start_date' => $startDate,
        'end_date' => $endDate
    ]);

    $reportJson = $stmt->fetchColumn();

    if (!is_string($reportJson)) {
        throw new RuntimeException(
            'The report function returned an invalid result.'
        );
    }

    $reportData = json_decode(
        $reportJson,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    /*
    |--------------------------------------------------------------------------
    | SUMMARY STATISTICS
    |--------------------------------------------------------------------------
    */

    $totalPatients = (int) ($reportData['total_patients'] ?? 0);
    $registeredPatients = (int) ($reportData['registered_patients'] ?? 0);
    $totalQueue = (int) ($reportData['total_queue'] ?? 0);
    $totalConsultations = (int) ($reportData['total_consultations'] ?? 0);

    /*
    |--------------------------------------------------------------------------
    | QUEUE STATUS BREAKDOWN
    |--------------------------------------------------------------------------
    */

    foreach (($reportData['status_rows'] ?? []) as $row) {

        $status = (string) ($row['status'] ?? 'Unknown');

        if (array_key_exists($status, $statusCounts)) {
            $statusCounts[$status] = (int) ($row['total'] ?? 0);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | TRIAGE PRIORITY BREAKDOWN
    |--------------------------------------------------------------------------
    */

    foreach (($reportData['priority_rows'] ?? []) as $row) {

        $priority = (string) ($row['priority_level'] ?? '');

        if (array_key_exists($priority, $priorityCounts)) {
            $priorityCounts[$priority] = (int) ($row['total'] ?? 0);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DAILY PATIENT REGISTRATIONS
    |--------------------------------------------------------------------------
    */

    $dailyPatients = $reportData['daily_patients'] ?? [];

    foreach ($dailyPatients as $row) {

        $reportDate = $row['report_date'] ?? null;

        $patientLabels[] = $reportDate
            ? date('M d', strtotime($reportDate))
            : '';

        $patientData[] = (int) ($row['total'] ?? 0);
    }

    /*
    |--------------------------------------------------------------------------
    | DAILY QUEUE VOLUME
    |--------------------------------------------------------------------------
    */

    $dailyQueue = $reportData['daily_queue'] ?? [];

    foreach ($dailyQueue as $row) {

        $reportDate = $row['report_date'] ?? null;

        $queueLabels[] = $reportDate
            ? date('M d', strtotime($reportDate))
            : '';

        $queueData[] = (int) ($row['total'] ?? 0);
    }

    /*
    |--------------------------------------------------------------------------
    | RECENT QUEUE ACTIVITY
    |--------------------------------------------------------------------------
    */

    $recentQueue = $reportData['recent_queue'] ?? [];

} catch (Throwable $e) {

    error_log(
        'ClinicQ reports error: ' . $e->getMessage()
    );

    http_response_code(500);

    exit(
        'Unable to load reports. Please check the database connection and try again.'
    );
}

/*
|--------------------------------------------------------------------------
| CHART DATA
|--------------------------------------------------------------------------
*/

$patientLabelsJson = json_encode(
    $patientLabels,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);

$patientDataJson = json_encode($patientData);

$queueLabelsJson = json_encode(
    $queueLabels,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);

$queueDataJson = json_encode($queueData);

$statusLabelsJson = json_encode(array_keys($statusCounts));
$statusDataJson = json_encode(array_values($statusCounts));

$priorityLabelsJson = json_encode(array_keys($priorityCounts));
$priorityDataJson = json_encode(array_values($priorityCounts));

/*
|--------------------------------------------------------------------------
| STATUS AND PRIORITY CSS CLASSES
|--------------------------------------------------------------------------
*/

$statusClasses = [
    'Waiting' => 'dot-waiting',
    'Called' => 'dot-called',
    'In Consultation' => 'dot-consult',
    'Completed' => 'dot-completed',
    'Cancelled' => 'dot-cancelled',
    'No Show' => 'dot-noshow'
];

$priorityClasses = [
    'Emergency' => 'dot-emergency',
    'Urgent' => 'dot-urgent',
    'Semi-Urgent' => 'dot-semi',
    'Non-Urgent' => 'dot-non'
];

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Reports & Analytics | ClinicQ</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <link rel="stylesheet" href="../assets/css/style.css">

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f4f7fb;
            color: #263b50;
            font-family: 'Inter', sans-serif;
        }

        button, input, select, textarea {
            font-family: inherit;
        }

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
            padding: 32px 34px !important;
            overflow: visible;
        }

        .page-container {
            width: 100%;
            max-width: 1500px;
            margin: 0 auto;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 25px;
        }

        .heading-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .heading-icon {
            width: 48px;
            height: 48px;
            border-radius: 13px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #e5eef7;
            color: #3d6c94;
            font-size: 22px;
            flex-shrink: 0;
        }

        .page-heading h2 {
            font-size: 25px;
            font-weight: 750;
            letter-spacing: -.7px;
            margin: 0 0 5px;
            color: #263b50;
        }

        .page-heading p {
            margin: 0;
            color: #7b8998;
            font-size: 13px;
        }

        .admin-label {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 9px 13px;
            border: 1px solid #e1e9f1;
            background: #fff;
            border-radius: 9px;
            color: #718195;
            font-size: 11px;
            font-weight: 600;
        }

        .admin-label i {
            color: #547fa3;
        }

        /* DATE FILTER */

        .date-filter {
            display: flex;
            align-items: end;
            flex-wrap: wrap;
            gap: 13px;
            padding: 18px 20px;
            background: #fff;
            border: 1px solid #e3eaf1;
            border-radius: 13px;
            margin-bottom: 22px;
            box-shadow: 0 3px 12px rgba(38,59,80,.025);
        }

        .filter-title {
            width: 100%;
            display: flex;
            align-items: center;
            gap: 8px;
            color: #354c63;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 1px;
        }

        .filter-title i {
            color: #6488a8;
            font-size: 15px;
        }

        .date-filter label {
            display: block;
            font-size: 11px;
            color: #718195;
            font-weight: 600;
            margin-bottom: 7px;
        }

        .date-filter input {
            min-width: 165px;
            border: 1px solid #dce5ee;
            border-radius: 8px;
            padding: 10px 12px;
            color: #354c63;
            background: #fff;
            font-size: 12px;
            outline: none;
            transition: border-color .2s, box-shadow .2s;
        }

        .date-filter input:focus {
            border-color: #7da3c4;
            box-shadow: 0 0 0 3px rgba(86,133,174,.12);
        }

        .btn-filter {
            background: #304e69;
            color: #fff;
            border: 1px solid #304e69;
            border-radius: 8px;
            padding: 10px 17px;
            font-size: 12px;
            font-weight: 600;
            transition: .2s;
        }

        .btn-filter:hover {
            background: #223c54;
            color: #fff;
        }

        .btn-reset {
            color: #718195;
            text-decoration: none;
            font-size: 12px;
            font-weight: 600;
            padding: 10px 7px;
        }

        .btn-reset:hover {
            color: #304e69;
        }

        /* SUMMARY CARDS */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }

        .stat-card {
            background: #fff;
            border: 1px solid #e3eaf1;
            border-radius: 13px;
            padding: 19px 20px;
            min-width: 0;
            box-shadow: 0 3px 12px rgba(38,59,80,.025);
            transition: transform .2s, box-shadow .2s;
        }

        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 7px 18px rgba(38,59,80,.06);
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 16px;
        }

        .stat-label {
            font-size: 10px;
            color: #8190a0;
            font-weight: 700;
            letter-spacing: .55px;
        }

        .stat-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #eaf1f8;
            color: #527da3;
            font-size: 17px;
            flex-shrink: 0;
        }

        .stat-card:nth-child(2) .stat-icon {
            background: #eaf3f3;
            color: #528c8b;
        }

        .stat-card:nth-child(3) .stat-icon {
            background: #edf0fa;
            color: #6679aa;
        }

        .stat-card:nth-child(4) .stat-icon {
            background: #edf4ed;
            color: #638b69;
        }

        .stat-value {
            font-size: 28px;
            font-weight: 750;
            color: #263b50;
            line-height: 1.2;
            letter-spacing: -.8px;
        }

        .stat-note {
            font-size: 10px;
            color: #96a2af;
            margin-top: 6px;
        }

        /* SECTION CARDS */

        .section-card {
            background: #fff;
            border: 1px solid #e3eaf1;
            border-radius: 13px;
            padding: 21px;
            margin-bottom: 20px;
            min-width: 0;
            box-shadow: 0 3px 12px rgba(38,59,80,.025);
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 19px;
        }

        .section-heading h5 {
            font-size: 14px;
            font-weight: 700;
            color: #30465c;
            margin: 0;
        }

        .section-heading span {
            font-size: 10px;
            color: #95a1ae;
        }

        .section-subtitle {
            font-size: 11px;
            color: #8a99a8;
            margin-top: 5px;
        }

        /* CHARTS */

        .charts-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .chart-wrap {
            position: relative;
            width: 100%;
            height: 270px;
        }

        /* BREAKDOWNS */

        .breakdown-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .breakdown-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 0;
            border-bottom: 1px solid #edf1f5;
            font-size: 12px;
        }

        .breakdown-item:last-child {
            border-bottom: none;
        }

        .breakdown-name {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #657588;
            font-weight: 500;
        }

        .breakdown-value {
            font-weight: 700;
            color: #30465c;
            font-size: 13px;
        }

        .dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            display: inline-block;
            flex-shrink: 0;
        }

        .dot-emergency { background: #d46c69; }
        .dot-urgent { background: #d7a04f; }
        .dot-semi { background: #8a9c77; }
        .dot-non { background: #7399b5; }

        .dot-waiting { background: #d7a04f; }
        .dot-called { background: #7399b5; }
        .dot-consult { background: #7d88b4; }
        .dot-completed { background: #79a17e; }
        .dot-cancelled { background: #c77c7c; }
        .dot-noshow { background: #a4adb8; }

        /* TABLE */

        .table-responsive {
            border-radius: 8px;
        }

        .table {
            font-size: 11px;
            vertical-align: middle;
            margin-bottom: 0;
            min-width: 750px;
        }

        .table thead th {
            color: #7e8d9d;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .55px;
            background: #f5f8fb;
            padding: 13px 11px;
            border-bottom: 1px solid #e3eaf1;
            white-space: nowrap;
        }

        .table tbody td {
            padding: 13px 11px;
            border-color: #edf1f5;
            color: #607184;
        }

        .table tbody tr:last-child td {
            border-bottom: none;
        }

        .table tbody tr:hover {
            background: #f8fafc;
        }

        .queue-number {
            color: #355c7d !important;
            font-weight: 700;
        }

        .patient-name {
            color: #344c63 !important;
            font-weight: 600;
        }

        .patient-code {
            color: #7d8da0;
            font-size: 10px;
        }

        .status-badge,
        .priority-badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 700;
            white-space: nowrap;
        }

        .status-waiting { background: #fff4df; color: #9c702d; }
        .status-called { background: #e9f1f7; color: #547b9a; }
        .status-in-consultation { background: #edf0fa; color: #6978a4; }
        .status-completed { background: #eaf3eb; color: #64876a; }
        .status-cancelled { background: #f9eaea; color: #a75f60; }
        .status-no-show { background: #eff1f3; color: #737f8c; }
        .status-unknown { background: #eff1f3; color: #737f8c; }

        .priority-emergency { background: #f9e8e7; color: #ad5551; }
        .priority-urgent { background: #fff3e1; color: #a47535; }
        .priority-semi-urgent { background: #edf2e8; color: #71845c; }
        .priority-non-urgent { background: #e9f1f7; color: #5d7e98; }

        .empty-state {
            text-align: center;
            padding: 34px 15px;
            color: #91a0af;
            font-size: 12px;
        }

        .empty-state i {
            display: block;
            font-size: 27px;
            margin-bottom: 9px;
            color: #a5b7c8;
        }

        .report-footer {
            text-align: center;
            color: #9aa6b2;
            font-size: 10px;
            padding: 6px 0 15px;
        }

        @media (max-width: 1150px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            .app-layout {
                grid-template-columns: 1fr !important;
            }

            .app-layout > aside.sidebar,
            .app-layout > .sidebar {
                display: none;
            }

            .app-layout > main.main-content {
                grid-column: 1 !important;
                padding: 22px 18px !important;
            }

            .charts-grid,
            .breakdown-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 520px) {
            .app-layout > main.main-content {
                padding: 18px 12px !important;
            }

            .page-heading h2 {
                font-size: 21px;
            }

            .stats-grid {
                gap: 10px;
            }

            .stat-card {
                padding: 14px;
            }

            .stat-value {
                font-size: 23px;
            }

            .stat-label {
                font-size: 9px;
            }

            .stat-icon {
                width: 33px;
                height: 33px;
                font-size: 15px;
            }

            .date-filter {
                align-items: stretch;
                padding: 15px;
            }

            .date-filter > div:not(.filter-title) {
                width: 100%;
            }

            .date-filter input {
                width: 100%;
            }

            .btn-filter {
                width: 100%;
            }

            .btn-reset {
                text-align: center;
            }

            .section-card {
                padding: 16px;
            }

            .chart-wrap {
                height: 235px;
            }
        }
    </style>
</head>

<body>

<div class="app-layout">

    <?php require_once __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="main-content">
        <div class="page-container">

            <!-- PAGE HEADING -->

            <div class="page-heading">
                <div class="heading-left">
                    <div class="heading-icon">
                        <i class="bi bi-bar-chart-line"></i>
                    </div>

                    <div>
                        <h2>Reports & Analytics</h2>
                        <p>Monitor clinic activity, patient volume, and queue performance.</p>
                    </div>
                </div>

                <div class="admin-label">
                    <i class="bi bi-shield-check"></i>
                    ClinicQ Administration
                </div>
            </div>

            <!-- DATE FILTER -->

            <form method="GET" class="date-filter">

                <div class="filter-title">
                    <i class="bi bi-calendar3"></i>
                    Report Date Range
                </div>

                <div>
                    <label for="start_date">Start Date</label>

                    <input
                        type="date"
                        id="start_date"
                        name="start_date"
                        value="<?= e($startDate) ?>"
                        max="<?= e($endDate) ?>"
                        required
                    >
                </div>

                <div>
                    <label for="end_date">End Date</label>

                    <input
                        type="date"
                        id="end_date"
                        name="end_date"
                        value="<?= e($endDate) ?>"
                        min="<?= e($startDate) ?>"
                        max="<?= e($today) ?>"
                        required
                    >
                </div>

                <button type="submit" class="btn-filter">
                    <i class="bi bi-funnel me-1"></i>
                    Apply Filter
                </button>

                <a href="reports.php" class="btn-reset">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>
                    Reset
                </a>

            </form>

            <!-- SUMMARY CARDS -->

            <div class="stats-grid">

                <div class="stat-card">
                    <div class="stat-top">
                        <span class="stat-label">TOTAL PATIENTS</span>

                        <div class="stat-icon">
                            <i class="bi bi-people"></i>
                        </div>
                    </div>

                    <div class="stat-value">
                        <?= reportNumber($totalPatients) ?>
                    </div>

                    <div class="stat-note">All registered patients</div>
                </div>

                <div class="stat-card">
                    <div class="stat-top">
                        <span class="stat-label">NEW REGISTRATIONS</span>

                        <div class="stat-icon">
                            <i class="bi bi-person-plus"></i>
                        </div>
                    </div>

                    <div class="stat-value">
                        <?= reportNumber($registeredPatients) ?>
                    </div>

                    <div class="stat-note">Within selected date range</div>
                </div>

                <div class="stat-card">
                    <div class="stat-top">
                        <span class="stat-label">TOTAL QUEUE ENTRIES</span>

                        <div class="stat-icon">
                            <i class="bi bi-list-ol"></i>
                        </div>
                    </div>

                    <div class="stat-value">
                        <?= reportNumber($totalQueue) ?>
                    </div>

                    <div class="stat-note">Patients added to the queue</div>
                </div>

                <div class="stat-card">
                    <div class="stat-top">
                        <span class="stat-label">CONSULTATIONS</span>

                        <div class="stat-icon">
                            <i class="bi bi-clipboard2-pulse"></i>
                        </div>
                    </div>

                    <div class="stat-value">
                        <?= reportNumber($totalConsultations) ?>
                    </div>

                    <div class="stat-note">Recorded consultation sessions</div>
                </div>

            </div>

            <!-- DAILY ACTIVITY CHARTS -->

            <div class="charts-grid">

                <div class="section-card">
                    <div class="section-heading">
                        <div>
                            <h5>Daily Patient Registrations</h5>
                            <div class="section-subtitle">
                                Patient registration activity per day
                            </div>
                        </div>

                        <span>
                            <i class="bi bi-graph-up me-1"></i>
                            Trend
                        </span>
                    </div>

                    <div class="chart-wrap">
                        <canvas id="patientChart"></canvas>
                    </div>
                </div>

                <div class="section-card">
                    <div class="section-heading">
                        <div>
                            <h5>Daily Queue Volume</h5>
                            <div class="section-subtitle">
                                Queue entries recorded per day
                            </div>
                        </div>

                        <span>
                            <i class="bi bi-bar-chart me-1"></i>
                            Volume
                        </span>
                    </div>

                    <div class="chart-wrap">
                        <canvas id="queueChart"></canvas>
                    </div>
                </div>

            </div>

            <!-- BREAKDOWNS -->

            <div class="breakdown-grid">

                <div class="section-card">
                    <div class="section-heading">
                        <div>
                            <h5>Queue Status Breakdown</h5>
                            <div class="section-subtitle">
                                Distribution of queue entries
                            </div>
                        </div>

                        <span>
                            <i class="bi bi-list-check"></i>
                        </span>
                    </div>

                    <?php foreach ($statusCounts as $status => $count): ?>

                        <div class="breakdown-item">

                            <div class="breakdown-name">
                                <span class="dot <?= e($statusClasses[$status] ?? '') ?>"></span>
                                <?= e($status) ?>
                            </div>

                            <span class="breakdown-value">
                                <?= reportNumber($count) ?>
                            </span>

                        </div>

                    <?php endforeach; ?>

                </div>

                <div class="section-card">
                    <div class="section-heading">
                        <div>
                            <h5>Triage Priority Breakdown</h5>
                            <div class="section-subtitle">
                                Distribution of patient priority levels
                            </div>
                        </div>

                        <span>
                            <i class="bi bi-heart-pulse"></i>
                        </span>
                    </div>

                    <?php foreach ($priorityCounts as $priority => $count): ?>

                        <div class="breakdown-item">

                            <div class="breakdown-name">
                                <span class="dot <?= e($priorityClasses[$priority] ?? '') ?>"></span>
                                <?= e($priority) ?>
                            </div>

                            <span class="breakdown-value">
                                <?= reportNumber($count) ?>
                            </span>

                        </div>

                    <?php endforeach; ?>

                </div>

            </div>

            <!-- RECENT QUEUE ACTIVITY -->

            <div class="section-card">

                <div class="section-heading">
                    <div>
                        <h5>Recent Queue Activity</h5>

                        <div class="section-subtitle">
                            Latest 10 queue entries within the selected date range
                        </div>
                    </div>

                    <span>
                        <i class="bi bi-clock-history me-1"></i>
                        Recent Records
                    </span>
                </div>

                <div class="table-responsive">

                    <table class="table">

                        <thead>
                            <tr>
                                <th>Queue No.</th>
                                <th>Patient</th>
                                <th>Patient Code</th>
                                <th>Date</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th>Arrival Time</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if (empty($recentQueue)): ?>

                            <tr>
                                <td colspan="7">
                                    <div class="empty-state">
                                        <i class="bi bi-inbox"></i>
                                        No queue records found for the selected dates.
                                    </div>
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($recentQueue as $record): ?>

                                <?php
                                $queueStatus = (string) ($record['queue_status'] ?? 'Unknown');
                                $priorityLevel = (string) ($record['priority_level'] ?? '');

                                $statusClass = 'status-' . strtolower(
                                    str_replace(' ', '-', $queueStatus)
                                );

                                $priorityClass = 'priority-' . strtolower(
                                    str_replace(' ', '-', $priorityLevel)
                                );

                                $queueDate = $record['queue_date'] ?? null;
                                $arrivalTime = $record['arrival_time'] ?? null;
                                ?>

                                <tr>

                                    <td class="queue-number">
                                        <?= e($record['queue_number'] ?? '') ?>
                                    </td>

                                    <td class="patient-name">
                                        <?= e(
                                            ($record['first_name'] ?? '') . ' ' .
                                            ($record['last_name'] ?? '')
                                        ) ?>
                                    </td>

                                    <td class="patient-code">
                                        <?= e($record['patient_code'] ?? '') ?>
                                    </td>

                                    <td>
                                        <?= $queueDate
                                            ? e(date('M d, Y', strtotime($queueDate)))
                                            : '—'
                                        ?>
                                    </td>

                                    <td>
                                        <span class="priority-badge <?= e($priorityClass) ?>">
                                            <?= e($priorityLevel ?: 'Unknown') ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="status-badge <?= e($statusClass) ?>">
                                            <?= e($queueStatus) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= $arrivalTime
                                            ? e(date('h:i A', strtotime($arrivalTime)))
                                            : '—'
                                        ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

            <div class="report-footer">
                ClinicQ Reports & Analytics
            </div>

        </div>
    </main>

</div>

<script>
const chartFont = {
    family: 'Inter',
    size: 10
};

const commonOptions = {
    responsive: true,
    maintainAspectRatio: false,

    interaction: {
        intersect: false,
        mode: 'index'
    },

    plugins: {
        legend: {
            display: false
        },

        tooltip: {
            backgroundColor: '#263b50',

            titleFont: {
                family: 'Inter',
                size: 11,
                weight: '600'
            },

            bodyFont: {
                family: 'Inter',
                size: 11
            },

            padding: 10,
            cornerRadius: 7
        }
    },

    scales: {
        y: {
            beginAtZero: true,

            ticks: {
                precision: 0,
                font: chartFont,
                color: '#8493a3',
                padding: 8
            },

            grid: {
                color: '#edf1f5',
                drawBorder: false
            },

            border: {
                display: false
            }
        },

        x: {
            ticks: {
                font: chartFont,
                color: '#8493a3'
            },

            grid: {
                display: false
            },

            border: {
                display: false
            }
        }
    }
};

// PATIENT REGISTRATION CHART

new Chart(document.getElementById('patientChart'), {
    type: 'line',

    data: {
        labels: <?= $patientLabelsJson ?>,

        datasets: [{
            label: 'Patients',
            data: <?= $patientDataJson ?>,
            borderColor: '#477da8',
            backgroundColor: 'rgba(71, 125, 168, 0.12)',
            fill: true,
            tension: 0.35,
            borderWidth: 2.5,
            pointRadius: 3,
            pointHoverRadius: 5,
            pointBackgroundColor: '#477da8',
            pointBorderColor: '#ffffff',
            pointBorderWidth: 2
        }]
    },

    options: commonOptions
});

// QUEUE VOLUME CHART

new Chart(document.getElementById('queueChart'), {
    type: 'bar',

    data: {
        labels: <?= $queueLabelsJson ?>,

        datasets: [{
            label: 'Queue Entries',
            data: <?= $queueDataJson ?>,
            backgroundColor: '#8eabc4',
            hoverBackgroundColor: '#527fa5',
            borderRadius: 5,
            maxBarThickness: 35
        }]
    },

    options: commonOptions
});
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
