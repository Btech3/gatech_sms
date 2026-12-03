<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Applicant;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use App\Services\Students\StudentNumberGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\Response;

class StudentImportController extends Controller
{
    private const HEADERS = [
        'first_name',
        'last_name',
        'date_of_birth',
        'gender',
        'phone',
        'email',
        'guardian_name',
        'guardian_phone',
    ];

    public function template(Request $request): Response
    {
        $validated = $request->validate([
            'format' => ['sometimes', 'string', 'in:csv,xlsx'],
        ]);
        if (($validated['format'] ?? 'csv') === 'xlsx') {
            $path = tempnam(sys_get_temp_dir(), 'student-import-template-');
            if ($path === false) {
                throw new \RuntimeException('Unable to create the student import template.');
            }

            $writer = new XlsxWriter;
            try {
                $writer->openToFile($path);
                $writer->addRow(Row::fromValues([...self::HEADERS, 'record_type']));
                $writer->addRow(Row::fromValues([
                    'Example',
                    'Student',
                    '2000-01-15',
                    'female',
                    '+1 555 010 1234',
                    'example@example.test',
                    '',
                    '',
                    'example',
                ]));
                $writer->close();
            } catch (\Throwable $exception) {
                if (is_file($path) && ! unlink($path)) {
                    report(new \RuntimeException('Unable to remove the incomplete student import template.'));
                }

                throw $exception;
            }

            return response()->download(
                $path,
                'student-import-template.xlsx',
                [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'Cache-Control' => 'private, no-store',
                ],
            )->deleteFileAfterSend();
        }

        return response()->streamDownload(function (): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, [...self::HEADERS, 'record_type']);
            fputcsv($stream, [
                'Example',
                'Student',
                '2000-01-15',
                'female',
                '+1 555 010 1234',
                'example@example.test',
                '',
                '',
                'example',
            ]);
            fclose($stream);
        }, 'student-import-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function preview(
        Request $request,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'extensions:csv,xlsx', 'max:5120'],
        ]);
        $actor = $this->actor($request);
        $campusAccess->findFor($actor, (int) $validated['campus_id']);
        $file = $request->file('file');
        $rows = $this->readRows($file->getRealPath(), $file->getClientOriginalExtension());
        if (count($rows) > 2000) {
            throw ValidationException::withMessages([
                'file' => ['A student import cannot contain more than 2,000 data rows.'],
            ]);
        }

        $processedRows = $this->validateRows($rows);
        $counts = [
            'valid' => collect($processedRows)->where('status', 'valid')->count(),
            'duplicates' => collect($processedRows)->where('status', 'duplicate')->count(),
            'invalid' => collect($processedRows)->where('status', 'invalid')->count(),
        ];
        $import = StudentImport::query()->create([
            'campus_id' => $validated['campus_id'],
            'created_by' => $actor->id,
            'original_filename' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
            'status' => 'previewed',
            'row_count' => count($processedRows),
            'valid_count' => $counts['valid'],
            'duplicate_count' => $counts['duplicates'],
            'invalid_count' => $counts['invalid'],
            'preview_data' => ['rows' => $processedRows],
            'expires_at' => now()->addHours(24),
        ]);
        $auditLogger->record(
            $actor,
            'Students',
            'import_previewed',
            'student_import',
            $import->id,
            afterValues: [
                'filename' => $import->original_filename,
                'row_count' => $import->row_count,
                'valid_count' => $import->valid_count,
                'duplicate_count' => $import->duplicate_count,
                'invalid_count' => $import->invalid_count,
            ],
            request: $request,
        );

        return response()->json([
            'data' => [
                'id' => $import->id,
                'status' => $import->status,
                'counts' => $counts,
                'rows' => $processedRows,
                'confirm_url' => route('api.v1.admin.students.imports.confirm', $import),
            ],
        ], 201);
    }

    public function confirm(
        Request $request,
        StudentImport $import,
        CampusAccess $campusAccess,
        StudentNumberGenerator $studentNumbers,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $actor = $this->actor($request);
        $import = $this->findImport($actor, $import, $campusAccess);
        $results = DB::transaction(function () use ($import, $actor, $campusAccess, $studentNumbers, $auditLogger, $request): array {
            $import = StudentImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
            $this->findImport($actor, $import, $campusAccess);
            abort_if($import->status !== 'previewed', 409, 'This import has already been confirmed.');
            abort_if($import->expires_at->isPast(), 410, 'This import preview has expired. Upload the file again.');

            $results = ['created' => [], 'skipped' => [], 'failed' => []];
            foreach ($import->preview_data['rows'] ?? [] as $row) {
                if ($row['status'] === 'duplicate') {
                    $results['skipped'][] = [
                        'row' => $row['row'],
                        'reason' => 'Possible duplicate; row skipped by default.',
                    ];

                    continue;
                }
                if ($row['status'] !== 'valid') {
                    $results['failed'][] = [
                        'row' => $row['row'],
                        'reason' => implode(' ', $row['errors']),
                    ];

                    continue;
                }

                try {
                    $student = DB::transaction(function () use ($row, $import, $actor, $studentNumbers, $auditLogger, $request): Student {
                        $applicant = Applicant::query()->create($row['values'] + [
                            'campus_id' => $import->campus_id,
                        ]);
                        $student = Student::query()->create([
                            'student_number' => $studentNumbers->next(),
                            'applicant_id' => $applicant->id,
                            'campus_id' => $import->campus_id,
                            'status' => Student::STATUS_ACTIVE,
                        ]);
                        $auditLogger->record(
                            $actor,
                            'Students',
                            'imported',
                            'student',
                            $student->id,
                            afterValues: [
                                'student_number' => $student->student_number,
                                'import_id' => $import->id,
                                'source_row' => $row['row'],
                            ],
                            request: $request,
                        );

                        return $student;
                    });
                } catch (QueryException $exception) {
                    if (($exception->errorInfo[0] ?? null) !== '23000') {
                        throw $exception;
                    }

                    $results['failed'][] = [
                        'row' => $row['row'],
                        'reason' => 'A conflicting record prevented this row from being imported.',
                    ];

                    continue;
                }

                $results['created'][] = [
                    'row' => $row['row'],
                    'student_id' => $student->id,
                    'student_number' => $student->student_number,
                ];
            }

            $import->forceFill([
                'status' => 'confirmed',
                'result_data' => $results,
                'confirmed_at' => now(),
            ])->save();
            $auditLogger->record(
                $actor,
                'Students',
                'import_confirmed',
                'student_import',
                $import->id,
                afterValues: [
                    'filename' => $import->original_filename,
                    'created_count' => count($results['created']),
                    'skipped_count' => count($results['skipped']),
                    'failed_count' => count($results['failed']),
                ],
                request: $request,
            );

            return $results;
        });

        return response()->json([
            'data' => [
                'id' => $import->id,
                'status' => $import->status,
                'counts' => [
                    'created' => count($results['created']),
                    'skipped' => count($results['skipped']),
                    'failed' => count($results['failed']),
                ],
                'report_url' => route('api.v1.admin.students.imports.report', $import),
            ],
        ]);
    }

    public function report(
        Request $request,
        StudentImport $import,
        CampusAccess $campusAccess,
    ): Response {
        $import = $this->findImport($this->actor($request), $import, $campusAccess);
        abort_if($import->status !== 'confirmed', 409, 'The import must be confirmed before a report is available.');

        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['row', 'result', 'student_number', 'reason']);
        foreach ($import->result_data['created'] ?? [] as $row) {
            fputcsv($stream, [$row['row'], 'created', $row['student_number'], '']);
        }
        foreach ($import->result_data['skipped'] ?? [] as $row) {
            fputcsv($stream, [$row['row'], 'skipped', '', $row['reason']]);
        }
        foreach ($import->result_data['failed'] ?? [] as $row) {
            fputcsv($stream, [$row['row'], 'failed', '', $row['reason']]);
        }
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return response($contents, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="student-import-'.$import->id.'-report.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readRows(string $path, string $extension): array
    {
        $reader = match (strtolower($extension)) {
            'csv' => new CsvReader,
            'xlsx' => new XlsxReader,
            default => throw ValidationException::withMessages([
                'file' => ['Only CSV and XLSX files can be imported.'],
            ]),
        };
        $reader->open($path);
        $data = [];
        $header = null;
        $line = 0;

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $line++;
                    $values = array_map(fn (mixed $value): mixed => $this->normalizeCell($value), $row->toArray());
                    if ($row->isEmpty()) {
                        continue;
                    }

                    if ($header === null) {
                        $header = array_map(
                            fn (mixed $value): string => Str::snake(preg_replace('/^\xEF\xBB\xBF/', '', trim((string) $value))),
                            $values,
                        );
                        $missingHeaders = array_diff(self::HEADERS, $header);
                        if ($missingHeaders !== []) {
                            throw ValidationException::withMessages([
                                'file' => ['The file is missing required columns: '.implode(', ', $missingHeaders).'.'],
                            ]);
                        }

                        continue;
                    }

                    $rowValues = array_combine(
                        $header,
                        array_slice(array_pad($values, count($header), null), 0, count($header)),
                    );
                    if (isset($rowValues['record_type']) && Str::lower((string) $rowValues['record_type']) === 'example') {
                        continue;
                    }
                    $data[] = [
                        'row' => $line,
                        'values' => array_intersect_key($rowValues, array_flip(self::HEADERS)),
                    ];
                    if (count($data) > 2000) {
                        throw ValidationException::withMessages([
                            'file' => ['A student import cannot contain more than 2,000 data rows.'],
                        ]);
                    }
                }

                break;
            }
        } finally {
            $reader->close();
        }

        if ($header === null) {
            throw ValidationException::withMessages(['file' => ['The uploaded file is empty.']]);
        }

        return $data;
    }

    /**
     * @param  list<array{row: int, values: array<string, mixed>}>  $rows
     * @return list<array{row: int, status: string, values: array<string, mixed>, errors: list<string>}>
     */
    private function validateRows(array $rows): array
    {
        $seenEmails = [];
        $seenPhoneDates = [];
        $processed = [];

        foreach ($rows as $row) {
            $values = $row['values'];
            $values['email'] = filled($values['email'] ?? null) ? Str::lower(trim((string) $values['email'])) : null;
            $validator = Validator::make($values, [
                'first_name' => ['required', 'string', 'max:120'],
                'last_name' => ['required', 'string', 'max:120'],
                'date_of_birth' => ['required', 'date', 'before_or_equal:today'],
                'gender' => ['required', 'string', 'max:30'],
                'phone' => ['required', 'string', 'max:30', 'regex:/^(?=(?:\\D*\\d){7,15}\\D*$)\\+?[0-9\\s().-]+$/'],
                'email' => ['nullable', 'email', 'max:255'],
                'guardian_name' => ['nullable', 'string', 'max:180'],
                'guardian_phone' => ['nullable', 'string', 'max:30', 'regex:/^(?=(?:\\D*\\d){7,15}\\D*$)\\+?[0-9\\s().-]+$/'],
            ]);
            $errors = collect($validator->errors()->all())->values()->all();

            if ($validator->passes() && Carbon::parse($values['date_of_birth'])->age < 18) {
                if (blank($values['guardian_name'] ?? null)) {
                    $errors[] = 'A guardian name is required for students under 18.';
                }
                if (blank($values['guardian_phone'] ?? null)) {
                    $errors[] = 'A guardian phone is required for students under 18.';
                }
            }

            if ($errors !== []) {
                $processed[] = ['row' => $row['row'], 'status' => 'invalid', 'values' => $values, 'errors' => $errors];

                continue;
            }

            $emailKey = $values['email'] === null ? null : mb_strtolower($values['email']);
            $phoneDateKey = $values['phone'].'|'.$values['date_of_birth'];
            $duplicate = ($emailKey !== null && isset($seenEmails[$emailKey]))
                || isset($seenPhoneDates[$phoneDateKey])
                || $this->duplicateExists($values);
            if ($duplicate) {
                $processed[] = [
                    'row' => $row['row'],
                    'status' => 'duplicate',
                    'values' => $values,
                    'errors' => ['A student with the same email or phone and date of birth already exists.'],
                ];

                continue;
            }

            if ($emailKey !== null) {
                $seenEmails[$emailKey] = true;
            }
            $seenPhoneDates[$phoneDateKey] = true;
            $processed[] = ['row' => $row['row'], 'status' => 'valid', 'values' => $values, 'errors' => []];
        }

        return $processed;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function duplicateExists(array $values): bool
    {
        return Applicant::query()
            ->where(function ($query) use ($values): void {
                if (filled($values['email'] ?? null)) {
                    $query->whereRaw('LOWER(email) = ?', [mb_strtolower($values['email'])]);
                }
                $query->orWhere(function ($query) use ($values): void {
                    $query->where('phone', $values['phone'])
                        ->whereDate('date_of_birth', $values['date_of_birth']);
                });
            })
            ->exists();
    }

    private function normalizeCell(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_string($value) ? trim($value) : $value;
    }

    private function findImport(User $actor, StudentImport $import, CampusAccess $campusAccess): StudentImport
    {
        if (! $actor->isBootstrapAdministrator() && (int) $import->created_by !== (int) $actor->id) {
            abort(404);
        }
        $campusAccess->findFor($actor, $import->campus_id);

        return $import;
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
