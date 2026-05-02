<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

class SpreadsheetImportService
{
    private const HEADER_ALIASES = [
        'admission_no' => ['gr', 'gr no', 'gr number', 'g r', 'g.r', 'g.r.', 'admission no', 'admission number'],
        'student_name' => ['name', 'student name', 'student'],
        'father_name' => ['father', 'father name', 'father_name'],
        'parent_phone_number' => ['mobile number', 'mobile no', 'mobile', 'phone', 'phone number', 'parent phone', 'parent mobile'],
        'student_class' => ['class', 'student class'],
        'attendance_days' => ['attendance', 'attendance days', 'days', 'present days', 'attended days'],
        'attendance_percentage' => ['attendance %', 'attendance percentage'],
        'progress_level' => ['progress', 'progress level', 'status'],
        'math_score' => ['math', 'math score'],
        'science_score' => ['science', 'science score'],
        'english_score' => ['english', 'english score'],
    ];

    public function rowsFromUpload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Please choose a valid Excel or CSV file.');
        }

        $path = (string) ($file['tmp_name'] ?? '');
        $name = strtolower((string) ($file['name'] ?? ''));

        if ($path === '' || !is_uploaded_file($path)) {
            throw new RuntimeException('The uploaded file could not be read.');
        }

        $rawRows = str_ends_with($name, '.csv')
            ? $this->readCsv($path)
            : $this->readXlsx($path);

        return $this->normalizeRows($rawRows);
    }

    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Unable to open the CSV file.');
        }

        $rows = [];

        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = array_map(static fn (mixed $value): string => trim((string) $value), $row);
        }

        fclose($handle);

        return $rows;
    }

    private function readXlsx(string $path): array
    {
        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            throw new RuntimeException('Unable to open the Excel worksheet. Please upload an .xlsx or .csv file.');
        }

        $sharedStrings = $this->sharedStrings($zip);
        $worksheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');

        if ($worksheetXml === false) {
            $zip->close();
            throw new RuntimeException('The Excel file does not contain a first worksheet.');
        }

        $worksheet = simplexml_load_string($worksheetXml);

        if (!$worksheet instanceof SimpleXMLElement) {
            $zip->close();
            throw new RuntimeException('The first worksheet could not be parsed.');
        }

        $rows = [];

        foreach ($worksheet->sheetData->row as $rowNode) {
            $row = [];

            foreach ($rowNode->c as $cell) {
                $reference = (string) ($cell['r'] ?? '');
                $columnIndex = $this->columnIndex($reference);
                $row[$columnIndex] = $this->cellValue($cell, $sharedStrings);
            }

            if ($row !== []) {
                ksort($row);
                $rows[] = $row;
            }
        }

        $zip->close();

        return $rows;
    }

    private function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');

        if ($xml === false) {
            return [];
        }

        $sharedStrings = simplexml_load_string($xml);

        if (!$sharedStrings instanceof SimpleXMLElement) {
            return [];
        }

        $values = [];

        foreach ($sharedStrings->si as $item) {
            if (isset($item->t)) {
                $values[] = trim((string) $item->t);
                continue;
            }

            $parts = [];

            foreach ($item->r as $run) {
                $parts[] = (string) ($run->t ?? '');
            }

            $values[] = trim(implode('', $parts));
        }

        return $values;
    }

    private function cellValue(SimpleXMLElement $cell, array $sharedStrings): string
    {
        $type = (string) ($cell['t'] ?? '');

        if ($type === 's') {
            $index = (int) ($cell->v ?? 0);
            return $sharedStrings[$index] ?? '';
        }

        if ($type === 'inlineStr') {
            return trim((string) ($cell->is->t ?? ''));
        }

        return trim((string) ($cell->v ?? ''));
    }

    private function columnIndex(string $reference): int
    {
        preg_match('/^[A-Z]+/i', $reference, $matches);
        $letters = strtoupper($matches[0] ?? 'A');
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private function normalizeRows(array $rawRows): array
    {
        $rawRows = array_values(array_filter($rawRows, static function (array $row): bool {
            return trim(implode('', $row)) !== '';
        }));

        if ($rawRows === []) {
            throw new RuntimeException('The worksheet is empty.');
        }

        $headers = array_map([$this, 'normalizeHeader'], $rawRows[0]);
        $rows = [];

        foreach (array_slice($rawRows, 1) as $rawRow) {
            $row = [];

            foreach ($headers as $index => $field) {
                if ($field === null) {
                    continue;
                }

                $row[$field] = trim((string) ($rawRow[$index] ?? ''));
            }

            if ($row !== []) {
                $rows[] = $row;
            }
        }

        if ($rows === []) {
            throw new RuntimeException('The worksheet has headers but no student rows.');
        }

        return $rows;
    }

    private function normalizeHeader(mixed $header): ?string
    {
        $normalized = preg_replace('/\s+/', ' ', strtolower(trim((string) $header)));

        foreach (self::HEADER_ALIASES as $field => $aliases) {
            if (in_array($normalized, $aliases, true)) {
                return $field;
            }
        }

        return null;
    }
}
