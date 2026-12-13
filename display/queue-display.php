<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

try {
    // Currently called patients (public display: queue number and status only)
    $calledStmt = $pdo->prepare(
        "SELECT
            q.queue_number,
            q.queue_status,
            q.called_at
         FROM queue_entries q
         WHERE q.queue_date = CURRENT_DATE
           AND q.queue_status IN ('Called', 'In Consultation')
         ORDER BY
            CASE q.queue_status
                WHEN 'Called' THEN 1
                WHEN 'In Consultation' THEN 2
                ELSE 3
            END,
            q.called_at DESC NULLS LAST
         LIMIT 8"
    );
    $calledStmt->execute();
    $calledPatients = $calledStmt->fetchAll(PDO::FETCH_ASSOC);

    // Total called / in-consultation patients
    $calledCount = (int) $pdo->query(
        "SELECT COUNT(*)
         FROM queue_entries
         WHERE queue_date = CURRENT_DATE
           AND queue_status IN ('Called', 'In Consultation')"
    )->fetchColumn();

    // Waiting patients
    $waitingStmt = $pdo->prepare(
        "SELECT
            q.queue_number,
            q.priority_level,
            q.arrival_time
         FROM queue_entries q
         WHERE q.queue_date = CURRENT_DATE
           AND q.queue_status = 'Waiting'
         ORDER BY
            CASE q.priority_level
                WHEN 'Emergency' THEN 1
                WHEN 'Urgent' THEN 2
                WHEN 'Semi-Urgent' THEN 3
                WHEN 'Non-Urgent' THEN 4
                ELSE 5
            END,
            q.arrival_time ASC
         LIMIT 12"
    );
    $waitingStmt->execute();
    $waitingPatients = $waitingStmt->fetchAll(PDO::FETCH_ASSOC);

    // Total waiting patients
    $waitingCount = (int) $pdo->query(
        "SELECT COUNT(*)
         FROM queue_entries
         WHERE queue_date = CURRENT_DATE
           AND queue_status = 'Waiting'"
    )->fetchColumn();

} catch (PDOException $e) {
    error_log('ClinicQ queue display error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load the queue display. Please try again later.');
}

function displayEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function statusClass(string $status): string
{
    return $status === 'Called'
        ? 'status-called'
        : 'status-consultation';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta http-equiv="refresh" content="10">

    <title>ClinicQ | Queue Display</title>

    <!-- Google Font -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Bootstrap -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <style>
        :root {
            --navy: #263b50;
            --navy-dark: #1d3043;
            --blue: #477da8;
            --blue-light: #eaf2f8;
            --background: #f4f7fa;
            --white: #ffffff;
            --text: #273746;
            --muted: #8493a1;
            --border: #e5ebf0;
            --green: #4c956c;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--background);
            color: var(--text);
            font-family: 'Inter', sans-serif;
        }

        /* HEADER */

        .topbar {
            background: var(--navy);
            color: var(--white);
            padding: 20px 40px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            box-shadow: 0 3px 12px rgba(29, 48, 67, 0.12);
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .brand-icon {
            width: 48px;
            height: 48px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 13px;
            background: rgba(255, 255, 255, 0.12);
            font-size: 24px;
        }

        .brand h1 {
            font-size: 23px;
            font-weight: 800;
            margin: 0;
            letter-spacing: -0.5px;
        }

        .brand p {
            font-size: 11px;
            margin: 4px 0 0;
            color: rgba(255, 255, 255, 0.72);
        }

        .clock {
            text-align: right;
        }

        .clock-time {
            font-size: 23px;
            font-weight: 700;
            letter-spacing: 0.3px;
        }

        .clock-date {
            font-size: 12px;
            color: rgba(255, 255, 255, 0.75);
            margin-top: 3px;
        }

        /* MAIN CONTENT */

        .main-container {
            max-width: 1700px;
            margin: 0 auto;
            padding: 32px 40px;
        }

        .welcome-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .welcome-heading h2 {
            font-size: 25px;
            font-weight: 800;
            color: var(--navy);
            margin: 0 0 6px;
            letter-spacing: -0.6px;
        }

        .welcome-heading p {
            color: var(--muted);
            font-size: 13px;
            margin: 0;
        }

        .live-indicator {
            display: flex;
            align-items: center;
            gap: 9px;
            color: var(--green);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.7px;
            background: #edf7f0;
            padding: 9px 14px;
            border-radius: 30px;
        }

        .live-dot {
            width: 8px;
            height: 8px;
            background: #55a875;
            border-radius: 50%;
            box-shadow: 0 0 0 4px rgba(85, 168, 117, 0.13);
        }

        /* CONTENT GRID */

        .content-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.15fr) minmax(320px, 0.85fr);
            gap: 22px;
            align-items: start;
        }

        .panel {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 16px;
            overflow: hidden;
            min-width: 0;
            box-shadow: 0 3px 12px rgba(38, 59, 80, 0.035);
        }

        .panel-header {
            padding: 20px 23px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }

        .panel-header h3 {
            font-size: 15px;
            font-weight: 800;
            color: var(--navy);
            margin: 0;
        }

        .panel-header h3 i {
            color: var(--blue);
        }

        .panel-header > span {
            font-size: 10px;
            color: var(--muted);
        }

        /* CALLED PATIENTS */

        .called-list {
            padding: 17px;
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 13px;
        }

        .called-card {
            padding: 20px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 13px;
            min-width: 0;
            transition: 0.2s ease;
        }

        .called-card.called-highlight {
            background: #eef5fb;
            border: 1px solid #cbddea;
            border-left: 4px solid var(--blue);
        }

        .called-number {
            font-size: 34px;
            font-weight: 800;
            color: var(--navy);
            margin-bottom: 8px;
            line-height: 1.15;
            letter-spacing: -1px;
            overflow-wrap: anywhere;
        }

        .called-meta {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 7px;
        }

        .status {
            display: inline-flex;
            align-items: center;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 0.2px;
        }

        .status-called {
            background: #e6f0f8;
            color: #477da8;
        }

        .status-consultation {
            background: #e9edf2;
            color: #596b7b;
        }

        /* WAITING QUEUE */

        .waiting-content {
            padding: 14px 22px 19px;
        }

        .waiting-count {
            font-size: 11px;
            color: var(--muted);
            margin-bottom: 8px;
        }

        .waiting-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 15px 0;
            border-bottom: 1px solid #edf1f4;
        }

        .waiting-row:last-child {
            border-bottom: none;
        }

        .waiting-number {
            font-size: 19px;
            font-weight: 800;
            color: var(--navy);
            overflow-wrap: anywhere;
        }

        .waiting-details {
            text-align: right;
            min-width: 0;
        }

        .waiting-time {
            font-size: 10px;
            color: var(--muted);
        }

        /* EMPTY STATE */

        .empty-state {
            padding: 48px 18px;
            text-align: center;
            color: var(--muted);
            font-size: 12px;
        }

        .empty-state i {
            display: block;
            font-size: 31px;
            margin-bottom: 12px;
            color: #a9bac8;
        }

        /* SUMMARY */

        .summary-strip {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 15px;
            margin-top: 22px;
        }

        .summary-box {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 20px;
            text-align: center;
            box-shadow: 0 3px 12px rgba(38, 59, 80, 0.025);
        }

        .summary-box strong {
            display: block;
            font-size: 27px;
            font-weight: 800;
            color: var(--navy);
            margin-bottom: 5px;
        }

        .summary-box span {
            font-size: 10px;
            font-weight: 600;
            color: var(--muted);
        }

        /* FOOTER */

        .footer {
            text-align: center;
            color: #98a5b0;
            font-size: 10px;
            line-height: 1.8;
            padding: 26px 10px 12px;
        }

        /* RESPONSIVE */

        @media (max-width: 1000px) {
            .content-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 650px) {
            .topbar {
                padding: 16px 18px;
            }

            .brand-icon {
                width: 40px;
                height: 40px;
                font-size: 20px;
            }

            .brand h1 {
                font-size: 19px;
            }

            .brand p {
                font-size: 9px;
            }

            .clock-time {
                font-size: 16px;
            }

            .clock-date {
                font-size: 9px;
            }

            .main-container {
                padding: 23px 15px;
            }

            .welcome-heading h2 {
                font-size: 22px;
            }

            .welcome-heading p {
                font-size: 11px;
                line-height: 1.6;
            }

            .called-list {
                grid-template-columns: 1fr;
            }

            .summary-strip {
                gap: 8px;
            }

            .summary-box {
                padding: 15px 6px;
            }

            .summary-box strong {
                font-size: 21px;
            }

            .summary-box span {
                font-size: 9px;
            }

            .panel-header {
                padding: 17px;
            }

            .panel-header > span {
                display: none;
            }
        }

        @media (min-width: 1400px) {
            .called-number {
                font-size: 42px;
            }

            .called-card {
                padding: 24px;
            }

            .waiting-row {
                padding: 18px 0;
            }
        }
    </style>
