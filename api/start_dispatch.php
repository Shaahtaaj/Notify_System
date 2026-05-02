<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Repositories\StudentRepository;
use App\Services\DispatchService;
use App\Services\SmsGatewayService;
use App\Services\TemplateEngine;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse([
        'success' => false,
        'message' => 'Only POST requests are allowed.',
    ], 405);
}

$className = trim((string) ($_POST['class_name'] ?? ''));
$notificationType = trim((string) ($_POST['notification_type'] ?? 'custom'));
$templateBody = trim((string) ($_POST['template_body'] ?? ''));

if ($templateBody === '') {
    jsonResponse([
        'success' => false,
        'message' => 'The message template cannot be empty.',
    ], 422);
}

try {
    $studentRepository = new StudentRepository(db());
    $students = $studentRepository->getStudents($className !== '' ? $className : null);

    if ($students === []) {
        jsonResponse([
            'success' => false,
            'message' => 'No students matched the selected class.',
        ], 422);
    }

    $dispatchService = new DispatchService(
        db(),
        new TemplateEngine(),
        new SmsGatewayService((array) appConfig('sms_gateway', [])),
        (int) appConfig('sms_gateway.throttle_seconds', 5)
    );

    $jobId = $dispatchService->createJob(
        $notificationType,
        $className !== '' ? $className : 'All Classes',
        $templateBody,
        $students
    );

    jsonResponse([
        'success' => true,
        'message' => 'Dispatch queue created successfully.',
        'job' => $dispatchService->getJobStatus($jobId),
        'items' => $dispatchService->getRecentItems($jobId),
    ], 201);
} catch (Throwable $exception) {
    jsonResponse([
        'success' => false,
        'message' => $exception->getMessage(),
    ], 500);
}
