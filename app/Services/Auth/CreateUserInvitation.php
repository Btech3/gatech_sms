<?php

namespace App\Services\Auth;

use App\Models\Role;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateUserInvitation
{
    public function __construct(
        private CampusAccess $campusAccess,
        private AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{first_name: string, last_name: string, email: string, role_ids: list<int>, phone?: ?string, campus_ids?: list<int>}  $attributes
     * @return array{user: User, token: string}
     */
    public function handle(User $actor, array $attributes, Request $request): array
    {
        $roles = Role::query()
            ->with('permissions:id,name')
            ->whereIn('id', $attributes['role_ids'])
            ->get();

        if ($roles->count() !== count(array_unique($attributes['role_ids']))) {
            throw ValidationException::withMessages([
                'role_ids' => ['One or more selected roles are no longer available.'],
            ]);
        }

        if ($roles->contains(fn (Role $role): bool => $role->is_bootstrap)) {
            throw ValidationException::withMessages([
                'role_ids' => ['The protected System Administrator role cannot be assigned through this endpoint.'],
            ]);
        }

        foreach ($attributes['campus_ids'] ?? [] as $campusId) {
            $this->campusAccess->findFor($actor, $campusId);
        }

        $this->ensureCanGrantRoles($actor, $roles, $request);

        $plainToken = Str::random(64);
        $user = DB::transaction(function () use ($attributes, $roles, $plainToken, $actor, $request): User {
            $user = User::query()->createOrFirst(
                ['email' => $attributes['email']],
                [
                    'first_name' => $attributes['first_name'],
                    'last_name' => $attributes['last_name'],
                    'name' => trim($attributes['first_name'].' '.$attributes['last_name']),
                    'phone' => $attributes['phone'] ?? null,
                    'password' => Str::random(64),
                ],
            );

            if (! $user->wasRecentlyCreated) {
                throw ValidationException::withMessages([
                    'email' => ['The email address already has an account.'],
                ]);
            }

            $user->forceFill([
                'is_active' => false,
                'email_verified_at' => null,
            ])->save();
            $user->roles()->sync($roles->modelKeys());
            $user->campuses()->sync(collect($attributes['campus_ids'] ?? [])
                ->mapWithKeys(fn (int $campusId, int $index): array => [
                    $campusId => ['is_primary' => $index === 0],
                ])->all());

            UserInvitation::query()->create([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $plainToken),
                'expires_at' => now()->addHours(48),
            ]);

            $this->auditLogger->record(
                $actor,
                'Users',
                'invited',
                'user',
                $user->id,
                afterValues: [
                    'email' => $user->email,
                    'role_names' => $roles->pluck('name')->all(),
                    'campus_ids' => $attributes['campus_ids'] ?? [],
                    'is_active' => false,
                ],
                request: $request,
            );

            return $user;
        });

        return ['user' => $user, 'token' => $plainToken];
    }

    /**
     * @param  Collection<int, Role>  $roles
     */
    private function ensureCanGrantRoles(User $actor, Collection $roles, Request $request): void
    {
        if ($actor->isBootstrapAdministrator()) {
            return;
        }

        $actorPermissions = $actor->permissionNames()->all();
        $requestedPermissions = $roles->flatMap(fn (Role $role) => $role->permissions->pluck('name'))->unique();
        $forbidden = $requestedPermissions
            ->reject(fn (string $permission): bool => in_array($permission, $actorPermissions, true))
            ->values()
            ->all();

        if ($forbidden === []) {
            return;
        }

        $this->auditLogger->record(
            $actor,
            'Authorization',
            'user_role_assignment_denied',
            'user',
            null,
            afterValues: ['permissions' => $forbidden],
            request: $request,
        );

        throw new AuthorizationException('You cannot assign roles with permissions you do not have.');
    }
}
