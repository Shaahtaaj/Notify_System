<?php
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

use App\Repositories\StudentRepository;
use App\Repositories\TemplateRepository;
use App\Services\SpreadsheetImportService;

$students = [];
$classOptions = [];
$templates = [];
$errorMessage = null;
$studentActionError = null;
$studentActionMessage = null;
$selectedClass = trim((string) ($_GET['class_name'] ?? ''));
$progressOptions = StudentRepository::PROGRESS_LEVELS;

$studentStatus = (string) ($_GET['student_status'] ?? '');

if ($studentStatus === 'added') {
    $studentActionMessage = 'Student added successfully.';
} elseif ($studentStatus === 'deleted') {
    $studentActionMessage = 'Student deleted successfully.';
} elseif ($studentStatus === 'deleted_all') {
    $studentActionMessage = sprintf('%d student records deleted.', (int) ($_GET['deleted'] ?? 0));
} elseif ($studentStatus === 'updated') {
    $studentActionMessage = 'Student updated successfully.';
} elseif ($studentStatus === 'imported') {
    $studentActionMessage = sprintf(
        'Import complete: %d added, %d updated, %d skipped.',
        (int) ($_GET['inserted'] ?? 0),
        (int) ($_GET['updated'] ?? 0),
        (int) ($_GET['skipped'] ?? 0)
    );
}

try {
    $studentRepository = new StudentRepository(db());
    $templateRepository = new TemplateRepository(db());
    $spreadsheetImportService = new SpreadsheetImportService();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['student_action'])) {
        try {
            $studentAction = (string) $_POST['student_action'];

            if ($studentAction === 'add') {
                $studentRepository->addStudent($_POST);
                $redirectStatus = 'added';
                $extraQuery = [];
            } elseif ($studentAction === 'update') {
                $studentRepository->updateStudent((int) ($_POST['student_id'] ?? 0), $_POST);
                $redirectStatus = 'updated';
                $extraQuery = [];
            } elseif ($studentAction === 'import') {
                $rows = $spreadsheetImportService->rowsFromUpload($_FILES['student_sheet'] ?? []);
                $summary = $studentRepository->importStudents($rows, trim((string) ($_POST['default_class'] ?? $selectedClass)));
                $redirectStatus = 'imported';
                $extraQuery = $summary;
            } elseif ($studentAction === 'delete') {
                $studentRepository->deleteStudent((int) ($_POST['student_id'] ?? 0));
                $redirectStatus = 'deleted';
                $extraQuery = [];
            } elseif ($studentAction === 'delete_all') {
                $deletedCount = $studentRepository->deleteAllStudents();
                $redirectStatus = 'deleted_all';
                $extraQuery = ['deleted' => $deletedCount];
            } else {
                throw new InvalidArgumentException('Unknown student action.');
            }

            $redirectQuery = http_build_query(array_filter(array_merge([
                'class_name' => $selectedClass,
                'student_status' => $redirectStatus,
            ], $extraQuery), static fn (string|int $value): bool => (string) $value !== ''));
            header('Location: ' . baseUrl('/') . ($redirectQuery !== '' ? '?' . $redirectQuery : ''));
            exit;
        } catch (Throwable $exception) {
            $studentActionError = $exception->getMessage();
        }
    }

    $students = $studentRepository->getStudents($selectedClass !== '' ? $selectedClass : null);
    $classOptions = $studentRepository->getClassOptions();
    $templates = $templateRepository->getActiveTemplates();
} catch (Throwable $exception) {
    $errorMessage = $exception->getMessage();
}

$templateMap = [];

foreach ($templates as $template) {
    $templateMap[$template['template_key']] = [
        'template_name' => $template['template_name'],
        'notification_type' => $template['notification_type'],
        'message_body' => $template['message_body'],
    ];
}

$selectedTemplate = array_key_first($templateMap);
$gatewayUrl = rtrim((string) appConfig('sms_gateway.base_url', ''), '/')
    . '/'
    . ltrim((string) appConfig('sms_gateway.endpoint', '/send-sms'), '/');

