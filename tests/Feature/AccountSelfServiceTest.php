<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountSelfServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_access_account_settings(): void
    {
        $this->get(route('account.edit'))
            ->assertRedirect(route('login'));
    }

    public function test_users_can_view_their_account_settings_and_access_limits(): void
    {
        $user = User::factory()->create([
            'device_limit' => 1,
            'child_account_limit' => 0,
        ]);

        $this->actingAs($user)
            ->get(route('account.edit'))
            ->assertOk()
            ->assertSeeText('Your account.')
            ->assertSee('1 of 1 allowed devices in use')
            ->assertSee('Account creation is not enabled yet.');
    }

    public function test_users_with_movie_search_permission_can_open_the_add_movie_search(): void
    {
        $user = User::factory()->create(['can_add_movies' => true]);

        $this->actingAs($user)
            ->get(route('friends-library.index'))
            ->assertOk()
            ->assertSee('Add new Movie')
            ->assertSee(route('admin.library.movies.create'), false);

        $this->actingAs($user)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee('Find movie')
            ->assertDontSee('Add a movie');
    }

    public function test_users_without_movie_search_permission_cannot_open_the_add_movie_search(): void
    {
        $user = User::factory()->create(['can_add_movies' => false]);

        $this->actingAs($user)
            ->get(route('friends-library.index'))
            ->assertOk()
            ->assertDontSee('Add new Movie');

        $this->actingAs($user)
            ->get(route('admin.library.movies.create'))
            ->assertForbidden();
    }

    public function test_users_can_update_their_profile_and_change_password(): void
    {
        $user = User::factory()->create([
            'password' => 'current-secure-password',
        ]);
        $newPassword = 'new-secure-family-password';

        $this->actingAs($user)
            ->patch(route('account.update'), [
                'name' => 'Updated Family Member',
                'email' => 'updated@example.com',
                'current_password' => 'current-secure-password',
                'password' => $newPassword,
                'password_confirmation' => $newPassword,
            ])
            ->assertRedirect(route('account.edit'));

        $user->refresh();
        self::assertSame('Updated Family Member', $user->name);
        self::assertSame('updated@example.com', $user->email);
        self::assertTrue(Hash::check($newPassword, $user->password));
    }

    public function test_new_accounts_must_set_a_new_password_before_accessing_the_library(): void
    {
        $user = User::factory()->create([
            'password' => 'sixsix',
            'password_change_required' => true,
        ]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertRedirect(route('account.edit'))
            ->assertSessionHas('status', 'Set a new password before continuing.');

        $this->actingAs($user)
            ->patch(route('account.update'), [
                'name' => $user->name,
                'email' => $user->email,
                'current_password' => 'sixsix',
                'password' => 'newsix',
                'password_confirmation' => 'newsix',
            ])
            ->assertRedirect(route('account.edit'));

        $this->assertTrue(Hash::check('newsix', $user->fresh()->password));
        $this->assertFalse($user->fresh()->password_change_required);
    }

    public function test_forced_password_change_rejects_reusing_the_temporary_password(): void
    {
        $user = User::factory()->create([
            'password' => 'sixsix',
            'password_change_required' => true,
        ]);

        $this->actingAs($user)
            ->from(route('account.edit'))
            ->patch(route('account.update'), [
                'name' => $user->name,
                'email' => $user->email,
                'current_password' => 'sixsix',
                'password' => 'sixsix',
                'password_confirmation' => 'sixsix',
            ])
            ->assertRedirect(route('account.edit'))
            ->assertSessionHasErrors('password');

        $this->assertTrue($user->fresh()->password_change_required);
    }

    public function test_users_must_provide_their_current_password_to_change_it(): void
    {
        $user = User::factory()->create([
            'password' => 'current-secure-password',
        ]);

        $this->actingAs($user)
            ->from(route('account.edit'))
            ->patch(route('account.update'), [
                'name' => $user->name,
                'email' => $user->email,
                'current_password' => 'incorrect-current-password',
                'password' => 'new-secure-family-password',
                'password_confirmation' => 'new-secure-family-password',
            ])
            ->assertRedirect(route('account.edit'))
            ->assertSessionHasErrors('current_password');

        self::assertTrue(Hash::check('current-secure-password', $user->fresh()->password));
    }

    public function test_users_can_create_child_accounts_within_their_allowance(): void
    {
        $user = User::factory()->create(['child_account_limit' => 1]);
        $password = 'a-secure-child-account-password';

        $this->actingAs($user)
            ->post(route('account.children.store'), [
                'name' => 'Child Account',
                'email' => 'child@example.com',
                'password' => $password,
                'password_confirmation' => $password,
                'is_admin' => '1',
                'device_limit' => '50',
                'child_account_limit' => '50',
            ])
            ->assertRedirect(route('account.edit'));

        $child = User::query()->where('email', 'child@example.com')->firstOrFail();
        $this->assertDatabaseHas('users', [
            'id' => $child->id,
            'parent_user_id' => $user->id,
            'is_admin' => false,
            'device_limit' => 1,
            'child_account_limit' => 0,
            'password_change_required' => true,
        ]);
        self::assertTrue(Hash::check($password, $child->password));

        $this->from(route('account.edit'))
            ->post(route('account.children.store'), [
                'name' => 'Second Child',
                'email' => 'second-child@example.com',
                'password' => $password,
                'password_confirmation' => $password,
            ])
            ->assertRedirect(route('account.edit'))
            ->assertSessionHasErrors('account_limit');

        $this->assertDatabaseMissing('users', ['email' => 'second-child@example.com']);
    }

    public function test_users_without_an_allowance_cannot_create_accounts(): void
    {
        $user = User::factory()->create(['child_account_limit' => 0]);

        $this->actingAs($user)
            ->from(route('account.edit'))
            ->post(route('account.children.store'), [
                'name' => 'Blocked Child',
                'email' => 'blocked-child@example.com',
                'password' => 'a-secure-child-account-password',
                'password_confirmation' => 'a-secure-child-account-password',
            ])
            ->assertRedirect(route('account.edit'))
            ->assertSessionHasErrors('account_limit');

        $this->assertDatabaseMissing('users', ['email' => 'blocked-child@example.com']);
    }

    public function test_users_can_remove_only_their_own_child_accounts(): void
    {
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $ownedChild = User::factory()->for($owner, 'parent')->create();
        $otherChild = User::factory()->for($otherOwner, 'parent')->create();

        $this->actingAs($owner)
            ->delete(route('account.children.destroy', $otherChild))
            ->assertNotFound();

        $this->assertModelExists($otherChild);

        $this->delete(route('account.children.destroy', $ownedChild))
            ->assertRedirect(route('account.edit'));

        $this->assertModelMissing($ownedChild);
    }

    public function test_login_registers_an_active_device_session(): void
    {
        $user = User::factory()->create([
            'password' => 'a-secure-login-password',
            'device_limit' => 1,
        ]);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'a-secure-login-password',
        ])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('user_device_sessions', 1);
        $deviceSession = UserDeviceSession::query()->where('user_id', $user->id)->firstOrFail();
        $sessionId = session()->getId();
        $this->assertDatabaseHas('user_device_sessions', [
            'user_id' => $user->id,
            'session_id_hash' => hash('sha256', $sessionId),
        ]);

        $this->withCookie(config('session.cookie'), $sessionId)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertDatabaseMissing('user_device_sessions', ['session_id_hash' => $deviceSession->session_id_hash]);
    }

    public function test_login_is_blocked_when_all_allowed_devices_are_active(): void
    {
        $user = User::factory()->create([
            'password' => 'a-secure-login-password',
            'device_limit' => 1,
        ]);
        UserDeviceSession::query()->create([
            'user_id' => $user->id,
            'session_id_hash' => hash('sha256', 'already-active-device'),
            'last_activity_at' => now(),
        ]);

        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => $user->email,
                'password' => 'a-secure-login-password',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseCount('user_device_sessions', 1);
    }
}
