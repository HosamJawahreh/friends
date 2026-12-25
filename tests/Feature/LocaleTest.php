<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_arabic_is_temporarily_disabled_for_guests(): void
    {
        $this->from(route('login'))
            ->post(route('locale.update'), ['locale' => 'ar'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('locale');

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertDontSee('dir="rtl"', false)
            ->assertDontSee('العربية', false);
    }

    public function test_user_never_sees_the_language_dialog_and_app_stays_english(): void
    {
        $user = User::factory()->create([
            'preferred_locale' => null,
            'password_change_required' => false,
        ]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('data-locale-modal', false)
            ->assertDontSee('العربية', false)
            ->assertSee('lang="en"', false)
            ->assertDontSee('dir="rtl"', false);
    }

    public function test_arabic_change_is_rejected_and_english_persists(): void
    {
        $user = User::factory()->create([
            'preferred_locale' => 'en',
            'password_change_required' => false,
        ]);

        $this->actingAs($user)
            ->post(route('locale.update'), ['locale' => 'ar'])
            ->assertRedirect()
            ->assertSessionHasErrors('locale');

        $this->assertTrue(in_array($user->fresh()->preferred_locale, [null, 'en'], true));

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertDontSee('dir="rtl"', false)
            ->assertDontSee('data-locale-modal', false);
    }

    public function test_locale_update_rejects_anunsupported_language(): void
    {
        $user = User::factory()->create([
            'preferred_locale' => 'en',
            'password_change_required' => false,
        ]);

        $this->actingAs($user)
            ->from(route('account.edit'))
            ->post(route('locale.update'), ['locale' => 'fr'])
            ->assertRedirect(route('account.edit'))
            ->assertSessionHasErrors('locale');

        $this->assertSame('en', $user->fresh()->preferred_locale);
    }
}
