<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'receptionist', 'nurse', 'doctor']);

$user = currentUser();

$currentRole = strtolower(trim((string) ($user['role_name'] ?? '')));

/*
|--------------------------------------------------------------------------
| DASHBOARD STATISTICS
|--------------------------------------------------------------------------
*/

$statsStmt = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM patients) AS total_patients,

        (SELECT COUNT(*)
         FROM queue_entries
         WHERE queue_date = CURRENT_DATE
         AND queue_status = 'Waiting') AS waiting_patients,

        (SELECT COUNT(*)
         FROM queue_entries
         WHERE queue_date = CURRENT_DATE
         AND queue_status IN ('Called', 'In Consultation')) AS in_progress,

        (SELECT COUNT(*)
         FROM queue_entries
         WHERE queue_date = CURRENT_DATE
         AND queue_status = 'Completed') AS completed,

        (SELECT COUNT(*)
         FROM queue_entries
         WHERE queue_date = CURRENT_DATE
         AND priority_level = 'Emergency'
         AND queue_status NOT IN ('Completed', 'Cancelled', 'No Show')) AS emergency,

        (SELECT COUNT(*)
         FROM queue_entries
         WHERE queue_date = CURRENT_DATE
         AND priority_level = 'Urgent'
         AND queue_status NOT IN ('Completed', 'Cancelled', 'No Show')) AS urgent
");

$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

/*
|--------------------------------------------------------------------------
| RECENT QUEUE ACTIVITY
|--------------------------------------------------------------------------
*/

