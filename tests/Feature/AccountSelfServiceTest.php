<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountController;
use App\Models\User;
use App\Models\UserDeviceSession;
use App\Support\UserDeviceSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;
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
        ]);

        $this->actingAs($user)
            ->get(route('account.edit'))
            ->assertOk()
            ->assertSeeText('Your account.')
            ->assertSee('1 of 1 allowed devices in use')
            ->assertSee('Manage devices')
            ->assertSee('1/1')
            ->assertDontSee('Accounts you can create')
            ->assertDontSee('name="device_limit"', false);
    }

    public function test_all_users_can_open_the_add_movie_search(): void
    {
        $user = User::factory()->create(['can_add_movies' => true]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('Find a movie')
            ->assertDontSee('Find a series')
            ->assertSee(route('admin.library.movies.create'), false);

        $this->actingAs($user)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee('Find movie')
            ->assertDontSee('Add a movie');
    }

    public function test_users_without_legacy_permission_flags_can_still_open_movie_search(): void
    {
        $user = User::factory()->create(['can_add_movies' => false]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('Find a movie')
            ->assertSee(route('admin.library.movies.create'), false);

        $this->actingAs($user)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee('Find movie');
    }

    public function test_movie_studio_is_simplified_for_regular_users(): void
    {
        $user = User::factory()->create(['can_add_movies' => true]);

        $this->actingAs($user)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertDontSee('Find a movie to download, add a movie to your collection, or manage the movies you already have.')
            ->assertSee('Find movies', false)
            ->assertDontSee('Search movie sources directly from this server.')
            ->assertDontSee('Choose a result and quality. The library resolves and imports the video directly on this server.');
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

    public function test_users_can_save_only_supported_subtitle_language_preferences(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('account.subtitle-preference.update'), ['language' => 'ru'])
            ->assertOk()
            ->assertJson([
                'status' => 'saved',
                'preferred_subtitle_language' => 'ru',
            ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'preferred_subtitle_language' => 'ru',
        ]);

        $this->actingAs($user)
            ->patchJson(route('account.subtitle-preference.update'), ['language' => 'xx'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('language');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'preferred_subtitle_language' => 'ru',
        ]);
    }

    public function test_guests_cannot_update_subtitle_language_preferences(): void
    {
        $this->patch(route('account.subtitle-preference.update'), ['language' => 'ru'])
            ->assertRedirect(route('login'));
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

    public function test_changing_a_password_signs_out_other_devices_and_keeps_the_current_device_signed_in(): void
    {
        $user = User::factory()->create([
            'password' => 'current-secure-password',
        ]);

        $this->actingAs($user)
            ->get(route('account.edit'))
            ->assertOk();

        $oldSessionId = session()->getId();
        $oldRememberToken = $user->fresh()->remember_token;
        $otherDevice = UserDeviceSession::query()->create([
            'user_id' => $user->id,
            'session_id_hash' => hash('sha256', 'other-device'),
            'last_activity_at' => now(),
        ]);

        $this->patch(route('account.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'current_password' => 'current-secure-password',
            'password' => 'new-secure-family-password',
            'password_confirmation' => 'new-secure-family-password',
        ])
            ->assertRedirect(route('account.edit'))
            ->assertSessionHas('status', 'Your password was changed. Other devices have been signed out.')
            ->assertCookie(Auth::guard()->getRecallerName());

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('user_device_sessions', ['id' => $otherDevice->id]);
        $currentDevice = UserDeviceSession::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(hash('sha256', session()->getId()), $currentDevice->session_id_hash);
        $this->assertNotSame(hash('sha256', $oldSessionId), $currentDevice->session_id_hash);
        $this->assertNotSame($oldRememberToken, $user->fresh()->remember_token);
    }

    public function test_users_can_sign_out_another_device_to_free_a_device_slot(): void
    {
        $user = User::factory()->create(['device_limit' => 3]);
        $device = UserDeviceSession::query()->create([
            'user_id' => $user->id,
            'session_id_hash' => hash('sha256', 'other-device'),
            'last_activity_at' => now(),
        ]);

        $this->actingAs($user)
            ->delete(route('account.devices.destroy', $device))
            ->assertRedirect(route('account.edit'))
            ->assertSessionHas('status', 'That signed-in device has been signed out.');

        $this->assertDatabaseMissing('user_device_sessions', ['id' => $device->id]);
    }

    public function test_users_cannot_remove_their_current_browser_from_the_device_list(): void
    {
        $user = User::factory()->create(['device_limit' => 3]);
        $session = $this->app['session']->driver();
        $session->start();
        $request = Request::create('/account/devices/current', 'DELETE');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn (): User => $user);
        $device = UserDeviceSession::query()->create([
            'user_id' => $user->id,
            'session_id_hash' => hash('sha256', $request->session()->getId()),
            'last_activity_at' => now(),
        ]);

        try {
            app(AccountController::class)->destroyDevice($request, $device, app(UserDeviceSessions::class));
            $this->fail('Expected the current device to be protected.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertModelExists($device);
    }

    public function test_users_cannot_remove_another_users_device_session(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $device = UserDeviceSession::query()->create([
            'user_id' => $other->id,
            'session_id_hash' => hash('sha256', 'other-user-device'),
            'last_activity_at' => now(),
        ]);

        $this->actingAs($owner)
            ->delete(route('account.devices.destroy', $device))
            ->assertNotFound();

        $this->assertModelExists($device);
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
        ])
            ->assertRedirect(route('home'))
            ->assertCookie(Auth::guard()->getRecallerName())
            ->assertCookieNotExpired(Auth::guard()->getRecallerName());

        $this->assertAuthenticatedAs($user);
        $rememberToken = $user->fresh()->remember_token;
        $this->assertDatabaseCount('user_device_sessions', 1);
        $deviceSession = UserDeviceSession::query()->where('user_id', $user->id)->firstOrFail();
        $sessionId = session()->getId();
        $this->assertDatabaseHas('user_device_sessions', [
            'user_id' => $user->id,
            'session_id_hash' => hash('sha256', $sessionId),
        ]);
        $otherDeviceSession = UserDeviceSession::query()->create([
            'user_id' => $user->id,
            'session_id_hash' => hash('sha256', 'other-active-device'),
            'last_activity_at' => now(),
        ]);

        $this->withCookie(config('session.cookie'), $sessionId)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertDatabaseMissing('user_device_sessions', ['session_id_hash' => $deviceSession->session_id_hash]);
        $this->assertModelExists($otherDeviceSession);
        $this->assertSame($rememberToken, $user->fresh()->remember_token);
    }

    public function test_login_is_blocked_when_all_allowed_devices_are_active(): void
    {
        $user = User::factory()->create([
            'password' => 'a-secure-login-password',
            'device_limit' => 1,
        ]);
        $rememberToken = $user->remember_token;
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
        $this->assertSame($rememberToken, $user->fresh()->remember_token);
    }
}
