<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_switch_language_without_an_account(): void
    {
        $this->from(route('login'))
            ->post(route('locale.update'), ['locale' => 'ar'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('preferred_locale', 'ar');

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('lang="ar"', false)
            ->assertSee('dir="rtl"', false)
            ->assertSee('العربية', false);
    }

    public function test_user_without_a_preference_sees_the_first_time_language_dialog(): void
    {
        $user = User::factory()->create([
            'preferred_locale' => null,
            'password_change_required' => false,
        ]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('data-locale-modal', false)
            ->assertSee('Your preferred language')
            ->assertSee('العربية', false);
    }

    public function test_user_can_choose_arabic_and_language_persists(): void
    {
        $user = User::factory()->create([
            'preferred_locale' => 'en',
            'password_change_required' => false,
        ]);

        $this->actingAs($user)
            ->post(route('locale.update'), ['locale' => 'ar'])
            ->assertRedirect();

        $this->assertSame('ar', $user->fresh()->preferred_locale);
        $this->assertNotNull($user->fresh()->locale_updated_at);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('lang="ar"', false)
            ->assertSee('dir="rtl"', false)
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
