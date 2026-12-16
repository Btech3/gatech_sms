<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use App\Services\Documents\ClamAvScanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ApplicationDocumentController extends Controller
{
    private const DOCUMENT_TYPES = ['id', 'certificate', 'passport_photo', 'transcript', 'other'];

    public function index(
        Request $request,
        Application $application,
        CampusAccess $campusAccess,
    ): JsonResponse {
        $this->ensureApplicationAccess($request, $application, $campusAccess);

        return response()->json([
            'data' => $application->documents()
                ->with(['uploadedBy:id,name', 'verifiedBy:id,name'])
                ->latest()
                ->paginate($request->integer('per_page', 25))
                ->through(fn (ApplicationDocument $document): array => $this->documentData($document)),
        ]);
    }

    public function store(
        Request $request,
        Application $application,
        CampusAccess $campusAccess,
        ClamAvScanner $scanner,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'document_type' => ['required', 'string', Rule::in(self::DOCUMENT_TYPES)],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $actor = $this->ensureApplicationAccess($request, $application, $campusAccess);
        $file = $request->file('file');
        $scanner->assertClean($file);
        $contents = file_get_contents($file->getRealPath());
        if (! is_string($contents)) {
            throw new \RuntimeException('The uploaded application document could not be read.');
        }

        $path = "applications/{$application->id}/documents/".Str::uuid().'.enc';
        if (! Storage::disk('local')->put($path, Crypt::encryptString($contents))) {
            throw new \RuntimeException('The encrypted application document could not be stored.');
        }

        $storedDocument = false;
        try {
            $document = DB::transaction(function () use ($validated, $application, $actor, $file, $path, $contents, $auditLogger, $request): ApplicationDocument {
                $document = $application->documents()->create([
                    'document_type' => $validated['document_type'],
                    'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size_bytes' => strlen($contents),
                    'storage_path' => $path,
                    'sha256' => hash('sha256', $contents),
                    'verification_status' => 'pending',
                    'uploaded_by' => $actor->id,
                ]);
                $auditLogger->record(
                    $actor,
                    'Admissions',
                    'application_document_uploaded',
                    'application_document',
                    $document->id,
                    afterValues: [
                        'application_id' => $application->id,
                        'document_type' => $document->document_type,
                        'original_name' => $document->original_name,
                    ],
                    request: $request,
                );

                return $document;
            });
            $storedDocument = true;
        } finally {
            if (! $storedDocument) {
                Storage::disk('local')->delete($path);
            }
        }

        return response()->json(['data' => $this->documentData($document)], 201);
    }

    public function verify(
        Request $request,
        Application $application,
        ApplicationDocument $document,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'verification_status' => ['required', 'string', 'in:verified,rejected'],
            'note' => ['required_if:verification_status,rejected', 'nullable', 'string', 'max:1000'],
        ]);
        $actor = $this->ensureApplicationAccess($request, $application, $campusAccess);
        $document = $application->documents()->whereKey($document->id)->firstOrFail();
        $before = ['verification_status' => $document->verification_status];

        DB::transaction(function () use ($document, $validated, $actor, $auditLogger, $request, $before): void {
            $document->forceFill([
                'verification_status' => $validated['verification_status'],
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'verification_note' => $validated['note'] ?? null,
            ])->save();
            $auditLogger->record(
                $actor,
                'Admissions',
                'application_document_'.$validated['verification_status'],
                'application_document',
                $document->id,
                beforeValues: $before,
                afterValues: [
                    'verification_status' => $document->verification_status,
                    'verification_note' => $document->verification_note,
                ],
                request: $request,
            );
        });

        return response()->json([
            'data' => $this->documentData($document->refresh()->load(['uploadedBy:id,name', 'verifiedBy:id,name'])),
        ]);
    }

    public function show(
        Request $request,
        Application $application,
        ApplicationDocument $document,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): Response {
        $actor = $this->ensureApplicationAccess($request, $application, $campusAccess);
        $document = $application->documents()->whereKey($document->id)->firstOrFail();
        $encryptedContents = Storage::disk('local')->get($document->storage_path);
        if (! is_string($encryptedContents)) {
            throw new \RuntimeException('The stored application document is unavailable.');
        }
        $contents = Crypt::decryptString($encryptedContents);
        $auditLogger->record(
            $actor,
            'Admissions',
            'application_document_viewed',
            'application_document',
            $document->id,
            afterValues: ['application_id' => $application->id],
            request: $request,
        );

        return response($contents, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'inline; filename="'.str_replace(["\r", "\n", '"', '\\'], '', $document->original_name).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    public function destroy(
        Request $request,
        Application $application,
        ApplicationDocument $document,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $actor = $this->ensureApplicationAccess($request, $application, $campusAccess);
        $document = $application->documents()->whereKey($document->id)->firstOrFail();
        abort_if(
            $application->status === Application::STATUS_ACCEPTED
                && in_array($document->document_type, ['certificate', 'transcript'], true)
                && $document->verification_status === 'verified',
            409,
            'Verified qualification evidence cannot be deleted while the application awaits admission.',
        );

        DB::transaction(function () use ($document, $validated, $actor, $auditLogger, $request, $application): void {
            $document->forceFill([
                'deleted_by' => $actor->id,
                'deletion_reason' => $validated['reason'],
            ])->save();
            $document->delete();
            $auditLogger->record(
                $actor,
                'Admissions',
                'application_document_deleted',
                'application_document',
                $document->id,
                afterValues: ['application_id' => $application->id, 'reason' => $validated['reason']],
                request: $request,
            );
        });

        return response()->json(null, 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function documentData(ApplicationDocument $document): array
    {
        return [
            'id' => $document->id,
            'document_type' => $document->document_type,
            'original_name' => $document->original_name,
            'mime_type' => $document->mime_type,
            'size_bytes' => $document->size_bytes,
            'verification_status' => $document->verification_status,
            'verification_note' => $document->verification_note,
            'uploaded_by' => $document->uploadedBy?->only(['id', 'name']),
            'verified_by' => $document->verifiedBy?->only(['id', 'name']),
            'verified_at' => $document->verified_at?->toIso8601String(),
            'created_at' => $document->created_at?->toIso8601String(),
            'url' => route('api.v1.admin.applications.documents.show', [
                'application' => $document->application_id,
                'document' => $document->id,
            ]),
        ];
    }

    private function ensureApplicationAccess(
        Request $request,
        Application $application,
        CampusAccess $campusAccess,
    ): User {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        if (! $actor->isBootstrapAdministrator() && $application->campus_id !== null) {
            $campusAccess->findFor($actor, $application->campus_id);
        }

        return $actor;
    }
}
