<?php

namespace Tests\Feature;

use Tests\TestCase;

class PrivateAccessTest extends TestCase
{
    public function test_the_library_requires_authentication(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_the_login_page_does_not_offer_public_registration(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('Create an account');
        $this->get('/register')->assertNotFound();
    }

    public function test_the_login_page_uses_the_friends_tv_logo_and_responsive_favicon_set(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('images/branding/friends-tv-logo.webp')
            ->assertSee('images/branding/friends-tv-logo-compact.webp')
            ->assertSee('images/branding/friends-tv-favicon-32.png')
            ->assertSee('images/branding/friends-tv-favicon-192.png')
            ->assertSee('images/branding/apple-touch-icon.png')
            ->assertSee('favicon.ico')
            ->assertSee('images/backgrounds/apartment-couch.webp')
            ->assertSee('images/hero/central-perk-cafe.webp');
    }
}