</head>

<body>

<!-- HEADER -->
<header class="topbar">

    <div class="brand">
        <div class="brand-icon">
            <i class="bi bi-hospital"></i>
        </div>

        <div>
            <h1>ClinicQ</h1>
            <p>Patient Queue Display System</p>
        </div>
    </div>

    <div class="clock">
        <div class="clock-time" id="clockTime">--:--:--</div>
        <div class="clock-date" id="clockDate">Loading date...</div>
    </div>

</header>

<!-- MAIN CONTENT -->
<main class="main-container">

    <!-- PAGE HEADING -->
    <div class="welcome-heading">

        <div>
            <h2>Now Serving</h2>
            <p>
                Please proceed to the designated clinic area
                when your queue number is called.
            </p>
        </div>

        <div class="live-indicator">
            <span class="live-dot"></span>
            LIVE QUEUE
        </div>

    </div>

    <div class="content-grid">

        <!-- CALLED PATIENTS -->
        <section class="panel">

            <div class="panel-header">
                <h3>
                    <i class="bi bi-megaphone me-2"></i>
                    Called Patients
                </h3>

                <span>Proceed when your number appears</span>
            </div>

            <?php if (empty($calledPatients)): ?>

                <div class="empty-state">
                    <i class="bi bi-bell-slash"></i>
                    No patients are currently being called.
                </div>

            <?php else: ?>

                <div class="called-list">

                    <?php foreach ($calledPatients as $index => $patient): ?>

                        <div class="called-card <?= $index === 0 ? 'called-highlight' : '' ?>">

                            <div class="called-number">
                                <?= displayEscape($patient['queue_number']) ?>
                            </div>

                            <div class="called-meta">

                                <span class="status <?= statusClass($patient['queue_status']) ?>">
                                    <?= displayEscape($patient['queue_status']) ?>
                                </span>

                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </section>

        <!-- WAITING QUEUE -->
        <section class="panel">

            <div class="panel-header">
                <h3>
                    <i class="bi bi-list-ol me-2"></i>
                    Waiting Queue
                </h3>

                <span>Next in line</span>
            </div>

            <div class="waiting-content">

                <div class="waiting-count">
                    <?= number_format($waitingCount) ?>
                    patient(s) currently waiting
                </div>

                <?php if (empty($waitingPatients)): ?>

                    <div class="empty-state">
                        <i class="bi bi-check-circle"></i>
                        No patients are waiting in the queue.
                    </div>

                <?php else: ?>

                    <?php foreach ($waitingPatients as $patient): ?>

                        <div class="waiting-row">

                            <div class="waiting-number">
                                <?= displayEscape($patient['queue_number']) ?>
                            </div>

                            <div class="waiting-details">

                                <span class="waiting-time">
                                    Arrived:

                                    <?php if (!empty($patient['arrival_time'])): ?>
                                        <?= displayEscape(
                                            date(
                                                'h:i A',
                                                strtotime($patient['arrival_time'])
                                            )
                                        ) ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>

                                </span>

                            </div>

                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>

        </section>

    </div>

    <!-- QUEUE SUMMARY -->
    <div class="summary-strip">

        <div class="summary-box">
            <strong>
                <?= number_format($calledCount) ?>
            </strong>

            <span>Currently Called / In Consultation</span>
        </div>

        <div class="summary-box">
            <strong>
                <?= number_format($waitingCount) ?>
            </strong>

            <span>Patients Waiting</span>
        </div>

        <div class="summary-box">
            <strong>
                <?= number_format($calledCount + $waitingCount) ?>
            </strong>

            <span>Total Active Queue Entries</span>
        </div>

    </div>

    <!-- FOOTER -->
    <div class="footer">
        ClinicQ Dynamic Queue and Priority-Based Patient Triage Management System
        <br>
        This display refreshes automatically every 10 seconds.
    </div>

</main>

<!-- CLOCK SCRIPT -->
<script>
function updateClock() {
    const now = new Date();

    const timeElement = document.getElementById('clockTime');
    const dateElement = document.getElementById('clockDate');

    if (timeElement) {
        timeElement.textContent = now.toLocaleTimeString('en-PH', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: true
        });
    }

    if (dateElement) {
        dateElement.textContent = now.toLocaleDateString('en-PH', {
            weekday: 'long',
            year: 'numeric',
            month: 'long',
            day: 'numeric'
        });
    }
}

updateClock();
setInterval(updateClock, 1000);
</script>

</body>
</html>