$recentStmt = $pdo->query("
    SELECT
        q.queue_number,
        q.priority_level,
        q.queue_status,
        q.arrival_time,
        p.patient_code,
        p.first_name,
        p.last_name
    FROM queue_entries q
    JOIN patients p
        ON p.patient_id = q.patient_id
    WHERE q.queue_date = CURRENT_DATE
    ORDER BY q.arrival_time DESC
    LIMIT 8
");

$recentQueue = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| HOURLY QUEUE ENTRY CHART
|--------------------------------------------------------------------------
*/

$chartStmt = $pdo->query("
    SELECT
        EXTRACT(HOUR FROM arrival_time)::INTEGER AS hour,
        COUNT(*) AS total
    FROM queue_entries
    WHERE queue_date = CURRENT_DATE
    GROUP BY EXTRACT(HOUR FROM arrival_time)
    ORDER BY hour
");

$chartRows = $chartStmt->fetchAll(PDO::FETCH_ASSOC);

$hourLabels = [];
$hourData = [];

for ($i = 7; $i <= 19; $i++) {
    $hourLabels[] = date('g A', strtotime("$i:00"));
    $hourData[] = 0;
}

foreach ($chartRows as $row) {
    $index = (int) $row['hour'] - 7;

    if ($index >= 0 && $index < count($hourData)) {
        $hourData[$index] = (int) $row['total'];
    }
}

$hasChartData = array_sum($hourData) > 0;

/*
|--------------------------------------------------------------------------
| BADGE HELPERS
|--------------------------------------------------------------------------
*/

function priorityBadge(string $priority): string
{
    return match (strtolower($priority)) {
        'emergency' => 'cq-priority-emergency',
        'urgent' => 'cq-priority-urgent',
        'semi-urgent' => 'cq-priority-semi',
        'non-urgent' => 'cq-priority-normal',
        default => 'cq-priority-normal'
    };
}

function statusBadge(string $status): string
{
    return match (strtolower($status)) {
        'waiting' => 'cq-status-waiting',
        'called' => 'cq-status-called',
        'in consultation' => 'cq-status-consultation',
        'completed' => 'cq-status-completed',
        'cancelled' => 'cq-status-cancelled',
        'no show' => 'cq-status-noshow',
        default => 'cq-status-default'
    };
}

$initial = clinicq_initials($user['full_name'] ?? 'User');
$roleLabel = ucfirst($currentRole ?: 'User');

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#263b50">

    <title>ClinicQ | Dashboard</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet"
    >

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <style>
        /* =====================================================
           CLINICQ DESIGN SYSTEM
        ===================================================== */

        :root {
            --cq-navy: #263b50;
            --cq-navy-dark: #1d3043;
            --cq-blue: #526f8a;
            --cq-blue-light: #eaf1f7;

            --cq-background: #f5f7fa;
            --cq-surface: #ffffff;
            --cq-surface-soft: #f5f8fb;

            --cq-text: #303c49;
            --cq-muted: #596b7e;
            --cq-border: #e1e7ed;

            --cq-green: #416649;
            --cq-orange: #80551f;
            --cq-red: #8d302a;
            --cq-purple: #625075;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        html {
            min-height: 100%;
            width: 100%;
            overflow-x: hidden;
            scroll-behavior: smooth;
        }

        body {
            width: 100%;
            min-height: 100vh;
            margin: 0;
            padding: 0;
            overflow-x: hidden;

            background: var(--cq-background);
            color: var(--cq-text);

            font-family: 'Inter', sans-serif;
            font-size: 16px;
            line-height: 1.5;
        }

        button,
        input,
        select,
        textarea {
            font-family: inherit;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 3px solid #3978ad;
            outline-offset: 3px;
        }

        /* =====================================================
           MAIN LAYOUT
        ===================================================== */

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

            background: var(--cq-background);
        }

        /* =====================================================
           SIDEBAR
        ===================================================== */

        .app-layout > aside.sidebar {
            flex: 0 0 255px !important;

            width: 255px !important;
            min-width: 255px !important;
            max-width: 255px !important;

            height: 100vh !important;
            min-height: 100vh;

            position: sticky !important;
            top: 0 !important;

            align-self: flex-start;

            margin: 0 !important;
            padding: 25px 17px 18px !important;

            display: flex !important;
            flex-direction: column !important;

            overflow-y: auto;
            overflow-x: hidden;

            background: var(--cq-navy) !important;
            color: #ffffff !important;

            z-index: 100;
        }

        .app-layout > aside.sidebar .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 4px 9px 28px;
            border-bottom: 1px solid rgba(255,255,255,.09);
        }

        .app-layout > aside.sidebar .brand-icon,
        .app-layout > aside.sidebar .profile-avatar {
            background: #eaf1f7 !important;
            color: var(--cq-navy) !important;
        }

        .app-layout > aside.sidebar .sidebar-section {
            color: #c4d0dc !important;
        }

        .app-layout > aside.sidebar .sidebar-nav a {
            color: #d4dfeb !important;
        }

        .app-layout > aside.sidebar .sidebar-nav a i {
            color: #c1d0df !important;
        }

        .app-layout > aside.sidebar .sidebar-nav a:hover {
            background: rgba(255,255,255,.10) !important;
            color: #ffffff !important;
        }

        .app-layout > aside.sidebar .sidebar-nav a.active {
            background: #eaf1f7 !important;
            color: var(--cq-navy) !important;
        }

        .app-layout > aside.sidebar .sidebar-nav a.active i {
            color: var(--cq-navy) !important;
        }

        .app-layout > aside.sidebar .user-details strong {
            color: #ffffff !important;
        }

        .app-layout > aside.sidebar .logout-button {
            color: #d5e0ee !important;
        }

        /* =====================================================
           MAIN CONTENT
        ===================================================== */

        .app-layout > main.main-content {
            display: block !important;

            flex: 1 1 0% !important;

            width: 0 !important;
            min-width: 0 !important;
            max-width: none !important;

            min-height: 100vh;

            position: relative !important;

            margin: 0 !important;
            padding: 0 !important;

            overflow-x: hidden;
            overflow-y: visible;

            background: var(--cq-background);
        }

        /* =====================================================
           TOPBAR
        ===================================================== */

        .cq-topbar {
            width: 100%;
            min-width: 0;
            min-height: 80px;

            padding: 15px 32px;

            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;

            background: #ffffff;
            border-bottom: 1px solid var(--cq-border);

            position: relative;
            z-index: 5;
        }

        .cq-topbar-title {
            margin: 0;
            color: var(--cq-navy);
            font-size: 20px;
            font-weight: 700;
        }

        .cq-topbar-subtitle {
            margin-top: 5px;
            color: var(--cq-muted);
            font-size: 13px;
        }

        .cq-topbar-right {
            display: flex;
            align-items: center;
            gap: 20px;
        }

        .cq-date {
            text-align: right;
        }

        .cq-date strong {
            display: block;
            color: var(--cq-text);
            font-size: 13px;
        }

        .cq-date span {
            color: var(--cq-muted);
            font-size: 12px;
        }

        .cq-profile {
            display: flex;
            align-items: center;
            gap: 10px;
            padding-left: 17px;
            border-left: 1px solid var(--cq-border);
        }

        .cq-avatar {
            width: 44px;
            height: 44px;
            flex-shrink: 0;

            display: grid;
            place-items: center;

            border-radius: 50%;
            background: var(--cq-blue-light);
            color: var(--cq-navy);

            font-size: 14px;
            font-weight: 700;
        }

        .cq-profile-info strong {
            display: block;
            color: var(--cq-navy);
            font-size: 13px;
        }

        .cq-profile-info span {
            color: var(--cq-muted);
            font-size: 12px;
        }

        /* =====================================================
           CONTENT
        ===================================================== */

        .cq-content {
            display: block;
            width: 100%;
            min-width: 0;
            max-width: 1600px;

            margin: 0 auto;
            padding: 30px 32px;
        }

        .cq-welcome {
            width: 100%;

            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 15px;

            margin-bottom: 25px;
        }

        .cq-welcome h2 {
            margin: 0 0 8px;
            color: var(--cq-navy);
            font-size: 25px;
            font-weight: 700;
            letter-spacing: -.5px;
        }

        .cq-welcome p {
            margin: 0;
            color: var(--cq-muted);
            font-size: 14px;
            line-height: 1.7;
        }

        .cq-live {
            display: inline-flex;
            align-items: center;
            gap: 9px;

            padding: 10px 15px;

            border-radius: 20px;
            background: #edf4ee;
            color: var(--cq-green);

            font-size: 12px;
            font-weight: 700;
            letter-spacing: .3px;
        }

        .cq-live-dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: var(--cq-green);
        }

        .cq-section-label {
            margin-bottom: 13px;

            color: #526579;
            font-size: 13px;
            font-weight: 700;
            letter-spacing: .6px;
            text-transform: uppercase;
        }

        .cq-content .row {
            width: auto;
            min-width: 0;
        }

        .cq-content [class*="col-"] {
            min-width: 0;
        }

        /* =====================================================
           STATISTICS CARDS
        ===================================================== */

        .cq-stat-card {
            height: 100%;
            min-width: 0;

            padding: 23px;

            background: var(--cq-surface);
            border: 1px solid var(--cq-border);
            border-radius: 13px;

            box-shadow: 0 2px 10px rgba(35,59,83,.035);
        }

        .cq-stat-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
        }

        .cq-stat-label {
            margin-bottom: 15px;
            color: var(--cq-muted);
            font-size: 14px;
            font-weight: 600;
        }

        .cq-stat-number {
            margin-bottom: 9px;
            color: var(--cq-navy);
            font-size: 34px;
            font-weight: 700;
            letter-spacing: -.7px;
            line-height: 1;
            font-variant-numeric: tabular-nums;
        }

        .cq-stat-caption {
            color: var(--cq-muted);
            font-size: 12px;
            line-height: 1.5;
        }

        .cq-stat-icon {
            width: 49px;
            height: 49px;
            flex-shrink: 0;

            display: grid;
            place-items: center;

            border-radius: 11px;
            font-size: 21px;
        }

        .cq-icon-beige {
            background: #eaf1f7;
            color: var(--cq-blue);
        }

        .cq-icon-orange {
            background: #f8f1e7;
            color: var(--cq-orange);
        }

        .cq-icon-purple {
            background: #f0edf4;
            color: var(--cq-purple);
        }

        .cq-icon-green {
            background: #edf3ed;
            color: var(--cq-green);
        }

        /* =====================================================
           PRIORITY MONITORING
        ===================================================== */

        .cq-priority-card {
            height: 100%;
            min-width: 0;

            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;

            padding: 23px;

            border: 1px solid transparent;
            border-radius: 13px;
        }

        .cq-priority-card small {
            font-size: 13px;
            font-weight: 700;
            letter-spacing: .5px;
        }

        .cq-priority-card h2 {
            margin: 10px 0 7px;
            font-size: 36px;
            font-weight: 700;
        }

        .cq-priority-card span {
            font-size: 13px;
            line-height: 1.5;
        }

        .cq-priority-card > i {
            flex-shrink: 0;
            font-size: 34px;
            opacity: .75;
        }

        .cq-emergency-card {
            background: #f8eae8;
            color: #8d302a;
            border-color: #eac9c5;
        }

        .cq-urgent-card {
            background: #f8f1e6;
            color: #80551f;
            border-color: #e8d9bd;
        }

        /* =====================================================
           PANELS
        ===================================================== */

        .cq-panel {
            height: 100%;
            min-width: 0;

            padding: 23px;

            background: var(--cq-surface);
            border: 1px solid var(--cq-border);
            border-radius: 13px;

            box-shadow: 0 2px 10px rgba(35,59,83,.035);
        }

        .cq-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;

            margin-bottom: 21px;
        }

        .cq-panel-header h6 {
            margin: 0 0 6px;
            color: var(--cq-navy);
            font-size: 16px;
            font-weight: 700;
        }

        .cq-panel-header small {
            color: var(--cq-muted);
            font-size: 13px;
        }

        .cq-panel-header > i {
            color: var(--cq-blue);
            font-size: 21px;
        }

        /* =====================================================
           CHART
        ===================================================== */

        .cq-chart-container {
            width: 100%;
            height: 270px;
            position: relative;
        }

        .cq-chart-empty {
            min-height: 270px;

            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;

            padding: 25px;

            border: 1px dashed var(--cq-border);
            border-radius: 10px;
            background: var(--cq-surface-soft);

            text-align: center;
        }

        .cq-chart-empty i {
            margin-bottom: 13px;
            color: #8293a4;
            font-size: 34px;
        }

        .cq-chart-empty strong {
            margin-bottom: 7px;
            color: var(--cq-text);
            font-size: 15px;
        }

        .cq-chart-empty span {
            color: var(--cq-muted);
            font-size: 13px;
            line-height: 1.6;
        }

        /* =====================================================
           TABLE
        ===================================================== */

        .cq-table {
            width: 100%;
            margin: 0;
            white-space: nowrap;
        }

        .cq-table thead th {
            padding: 15px;

            background: var(--cq-surface-soft);
            color: #526579;

            border-bottom: 1px solid var(--cq-border);

            font-size: 12px;
            font-weight: 700;
            letter-spacing: .3px;
            text-transform: uppercase;
        }

        .cq-table tbody td {
            padding: 16px 15px;

            color: var(--cq-text);
            border-bottom: 1px solid var(--cq-border);

            font-size: 13px;
            vertical-align: middle;
        }

        .cq-table tbody tr:last-child td {
            border-bottom: none;
        }

        .cq-table tbody tr:hover {
            background: #f9fbfd;
        }

        .cq-queue-number {
            color: var(--cq-blue);
            font-size: 14px;
            font-weight: 700;
        }

        .cq-patient-name {
            margin-bottom: 5px;
            color: var(--cq-text);
            font-size: 13px;
            font-weight: 600;
        }

        .cq-patient-code {
            color: var(--cq-muted);
            font-size: 12px;
        }

        /* =====================================================
           PRIORITY BADGES
        ===================================================== */

        .cq-priority-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;

            padding: 7px 11px;

            border-radius: 20px;

            font-size: 12px;
            font-weight: 700;
        }

        .cq-priority-emergency {
            background: #f8e8e6;
            color: #8d302a;
        }

        .cq-priority-urgent {
            background: #f8f0e3;
            color: #80551f;
        }

        .cq-priority-semi {
            background: #f1f2e8;
            color: #696936;
        }

        .cq-priority-normal {
            background: #eaf1f7;
            color: #355b7d;
        }

        /* =====================================================
           STATUS BADGES
        ===================================================== */

        .cq-status {
            display: inline-block;
            padding: 7px 11px;

            border-radius: 20px;

            font-size: 12px;
            font-weight: 700;
        }

        .cq-status-waiting {
            background: #f8f0e3;
            color: #80551f;
        }

        .cq-status-called {
            background: #eaf1f7;
            color: #355b7d;
        }

        .cq-status-consultation {
            background: #f0edf4;
            color: #625075;
        }

        .cq-status-completed {
            background: #edf3ed;
            color: #416649;
        }

        .cq-status-cancelled {
            background: #f8e8e6;
            color: #8d302a;
        }

        .cq-status-noshow,
        .cq-status-default {
            background: #f0f2f5;
            color: #526579;
        }

        /* =====================================================
           VIEW BUTTON
        ===================================================== */

        .cq-view-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;

            min-height: 44px;
            padding: 10px 15px;

            border: 1px solid #dce6ef;
            border-radius: 8px;

            background: var(--cq-blue-light);
            color: var(--cq-navy);

            font-size: 13px;
            font-weight: 600;
            text-decoration: none;

            transition: .2s ease;
        }

        .cq-view-button:hover {
            background: var(--cq-navy);
            color: #ffffff;
            border-color: var(--cq-navy);
        }

        /* =====================================================
           EMPTY STATE
        ===================================================== */

        .cq-empty-state {
            padding: 45px 15px !important;
            color: var(--cq-muted) !important;
            text-align: center;
        }

        .cq-empty-state i {
            display: block;
            margin-bottom: 13px;
            color: #8293a4;
            font-size: 32px;
        }

        .cq-empty-state strong {
            display: block;
            margin-bottom: 7px;
            color: var(--cq-text);
            font-size: 15px;
        }

        .cq-empty-state span {
            font-size: 13px;
        }

        /* =====================================================
           ACCESSIBILITY
        ===================================================== */

        .cq-accessibility {
            margin-bottom: 27px;
            padding: 23px;

            background: #ffffff;
            border: 1px solid var(--cq-border);
            border-radius: 13px;

            box-shadow: 0 2px 10px rgba(35,59,83,.035);
        }

        .cq-accessibility-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;

            margin-bottom: 19px;
        }

        .cq-accessibility-heading h3 {
            margin: 0 0 6px;
            color: var(--cq-navy);
            font-size: 17px;
            font-weight: 700;
        }

        .cq-accessibility-heading p {
            margin: 0;
            color: var(--cq-muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .cq-accessibility-heading > i {
            color: var(--cq-blue);
            font-size: 34px;
        }

        .cq-accessibility-controls {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 11px;
        }

        .cq-accessibility-button,
        .cq-accessibility-size button {
            min-height: 48px;
            padding: 11px 16px;

            border: 2px solid #526f8a;
            border-radius: 9px;

            background: #ffffff;
            color: #263b50;

            font-family: inherit;
            font-size: 14px;
            font-weight: 600;

            cursor: pointer;
            transition: .2s ease;
        }

        .cq-accessibility-button:hover,
        .cq-accessibility-size button:hover,
        .cq-accessibility-button[aria-pressed="true"] {
            background: var(--cq-navy);
            color: #ffffff;
        }

        .cq-accessibility-button i {
            margin-right: 7px;
        }

        .cq-accessibility-button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .cq-accessibility-size {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;

            color: var(--cq-text);
            font-size: 14px;
            font-weight: 600;
        }

        .cq-accessibility-size button {
            min-width: 48px;
            font-size: 17px;
        }

        .cq-speech-rate {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;

            margin-top: 17px;

            color: var(--cq-text);
            font-size: 14px;
        }

        .cq-speech-rate input {
            width: 180px;
            max-width: 100%;
            accent-color: var(--cq-navy);
        }

        .cq-speech-rate span {
            font-weight: 700;
        }

        /* =====================================================
           LARGE TEXT MODE
        ===================================================== */

        body.cq-large-text {
            font-size: 19px;
        }

        body.cq-large-text .cq-topbar-title {
            font-size: 25px;
        }

        body.cq-large-text .cq-topbar-subtitle,
        body.cq-large-text .cq-date strong,
        body.cq-large-text .cq-date span,
        body.cq-large-text .cq-profile-info strong,
        body.cq-large-text .cq-profile-info span,
        body.cq-large-text .cq-welcome p,
        body.cq-large-text .cq-stat-label,
        body.cq-large-text .cq-stat-caption,
        body.cq-large-text .cq-priority-card small,
        body.cq-large-text .cq-priority-card span,
        body.cq-large-text .cq-panel-header small,
        body.cq-large-text .cq-table thead th,
        body.cq-large-text .cq-table tbody td,
        body.cq-large-text .cq-patient-name,
        body.cq-large-text .cq-patient-code,
        body.cq-large-text .cq-status,
        body.cq-large-text .cq-priority-badge,
        body.cq-large-text .cq-view-button {
            font-size: 17px;
        }

        body.cq-large-text .cq-welcome h2 {
            font-size: 30px;
        }

        body.cq-large-text .cq-stat-number,
        body.cq-large-text .cq-priority-card h2 {
            font-size: 40px;
        }

        /* =====================================================
           HIGH CONTRAST MODE
        ===================================================== */

        body.cq-high-contrast {
            --cq-background: #ffffff;
            --cq-surface: #ffffff;
            --cq-surface-soft: #eeeeee;

            --cq-text: #000000;
            --cq-muted: #222222;
            --cq-border: #555555;

            --cq-navy: #102c48;
            --cq-blue: #164c78;
        }

        body.cq-high-contrast .cq-stat-card,
        body.cq-high-contrast .cq-panel,
        body.cq-high-contrast .cq-accessibility {
            border: 2px solid #222222;
        }

        body.cq-high-contrast .cq-table tbody td,
        body.cq-high-contrast .cq-table thead th {
            color: #000000;
        }

        body.cq-high-contrast .cq-status,
        body.cq-high-contrast .cq-priority-badge {
            border: 1px solid currentColor;
        }

        /* =====================================================
           FOOTER
        ===================================================== */

        .cq-footer {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;

            margin-top: 25px;
            padding: 21px 0 5px;

            border-top: 1px solid var(--cq-border);

            color: var(--cq-muted);
            font-size: 12px;
        }

        .cq-footer strong {
            color: var(--cq-navy);
        }

        /* =====================================================
           RESPONSIVE
        ===================================================== */

        @media (max-width: 1100px) {
            .cq-content {
                padding: 24px;
            }

            .cq-topbar {
                padding: 15px 24px;
            }
        }

        @media (max-width: 768px) {
            .app-layout > aside.sidebar {
                flex-basis: 245px !important;
                width: 245px !important;
                min-width: 245px !important;
                max-width: 245px !important;
            }

            .cq-topbar {
                min-height: 70px;
                padding: 13px 17px;
            }

            .cq-content {
                padding: 22px 17px;
            }

            .cq-welcome h2 {
                font-size: 22px;
            }

            .cq-stat-card,
            .cq-panel,
            .cq-priority-card {
                padding: 19px;
            }

            .cq-stat-number {
                font-size: 30px;
            }

            .cq-profile {
                padding-left: 10px;
            }

            .cq-profile-info {
                display: none;
            }

            .cq-chart-container {
                height: 230px;
            }
        }

        @media (max-width: 600px) {
            .app-layout {
                flex-direction: column !important;
            }

            .app-layout > aside.sidebar {
                position: relative !important;
                top: auto !important;

                width: 100% !important;
                min-width: 100% !important;
                max-width: 100% !important;

                height: auto !important;
                min-height: 0;

                flex: 0 0 auto !important;
            }

            .app-layout > main.main-content {
                width: 100% !important;
                min-width: 0 !important;
                flex: 1 1 auto !important;
            }

            .cq-accessibility-controls {
                align-items: stretch;
                flex-direction: column;
            }

            .cq-accessibility-button {
                width: 100%;
                text-align: left;
            }

            .cq-speech-rate {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media (max-width: 480px) {
            .cq-date {
                display: none;
            }

            .cq-welcome {
                align-items: flex-start;
            }

            .cq-live {
                font-size: 11px;
            }

            .cq-footer {
                flex-direction: column;
            }

            .cq-panel-header {
                align-items: flex-start;
            }

            .cq-accessibility {
                padding: 18px;
            }

            .cq-stat-number {
                font-size: 28px;
            }
        }

        /* =====================================================
           REDUCED MOTION
        ===================================================== */

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                transition-duration: .01ms !important;
                animation-duration: .01ms !important;
                animation-iteration-count: 1 !important;
            }
        }
    </style>
</head>

<body>

<div class="app-layout">

    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="main-content">

        <!-- TOPBAR -->

        <header class="cq-topbar">

            <div>
                <h1 class="cq-topbar-title">Dashboard</h1>

                <p class="cq-topbar-subtitle mb-0">
                    Your ClinicQ Workspace
                </p>
            </div>

            <div class="cq-topbar-right">

                <div class="cq-date">
                    <strong><?= e(date('F d, Y')) ?></strong>
                    <span><?= e(date('l')) ?></span>
                </div>

                <div class="cq-profile">

                    <div class="cq-avatar" aria-hidden="true">
                        <?= e($initial) ?>
                    </div>

                    <div class="cq-profile-info">
                        <strong>
                            <?= e($user['full_name'] ?? 'User') ?>
                        </strong>

                        <span><?= e($roleLabel) ?></span>
                    </div>

                </div>

            </div>

        </header>

        <div class="cq-content">

            <!-- WELCOME -->

            <section class="cq-welcome">

                <div>
                    <h2>
                        Good day, <?= e($user['full_name'] ?? 'User') ?>!
                    </h2>

                    <p>
                        Here's an overview of today's clinic operations
                        and patient queue activity.
                    </p>
                </div>

                <div class="cq-live">
                    <span class="cq-live-dot" aria-hidden="true"></span>
                    DAILY OVERVIEW
                </div>

            </section>

            <!-- ACCESSIBILITY ASSISTANCE -->

            <section
                class="cq-accessibility"
                aria-labelledby="accessibilityTitle"
            >

                <div class="cq-accessibility-heading">

                    <div>
                        <h3 id="accessibilityTitle">
                            Accessibility Assistance
                        </h3>

                        <p>
                            Adjust the dashboard to make it easier to read
                            and navigate.
                        </p>
                    </div>

                    <i
                        class="bi bi-universal-access-circle"
                        aria-hidden="true"
                    ></i>

                </div>

                <div class="cq-accessibility-controls">

                    <button
                        type="button"
                        id="voiceToggle"
                        class="cq-accessibility-button"
                        aria-pressed="false"
                    >
                        <i class="bi bi-volume-up-fill" aria-hidden="true"></i>

                        <span id="voiceToggleText">
                            Enable Voice Guidance
                        </span>
                    </button>

                    <div class="cq-accessibility-size">

                        <span>Text Size:</span>

                        <button
                            type="button"
                            id="decreaseText"
                            aria-label="Decrease text size"
                        >
                            A−
                        </button>

                        <button
                            type="button"
                            id="increaseText"
                            aria-label="Increase text size"
                        >
                            A+
                        </button>

                    </div>

                    <button
                        type="button"
                        id="contrastToggle"
                        class="cq-accessibility-button"
                        aria-pressed="false"
                    >
                        <i class="bi bi-circle-half" aria-hidden="true"></i>
                        High Contrast
                    </button>

                    <button
                        type="button"
                        id="repeatSpeech"
                        class="cq-accessibility-button"
                    >
                        <i class="bi bi-volume-up" aria-hidden="true"></i>
                        Read Page Introduction
                    </button>

                    <button
                        type="button"
                        id="resetAccessibility"
                        class="cq-accessibility-button"
                    >
                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                        Reset Settings
                    </button>

                </div>

                <div class="cq-speech-rate">

                    <label for="speechRate">
                        Voice Speed
                    </label>

                    <input
                        type="range"
                        id="speechRate"
                        min="0.7"
                        max="1.3"
                        step="0.1"
                        value="1"
                    >

                    <span id="speechRateValue">1.0x</span>

                </div>

                <div
                    id="voiceAnnouncement"
                    class="visually-hidden"
                    aria-live="polite"
                    aria-atomic="true"
                ></div>

            </section>

            <!-- CLINIC STATISTICS -->

            <div class="cq-section-label">
                Clinic Statistics
            </div>

            <div class="row g-3 mb-4">

                <div class="col-12 col-sm-6 col-xl-3">

                    <div class="cq-stat-card">

                        <div class="cq-stat-top">

                            <div>
                                <div class="cq-stat-label">
                                    Total Patients
                                </div>

                                <div class="cq-stat-number">
                                    <?= number_format((int)($stats['total_patients'] ?? 0)) ?>
                                </div>

                                <div class="cq-stat-caption">
                                    All registered patient records
                                </div>
                            </div>

                            <div class="cq-stat-icon cq-icon-beige">
                                <i class="bi bi-people-fill" aria-hidden="true"></i>
                            </div>

                        </div>

                    </div>

                </div>

                <div class="col-12 col-sm-6 col-xl-3">

                    <div class="cq-stat-card">

                        <div class="cq-stat-top">

                            <div>
                                <div class="cq-stat-label">
                                    Waiting Patients
                                </div>

                                <div class="cq-stat-number">
                                    <?= number_format((int)($stats['waiting_patients'] ?? 0)) ?>
                                </div>

                                <div class="cq-stat-caption">
                                    Waiting in today's queue
                                </div>
                            </div>

                            <div class="cq-stat-icon cq-icon-orange">
                                <i class="bi bi-hourglass-split" aria-hidden="true"></i>
                            </div>

                        </div>

                    </div>

                </div>

                <div class="col-12 col-sm-6 col-xl-3">

                    <div class="cq-stat-card">

                        <div class="cq-stat-top">

                            <div>
                                <div class="cq-stat-label">
                                    In Progress
                                </div>

                                <div class="cq-stat-number">
                                    <?= number_format((int)($stats['in_progress'] ?? 0)) ?>
                                </div>

                                <div class="cq-stat-caption">
                                    Called or in consultation today
                                </div>
                            </div>

                            <div class="cq-stat-icon cq-icon-purple">
                                <i class="bi bi-person-check-fill" aria-hidden="true"></i>
                            </div>

                        </div>

                    </div>

                </div>

                <div class="col-12 col-sm-6 col-xl-3">

                    <div class="cq-stat-card">

                        <div class="cq-stat-top">

                            <div>
                                <div class="cq-stat-label">
                                    Completed
                                </div>

                                <div class="cq-stat-number">
                                    <?= number_format((int)($stats['completed'] ?? 0)) ?>
                                </div>

                                <div class="cq-stat-caption">
                                    Completed queue entries today
                                </div>
                            </div>

                            <div class="cq-stat-icon cq-icon-green">
                                <i class="bi bi-clipboard2-check-fill" aria-hidden="true"></i>
                            </div>

                        </div>

                    </div>

                </div>

            </div>

            <!-- CLINICAL PRIORITY MONITORING -->

            <div class="cq-section-label">
                Clinical Priority Monitoring
            </div>

            <div class="row g-3 mb-4">

                <div class="col-md-6">

                    <div class="cq-priority-card cq-emergency-card">

                        <div>
                            <small>ACTIVE EMERGENCY CASES</small>

                            <h2>
                                <?= number_format((int)($stats['emergency'] ?? 0)) ?>
                            </h2>

                            <span>
                                Requires immediate clinical attention
                            </span>
                        </div>

                        <i
                            class="bi bi-exclamation-triangle-fill"
                            aria-hidden="true"
                        ></i>

                    </div>

                </div>

                <div class="col-md-6">

                    <div class="cq-priority-card cq-urgent-card">

                        <div>
                            <small>ACTIVE URGENT CASES</small>

                            <h2>
                                <?= number_format((int)($stats['urgent'] ?? 0)) ?>
                            </h2>

                            <span>
                                Requires prompt medical assessment
                            </span>
                        </div>

                        <i class="bi bi-activity" aria-hidden="true"></i>

                    </div>

                </div>

            </div>

            <!-- PATIENT ANALYTICS -->

            <div class="cq-section-label">
                Patient Analytics
            </div>

            <div class="row g-3 mb-4">

                <div class="col-12">

                    <div class="cq-panel">

                        <div class="cq-panel-header">

                            <div>
                                <h6>Hourly Queue Entries</h6>

                                <small>
                                    Number of queue entries recorded during
                                    each hour today
                                </small>
                            </div>

                            <i
                                class="bi bi-bar-chart-line"
                                aria-hidden="true"
                            ></i>

                        </div>

                        <?php if ($hasChartData): ?>

                            <div
                                class="cq-chart-container"
                                role="img"
                                aria-label="Line chart showing the number of queue entries recorded during each hour today."
                            >
                                <canvas
                                    id="patientChart"
                                    aria-hidden="true"
                                ></canvas>
                            </div>

                            <div class="visually-hidden">

                                <p>Hourly queue entries:</p>

                                <ul>
                                    <?php foreach ($hourLabels as $index => $label): ?>
                                        <li>
                                            <?= e($label) ?>:
                                            <?= (int)$hourData[$index] ?> queue entries
                                        </li>
                                    <?php endforeach; ?>
                                </ul>

                            </div>

                        <?php else: ?>

                            <div class="cq-chart-empty">

                                <i
                                    class="bi bi-bar-chart"
                                    aria-hidden="true"
                                ></i>

                                <strong>No queue entries recorded yet</strong>

                                <span>
                                    Today's hourly queue activity will appear
                                    here when queue entries are recorded.
                                </span>

                            </div>

                        <?php endif; ?>

                    </div>

                </div>

            </div>

            <!-- RECENT QUEUE ACTIVITY -->

            <div class="cq-section-label">
                Patient Queue Management
            </div>

            <div class="cq-panel">

                <div class="cq-panel-header">

                    <div>
                        <h6>Recent Queue Activity</h6>

                        <small>
                            Latest patient queue entries for today
                        </small>
                    </div>

                    <?php if (clinicq_has_permission('queue_management')): ?>

                        <a
                            href="../receptionist/queue.php"
                            class="cq-view-button"
                        >
                            View Full Queue
                            <i class="bi bi-arrow-right" aria-hidden="true"></i>
                        </a>

                    <?php elseif (clinicq_has_permission('patient_records')): ?>

                        <a
                            href="patients.php"
                            class="cq-view-button"
                        >
                            View Patient Records
                            <i class="bi bi-arrow-right" aria-hidden="true"></i>
                        </a>

                    <?php endif; ?>

                </div>

                <div class="table-responsive">

                    <table class="table cq-table align-middle">

                        <caption class="visually-hidden">
                            Recent patient queue activity, including queue
                            number, patient information, priority, arrival
                            time, and queue status.
                        </caption>

                        <thead>
                            <tr>
                                <th scope="col">Queue Number</th>
                                <th scope="col">Patient Information</th>
                                <th scope="col">Priority Level</th>
                                <th scope="col">Arrival Time</th>
                                <th scope="col">Queue Status</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if (empty($recentQueue)): ?>

                            <tr>
                                <td colspan="5" class="cq-empty-state">

                                    <i
                                        class="bi bi-clipboard2"
                                        aria-hidden="true"
                                    ></i>

                                    <strong>
                                        No patients registered today.
                                    </strong>

                                    <span>
                                        Today's queue entries will appear here.
                                    </span>

                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($recentQueue as $item): ?>

                                <tr>

                                    <td>
                                        <span class="cq-queue-number">
                                            <?= e($item['queue_number']) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <div class="cq-patient-name">
                                            <?= e(
                                                clinicq_patient_name(
                                                    $item['first_name'] ?? '',
                                                    $item['last_name'] ?? ''
                                                )
                                            ) ?>
                                        </div>

                                        <div class="cq-patient-code">
                                            <?= e($item['patient_code']) ?>
                                        </div>
                                    </td>

                                    <td>
                                        <span class="cq-priority-badge <?= e(priorityBadge($item['priority_level'] ?? '')) ?>">
                                            <i
                                                class="bi bi-circle-fill"
                                                aria-hidden="true"
                                                style="font-size:7px"
                                            ></i>

                                            <?= e($item['priority_level'] ?? 'Unclassified') ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= e(
                                            clinicq_format_time(
                                                $item['arrival_time'] ?? null
                                            )
                                        ) ?>
                                    </td>

                                    <td>
                                        <span class="cq-status <?= e(statusBadge($item['queue_status'] ?? '')) ?>">
                                            <?= e($item['queue_status'] ?? 'Unknown') ?>
                                        </span>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

            <!-- FOOTER -->

            <footer class="cq-footer">

                <span>
                    <strong>ClinicQ</strong>
                    · Dynamic Queue & Patient Triage Management
                </span>

                <span>
                    © <?= date('Y') ?> · Santo Tomas, Batangas
                </span>

            </footer>

        </div>

    </main>

</div>

<!-- =====================================================
     CHART.JS
===================================================== -->

<?php if ($hasChartData): ?>

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <script>
        const labels = <?= json_encode($hourLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

        const patientData = <?= json_encode($hourData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

        const chartElement = document.getElementById('patientChart');

        if (chartElement && typeof Chart !== 'undefined') {

            new Chart(chartElement, {

                type: 'line',

                data: {
                    labels: labels,

                    datasets: [{
                        label: 'Queue Entries',

                        data: patientData,

                        borderColor: '#526f8a',
                        backgroundColor: 'rgba(82, 111, 138, 0.12)',

                        fill: true,
                        tension: 0.35,
                        borderWidth: 3,

                        pointRadius: 4,
                        pointHoverRadius: 6,

                        pointBackgroundColor: '#526f8a',
                        pointBorderColor: '#ffffff',
                        pointBorderWidth: 2
                    }]
                },

                options: {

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
                            padding: 13,
                            cornerRadius: 8
                        }
                    },

                    scales: {

                        y: {

                            beginAtZero: true,

                            ticks: {
                                precision: 0,
                                color: '#526579',

                                font: {
                                    size: 12
                                }
                            },

                            grid: {
                                color: '#e1e7ed',
                                drawBorder: false
                            }
                        },

                        x: {

                            ticks: {
                                color: '#526579',

                                font: {
                                    size: 12
                                }
                            },

                            grid: {
                                display: false
                            }
                        }
                    }
                }
            });
        }
    </script>

<?php endif; ?>

<!-- =====================================================
     ACCESSIBILITY JAVASCRIPT
===================================================== -->

<script>
(function () {

    function initializeClinicQAccessibility() {

        const voiceToggle = document.getElementById('voiceToggle');
        const voiceToggleText = document.getElementById('voiceToggleText');

        const repeatSpeech = document.getElementById('repeatSpeech');
        const contrastToggle = document.getElementById('contrastToggle');
        const resetAccessibility = document.getElementById('resetAccessibility');

        const increaseText = document.getElementById('increaseText');
        const decreaseText = document.getElementById('decreaseText');

        const speechRate = document.getElementById('speechRate');
        const speechRateValue = document.getElementById('speechRateValue');

        const announcement = document.getElementById('voiceAnnouncement');

        if (
            !voiceToggle ||
            !repeatSpeech ||
            !contrastToggle ||
            !resetAccessibility ||
            !increaseText ||
            !decreaseText ||
            !speechRate ||
            !speechRateValue
        ) {
            console.error('ClinicQ accessibility controls could not be initialized.');
            return;
        }

        const speechSupported =
            'speechSynthesis' in window &&
            'SpeechSynthesisUtterance' in window;

        let voiceEnabled = false;
        let fontScale = 1;
        let highContrast = false;
        let speechRateCurrent = 1;
        let speechTimer = null;
        let lastSpokenElement = null;

        /*
        |--------------------------------------------------------------------------
        | ANNOUNCEMENTS
        |--------------------------------------------------------------------------
        */

        function announce(message) {

            if (!announcement) return;

            announcement.textContent = '';

            window.setTimeout(function () {
                announcement.textContent = message;
            }, 50);
        }

        /*
        |--------------------------------------------------------------------------
        | STOP SPEECH
        |--------------------------------------------------------------------------
        */

        function stopSpeech() {

            window.clearTimeout(speechTimer);

            if (speechSupported) {
                window.speechSynthesis.cancel();
            }
        }

        /*
        |--------------------------------------------------------------------------
        | TEXT TO SPEECH
        |--------------------------------------------------------------------------
        */

        function speak(message, force = false) {

            if (
                !speechSupported ||
                (!voiceEnabled && !force) ||
                !message
            ) {
                return;
            }

            stopSpeech();

            speechTimer = window.setTimeout(function () {

                const utterance = new SpeechSynthesisUtterance(message);

                utterance.lang = 'en-US';
                utterance.rate = speechRateCurrent;
                utterance.pitch = 1;
                utterance.volume = 1;

                window.speechSynthesis.speak(utterance);

            }, 150);
        }

        /*
        |--------------------------------------------------------------------------
        | SPEECH AVAILABILITY
        |--------------------------------------------------------------------------
        */

        if (!speechSupported) {

            voiceToggle.disabled = true;
            repeatSpeech.disabled = true;

            voiceToggleText.textContent =
                'Voice Guidance Unavailable';

            announce(
                'Voice guidance is not supported by this browser.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | ENABLE / DISABLE VOICE GUIDANCE
        |--------------------------------------------------------------------------
        */

        voiceToggle.addEventListener('click', function () {

            if (!speechSupported) return;

            voiceEnabled = !voiceEnabled;

            voiceToggle.setAttribute(
                'aria-pressed',
                String(voiceEnabled)
            );

            voiceToggleText.textContent = voiceEnabled
                ? 'Disable Voice Guidance'
                : 'Enable Voice Guidance';

            if (voiceEnabled) {

                speak(
                    'Voice guidance enabled. Welcome to ClinicQ. ' +
                    'Use the Tab key to navigate through the page. ' +
                    'Focused buttons, links, and form fields will be read aloud.'
                );

                announce('Voice guidance enabled.');

            } else {

                stopSpeech();

                announce('Voice guidance disabled.');
            }
        });

        /*
        |--------------------------------------------------------------------------
        | READ FOCUSED INTERACTIVE ELEMENTS
        |--------------------------------------------------------------------------
        */

        document.addEventListener('focusin', function (event) {

            if (!voiceEnabled) return;

            const element = event.target;

            if (!element.matches(
                'a, button, input, select, textarea'
            )) {
                return;
            }

            if (element === lastSpokenElement) return;

            lastSpokenElement = element;

            let label = '';

            /*
             * Get associated labels first.
             */

            if (element.labels && element.labels.length > 0) {

                label = Array.from(element.labels)
                    .map(function (item) {
                        return item.innerText.trim();
                    })
                    .join(', ');
            }

            /*
             * Get accessible label.
             */

            if (!label) {
                label = element.getAttribute('aria-label') || '';
            }

            /*
             * Get text from buttons and links.
             */

            if (
                !label &&
                (
                    element.tagName === 'BUTTON' ||
                    element.tagName === 'A'
                )
            ) {
                label = element.innerText.trim();
            }

            /*
             * Get placeholder for form fields.
             */

            if (!label && element.placeholder) {
                label = element.placeholder;
            }

            /*
             * Describe the element.
             */

            let elementType = '';

            if (element.tagName === 'BUTTON') {
                elementType = 'Button';
            } else if (element.tagName === 'A') {
                elementType = 'Link';
            } else if (element.tagName === 'INPUT') {
                elementType = 'Input field';
            } else if (element.tagName === 'SELECT') {
                elementType = 'Selection field';
            } else if (element.tagName === 'TEXTAREA') {
                elementType = 'Text area';
            }

            /*
             * Read current values without exposing passwords.
             */

            let valueDescription = '';

            if (
                element.tagName === 'INPUT' &&
                element.type !== 'password' &&
                element.type !== 'hidden' &&
                element.type !== 'button' &&
                element.type !== 'submit' &&
                element.value
            ) {
                valueDescription =
                    ', current value ' + element.value;
            }

            if (element.tagName === 'SELECT') {

                const selectedOption =
                    element.options[element.selectedIndex];

                if (selectedOption) {
                    valueDescription =
                        ', selected ' + selectedOption.text;
                }
            }

            if (label) {
                speak(
                    label + '. ' +
                    elementType +
                    valueDescription
                );
            }
        });

        document.addEventListener('focusout', function () {
            lastSpokenElement = null;
        });

        /*
        |--------------------------------------------------------------------------
        | READ DASHBOARD INTRODUCTION
        |--------------------------------------------------------------------------
        */

        repeatSpeech.addEventListener('click', function () {

            if (!speechSupported) {

                announce(
                    'Voice guidance is not supported by this browser.'
                );

                return;
            }

            const introduction =
                'Welcome to the ClinicQ dashboard. ' +
                'This page provides an overview of today’s clinic operations. ' +
                'Clinic statistics show total registered patients, waiting patients, ' +
                'patients in progress, and completed queue entries. ' +
                'Clinical priority monitoring displays active emergency and urgent cases. ' +
                'Patient analytics displays hourly queue entries. ' +
                'Recent queue activity displays the latest patient queue records.';

            speak(introduction, true);
        });

        /*
        |--------------------------------------------------------------------------
        | APPLY TEXT SIZE
        |--------------------------------------------------------------------------
        */

        function applyTextSize() {

            document.body.classList.toggle(
                'cq-large-text',
                fontScale > 1
            );

            document.body.style.fontSize =
                (16 * fontScale) + 'px';

            announce(
                'Text size is now ' +
                Math.round(fontScale * 100) +
                ' percent.'
            );

            speak('Text size changed.');
        }

        /*
        |--------------------------------------------------------------------------
        | INCREASE TEXT
        |--------------------------------------------------------------------------
        */

        increaseText.addEventListener('click', function () {

            fontScale = Math.min(
                1.4,
                Number((fontScale + 0.1).toFixed(1))
            );

            applyTextSize();
        });

        /*
        |--------------------------------------------------------------------------
        | DECREASE TEXT
        |--------------------------------------------------------------------------
        */

        decreaseText.addEventListener('click', function () {

            fontScale = Math.max(
                0.9,
                Number((fontScale - 0.1).toFixed(1))
            );

            applyTextSize();
        });

        /*
        |--------------------------------------------------------------------------
        | HIGH CONTRAST
        |--------------------------------------------------------------------------
        */

        contrastToggle.addEventListener('click', function () {

            highContrast = !highContrast;

            document.body.classList.toggle(
                'cq-high-contrast',
                highContrast
            );

            contrastToggle.setAttribute(
                'aria-pressed',
                String(highContrast)
            );

            const message = highContrast
                ? 'High contrast enabled.'
                : 'High contrast disabled.';

            announce(message);
            speak(message);
        });

        /*
        |--------------------------------------------------------------------------
        | SPEECH RATE
        |--------------------------------------------------------------------------
        */

        speechRate.addEventListener('input', function () {

            speechRateCurrent = Number(speechRate.value);

            speechRateValue.textContent =
                speechRateCurrent.toFixed(1) + 'x';

            announce(
                'Voice speed set to ' +
                speechRateCurrent.toFixed(1) +
                ' times.'
            );
        });

        /*
        |--------------------------------------------------------------------------
        | RESET ACCESSIBILITY SETTINGS
        |--------------------------------------------------------------------------
        */

        resetAccessibility.addEventListener('click', function () {

            voiceEnabled = false;
            fontScale = 1;
            highContrast = false;
            speechRateCurrent = 1;

            stopSpeech();

            voiceToggle.setAttribute('aria-pressed', 'false');

            voiceToggleText.textContent =
                speechSupported
                    ? 'Enable Voice Guidance'
                    : 'Voice Guidance Unavailable';

            contrastToggle.setAttribute('aria-pressed', 'false');

            document.body.classList.remove(
                'cq-large-text',
                'cq-high-contrast'
            );

            document.body.style.fontSize = '';

            speechRate.value = '1';
            speechRateValue.textContent = '1.0x';

            lastSpokenElement = null;

            announce(
                'All accessibility settings have been reset.'
            );
        });

        /*
        |--------------------------------------------------------------------------
        | STOP SPEECH WHEN PAGE IS HIDDEN
        |--------------------------------------------------------------------------
        */

        document.addEventListener('visibilitychange', function () {

            if (document.hidden) {
                stopSpeech();
            }
        });

        console.log('ClinicQ accessibility controls initialized.');
    }

    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded',
            initializeClinicQAccessibility
        );
    } else {
        initializeClinicQAccessibility();
    }

})();
</script>

</body>
</html>
