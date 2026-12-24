<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_users_cannot_manage_accounts(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get(route('admin.users.index'))
            ->assertForbidden();
    }

    public function test_administrators_can_view_the_account_manager(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Manage accounts')
            ->assertSee($admin->email);
    }

    public function test_account_manager_escapes_user_supplied_names(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        User::factory()->create([
            'name' => "Family <script>alert('x')</script>",
            'email' => 'script@example.com',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee("<script>alert('x')</script>", false);
    }

    public function test_administrators_can_create_members_and_other_administrators(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $password = 'sixsix';

        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Family Member',
                'email' => 'member@example.com',
                'password' => $password,
                'password_confirmation' => $password,
                'can_add_movies' => '1',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'member@example.com',
            'is_admin' => false,
            'device_limit' => 1,
            'child_account_limit' => 0,
            'can_add_movies' => true,
            'password_change_required' => true,
        ]);
        self::assertTrue(Hash::check($password, User::query()->where('email', 'member@example.com')->firstOrFail()->password));

        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Another Admin',
                'email' => 'admin@example.com',
                'password' => $password,
                'password_confirmation' => $password,
                'is_admin' => '1',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'admin@example.com',
            'is_admin' => true,
        ]);
    }

    public function test_weak_passwords_are_rejected_for_new_accounts(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.store'), [
                'name' => 'Family Member',
                'email' => 'member@example.com',
                'password' => '12345',
                'password_confirmation' => '12345',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'member@example.com']);
    }

    public function test_administrators_can_edit_roles_and_remove_other_accounts(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($admin)
            ->patch(route('admin.users.update', $member), [
                'name' => 'Updated Member',
                'email' => $member->email,
                'is_admin' => '1',
                'device_limit' => '3',
                'child_account_limit' => '2',
                'password' => 'a-new-secure-password',
                'password_confirmation' => 'a-new-secure-password',
                'can_add_movies' => '1',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'name' => 'Updated Member',
            'is_admin' => true,
            'device_limit' => 3,
            'child_account_limit' => 2,
            'can_add_movies' => true,
        ]);
        self::assertTrue(Hash::check('a-new-secure-password', $member->fresh()->password));

        $this->delete(route('admin.users.destroy', $member))
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseMissing('users', ['id' => $member->id]);
    }

    public function test_the_last_administrator_cannot_be_removed_or_demoted(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.update', $admin), [
                'name' => $admin->name,
                'email' => $admin->email,
                'is_admin' => '0',
                'can_add_movies' => '0',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('is_admin');

        $this->delete(route('admin.users.destroy', $admin))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('account');

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'is_admin' => true,
        ]);
    }

    public function test_administrators_can_assign_a_new_password_to_their_own_account(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newPassword = 'a-new-admin-account-password';

        $this->actingAs($admin)
            ->patch(route('admin.users.update', $admin), [
                'name' => $admin->name,
                'email' => $admin->email,
                'is_admin' => '1',
                'device_limit' => 1,
                'child_account_limit' => 0,
                'password' => $newPassword,
                'password_confirmation' => $newPassword,
                'can_add_movies' => '0',
            ])
            ->assertRedirect(route('admin.users.index'));

        self::assertTrue(Hash::check($newPassword, $admin->fresh()->password));
        $this->assertTrue($admin->fresh()->password_change_required);
    }

    public function test_administrators_can_search_and_paginate_accounts(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        User::factory()->create([
            'name' => 'Searchable Family Member',
            'email' => 'find-me@example.com',
        ]);
        User::factory()->create([
            'name' => 'Unrelated Family Member',
            'email' => 'not-this-one@example.com',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['q' => 'find-me']))
            ->assertOk()
            ->assertSee('find-me@example.com')
            ->assertDontSee('not-this-one@example.com');

        User::factory()->count(24)->create();

        $this->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Showing 1&ndash;24 accounts', false)
            ->assertSee('page=2', false);
    }
}
