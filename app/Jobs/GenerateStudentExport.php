<?php

namespace App\Jobs;

use App\Models\StudentExport;
use App\Models\User;
use App\Notifications\StudentExportReadyNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use App\Services\Students\StudentExportGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class GenerateStudentExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public readonly int $exportId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('student-export-'.$this->exportId))->expireAfter(1800)];
    }

    public function handle(
        StudentExportGenerator $generator,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): void {
        $export = StudentExport::query()->findOrFail($this->exportId);

        if (in_array($export->status, ['completed', 'failed'], true)) {
            return;
        }

        $export->forceFill(['status' => 'processing', 'failure_reason' => null])->save();
        $actor = User::query()->findOrFail($export->created_by);
        if (! $actor->is_active || ! $actor->hasPermission('Students.Export')) {
            $export->forceFill([
                'status' => 'failed',
                'failure_reason' => 'Export generation is no longer authorized. Request a new export.',
            ])->save();

            return;
        }

        $campusScopeIds = $export->filters['campus_scope_ids'] ?? [];
        $accessibleCampusCount = $campusAccess->queryFor($actor)
            ->whereIn('campuses.id', $campusScopeIds)
            ->count();
        if ($accessibleCampusCount !== count(array_unique($campusScopeIds))) {
            $export->forceFill([
                'status' => 'failed',
                'failure_reason' => 'Campus access changed before export generation. Request a new export.',
            ])->save();

            return;
        }

        $generated = $generator->generate($export, $actor, $campusAccess);
        $storagePath = 'student-exports/'.$export->id.'/export.'.$generated['extension'];

        try {
            $stream = fopen($generated['path'], 'rb');
            if ($stream === false) {
                throw new RuntimeException('Unable to open the generated student export.');
            }

            try {
                if (! Storage::disk('local')->put($storagePath, $stream)) {
                    throw new RuntimeException('Unable to save the generated student export.');
                }
            } finally {
                fclose($stream);
            }

            DB::transaction(function () use ($export, $generated, $storagePath, $actor, $auditLogger): void {
                $lockedExport = StudentExport::query()->lockForUpdate()->findOrFail($export->id);
                $lockedExport->forceFill([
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
                );
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storagePath);
            throw $exception;
        } finally {
            if (is_file($generated['path']) && ! unlink($generated['path'])) {
                report(new RuntimeException('Unable to remove temporary student export file.'));
            }
        }

        $actor->notify(new StudentExportReadyNotification($export->id));
    }

    public function failed(?Throwable $exception): void
    {
        $export = StudentExport::query()
            ->whereKey($this->exportId)
            ->whereIn('status', ['queued', 'processing'])
            ->first();

        if ($export === null) {
            return;
        }

        $export->forceFill([
            'status' => 'failed',
            'failure_reason' => 'Export generation failed. Please request a new export.',
        ])->save();
    }
}
