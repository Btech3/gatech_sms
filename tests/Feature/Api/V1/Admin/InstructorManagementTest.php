<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\Instructor;
use App\Models\Role;
use App\Models\User;
use App\Notifications\Auth\UserInvitationNotification;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class InstructorManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Group('TC-INS-001-P')]
    public function test_creates_active_instructor_and_invited_user_account(): void
    {
        Notification::fake([UserInvitationNotification::class]);
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('Academy Administrator');
        $instructorRole = Role::query()->where('name', 'Instructor')->firstOrFail();

        $response = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/instructors', $this->instructorPayload([
                'create_user_account' => true,
            ]))
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.email', 'bello@example.test');

        $instructor = Instructor::query()->findOrFail($response->json('data.id'));
        $account = User::query()->findOrFail($instructor->user_id);

        $this->assertDatabaseHas('instructors', [
            'id' => $instructor->id,
            'status' => 'active',
            'user_id' => $account->id,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $account->id,
            'email' => 'bello@example.test',
            'is_active' => false,
            'email_verified_at' => null,
        ]);
        $this->assertDatabaseHas('user_invitations', [
            'user_id' => $account->id,
            'accepted_at' => null,
        ]);
        $this->assertTrue($account->roles()->whereKey($instructorRole->id)->exists());
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Instructors',
            'action' => 'created',
            'entity_type' => 'instructor',
            'entity_id' => $instructor->id,
        ]);
        $this->assertArrayNotHasKey('password', $response->json('data'));
        $this->assertArrayNotHasKey('token', $response->json('data'));
        Notification::assertSentTo($account, UserInvitationNotification::class);
    }

    #[Group('TC-INS-001-N')]
    public function test_rejects_duplicate_instructor_email_without_creating_an_account(): void
    {
        Notification::fake([UserInvitationNotification::class]);
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('Academy Administrator');
        Instructor::factory()->create(['email' => 'bello@example.test']);

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/instructors', $this->instructorPayload([
                'create_user_account' => true,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(1, Instructor::query()->count());
        $this->assertDatabaseMissing('users', ['email' => 'bello@example.test']);
        Notification::assertNothingSent();
    }

    public function test_rejects_email_already_used_by_a_user(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('Academy Administrator');
        User::factory()->create(['email' => 'bello@example.test']);

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/instructors', $this->instructorPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('instructors', 0);
    }

    public function test_rejects_instructor_creation_without_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/admin/instructors', $this->instructorPayload())
            ->assertForbidden();

        $this->assertDatabaseCount('instructors', 0);
    }

    public function test_ignores_privileged_role_input_when_creating_the_instructor_account(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('Academy Administrator');
        $bootstrapRole = Role::query()->where('is_bootstrap', true)->firstOrFail();

        $response = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/instructors', $this->instructorPayload([
                'create_user_account' => true,
                'role_ids' => [$bootstrapRole->id],
            ]))
            ->assertCreated();

        $instructor = Instructor::query()->findOrFail($response->json('data.id'));
        $account = User::query()->findOrFail($instructor->user_id);

        $this->assertFalse($account->roles()->where('roles.is_bootstrap', true)->exists());
        $this->assertTrue($account->roles()->where('roles.name', 'Instructor')->exists());
    }

    public function test_creates_active_instructor_without_a_user_account_by_default(): void
    {
        Notification::fake([UserInvitationNotification::class]);
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('Academy Administrator');

        $response = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/instructors', $this->instructorPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.user_id', null);

        $this->assertModelExists(Instructor::query()->findOrFail($response->json('data.id')));
        $this->assertDatabaseCount('users', 1);
        Notification::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function instructorPayload(array $overrides = []): array
    {
        return array_merge([
            'staff_id' => 'STAFF-001',
            'first_name' => 'Mary',
            'last_name' => 'Bello',
            'email' => 'bello@example.test',
            'phone' => '08012345678',
            'qualifications' => ['BSc Education'],
            'specialisation' => 'Mathematics',
            'employment_type' => 'Full-time',
            'start_date' => '2026-01-15',
        ], $overrides);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }
}
