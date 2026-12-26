<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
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

    public function test_administrators_can_create_members_without_granting_administrator_access(): void
    {
        config([
            'mail.default' => 'array',
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Family Member',
                'email' => 'member@example.com',
                'can_add_movies' => '1',
                'can_add_series' => '1',
                'is_admin' => '1',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status', 'Account created. The welcome email was sent.');

        $this->assertDatabaseHas('users', [
            'email' => 'member@example.com',
            'is_admin' => false,
            'device_limit' => 3,
            'can_add_movies' => true,
            'can_add_series' => true,
            'password_change_required' => true,
        ]);
        $member = User::query()->where('email', 'member@example.com')->firstOrFail();
        self::assertFalse(Hash::check('sixsix', $member->password));
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $message = $messages->first();
        $this->assertInstanceOf(SentMessage::class, $message);
        $this->assertSame(
            'member@example.com',
            $message->getEnvelope()->getRecipients()[0]->getAddress(),
        );
        $emailBody = $message->getOriginalMessage()->toString();
        $this->assertStringContainsString('Welcome to Friends TV', $emailBody);
        $this->assertStringContainsString('member@example.com', $emailBody);
        $this->assertStringContainsString('Set your password', $emailBody);
        $this->assertStringContainsString(route('login'), $emailBody);
        $this->assertStringContainsString('/reset-password/', $emailBody);
        Queue::assertNothingPushed();
    }

    public function test_new_accounts_default_to_three_devices(): void
    {
        config([
            'mail.default' => 'array',
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Three Device Member',
                'email' => 'three-devices@example.com',
                'can_add_movies' => '0',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'three-devices@example.com',
            'device_limit' => 3,
            'can_add_series' => true,
        ]);

        $this->assertDatabaseMissing('users', ['email' => 'admin@example.com']);
    }

    public function test_invalid_email_addresses_are_rejected_for_new_accounts(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.store'), [
                'name' => 'Family Member',
                'email' => 'not-an-email',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'member@example.com']);
    }

    public function test_administrators_can_resend_a_secure_setup_email_for_a_new_account(): void
    {
        config([
            'mail.default' => 'array',
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create([
            'email' => 'member@example.com',
            'password_change_required' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.users.invite', $member))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status', 'The password setup email was sent.');

        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        Queue::assertNothingPushed();
    }

    public function test_failed_welcome_email_is_reported_without_discarding_the_new_account(): void
    {
        config(['mail.default' => 'array']);
        $admin = User::factory()->create(['is_admin' => true]);
        Event::listen(
            MessageSending::class,
            fn (MessageSending $event) => throw new RuntimeException('Simulated mail transport failure.'),
        );

        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Family Member',
                'email' => 'member@example.com',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('invite');

        $this->assertDatabaseHas('users', [
            'email' => 'member@example.com',
            'password_change_required' => true,
        ]);
    }

    public function test_administrators_can_edit_access_and_remove_other_accounts(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);
        $memberDevice = UserDeviceSession::query()->create([
            'user_id' => $member->id,
            'session_id_hash' => hash('sha256', 'member-device'),
            'last_activity_at' => now(),
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.users.update', $member), [
                'name' => 'Updated Member',
                'email' => $member->email,
                'device_limit' => '3',
                'password' => 'a-new-secure-password',
                'password_confirmation' => 'a-new-secure-password',
                'can_add_movies' => '1',
                'can_add_series' => '1',
                'is_admin' => '1',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'name' => 'Updated Member',
            'is_admin' => false,
            'device_limit' => 3,
            'can_add_movies' => true,
            'can_add_series' => true,
        ]);
        self::assertTrue(Hash::check('a-new-secure-password', $member->fresh()->password));
        $this->assertDatabaseMissing('user_device_sessions', ['id' => $memberDevice->id]);

        $this->delete(route('admin.users.destroy', $member))
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseMissing('users', ['id' => $member->id]);
    }

    public function test_the_main_administrator_cannot_be_removed(): void
    {
        $this->withoutMiddleware();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->be($admin);

        $this->from(route('admin.users.index'))
            ->delete(route('admin.users.destroy', $admin))
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'is_admin' => true,
        ]);
    }

    public function test_administrators_can_assign_a_new_password_to_their_own_account(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newPassword = 'a-new-admin-account-password';
        $otherDevice = UserDeviceSession::query()->create([
            'user_id' => $admin->id,
            'session_id_hash' => hash('sha256', 'other-admin-device'),
            'last_activity_at' => now(),
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.users.update', $admin), [
                'name' => $admin->name,
                'email' => $admin->email,
                'device_limit' => 1,
                'password' => $newPassword,
                'password_confirmation' => $newPassword,
                'can_add_movies' => '0',
                'can_add_series' => '0',
            ])
            ->assertRedirect(route('admin.users.index'));

        self::assertTrue(Hash::check($newPassword, $admin->fresh()->password));
        $this->assertTrue($admin->fresh()->password_change_required);
        $this->assertDatabaseMissing('user_device_sessions', ['id' => $otherDevice->id]);
        $this->assertAuthenticatedAs($admin);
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
