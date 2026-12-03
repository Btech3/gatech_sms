<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\SystemSetting;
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

class StudentDocumentController extends Controller
{
    private const DOCUMENT_TYPES = ['id', 'certificate', 'passport_photo', 'transcript', 'other'];

    public function index(Request $request, Student $student, CampusAccess $campusAccess): JsonResponse
    {
        $student = $this->findStudent($request, $student, $campusAccess);
        $documents = $student->documents()
            ->with(['uploadedBy:id,name', 'verifiedBy:id,name'])
            ->latest()
            ->paginate($request->integer('per_page', 25));
        $requiredTypes = $this->requiredDocumentTypes();
        $uploadedTypes = $student->documents()->pluck('document_type')->unique()->all();
        $documentsByType = $student->documents()
            ->select('document_type', 'verification_status')
            ->get()
            ->groupBy('document_type');

        return response()->json([
            'data' => $documents->through(fn (StudentDocument $document): array => $this->documentData($document)),
            'checklist' => collect($requiredTypes)->map(fn (string $type): array => [
                'document_type' => $type,
                'uploaded' => in_array($type, $uploadedTypes, true),
                'verified' => $documentsByType->get($type, collect())
                    ->contains(fn (StudentDocument $document): bool => $document->verification_status === 'verified'),
            ])->values(),
        ]);
    }

    public function store(
        Request $request,
        Student $student,
        CampusAccess $campusAccess,
        ClamAvScanner $scanner,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'document_type' => ['required', 'string', Rule::in(self::DOCUMENT_TYPES)],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $actor = $this->actor($request);
        $student = $this->findStudent($request, $student, $campusAccess);
        $file = $request->file('file');
        $scanner->assertClean($file);

        $contents = file_get_contents($file->getRealPath());
        if (! is_string($contents)) {
            throw new \RuntimeException('The uploaded document could not be read.');
        }

        $path = "students/{$student->id}/documents/".Str::uuid().'.enc';
        if (! Storage::disk('local')->put($path, Crypt::encryptString($contents))) {
            throw new \RuntimeException('The encrypted document could not be stored.');
        }

        $storedDocument = false;
        try {
            $document = DB::transaction(function () use ($validated, $student, $actor, $file, $path, $contents, $auditLogger, $request): StudentDocument {
                $document = $student->documents()->create([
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
                    'Documents',
                    'document_uploaded',
                    'student_document',
                    $document->id,
                    afterValues: [
                        'student_id' => $student->id,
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
        Student $student,
        StudentDocument $document,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'verification_status' => ['required', 'string', 'in:verified,rejected'],
            'note' => ['required_if:verification_status,rejected', 'nullable', 'string', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        $student = $this->findStudent($request, $student, $campusAccess);
        $document = $student->documents()->whereKey($document->id)->firstOrFail();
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
                'Documents',
                'document_'.$validated['verification_status'],
                'student_document',
                $document->id,
                beforeValues: $before,
                afterValues: [
                    'verification_status' => $document->verification_status,
                    'verification_note' => $document->verification_note,
                ],
                request: $request,
            );
        });

        return response()->json(['data' => $this->documentData($document->refresh()->load(['uploadedBy:id,name', 'verifiedBy:id,name']))]);
    }

    public function show(
        Request $request,
        Student $student,
        StudentDocument $document,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ) {
        $actor = $this->actor($request);
        $student = $this->findStudent($request, $student, $campusAccess);
        $document = $student->documents()->whereKey($document->id)->firstOrFail();
        $encryptedContents = Storage::disk('local')->get($document->storage_path);
        if (! is_string($encryptedContents)) {
            throw new \RuntimeException('The stored document is unavailable.');
        }
        $contents = Crypt::decryptString($encryptedContents);

        $auditLogger->record(
            $actor,
            'Documents',
            'document_viewed',
            'student_document',
            $document->id,
            afterValues: ['student_id' => $student->id],
            request: $request,
        );

        return response($contents, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $document->original_name).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    public function destroy(
        Request $request,
        Student $student,
        StudentDocument $document,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        $student = $this->findStudent($request, $student, $campusAccess);
        $document = $student->documents()->whereKey($document->id)->firstOrFail();

        DB::transaction(function () use ($document, $validated, $actor, $auditLogger, $request, $student): void {
            $document->forceFill([
                'deleted_by' => $actor->id,
                'deletion_reason' => $validated['reason'],
            ])->save();
            $document->delete();
            $auditLogger->record(
                $actor,
                'Documents',
                'document_deleted',
                'student_document',
                $document->id,
                afterValues: ['student_id' => $student->id, 'reason' => $validated['reason']],
                request: $request,
            );
        });

        return response()->json(null, 204);
    }

    /**
     * @return list<string>
     */
    private function requiredDocumentTypes(): array
    {
        $setting = SystemSetting::query()->where('key', 'document.required_documents')->first();
        if ($setting === null || ! is_array($setting->value)) {
            return [];
        }

        return collect($setting->value)
            ->filter(fn (mixed $type): bool => is_string($type) && in_array($type, self::DOCUMENT_TYPES, true))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function documentData(StudentDocument $document): array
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
            'url' => route('api.v1.admin.students.documents.show', [
                'student' => $document->student_id,
                'document' => $document->id,
            ]),
        ];
    }

    private function findStudent(Request $request, Student $student, CampusAccess $campusAccess): Student
    {
        $actor = $this->actor($request);
        $query = Student::query()->whereKey($student->id);

        if (! $actor->isBootstrapAdministrator()) {
            $query->whereIn('campus_id', $campusAccess->queryFor($actor)->select('campuses.id'));
        }

        return $query->firstOrFail();
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
