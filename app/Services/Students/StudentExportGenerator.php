<?php

namespace App\Services\Students;

use App\Models\Student;
use App\Models\StudentExport;
use App\Models\User;
use App\Services\Authorization\CampusAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

class StudentExportGenerator
{
    public function __construct(private readonly StudentDirectory $directory) {}

    /**
     * @return array{path: string, row_count: int, content_type: string, extension: string}
     */
    public function generate(
        StudentExport $export,
        User $actor,
        CampusAccess $campusAccess,
    ): array {
        $extension = $export->format;
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'students-export-'.Str::uuid().'.'.$extension;
        $writer = $this->writer($extension);
        $opened = false;
        $completed = false;
        $rowCount = 0;

        try {
            $writer->openToFile($path);
            $opened = true;
            $writer->addRow(Row::fromValues(['Generated at', now()->toIso8601String()]));
            $writer->addRow(Row::fromValues(['Filters', json_encode($export->filters, JSON_THROW_ON_ERROR)]));
            $writer->addRow(Row::fromValues($export->columns));

            $query = $this->directory->queryFor($actor, $campusAccess, $export->filters)
                ->orderBy('students.id');
            $query->chunkById(500, function (Collection $students) use ($writer, $export, &$rowCount): void {
                foreach ($students as $student) {
                    $writer->addRow(Row::fromValues(array_map(
                        fn (string $column): string => $this->columnValue($student, $column),
                        $export->columns,
                    )));
                    $rowCount++;
                }
            });
            $writer->close();
            $opened = false;
            $completed = true;

            return [
                'path' => $path,
                'row_count' => $rowCount,
                'content_type' => $extension === 'xlsx'
                    ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                    : 'text/csv; charset=UTF-8',
                'extension' => $extension,
            ];
        } finally {
            if ($opened) {
                $writer->close();
            }
            if (! $completed && is_file($path) && ! unlink($path)) {
                report(new \RuntimeException('Unable to remove temporary student export file.'));
            }
        }
    }

    private function writer(string $extension): WriterInterface
    {
        return match ($extension) {
            'csv' => new CsvWriter,
            'xlsx' => new XlsxWriter,
            default => throw new \InvalidArgumentException('Unsupported student export format.'),
        };
    }

    private function columnValue(Student $student, string $column): string
    {
        $value = match ($column) {
            'student_number' => (string) $student->student_number,
            'first_name' => (string) $student->applicant?->first_name,
            'last_name' => (string) $student->applicant?->last_name,
            'status' => (string) $student->status,
            'phone' => (string) $student->applicant?->phone,
            'email' => (string) $student->applicant?->email,
            'date_of_birth' => $student->applicant?->date_of_birth?->toDateString() ?? '',
            'gender' => (string) $student->applicant?->gender,
            'guardian_name' => (string) $student->applicant?->guardian_name,
            'guardian_phone' => (string) $student->applicant?->guardian_phone,
            'course' => $student->enrollments
                ->where('status', 'active')
                ->pluck('course.name')
                ->filter()
                ->unique()
                ->implode('; '),
            'class' => $student->classEnrollments
                ->where('status', 'enrolled')
                ->pluck('academicClass.code')
                ->filter()
                ->unique()
                ->implode('; '),
            default => throw new \InvalidArgumentException('Unsupported student export column.'),
        };

        return preg_match('/^[\s]*[=+\-@]/u', $value) === 1 ? "'".$value : $value;
    }
}
