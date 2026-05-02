<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Services\DispatchService;
use App\Services\SmsGatewayService;
use App\Services\TemplateEngine;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse([
        'success' => false,
        'message' => 'Only POST requests are allowed.',
    ], 405);
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

ignore_user_abort(true);
set_time_limit(0);

$jobId = (int) ($_GET['job_id'] ?? $_POST['job_id'] ?? 0);

if ($jobId < 1) {
    jsonResponse([
        'success' => false,
        'message' => 'A valid dispatch job ID is required.',
    ], 422);
}

try {
    $dispatchService = new DispatchService(
        db(),
        new TemplateEngine(),
        new SmsGatewayService((array) appConfig('sms_gateway', [])),
        (int) appConfig('sms_gateway.throttle_seconds', 5)
    );

    jsonResponse([
        'success' => true,
        'message' => 'Dispatch job processed.',
        'job' => $dispatchService->processJob($jobId),
        'items' => $dispatchService->getRecentItems($jobId),
    ]);
} catch (Throwable $exception) {
    jsonResponse([
        'success' => false,
        'message' => $exception->getMessage(),
    ], 500);
}
