<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

class StudentRepository
{
    public const PROGRESS_LEVELS = ['poor', 'good', 'best', 'excellent'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function getClassOptions(): array
    {
        $statement = $this->pdo->query(
            'SELECT DISTINCT student_class
             FROM students
             ORDER BY student_class ASC'
        );

        return array_map(
            static fn (array $row): string => (string) $row['student_class'],
            $statement->fetchAll()
        );
    }

    public function getStudents(?string $className = null): array
    {
        $sql = 'SELECT
                    id,
                    admission_no,
                    student_name,
                    father_name,
                    student_class,
                    parent_phone_number,
                    attendance_days,
                    attendance_percentage,
                    progress_level,
                    math_score,
                    science_score,
                    english_score
                FROM students';

        $parameters = [];

        if ($className !== null && $className !== '') {
            $sql .= ' WHERE student_class = :class_name';
            $parameters['class_name'] = $className;
        }

        $sql .= ' ORDER BY student_class ASC, student_name ASC';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return array_map([$this, 'withAttendanceSummary'], $statement->fetchAll());
    }

    public function addStudent(array $data): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO students (
                admission_no,
                student_name,
                father_name,
                student_class,
                parent_phone_number,
                attendance_days,
                attendance_percentage,
                progress_level,
                math_score,
                science_score,
                english_score
             ) VALUES (
                :admission_no,
                :student_name,
                :father_name,
                :student_class,
                :parent_phone_number,
                :attendance_days,
                :attendance_percentage,
                :progress_level,
                :math_score,
                :science_score,
                :english_score
             )'
        );

        try {
            $statement->execute([
                'admission_no' => $this->requireText($data, 'admission_no', 'Admission number'),
                'student_name' => $this->requireText($data, 'student_name', 'Student name'),
                'father_name' => trim((string) ($data['father_name'] ?? '')),
                'student_class' => $this->requireText($data, 'student_class', 'Class'),
                'parent_phone_number' => $this->requireText($data, 'parent_phone_number', 'Parent phone number'),
                'attendance_days' => $this->attendanceDays($data['attendance_days'] ?? 0),
                'attendance_percentage' => \attendancePercentFromDays($this->attendanceDays($data['attendance_days'] ?? 0)),
                'progress_level' => $this->progressLevel((string) ($data['progress_level'] ?? 'good')),
                'math_score' => $this->percentage($data['math_score'] ?? 0),
                'science_score' => $this->percentage($data['science_score'] ?? 0),
                'english_score' => $this->percentage($data['english_score'] ?? 0),
            ]);
        } catch (\PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new \InvalidArgumentException('A student with this admission number already exists.');
            }

