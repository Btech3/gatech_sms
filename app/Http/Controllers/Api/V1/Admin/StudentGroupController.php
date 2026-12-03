<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\Intake;
use App\Models\Student;
use App\Models\StudentGroup;
use App\Models\StudentGroupMembership;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentGroupController extends Controller
{
    public function index(Request $request, CampusAccess $campusAccess): JsonResponse
    {
        $validated = $request->validate([
            'campus_id' => ['sometimes', 'integer', 'exists:campuses,id'],
            'type' => ['sometimes', 'string', 'in:cohort,group'],
            'include_archived' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'in:25,50,100'],
        ]);
        $actor = $this->actor($request);
        $query = $this->groupQuery($actor, $campusAccess)
            ->with(['course:id,name', 'intake:id,name'])
            ->withCount(['memberships as member_count' => fn ($members) => $members->whereNull('left_at')]);

        if (isset($validated['campus_id'])) {
            $campusAccess->findFor($actor, (int) $validated['campus_id']);
            $query->where('campus_id', $validated['campus_id']);
        }
        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }
        if (! ($validated['include_archived'] ?? false)) {
            $query->whereNull('archived_at');
        }

        return response()->json([
            'data' => $query->orderBy('name')->paginate($validated['per_page'] ?? 25),
        ]);
    }

    public function store(Request $request, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'name' => [
                'required',
                'string',
                'max:120',
                Rule::unique('student_groups', 'name')->where('campus_id', $request->integer('campus_id')),
            ],
            'type' => ['required', 'string', 'in:cohort,group'],
            'intake_id' => ['nullable', 'integer', 'exists:intakes,id'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $actor = $this->actor($request);
        $campusAccess->findFor($actor, (int) $validated['campus_id']);
        $this->validateCohortScope($validated);

        $group = DB::transaction(function () use ($validated, $actor, $auditLogger, $request): StudentGroup {
            $group = StudentGroup::query()->create($validated + ['created_by' => $actor->id]);
            $auditLogger->record(
                $actor,
                'Students',
                'group_created',
                'student_group',
                $group->id,
                afterValues: $group->only(['campus_id', 'name', 'type', 'intake_id', 'course_id']),
                request: $request,
            );

            return $group;
        });

        return response()->json(['data' => $group->load(['course:id,name', 'intake:id,name'])], 201);
    }

    public function show(Request $request, StudentGroup $group, CampusAccess $campusAccess): JsonResponse
    {
        $group = $this->findGroup($request, $group, $campusAccess);

        return response()->json([
            'data' => $group->load(['course:id,name', 'intake:id,name'])
                ->loadCount(['memberships as member_count' => fn ($members) => $members->whereNull('left_at')]),
            'students' => $group->students()
                ->wherePivotNull('left_at')
                ->with('applicant:id,first_name,last_name,email,phone')
                ->orderBy('student_number')
                ->paginate($request->integer('per_page', 25)),
        ]);
    }

    public function addMembers(
        Request $request,
        StudentGroup $group,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:500'],
            'student_ids.*' => ['required', 'integer', 'distinct', 'exists:students,id'],
        ]);
        $actor = $this->actor($request);
        $group = $this->findGroup($request, $group, $campusAccess);
        abort_if($group->archived_at !== null, 409, 'Archived groups cannot receive new members.');

        $students = Student::query()
            ->whereIn('id', $validated['student_ids'])
            ->where('campus_id', $group->campus_id)
            ->get();
        if ($students->count() !== count($validated['student_ids'])) {
            throw ValidationException::withMessages([
                'student_ids' => ['Every student must belong to the group campus.'],
            ]);
        }

        DB::transaction(function () use ($validated, $group, $actor, $auditLogger, $request): void {
            foreach ($validated['student_ids'] as $studentId) {
                StudentGroupMembership::query()->updateOrCreate(
                    ['student_group_id' => $group->id, 'student_id' => $studentId],
                    ['added_by' => $actor->id, 'removed_by' => null, 'joined_at' => now(), 'left_at' => null],
                );
            }
            $auditLogger->record(
                $actor,
                'Students',
                'group_members_added',
                'student_group',
                $group->id,
                afterValues: ['student_ids' => $validated['student_ids']],
                request: $request,
            );
        });

        return response()->json([
            'data' => ['member_count' => $group->memberships()->whereNull('left_at')->count()],
        ]);
    }

    public function removeMembers(
        Request $request,
        StudentGroup $group,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:500'],
            'student_ids.*' => ['required', 'integer', 'distinct', 'exists:students,id'],
        ]);
        $actor = $this->actor($request);
        $group = $this->findGroup($request, $group, $campusAccess);

        $removed = DB::transaction(function () use ($validated, $group, $actor, $auditLogger, $request): int {
            $removed = StudentGroupMembership::query()
                ->where('student_group_id', $group->id)
                ->whereIn('student_id', $validated['student_ids'])
                ->whereNull('left_at')
                ->update(['left_at' => now(), 'removed_by' => $actor->id, 'updated_at' => now()]);

            $auditLogger->record(
                $actor,
                'Students',
                'group_members_removed',
                'student_group',
                $group->id,
                afterValues: ['student_ids' => $validated['student_ids'], 'removed_count' => $removed],
                request: $request,
            );

            return $removed;
        });

        return response()->json(['data' => ['removed_count' => $removed]]);
    }

    public function archive(
        Request $request,
        StudentGroup $group,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $group = $this->findGroup($request, $group, $campusAccess);
        abort_if($group->archived_at !== null, 409, 'The group is already archived.');

        DB::transaction(function () use ($group, $request, $auditLogger): void {
            $group->forceFill(['archived_at' => now()])->save();
            $auditLogger->record(
                $this->actor($request),
                'Students',
                'group_archived',
                'student_group',
                $group->id,
                afterValues: ['archived_at' => $group->archived_at?->toIso8601String()],
                request: $request,
            );
        });

        return response()->json(['data' => $group->refresh()]);
    }

    private function findGroup(Request $request, StudentGroup $group, CampusAccess $campusAccess): StudentGroup
    {
        $actor = $this->actor($request);

        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $group->campus_id);
        }

        return StudentGroup::query()
            ->whereKey($group->id)
            ->whereIn('campus_id', $actor->isBootstrapAdministrator()
                ? Campus::query()->select('id')
                : $campusAccess->queryFor($actor)->select('campuses.id'))
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function validateCohortScope(array $validated): void
    {
        if ($validated['type'] !== 'cohort') {
            return;
        }

        if (empty($validated['intake_id']) || empty($validated['course_id'])) {
            throw ValidationException::withMessages([
                'intake_id' => ['A cohort requires both a course and an intake.'],
            ]);
        }

        $intake = Intake::query()->findOrFail($validated['intake_id']);
        if ((int) $intake->campus_id !== (int) $validated['campus_id']
            || (int) $intake->course_id !== (int) $validated['course_id']) {
            throw ValidationException::withMessages([
                'intake_id' => ['The cohort intake must belong to the selected campus and course.'],
            ]);
        }
    }

    private function groupQuery(User $actor, CampusAccess $campusAccess): Builder
    {
        return StudentGroup::query()->whereIn('campus_id', $actor->isBootstrapAdministrator()
            ? Campus::query()->select('id')
            : $campusAccess->queryFor($actor)->select('campuses.id'));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
