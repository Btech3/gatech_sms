<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\CreateInstructorRequest;
use App\Http\Resources\Api\V1\Admin\InstructorResource;
use App\Models\Instructor;
use App\Models\Role;
use App\Models\User;
use App\Notifications\Auth\UserInvitationNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CreateUserInvitation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class InstructorController extends Controller
{
    public function store(
        CreateInstructorRequest $request,
        CreateUserInvitation $createUserInvitation,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, Response::HTTP_UNAUTHORIZED);
        $attributes = $request->validated();

        $result = DB::transaction(function () use ($attributes, $actor, $createUserInvitation, $auditLogger, $request): array {
            $invitation = null;

            if ($attributes['create_user_account'] ?? false) {
                $instructorRole = Role::query()
                    ->where('name_key', mb_strtolower('Instructor'))
                    ->firstOrFail();

                $invitation = $createUserInvitation->handle($actor, [
                    'first_name' => $attributes['first_name'],
                    'last_name' => $attributes['last_name'],
                    'email' => $attributes['email'],
                    'phone' => $attributes['phone'],
                    'role_ids' => [$instructorRole->id],
                ], $request);
            }

            $instructor = Instructor::query()->create([
                'user_id' => $invitation['user']->id ?? null,
                'staff_id' => $attributes['staff_id'],
                'first_name' => $attributes['first_name'],
                'last_name' => $attributes['last_name'],
                'email' => $attributes['email'],
                'phone' => $attributes['phone'],
                'qualifications' => $attributes['qualifications'],
                'specialisation' => $attributes['specialisation'],
                'employment_type' => $attributes['employment_type'],
                'start_date' => $attributes['start_date'],
                'status' => 'active',
            ]);

            $auditLogger->record(
                $actor,
                'Instructors',
                'created',
                'instructor',
                $instructor->id,
                afterValues: [
                    'staff_id' => $instructor->staff_id,
                    'email' => $instructor->email,
                    'status' => $instructor->status,
                    'user_id' => $instructor->user_id,
                ],
                request: $request,
            );

            return ['instructor' => $instructor, 'invitation' => $invitation];
        });

        if ($result['invitation'] !== null) {
            $user = $result['invitation']['user'];
            $invitationUrl = route('api.v1.auth.invitation.show', [
                'user' => $user->id,
                'token' => $result['invitation']['token'],
            ]);
            $user->notify(new UserInvitationNotification($invitationUrl));
        }

        return InstructorResource::make($result['instructor'])
            ->additional([
                'message' => $result['invitation'] === null
                    ? 'The instructor was created.'
                    : 'The instructor was created and the invitation notification was queued.',
            ])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
