<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

class DispatchService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TemplateEngine $templateEngine,
        private readonly SmsGatewayService $smsGatewayService,
        private readonly int $throttleSeconds = 5
    ) {
    }

    public function createJob(string $notificationType, string $className, string $templateBody, array $students): int
    {
        if ($students === []) {
            throw new RuntimeException('No students matched the selected class.');
        }

        $this->pdo->beginTransaction();

        try {
            $jobStatement = $this->pdo->prepare(
                'INSERT INTO sms_dispatch_jobs (
                    notification_type,
                    class_name,
                    template_body,
                    total_students,
                    status
                 ) VALUES (
                    :notification_type,
                    :class_name,
                    :template_body,
                    :total_students,
                    :status
                 )'
            );

            $jobStatement->execute([
                'notification_type' => $notificationType,
                'class_name' => $className,
                'template_body' => $templateBody,
                'total_students' => count($students),
                'status' => 'queued',
            ]);

            $jobId = (int) $this->pdo->lastInsertId();

            $itemStatement = $this->pdo->prepare(
                'INSERT INTO sms_dispatch_items (
                    job_id,
                    student_id,
                    student_name,
                    phone_number,
                    message_body,
                    status
                 ) VALUES (
                    :job_id,
                    :student_id,
                    :student_name,
                    :phone_number,
                    :message_body,
                    :status
                 )'
            );

            foreach ($students as $student) {
                $message = $this->templateEngine->render($templateBody, $student);

                $itemStatement->execute([
                    'job_id' => $jobId,
                    'student_id' => (int) $student['id'],
                    'student_name' => (string) $student['student_name'],
                    'phone_number' => normalizePhoneNumber((string) $student['parent_phone_number']),
                    'message_body' => $message,
                    'status' => 'pending',
                ]);
            }

            $this->pdo->commit();

            return $jobId;
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function processJob(int $jobId): array
    {
        $job = $this->getJobStatus($jobId);

        if ($job === null) {
            throw new RuntimeException('Dispatch job not found.');
        }

        if (in_array($job['status'], ['completed', 'completed_with_errors', 'cancelled'], true)) {
            return $job;
        }

        $this->setJobStatus($jobId, 'processing', true);

        while (true) {
            $item = $this->claimNextPendingItem($jobId);

            if ($item === null) {
                break;
            }

            $result = $this->sendItem($item);
            $this->storeItemResult($jobId, $item, $result);
            $this->refreshJobCounters($jobId);

            if ($this->hasPendingItems($jobId)) {
                sleep($this->throttleSeconds);
            }
        }

        $this->refreshJobCounters($jobId);
        $job = $this->getJobStatus($jobId);

        if ($job === null) {
            throw new RuntimeException('Dispatch job summary could not be loaded.');
        }

        return $job;
    }

    public function getJobStatus(int $jobId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT
                id,
                notification_type,
                class_name,
                template_body,
                total_students,
                processed_count,
                sent_count,
                failed_count,
                status,
                started_at,
                finished_at,
                created_at,
                updated_at
             FROM sms_dispatch_jobs
             WHERE id = :job_id
             LIMIT 1'
        );

        $statement->execute(['job_id' => $jobId]);
        $job = $statement->fetch();

        if ($job === false) {
            return null;
        }

        $pendingCounts = $this->getPendingCounts($jobId);
        $job['pending_count'] = $pendingCounts['pending_count'];
        $job['sending_count'] = $pendingCounts['sending_count'];
        $job['progress_percent'] = (int) round(
            ((int) $job['processed_count'] / max(1, (int) $job['total_students'])) * 100
        );

        return $job;
    }

    public function getRecentItems(int $jobId, int $limit = 12): array
    {
        $statement = $this->pdo->prepare(
            'SELECT
                id,
                job_id,
                student_id,
                student_name,
                phone_number,
                status,
                http_code,
                last_error,
                processed_at,
                message_body
             FROM sms_dispatch_items
             WHERE job_id = :job_id
             ORDER BY id DESC
             LIMIT ' . (int) $limit
        );

        $statement->execute(['job_id' => $jobId]);

        return $statement->fetchAll();
    }

    private function claimNextPendingItem(int $jobId): ?array
    {
        $this->pdo->beginTransaction();

        try {
            $statement = $this->pdo->prepare(
                'SELECT
                    id,
                    student_id,
                    student_name,
                    phone_number,
                    message_body,
                    attempt_count
                 FROM sms_dispatch_items
                 WHERE job_id = :job_id
                   AND status = :status
                 ORDER BY id ASC
                 LIMIT 1
                 FOR UPDATE'
            );

            $statement->execute([
                'job_id' => $jobId,
                'status' => 'pending',
            ]);

            $item = $statement->fetch();

            if ($item === false) {
                $this->pdo->commit();

                return null;
            }

            $updateStatement = $this->pdo->prepare(
                'UPDATE sms_dispatch_items
                 SET status = :status, updated_at = NOW()
                 WHERE id = :id'
            );

            $updateStatement->execute([
                'status' => 'sending',
                'id' => (int) $item['id'],
            ]);

            $this->pdo->commit();
            $item['status'] = 'sending';

            return $item;
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function sendItem(array $item): array
    {
        $phoneNumber = trim((string) ($item['phone_number'] ?? ''));

        if ($phoneNumber === '') {
            return [
                'success' => false,
                'http_code' => 0,
                'response_body' => '',
                'error_message' => 'Parent phone number is missing.',
            ];
        }

        return $this->smsGatewayService->send($phoneNumber, (string) $item['message_body']);
    }

    private function storeItemResult(int $jobId, array $item, array $result): void
    {
        $status = ($result['success'] ?? false) ? 'sent' : 'failed';

        $itemStatement = $this->pdo->prepare(
            'UPDATE sms_dispatch_items
             SET
                status = :status,
                http_code = :http_code,
                gateway_response = :gateway_response,
                last_error = :last_error,
                attempt_count = attempt_count + 1,
                processed_at = NOW(),
                updated_at = NOW()
             WHERE id = :id'
        );

        $itemStatement->execute([
            'status' => $status,
            'http_code' => (int) ($result['http_code'] ?? 0),
            'gateway_response' => (string) ($result['response_body'] ?? ''),
            'last_error' => $result['error_message'] ?? null,
            'id' => (int) $item['id'],
        ]);

        $logStatement = $this->pdo->prepare(
            'INSERT INTO sms_logs (
                job_id,
                dispatch_item_id,
                student_id,
                student_name,
                phone_number,
                message_body,
                status,
                http_code,
                gateway_response,
                error_message,
                `timestamp`
             ) VALUES (
                :job_id,
                :dispatch_item_id,
                :student_id,
                :student_name,
                :phone_number,
                :message_body,
                :status,
                :http_code,
                :gateway_response,
                :error_message,
                NOW()
             )'
        );

        $logStatement->execute([
            'job_id' => $jobId,
            'dispatch_item_id' => (int) $item['id'],
            'student_id' => (int) $item['student_id'],
            'student_name' => (string) $item['student_name'],
            'phone_number' => (string) $item['phone_number'],
            'message_body' => (string) $item['message_body'],
            'status' => $status === 'sent' ? 'Sent' : 'Failed',
            'http_code' => (int) ($result['http_code'] ?? 0),
            'gateway_response' => (string) ($result['response_body'] ?? ''),
            'error_message' => $result['error_message'] ?? null,
        ]);
    }

    private function refreshJobCounters(int $jobId): void
    {
        $statement = $this->pdo->prepare(
            'SELECT
                COUNT(*) AS total_students,
                SUM(CASE WHEN status IN (\'sent\', \'failed\') THEN 1 ELSE 0 END) AS processed_count,
                SUM(CASE WHEN status = \'sent\' THEN 1 ELSE 0 END) AS sent_count,
                SUM(CASE WHEN status = \'failed\' THEN 1 ELSE 0 END) AS failed_count,
                SUM(CASE WHEN status = \'pending\' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN status = \'sending\' THEN 1 ELSE 0 END) AS sending_count
             FROM sms_dispatch_items
             WHERE job_id = :job_id'
        );

        $statement->execute(['job_id' => $jobId]);
        $counts = $statement->fetch();

        if ($counts === false) {
            throw new RuntimeException('Unable to refresh job counters.');
        }

        $processedCount = (int) ($counts['processed_count'] ?? 0);
        $sentCount = (int) ($counts['sent_count'] ?? 0);
        $failedCount = (int) ($counts['failed_count'] ?? 0);
        $pendingCount = (int) ($counts['pending_count'] ?? 0);
        $sendingCount = (int) ($counts['sending_count'] ?? 0);
        $totalStudents = (int) ($counts['total_students'] ?? 0);

        $status = 'processing';
        $finishedAt = null;

        if ($processedCount === $totalStudents && $failedCount === 0) {
            $status = 'completed';
            $finishedAt = date('Y-m-d H:i:s');
        } elseif ($processedCount === $totalStudents && $failedCount === $totalStudents) {
            $status = 'failed';
            $finishedAt = date('Y-m-d H:i:s');
        } elseif ($processedCount === $totalStudents && $failedCount > 0) {
            $status = 'completed_with_errors';
            $finishedAt = date('Y-m-d H:i:s');
        }

        $jobStatement = $this->pdo->prepare(
            'UPDATE sms_dispatch_jobs
             SET
                total_students = :total_students,
                processed_count = :processed_count,
                sent_count = :sent_count,
                failed_count = :failed_count,
                status = :status,
                finished_at = :finished_at,
                updated_at = NOW()
             WHERE id = :job_id'
        );

        $jobStatement->execute([
            'total_students' => $totalStudents,
            'processed_count' => $processedCount,
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'status' => $status,
            'finished_at' => $finishedAt,
            'job_id' => $jobId,
        ]);
    }

    private function setJobStatus(int $jobId, string $status, bool $setStartedAt = false): void
    {
        $sql = 'UPDATE sms_dispatch_jobs
                SET status = :status, updated_at = NOW()';

        if ($setStartedAt) {
            $sql .= ', started_at = COALESCE(started_at, NOW())';
        }

        $sql .= ' WHERE id = :job_id';

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'status' => $status,
            'job_id' => $jobId,
        ]);
    }

    private function hasPendingItems(int $jobId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM sms_dispatch_items WHERE job_id = :job_id AND status = :status'
        );

        $statement->execute([
            'job_id' => $jobId,
            'status' => 'pending',
        ]);

        return (int) $statement->fetchColumn() > 0;
    }

    private function getPendingCounts(int $jobId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT
                SUM(CASE WHEN status = \'pending\' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN status = \'sending\' THEN 1 ELSE 0 END) AS sending_count
             FROM sms_dispatch_items
             WHERE job_id = :job_id'
        );

        $statement->execute(['job_id' => $jobId]);
        $counts = $statement->fetch();

        return [
            'pending_count' => (int) ($counts['pending_count'] ?? 0),
            'sending_count' => (int) ($counts['sending_count'] ?? 0),
        ];
    }
}
