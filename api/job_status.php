<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Services\DispatchService;
use App\Services\SmsGatewayService;
use App\Services\TemplateEngine;

$jobId = (int) ($_GET['job_id'] ?? 0);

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

    $job = $dispatchService->getJobStatus($jobId);

    if ($job === null) {
        jsonResponse([
            'success' => false,
            'message' => 'Dispatch job not found.',
        ], 404);
    }

    jsonResponse([
        'success' => true,
        'job' => $job,
        'items' => $dispatchService->getRecentItems($jobId),
    ]);
} catch (Throwable $exception) {
    jsonResponse([
        'success' => false,
        'message' => $exception->getMessage(),
    ], 500);
}