$studentCount = count($students);
$classLabel = $selectedClass !== '' ? $selectedClass : 'All Classes';
$attendanceTotalDays = attendanceWorkingDaysTotal();
$templatePayload = json_encode($templateMap, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$studentPreviewRows = array_map(static fn (array $student): array => [
    'student_name' => (string) $student['student_name'],
    'father_name' => (string) $student['father_name'],
    'student_class' => (string) $student['student_class'],
    'attendance_days' => (string) $student['attendance_days'],
    'attendance_total_days' => (string) $student['attendance_total_days'],
    'attendance_summary' => (string) $student['attendance_summary'],
    'progress_level' => (string) $student['progress_level'],
    'progress_sindhi' => (string) $student['progress_sindhi'],
    'math_score' => (string) $student['math_score'],
    'science_score' => (string) $student['science_score'],
    'english_score' => (string) $student['english_score'],
], $students);
$notifyPayload = json_encode([
    'baseUrl' => baseUrl(),
    'templates' => $templateMap,
    'students' => $studentPreviewRows,
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$placeholderList = [
    'student_name',
    'father_name',
    'student_class',
    'attendance_days',
    'attendance_total_days',
    'attendance_summary',
    'progress_level',
    'progress_sindhi',
    'math_score',
    'science_score',
    'english_score',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(appConfig('app.name', 'Notify System SMS Gateway')) ?></title>
    <link rel="stylesheet" href="<?= e(baseUrl('/assets/style.css')) ?>">
</head>
<body>
    <div class="shell" data-notify-app="<?= e($notifyPayload) ?>">
        <header class="hero">
            <h1>Student SMS Dispatch Console</h1>
            <p>
                Queue personalized attendance and result alerts from PHP, route them through a local Android SMS bridge,
                and track every message with per-student delivery logs.
            </p>

            <div class="hero-grid">
                <div class="hero-card">
                    <span>Gateway Endpoint</span>
                    <strong><?= e($gatewayUrl) ?></strong>
                </div>
                <div class="hero-card">
                    <span>Throttle Delay</span>
                    <strong><?= e((string) appConfig('sms_gateway.throttle_seconds', 5)) ?> seconds per SMS</strong>
                </div>
                <div class="hero-card">
                    <span>Current Selection</span>
                    <strong><?= e($classLabel) ?> • <?= e((string) $studentCount) ?> students</strong>
                </div>
            </div>

            <nav class="quick-nav" aria-label="Dashboard sections">
                <a href="#students">Students</a>
                <a href="#import">Import</a>
                <a href="#composer">Composer</a>
                <a href="#student-list">Student List</a>
                <a href="#live-progress">Progress</a>
            </nav>
        </header>

        <main class="layout">
            <div class="left-stack">
                <section class="panel" id="students">
                    <div class="panel-head">
                        <div>
                            <h2>Class Filter</h2>
                            <p>Pick a class first, then dispatch a customized message to every parent in that batch.</p>
                        </div>
                    </div>

                    <?php if ($errorMessage !== null): ?>
                        <div class="error-banner">
                            Database setup is incomplete: <?= e($errorMessage) ?><br>
                            Import <code>database/schema.sql</code> into MySQL, then refresh this page.
                        </div>
                    <?php else: ?>
                        <div class="stat-grid">
                            <div class="stat-card">
                                <span>Students Loaded</span>
                                <strong><?= e((string) $studentCount) ?></strong>
                            </div>
                            <div class="stat-card">
                                <span>Classes Found</span>
                                <strong><?= e((string) count($classOptions)) ?></strong>
                            </div>
                            <div class="stat-card">
                                <span>Templates Ready</span>
                                <strong><?= e((string) count($templates)) ?></strong>
                            </div>
                        </div>

                        <form method="get" class="button-row" style="margin-top: 18px;">
                            <div class="field" style="min-width: 260px; flex: 1;">
                                <label for="class_name">Class</label>
                                <select name="class_name" id="class_name">
                                    <option value="">All Classes</option>
                                    <?php foreach ($classOptions as $classOption): ?>
                                        <option value="<?= e($classOption) ?>" <?= $classOption === $selectedClass ? 'selected' : '' ?>>
                                            <?= e($classOption) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="submit" class="button button-secondary">Load Students</button>
                        </form>
                    <?php endif; ?>
                </section>

                <section class="panel" id="import">
                    <div class="panel-head">
                        <div>
                            <h2>Student Records</h2>
                            <p>Add students, parent phone numbers, attendance days, marks, and progress status.</p>
                        </div>
                    </div>

                    <?php if ($studentActionMessage !== null): ?>
                        <div class="success-banner"><?= e($studentActionMessage) ?></div>
                    <?php endif; ?>

                    <?php if ($studentActionError !== null): ?>
                        <div class="error-banner"><?= e($studentActionError) ?></div>
                    <?php endif; ?>

                    <details class="collapsible-form">
                        <summary>
                            <span>Add Student Details</span>
                            <span class="summary-arrow" aria-hidden="true">›</span>
                        </summary>

                        <form method="post" class="student-form">
                            <input type="hidden" name="student_action" value="add">

                            <div class="form-grid">
                                <div class="field">
                                    <label for="admission_no">GR</label>
                                    <input id="admission_no" name="admission_no" type="text" placeholder="GR-003" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                </div>
                                <div class="field">
                                    <label for="student_name">Student Name</label>
                                    <input id="student_name" name="student_name" type="text" placeholder="Student full name" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                </div>
                                <div class="field">
                                    <label for="father_name">Father Name</label>
                                    <input id="father_name" name="father_name" type="text" placeholder="Father full name" <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                </div>
                                <div class="field">
                                    <label for="student_class">Class</label>
                                    <input id="student_class" name="student_class" type="text" value="<?= e($selectedClass) ?>" placeholder="Ninth Class" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                </div>
                                <div class="field">
                                    <label for="parent_phone_number">Mobile Number</label>
                                    <input id="parent_phone_number" name="parent_phone_number" type="tel" placeholder="+923001112223" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                </div>
                            </div>

                            <div class="form-grid score-grid">
                                <div class="field">
                                    <label for="attendance_days">Attendance Days</label>
                                    <input id="attendance_days" name="attendance_days" type="number" min="0" max="<?= e($attendanceTotalDays) ?>" step="1" value="0" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                    <span class="field-hint">Out of <?= e((string) $attendanceTotalDays) ?> working days this month</span>
                                </div>
                                <div class="field">
                                    <label for="progress_level">Progress</label>
                                    <select id="progress_level" name="progress_level" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                        <?php foreach ($progressOptions as $progressOption): ?>
                                            <option value="<?= e($progressOption) ?>"><?= e(ucfirst($progressOption)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="math_score">Math</label>
                                    <input id="math_score" name="math_score" type="number" min="0" max="100" step="0.01" value="0" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                </div>
                                <div class="field">
                                    <label for="science_score">Science</label>
                                    <input id="science_score" name="science_score" type="number" min="0" max="100" step="0.01" value="0" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                </div>
                                <div class="field">
                                    <label for="english_score">English</label>
                                    <input id="english_score" name="english_score" type="number" min="0" max="100" step="0.01" value="0" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                </div>
                            </div>

                            <div class="button-row">
                                <button type="submit" class="button button-primary" <?= $errorMessage !== null ? 'disabled' : '' ?>>Add Student</button>
                            </div>
                        </form>
                    </details>
                </section>

                <section class="panel" id="composer">
                    <div class="panel-head">
                        <div>
                            <h2>Import Excel Worksheet</h2>
                            <p>Upload an .xlsx or .csv sheet with columns: GR, Name, Father, Mobile Number.</p>
                        </div>
                    </div>

                    <form method="post" enctype="multipart/form-data" class="student-form">
                        <input type="hidden" name="student_action" value="import">

                        <div class="form-grid">
                            <div class="field">
                                <label for="student_sheet">Worksheet</label>
                                <input id="student_sheet" name="student_sheet" type="file" accept=".xlsx,.csv" required <?= $errorMessage !== null ? 'disabled' : '' ?>>
                            </div>
                            <div class="field">
                                <label for="default_class">Default Class</label>
                                <input id="default_class" name="default_class" type="text" value="<?= e($selectedClass) ?>" placeholder="Used if Class column is missing" <?= $errorMessage !== null ? 'disabled' : '' ?>>
                            </div>
                        </div>

                        <div class="helper">
                            Existing GR numbers are updated. New GR numbers are added. Optional columns: Class, Attendance Days, Progress, Math, Science, English.
                        </div>

                        <div class="button-row">
                            <button type="submit" class="button button-primary" <?= $errorMessage !== null ? 'disabled' : '' ?>>Import Students</button>
                        </div>
                    </form>
                </section>

                <section class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Message Composer</h2>
                            <p>Templates are rendered separately for each student so variables can be personalized safely.</p>
                        </div>
                    </div>

                    <form id="dispatch-form">
                        <input type="hidden" name="class_name" value="<?= e($selectedClass) ?>">
                        <input type="hidden" name="notification_type" id="notification-type" value="">

                        <div class="form-grid">
                            <div class="field">
                                <label for="template-key">Template</label>
                                <select name="template_key" id="template-key" data-templates="<?= e($templatePayload) ?>" <?= $errorMessage !== null ? 'disabled' : '' ?>>
                                    <?php foreach ($templates as $template): ?>
                                        <option value="<?= e($template['template_key']) ?>" <?= $template['template_key'] === $selectedTemplate ? 'selected' : '' ?>>
                                            <?= e($template['template_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="gateway-info">Dispatch Rules</label>
                                <input
                                    id="gateway-info"
                                    type="text"
                                    value="Individual requests, HTTP logging, and <?= e((string) appConfig('sms_gateway.throttle_seconds', 5)) ?> second throttling"
                                    disabled
                                >
                            </div>
                        </div>

                        <div class="field" style="margin-top: 14px;">
                            <label for="template-body">Message Template</label>
                            <textarea
                                id="template-body"
                                name="template_body"
                                placeholder="Dear Parent, {student_name} scored {math_score} in Math."
                                <?= $errorMessage !== null ? 'disabled' : '' ?>
                            ><?= e($selectedTemplate !== null && isset($templateMap[$selectedTemplate]) ? $templateMap[$selectedTemplate]['message_body'] : '') ?></textarea>
                        </div>

                        <div class="pill-row">
                            <?php foreach ($placeholderList as $placeholder): ?>
                                <button type="button" class="pill" data-placeholder="<?= e($placeholder) ?>">{<?= e($placeholder) ?>}</button>
                            <?php endforeach; ?>
                        </div>

                        <div class="message-tools">
                            <div class="preview-box">
                                <div class="preview-head">
                                    <span>Live Preview</span>
                                    <strong id="preview-student-name">No student selected</strong>
                                </div>
                                <p id="message-preview">Load students to preview the final SMS text.</p>
                            </div>
                            <div class="sms-meter">
                                <span>SMS Size</span>
                                <strong id="sms-counter">0 chars • 0 SMS</strong>
                                <p id="sms-counter-help">Unicode messages usually fit 70 characters per SMS.</p>
                            </div>
                        </div>

                        <div class="button-row">
                            <button
                                type="submit"
                                id="dispatch-button"
                                class="button button-primary"
                                <?= $errorMessage !== null || $studentCount === 0 ? 'disabled' : '' ?>
                            >
                                Dispatch All
                            </button>
                            <button
                                type="button"
                                id="reset-template"
                                class="button button-secondary"
                                <?= $errorMessage !== null ? 'disabled' : '' ?>
                            >
                                Reset Template
                            </button>
                        </div>

                        <div class="callout" id="status-message">
                            The dispatcher will send each SMS one by one and sleep between requests to reduce telecom spam risk.
                        </div>
                    </form>
                </section>

                <section class="table-panel" id="student-list">
                    <div class="panel-head">
                        <div>
                            <h2>Student Batch Preview</h2>
                            <p>These are the students currently included in the next dispatch queue.</p>
                        </div>
                        <?php if ($errorMessage === null && $studentCount > 0): ?>
                            <form method="post" class="inline-form" data-confirm-delete-all>
                                <input type="hidden" name="student_action" value="delete_all">
                                <button type="submit" class="button button-danger">Delete All</button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <?php if ($errorMessage !== null): ?>
                        <div class="empty-state">Connect the database first to preview student records.</div>
                    <?php elseif ($studentCount === 0): ?>
                        <div class="empty-state">No students matched the selected class.</div>
                    <?php else: ?>
                        <div class="table-toolbar">
                            <div class="field">
                                <label for="student-search">Find Student</label>
                                <input id="student-search" type="search" placeholder="Search by GR, name, father, class, or mobile">
                            </div>
                            <div class="toolbar-status">
                                <span id="student-filter-count"><?= e((string) $studentCount) ?></span>
                                <span>visible</span>
                            </div>
                        </div>
                        <div id="student-search-empty" class="empty-state compact-empty" hidden>No matching students found.</div>

                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        <th>Father</th>
                                        <th>Class</th>
                                        <th>Mobile Number</th>
                                        <th>Attendance</th>
                                        <th>Progress</th>
                                        <th>Math</th>
                                        <th>Science</th>
                                        <th>English</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($students as $student): ?>
                                        <?php
                                            $studentSearchText = strtolower(implode(' ', [
                                                $student['admission_no'],
                                                $student['student_name'],
                                                $student['father_name'],
                                                $student['student_class'],
                                                $student['parent_phone_number'],
                                                $student['attendance_summary'],
                                                $student['progress_level'],
                                            ]));
                                        ?>
                                        <tr data-student-row data-search-text="<?= e($studentSearchText) ?>" data-student-id="<?= e($student['id']) ?>">
                                            <td data-label="Student">
                                                <div class="student-card-head">
                                                    <div>
                                                        <strong><?= e($student['student_name']) ?></strong><br>
                                                        <span class="muted">GR: <?= e($student['admission_no']) ?></span>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        class="mobile-row-toggle"
                                                        data-student-toggle="<?= e($student['id']) ?>"
                                                        aria-label="Show student details"
                                                    >
                                                        ›
                                                    </button>
                                                </div>
                                            </td>
                                            <td data-label="Father"><?= e($student['father_name']) ?></td>
                                            <td data-label="Class"><?= e($student['student_class']) ?></td>
                                            <td data-label="Mobile Number"><?= e($student['parent_phone_number']) ?></td>
                                            <td data-label="Attendance"><?= e($student['attendance_summary']) ?></td>
                                            <td data-label="Progress">
                                                <span class="progress-pill progress-<?= e($student['progress_level']) ?>">
                                                    <?= e(ucfirst((string) $student['progress_level'])) ?>
                                                </span>
                                            </td>
                                            <td data-label="Math"><?= e($student['math_score']) ?></td>
                                            <td data-label="Science"><?= e($student['science_score']) ?></td>
                                            <td data-label="English"><?= e($student['english_score']) ?></td>
                                            <td data-label="Action">
                                                <div class="table-actions">
                                                    <button type="button" class="button button-secondary button-small" data-edit-student="<?= e($student['id']) ?>">Edit</button>
                                                    <form method="post" class="inline-form" data-confirm-delete>
                                                        <input type="hidden" name="student_action" value="delete">
                                                        <input type="hidden" name="student_id" value="<?= e($student['id']) ?>">
                                                        <button type="submit" class="button button-danger">Delete</button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                        <tr class="edit-row" id="edit-student-<?= e($student['id']) ?>" data-edit-row="<?= e($student['id']) ?>" hidden>
                                            <td colspan="10">
                                                <form method="post" class="student-form edit-student-form">
                                                    <input type="hidden" name="student_action" value="update">
                                                    <input type="hidden" name="student_id" value="<?= e($student['id']) ?>">

                                                    <div class="form-grid">
                                                        <div class="field">
                                                            <label for="edit_admission_no_<?= e($student['id']) ?>">GR</label>
                                                            <input id="edit_admission_no_<?= e($student['id']) ?>" name="admission_no" type="text" value="<?= e($student['admission_no']) ?>" required>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_student_name_<?= e($student['id']) ?>">Student Name</label>
                                                            <input id="edit_student_name_<?= e($student['id']) ?>" name="student_name" type="text" value="<?= e($student['student_name']) ?>" required>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_father_name_<?= e($student['id']) ?>">Father Name</label>
                                                            <input id="edit_father_name_<?= e($student['id']) ?>" name="father_name" type="text" value="<?= e($student['father_name']) ?>">
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_student_class_<?= e($student['id']) ?>">Class</label>
                                                            <input id="edit_student_class_<?= e($student['id']) ?>" name="student_class" type="text" value="<?= e($student['student_class']) ?>" required>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_parent_phone_number_<?= e($student['id']) ?>">Mobile Number</label>
                                                            <input id="edit_parent_phone_number_<?= e($student['id']) ?>" name="parent_phone_number" type="tel" value="<?= e($student['parent_phone_number']) ?>" required>
                                                        </div>
                                                    </div>

                                                    <div class="form-grid score-grid">
                                                        <div class="field">
                                                            <label for="edit_attendance_days_<?= e($student['id']) ?>">Attendance Days</label>
                                                            <input id="edit_attendance_days_<?= e($student['id']) ?>" name="attendance_days" type="number" min="0" max="<?= e($attendanceTotalDays) ?>" step="1" value="<?= e($student['attendance_days']) ?>" required>
                                                            <span class="field-hint">Out of <?= e((string) $attendanceTotalDays) ?> working days</span>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_progress_level_<?= e($student['id']) ?>">Progress</label>
                                                            <select id="edit_progress_level_<?= e($student['id']) ?>" name="progress_level" required>
                                                                <?php foreach ($progressOptions as $progressOption): ?>
                                                                    <option value="<?= e($progressOption) ?>" <?= $progressOption === $student['progress_level'] ? 'selected' : '' ?>>
                                                                        <?= e(ucfirst($progressOption)) ?>
                                                                    </option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_math_score_<?= e($student['id']) ?>">Math</label>
                                                            <input id="edit_math_score_<?= e($student['id']) ?>" name="math_score" type="number" min="0" max="100" step="0.01" value="<?= e($student['math_score']) ?>" required>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_science_score_<?= e($student['id']) ?>">Science</label>
                                                            <input id="edit_science_score_<?= e($student['id']) ?>" name="science_score" type="number" min="0" max="100" step="0.01" value="<?= e($student['science_score']) ?>" required>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_english_score_<?= e($student['id']) ?>">English</label>
                                                            <input id="edit_english_score_<?= e($student['id']) ?>" name="english_score" type="number" min="0" max="100" step="0.01" value="<?= e($student['english_score']) ?>" required>
                                                        </div>
                                                    </div>

                                                    <div class="button-row">
                                                        <button type="submit" class="button button-primary">Save Changes</button>
                                                        <button type="button" class="button button-secondary" data-edit-cancel="<?= e($student['id']) ?>">Cancel</button>
                                                    </div>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>

            <aside class="right-stack">
                <section class="panel" id="live-progress">
                    <div class="panel-head">
                        <div>
                            <h2>Live Progress</h2>
                            <p>The dashboard polls the job log while the server processes the queue in the background.</p>
                        </div>
                        <span id="job-status" class="status-badge status-warning">queued</span>
                    </div>

                    <div id="job-meta" class="helper">No job has been started yet.</div>

                    <div class="progress-bar">
                        <span id="progress-fill"></span>
                    </div>

                    <div class="progress-grid">
                        <div class="progress-card">
                            <span>Total</span>
                            <strong id="total-count">0</strong>
                        </div>
                        <div class="progress-card">
                            <span>Processed</span>
                            <strong id="processed-count">0</strong>
                        </div>
                        <div class="progress-card">
                            <span>Sent</span>
                            <strong id="sent-count">0</strong>
                        </div>
                        <div class="progress-card">
                            <span>Failed</span>
                            <strong id="failed-count">0</strong>
                        </div>
                    </div>
                </section>

                <section class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Recent Activity</h2>
                            <p>The newest student events appear first so the operator can watch the queue move.</p>
                        </div>
                    </div>

                    <div id="activity-empty" class="empty-state">Dispatch activity will appear here after the first job starts.</div>
                    <div id="activity-list" class="activity-list"></div>
                </section>
            </aside>
        </main>
    </div>

    <script src="<?= e(baseUrl('/assets/app.js')) ?>"></script>
</body>
</html>
