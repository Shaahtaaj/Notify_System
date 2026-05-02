<?php
declare(strict_types=1);

use App\Database;

function appConfig(?string $path = null, mixed $default = null): mixed
{
    $config = $GLOBALS['config'] ?? [];

    if ($path === null || $path === '') {
        return $config;
    }

    $segments = explode('.', $path);
    $value = $config;

    foreach ($segments as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            return $default;
        }

        $value = $value[$segment];
    }

    return $value;
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $database = new Database((array) appConfig('database', []));
    $pdo = $database->connection();

    return $pdo;
}

function e(null|string|int|float $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function baseUrl(string $path = ''): string
{
    $baseUrl = rtrim((string) appConfig('app.base_url', ''), '/');
    $suffix = '/' . ltrim($path, '/');

    if ($baseUrl === '') {
        return $suffix === '/' ? '' : $suffix;
    }

    return $suffix === '/' ? $baseUrl : $baseUrl . $suffix;
}

function jsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

function normalizePhoneNumber(string $phoneNumber): string
{
    $sanitized = preg_replace('/(?!^\+)[^\d]/', '', trim($phoneNumber));

    return $sanitized ?? '';
}

function attendanceWorkingDaysTotal(?DateTimeImmutable $date = null): int
{
    $date ??= new DateTimeImmutable('now');
    $monthStart = $date->modify('first day of this month')->setTime(0, 0);
    $monthEnd = $date->modify('last day of this month')->setTime(0, 0);
    $cursor = $monthStart;
    $total = 0;

    while ($cursor <= $monthEnd) {
        $isWeekend = in_array((int) $cursor->format('N'), [6, 7], true);
        $isPreAnnouncementApril = $cursor->format('Y-m') === '2026-04' && (int) $cursor->format('j') <= 4;

        if (!$isWeekend && !$isPreAnnouncementApril) {
            $total++;
        }

        $cursor = $cursor->modify('+1 day');
    }

    return $total;
}

function attendancePercentFromDays(int $attendanceDays, ?int $totalDays = null): string
{
    $totalDays ??= attendanceWorkingDaysTotal();
    $percentage = $totalDays > 0 ? ($attendanceDays / $totalDays) * 100 : 0;

    return number_format(min(100, max(0, $percentage)), 2, '.', '');
}

function badgeClass(string $status): string
{
    return match ($status) {
        'sent', 'completed' => 'success',
        'processing', 'sending' => 'info',
        'queued', 'pending' => 'warning',
        'failed', 'completed_with_errors', 'cancelled' => 'danger',
        default => 'neutral',
    };
}
