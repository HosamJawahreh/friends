<?php

namespace Tests\Feature;

use App\Mail\PasswordResetLink;
use App\Models\User;
use App\Models\UserDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_reset_request_sends_a_friends_tv_email(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'member@example.com']);

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect()
            ->assertSessionHas('status');

        Mail::assertSent(PasswordResetLink::class);
        $mail = Mail::sent(PasswordResetLink::class)->first();
        $this->assertTrue($mail->hasTo($user->email));
        $this->assertSame($user->name, $mail->name);
        $this->assertStringContainsString('/reset-password/', $mail->resetUrl);
        $mail->assertSeeInHtml('Friends TV');
        $mail->assertSeeInHtml('data:image/png;base64,');
    }

    public function test_forgot_password_page_links_back_to_sign_in(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Forgot your')
            ->assertSee('friends-tv-logo', false)
            ->assertSee('login-art', false)
            ->assertSee(route('password.email'), false)
            ->assertSee(route('login'), false);
    }

    public function test_password_reset_request_does_not_reveal_whether_an_email_exists(): void
    {
        Mail::fake();

        $this->post(route('password.email'), ['email' => 'unknown@example.com'])
            ->assertRedirect()
            ->assertSessionHas('status');

        Mail::assertNothingSent();
    }

    public function test_password_reset_link_updates_the_password_and_clears_the_forced_change_flag(): void
    {
        $user = User::factory()->create([
            'password' => 'temporary',
            'password_change_required' => true,
        ]);
        $device = UserDeviceSession::query()->create([
            'user_id' => $user->id,
            'session_id_hash' => hash('sha256', 'remembered-device'),
            'last_activity_at' => now(),
        ]);
        $token = Password::createToken($user);

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()
            ->assertSee($token, false);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-six',
            'password_confirmation' => 'new-six',
        ])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');

        $user->refresh();
        $this->assertTrue(Hash::check('new-six', $user->password));
        $this->assertFalse($user->password_change_required);
        $this->assertDatabaseMissing('user_device_sessions', ['id' => $device->id]);
    }
}
