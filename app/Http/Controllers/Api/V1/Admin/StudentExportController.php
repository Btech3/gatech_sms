<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateStudentExport;
use App\Models\StudentExport;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use App\Services\Students\StudentDirectory;
use App\Services\Students\StudentExportGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class StudentExportController extends Controller
{
    private const array PUBLIC_COLUMNS = [
        'student_number',
        'first_name',
        'last_name',
        'status',
        'phone',
        'email',
        'course',
        'class',
    ];

    private const array SENSITIVE_COLUMNS = [
        'date_of_birth',
        'gender',
        'guardian_name',
        'guardian_phone',
    ];

    public function store(
        Request $request,
        CampusAccess $campusAccess,
        StudentDirectory $directory,
        StudentExportGenerator $generator,
        AuditLogger $auditLogger,
    ): Response {
        $attributes = $request->validate([
            'filters' => ['sometimes', 'array'],
            'filters.status' => ['sometimes', 'string', 'in:all,active,inactive,withdrawn,graduated'],
            'filters.course_id' => ['sometimes', 'integer', 'exists:courses,id'],
            'filters.class_id' => ['sometimes', 'integer', 'exists:classes,id'],
            'filters.cohort_id' => ['sometimes', 'integer', 'exists:student_groups,id'],
            'filters.campus_id' => ['sometimes', 'integer', 'exists:campuses,id'],
            'filters.search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'format' => ['required', 'string', 'in:csv,xlsx'],
            'columns' => ['sometimes', 'array', 'min:1', 'max:12'],
            'columns.*' => ['required', 'string', 'distinct:strict', 'in:'.implode(',', [
                ...self::PUBLIC_COLUMNS,
                ...self::SENSITIVE_COLUMNS,
            ])],
        ]);
        $actor = $this->actor($request);
        $filters = Arr::only($attributes['filters'] ?? [], [
            'status',
            'course_id',
            'class_id',
            'cohort_id',
            'campus_id',
            'search',
        ]);

        if (isset($filters['campus_id'])) {
            $campus = $campusAccess->findFor($actor, (int) $filters['campus_id']);
            $filters['campus_scope_ids'] = [$campus->id];
        } else {
            $filters['campus_scope_ids'] = $campusAccess->queryFor($actor)->pluck('campuses.id')->all();
        }

        $columns = $attributes['columns'] ?? self::PUBLIC_COLUMNS;
        if (! $actor->hasPermission('Students.Manage')
            && array_intersect($columns, self::SENSITIVE_COLUMNS) !== []) {
            abort(Response::HTTP_FORBIDDEN, 'Sensitive student columns require the Students.Manage permission.');
        }

        $matchingRows = $directory->queryFor($actor, $campusAccess, $filters)->count();
        $export = StudentExport::query()->create([
            'created_by' => $actor->id,
            'filters' => $filters,
            'columns' => $columns,
            'format' => $attributes['format'],
            'status' => $matchingRows > 5000 ? 'queued' : 'processing',
        ]);
        $storagePath = null;

        if ($matchingRows > 5000) {
            GenerateStudentExport::dispatch($export->id);

            return response()->json([
                'message' => 'The export is being generated.',
                'export' => $this->exportData($export),
                'status_url' => route('api.v1.admin.student-exports.show', $export),
            ], Response::HTTP_ACCEPTED);
        }

        try {
            $generated = $generator->generate($export, $actor, $campusAccess);
            $storagePath = 'student-exports/'.$export->id.'/export.'.$generated['extension'];
            $stream = fopen($generated['path'], 'rb');

            if ($stream === false) {
                throw new \RuntimeException('Unable to open the generated student export.');
            }

            try {
                if (! Storage::disk('local')->put($storagePath, $stream)) {
                    throw new \RuntimeException('Unable to save the generated student export.');
                }
            } finally {
                fclose($stream);
            }

            $export->forceFill([
                'status' => 'completed',
                'storage_path' => $storagePath,
                'row_count' => $generated['row_count'],
                'completed_at' => now(),
                'expires_at' => now()->addDay(),
            ])->save();
            $auditLogger->record(
                $actor,
                'Students',
                'exported',
                'student_export',
                $export->id,
                afterValues: [
                    'format' => $export->format,
                    'row_count' => $generated['row_count'],
                ],
                request: $request,
            );
        } catch (Throwable $exception) {
            if ($storagePath !== null) {
                Storage::disk('local')->delete($storagePath);
            }
            $export->forceFill([
                'status' => 'failed',
                'failure_reason' => 'Export generation failed. Please request a new export.',
            ])->save();

            throw $exception;
        } finally {
            if (isset($generated['path']) && is_file($generated['path']) && ! unlink($generated['path'])) {
                report(new \RuntimeException('Unable to remove temporary student export file.'));
            }
        }

        return Storage::disk('local')->download(
            $storagePath,
            'students-'.now()->format('Ymd-His').'.'.$generated['extension'],
            ['Content-Type' => $generated['content_type']],
        );
    }

    public function show(
        Request $request,
        StudentExport $studentExport,
        CampusAccess $campusAccess,
    ): JsonResponse {
        $actor = $this->actor($request);
        $this->authorizeOwner($actor, $studentExport);
        $this->authorizeCurrentCampusScope($actor, $studentExport, $campusAccess);

        return response()->json([
            'export' => $this->exportData($studentExport),
            'download_url' => $studentExport->status === 'completed'
                && $studentExport->expires_at?->isFuture()
                ? route('api.v1.admin.student-exports.download', $studentExport)
                : null,
        ]);
    }

    public function download(
        Request $request,
        StudentExport $studentExport,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): Response {
        $actor = $this->actor($request);
        $this->authorizeOwner($actor, $studentExport);
        $this->authorizeCurrentCampusScope($actor, $studentExport, $campusAccess);

        abort_if($studentExport->status !== 'completed' || $studentExport->storage_path === null, 404);
        if ($studentExport->expires_at === null || $studentExport->expires_at->isPast()) {
            if ($studentExport->storage_path !== null) {
                Storage::disk('local')->delete($studentExport->storage_path);
            }

            abort(Response::HTTP_GONE, 'This export has expired. Request a new export.');
        }

        abort_unless(Storage::disk('local')->exists($studentExport->storage_path), 404);
        $auditLogger->record(
            $actor,
            'Students',
            'export_downloaded',
            'student_export',
            $studentExport->id,
            request: $request,
        );

        return Storage::disk('local')->download(
            $studentExport->storage_path,
            'students-'.$studentExport->id.'.'.$studentExport->format,
        );
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, Response::HTTP_UNAUTHORIZED);

        return $actor;
    }

    private function authorizeOwner(User $actor, StudentExport $export): void
    {
        abort_unless($export->created_by === $actor->id, Response::HTTP_NOT_FOUND);
    }

    private function authorizeCurrentCampusScope(
        User $actor,
        StudentExport $export,
        CampusAccess $campusAccess,
    ): void {
        $scopedCampusIds = $export->filters['campus_scope_ids'] ?? [];
        $accessibleCampusCount = $campusAccess->queryFor($actor)
            ->whereIn('campuses.id', $scopedCampusIds)
            ->count();

        abort_unless($accessibleCampusCount === count(array_unique($scopedCampusIds)), Response::HTTP_NOT_FOUND);
    }

    /**
     * @return array<string, mixed>
     */
    private function exportData(StudentExport $export): array
    {
        return [
            'id' => $export->id,
            'status' => $export->status,
            'filters' => $export->filters,
            'columns' => $export->columns,
            'format' => $export->format,
            'row_count' => $export->row_count,
            'failure_reason' => $export->failure_reason,
            'created_at' => $export->created_at,
            'completed_at' => $export->completed_at,
            'expires_at' => $export->expires_at,
        ];
    }
}
