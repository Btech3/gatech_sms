<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

class CourseController extends Controller
{
    public function categoryIndex(Request $request): JsonResponse
    {
        return response()->json([
            'data' => CourseCategory::query()->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    public function categoryStore(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:course_categories,name'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
        $category = DB::transaction(function () use ($validated, $request, $auditLogger): CourseCategory {
            $category = CourseCategory::query()->create($validated);
            $auditLogger->record($this->actor($request), 'Courses', 'category_created', 'course_category', $category->id, afterValues: $category->only(['name', 'sort_order']), request: $request);

            return $category;
        });

        return response()->json(['data' => $category], 201);
    }

    public function categoryUpdate(Request $request, CourseCategory $category, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120', Rule::unique('course_categories', 'name')->ignore($category->id)],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
        DB::transaction(function () use ($category, $validated, $request, $auditLogger): void {
            $before = $category->only(['name', 'sort_order']);
            $category->update($validated);
            $auditLogger->record($this->actor($request), 'Courses', 'category_updated', 'course_category', $category->id, beforeValues: $before, afterValues: $category->only(['name', 'sort_order']), request: $request);
        });

        return response()->json(['data' => $category->refresh()]);
    }

    public function categoryDestroy(Request $request, CourseCategory $category, AuditLogger $auditLogger): JsonResponse
    {
        $count = $category->courses()->count();
        if ($count > 0) {
            throw ValidationException::withMessages([
                'category' => ["This category is used by {$count} course(s). Reassign them before deleting the category."],
            ]);
        }

        DB::transaction(function () use ($category, $request, $auditLogger): void {
            $before = $category->only(['name', 'sort_order']);
            $category->delete();
            $auditLogger->record($this->actor($request), 'Courses', 'category_deleted', 'course_category', $category->id, beforeValues: $before, request: $request);
        });

        return response()->json(null, 204);
    }

    public function index(Request $request): JsonResponse
    {
        $query = Course::query()->with(['category:id,name', 'department:id,name']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }
        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($query) use ($search): void {
                $query->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        return response()->json([
            'data' => $query->orderBy('name')->paginate($request->integer('per_page', 50)),
        ]);
    }

    public function store(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:course_categories,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'code' => ['required', 'string', 'max:40', 'unique:courses,code'],
            'name' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'duration_months' => ['required', 'integer', 'min:1'],
            'duration_unit' => ['required', 'string', 'in:weeks,months,contact_hours'],
            'delivery_mode' => ['required', 'string', 'in:onsite,online,hybrid'],
            'default_capacity' => ['required', 'integer', 'min:1'],
            'currency' => ['sometimes', 'string', 'size:3'],
        ]);
        $validated['status'] = 'draft';
        $validated['is_active'] = false;

        $course = DB::transaction(function () use ($validated, $request, $auditLogger): Course {
            $course = Course::query()->create($validated);
            $auditLogger->record($this->actor($request), 'Courses', 'created', 'course', $course->id, afterValues: $course->only(['code', 'name', 'status', 'category_id', 'default_capacity']), request: $request);

            return $course;
        });

        return response()->json(['data' => $course->load('category')], 201);
    }

    public function show(Course $course): JsonResponse
    {
        return response()->json([
            'data' => $course->load([
                'category:id,name',
                'department:id,name',
            ])->loadCount(['classes', 'intakes']),
        ]);
    }

    public function update(Request $request, Course $course, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['sometimes', 'integer', 'exists:course_categories,id'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'code' => ['prohibited'],
            'name' => ['sometimes', 'string', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'duration_months' => ['sometimes', 'integer', 'min:1'],
            'duration_unit' => ['sometimes', 'string', 'in:weeks,months,contact_hours'],
            'delivery_mode' => ['sometimes', 'string', 'in:onsite,online,hybrid'],
            'default_capacity' => ['sometimes', 'integer', 'min:1'],
            'confirm_impact' => ['sometimes', 'boolean'],
        ]);

        if (($validated['duration_months'] ?? null) !== null || ($validated['default_capacity'] ?? null) !== null) {
            $activeClasses = $course->classes()->whereIn('status', ['draft', 'upcoming', 'active'])->count();
            if ($activeClasses > 0 && ($validated['confirm_impact'] ?? false) !== true) {
                throw ValidationException::withMessages([
                    'confirm_impact' => ["This change affects {$activeClasses} active or upcoming class(es). Set confirm_impact to true."],
                ]);
            }
        }

        unset($validated['confirm_impact']);
        $before = $course->only(['category_id', 'name', 'description', 'duration_months', 'duration_unit', 'delivery_mode', 'default_capacity']);
        DB::transaction(function () use ($course, $validated, $before, $request, $auditLogger): void {
            $course->update($validated);
            $course->increment('version');
            $auditLogger->record($this->actor($request), 'Courses', 'updated', 'course', $course->id, beforeValues: $before, afterValues: $course->refresh()->only(['category_id', 'name', 'description', 'duration_months', 'duration_unit', 'delivery_mode', 'default_capacity', 'version']), request: $request);
        });

        return response()->json(['data' => $course->refresh()->load('category')]);
    }

    public function publish(Request $request, Course $course, AuditLogger $auditLogger): JsonResponse
    {
        if ($course->category_id === null) {
            throw ValidationException::withMessages(['category_id' => ['A course category is required before publishing.']]);
        }

        DB::transaction(function () use ($course, $request, $auditLogger): void {
            $course->forceFill(['status' => 'active', 'is_active' => true])->save();
            $auditLogger->record($this->actor($request), 'Courses', 'published', 'course', $course->id, afterValues: ['status' => 'active'], request: $request);
        });

        return response()->json(['data' => $course->refresh()]);
    }

    public function archive(Request $request, Course $course, AuditLogger $auditLogger): JsonResponse
    {
        $blockers = [
            'active_or_upcoming_classes' => $course->classes()->whereIn('status', ['upcoming', 'active'])->count(),
            'open_applications' => $course->intakes()->whereHas('applications', fn ($query) => $query->whereIn('status', ['draft', 'submitted', 'under_review', 'info_requested']))->count(),
        ];
        if (array_sum($blockers) > 0) {
            return response()->json([
                'message' => 'The course cannot be archived while blockers exist.',
                'blockers' => $blockers,
            ], 409);
        }

        DB::transaction(function () use ($course, $request, $auditLogger): void {
            $course->forceFill(['status' => 'archived', 'is_active' => false])->save();
            $auditLogger->record($this->actor($request), 'Courses', 'archived', 'course', $course->id, afterValues: ['status' => 'archived'], request: $request);
        });

        return response()->json(['data' => $course->refresh()]);
    }

    public function fees(Request $request, Course $course, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'intake_id' => ['nullable', 'integer', 'exists:intakes,id'],
            'currency' => ['required', 'string', 'size:3'],
            'components' => ['required', 'array', 'min:1'],
            'components.*.name' => ['required', 'string', 'max:80'],
            'components.*.amount' => ['required', 'numeric', 'min:0'],
            'components.*.is_mandatory' => ['sometimes', 'boolean'],
        ]);

        $total = collect($validated['components'])->sum(fn (array $component): float => (float) $component['amount']);
        $version = DB::transaction(function () use ($validated, $total, $course, $request, $auditLogger): array {
            $existing = DB::table('course_fee_versions')
                ->where('course_id', $course->id)
                ->where('intake_id', $validated['intake_id'] ?? null)
                ->max('version');
            $actor = $this->actor($request);
            $versionId = DB::table('course_fee_versions')->insertGetId([
                'course_id' => $course->id,
                'intake_id' => $validated['intake_id'] ?? null,
                'version' => ((int) ($existing ?? 0)) + 1,
                'currency' => $validated['currency'],
                'total_amount' => $total,
                'changed_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($validated['components'] as $component) {
                DB::table('course_fee_components')->insert([
                    'fee_version_id' => $versionId,
                    'name' => $component['name'],
                    'amount' => $component['amount'],
                    'is_mandatory' => $component['is_mandatory'] ?? true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $auditLogger->record($actor, 'Courses', 'fees_versioned', 'course', $course->id, afterValues: ['fee_version_id' => $versionId, 'total_amount' => $total], request: $request);

            return ['id' => $versionId, 'version' => ((int) ($existing ?? 0)) + 1, 'total_amount' => $total];
        });

        return response()->json(['data' => $version], 201);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
