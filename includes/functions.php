<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CLINICQ GENERAL FUNCTIONS
|--------------------------------------------------------------------------
*/

function clinicq_format_date(
    ?string $date,
    string $format = 'M d, Y'
): string {
    if (empty($date)) {
        return '—';
    }

    try {
        return (new DateTimeImmutable($date))->format($format);
    } catch (Throwable $e) {
        return '—';
    }
}

function clinicq_format_time(?string $date): string
{
    return clinicq_format_date($date, 'h:i A');
}

function clinicq_format_datetime(?string $date): string
{
    return clinicq_format_date($date, 'M d, Y · h:i A');
}

function clinicq_initials(?string $name): string
{
    $name = trim((string) $name);

    if ($name === '') {
        return 'NA';
    }

    $parts = preg_split('/\s+/', $name) ?: [];
    $initials = '';

    foreach ($parts as $part) {
        if ($part !== '') {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        if (mb_strlen($initials) >= 2) {
            break;
        }
    }

    return $initials !== '' ? $initials : 'NA';
}

/*
|--------------------------------------------------------------------------
| PRIORITY FUNCTIONS
|--------------------------------------------------------------------------
*/

function clinicq_priority_label(?string $priority): string
{
    return match (strtolower(trim((string) $priority))) {
        'emergency' => 'Emergency',
        'urgent' => 'Urgent',
        'semi-urgent' => 'Semi-Urgent',
        'non-urgent' => 'Non-Urgent',
        default => 'Unclassified'
    };
}

function clinicq_priority_class(?string $priority): string
{
    return match (strtolower(trim((string) $priority))) {
        'emergency' => 'priority-emergency',
        'urgent' => 'priority-urgent',
        'semi-urgent' => 'priority-semi-urgent',
        'non-urgent' => 'priority-non-urgent',
        default => 'priority-default'
    };
}

/*
|--------------------------------------------------------------------------
| QUEUE STATUS FUNCTIONS
|--------------------------------------------------------------------------
*/

function clinicq_status_label(?string $status): string
{
    return match (strtolower(trim((string) $status))) {
        'waiting' => 'Waiting',
        'called' => 'Called',
        'in consultation' => 'In Consultation',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'no show' => 'No Show',
        default => ucwords(str_replace('_', ' ', (string) $status))
    };
}

function clinicq_status_class(?string $status): string
{
    return match (strtolower(trim((string) $status))) {
        'waiting' => 'status-waiting',
        'called' => 'status-called',
        'in consultation' => 'status-consultation',
        'completed' => 'status-completed',
        'cancelled' => 'status-cancelled',
        'no show' => 'status-no-show',
        default => 'status-default'
    };
}

/*
|--------------------------------------------------------------------------
| PATIENT FUNCTIONS
|--------------------------------------------------------------------------
*/

function clinicq_patient_name(
    ?string $firstName,
    ?string $lastName
): string {
    return trim((string) $firstName . ' ' . (string) $lastName);
}

/*
|--------------------------------------------------------------------------
| PAGINATION FUNCTIONS
|--------------------------------------------------------------------------
*/

function clinicq_total_pages(
    int $totalRecords,
    int $recordsPerPage
): int {
    if ($recordsPerPage <= 0) {
        return 1;
    }

    return max(1, (int) ceil($totalRecords / $recordsPerPage));
}

function clinicq_is_current_page(string $page): bool
{
    return basename($_SERVER['PHP_SELF'] ?? '') === $page;
}

/*
|--------------------------------------------------------------------------
| ROLE-BASED REDIRECTION
|--------------------------------------------------------------------------
*/

if (!function_exists('clinicq_role_destination')) {

    function clinicq_role_destination(?string $role): string
    {
        return match (strtolower(trim((string) $role))) {
            'admin' => 'admin/dashboard.php',
            'receptionist' => 'receptionist/queue.php',
            'nurse' => 'nurse/triage.php',
            'doctor' => 'doctor/consultation.php',
            default => 'login.php'
        };
    }
}