            throw $exception;
        }
    }

    public function updateStudent(int $studentId, array $data): void
    {
        if ($studentId <= 0) {
            throw new \InvalidArgumentException('Student record was not found.');
        }

        $statement = $this->pdo->prepare(
            'UPDATE students
             SET
                admission_no = :admission_no,
                student_name = :student_name,
                father_name = :father_name,
                student_class = :student_class,
                parent_phone_number = :parent_phone_number,
                attendance_days = :attendance_days,
                attendance_percentage = :attendance_percentage,
                progress_level = :progress_level,
                math_score = :math_score,
                science_score = :science_score,
                english_score = :english_score,
                updated_at = NOW()
             WHERE id = :student_id'
        );

        try {
            $statement->execute([
                'admission_no' => $this->requireText($data, 'admission_no', 'Admission number'),
                'student_name' => $this->requireText($data, 'student_name', 'Student name'),
                'father_name' => trim((string) ($data['father_name'] ?? '')),
                'student_class' => $this->requireText($data, 'student_class', 'Class'),
                'parent_phone_number' => $this->requireText($data, 'parent_phone_number', 'Parent phone number'),
                'attendance_days' => $this->attendanceDays($data['attendance_days'] ?? 0),
                'attendance_percentage' => \attendancePercentFromDays($this->attendanceDays($data['attendance_days'] ?? 0)),
                'progress_level' => $this->progressLevel((string) ($data['progress_level'] ?? 'good')),
                'math_score' => $this->percentage($data['math_score'] ?? 0),
                'science_score' => $this->percentage($data['science_score'] ?? 0),
                'english_score' => $this->percentage($data['english_score'] ?? 0),
                'student_id' => $studentId,
            ]);
        } catch (\PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new \InvalidArgumentException('A student with this GR/admission number already exists.');
            }

            throw $exception;
        }
    }

    public function importStudents(array $rows, string $defaultClass): array
    {
        $summary = [
            'inserted' => 0,
            'updated' => 0,
            'skipped' => 0,
        ];

        foreach ($rows as $row) {
            $admissionNo = trim((string) ($row['admission_no'] ?? ''));
            $studentName = trim((string) ($row['student_name'] ?? ''));
            $phoneNumber = trim((string) ($row['parent_phone_number'] ?? ''));

            if ($admissionNo === '' || $studentName === '' || $phoneNumber === '') {
                $summary['skipped']++;
                continue;
            }

            $studentId = $this->findStudentIdByAdmissionNo($admissionNo);
            $attendanceDays = $row['attendance_days'] ?? null;

            if ($attendanceDays === null && isset($row['attendance_percentage'])) {
                $attendanceDays = (int) round(((float) $row['attendance_percentage'] / 100) * \attendanceWorkingDaysTotal());
            }

            $payload = [
                'admission_no' => $admissionNo,
                'student_name' => $studentName,
                'father_name' => trim((string) ($row['father_name'] ?? '')),
                'student_class' => trim((string) ($row['student_class'] ?? '')) ?: $defaultClass,
                'parent_phone_number' => $phoneNumber,
                'attendance_days' => $attendanceDays ?? 0,
                'progress_level' => $row['progress_level'] ?? 'good',
                'math_score' => $row['math_score'] ?? 0,
                'science_score' => $row['science_score'] ?? 0,
                'english_score' => $row['english_score'] ?? 0,
            ];

            if ($payload['student_class'] === '') {
                $payload['student_class'] = 'Imported';
            }

            if ($studentId === null) {
                $this->addStudent($payload);
                $summary['inserted']++;
            } else {
                $this->updateStudent($studentId, $payload);
                $summary['updated']++;
            }
        }

        return $summary;
    }

    public function deleteStudent(int $studentId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM students WHERE id = :student_id');
        $statement->execute(['student_id' => $studentId]);
    }

    public function deleteAllStudents(): int
    {
        $deletedRows = $this->pdo->exec('DELETE FROM students');

        return $deletedRows === false ? 0 : $deletedRows;
    }

    private function findStudentIdByAdmissionNo(string $admissionNo): ?int
    {
        $statement = $this->pdo->prepare('SELECT id FROM students WHERE admission_no = :admission_no LIMIT 1');
        $statement->execute(['admission_no' => $admissionNo]);
        $studentId = $statement->fetchColumn();

        return $studentId === false ? null : (int) $studentId;
    }

    private function requireText(array $data, string $key, string $label): string
    {
        $value = trim((string) ($data[$key] ?? ''));

        if ($value === '') {
            throw new \InvalidArgumentException($label . ' is required.');
        }

        return $value;
    }

    private function attendanceDays(mixed $value): int
    {
        $days = (int) $value;
        $totalDays = \attendanceWorkingDaysTotal();

        if ($days < 0 || $days > $totalDays) {
            throw new \InvalidArgumentException(sprintf('Attendance days must be between 0 and %d.', $totalDays));
        }

        return $days;
    }

    private function percentage(mixed $value): string
    {
        $number = (float) $value;

        if ($number < 0 || $number > 100) {
            throw new \InvalidArgumentException('Scores and attendance must be between 0 and 100.');
        }

        return number_format($number, 2, '.', '');
    }

    private function progressLevel(string $value): string
    {
        $normalized = strtolower(trim($value));

        if (!in_array($normalized, self::PROGRESS_LEVELS, true)) {
            throw new \InvalidArgumentException('Progress must be Poor, Good, Best, or Excellent.');
        }

        return $normalized;
    }

    private function withAttendanceSummary(array $student): array
    {
        $totalDays = \attendanceWorkingDaysTotal();
        $attendanceDays = (int) ($student['attendance_days'] ?? 0);
        $attendanceDays = min($totalDays, max(0, $attendanceDays));

        $student['attendance_days'] = $attendanceDays;
        $student['attendance_total_days'] = $totalDays;
        $student['attendance_summary'] = sprintf('%d out of %d days', $attendanceDays, $totalDays);
        $student['attendance_percentage'] = \attendancePercentFromDays($attendanceDays, $totalDays);
        $student['progress_sindhi'] = match ((string) ($student['progress_level'] ?? 'good')) {
            'poor' => 'ڪمزور',
            'best' => 'بهترين',
            'excellent' => 'شاندار',
            default => 'سٺو',
        };

        return $student;
    }
}
