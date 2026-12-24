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

    public function test_the_pwa_manifest_uses_the_friends_tv_app_icon(): void
    {
        $manifest = json_decode(file_get_contents(public_path('site.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

        self::assertContains([
            'src' => '/images/branding/friends-tv-app-icon-512.png?v=4',
            'sizes' => '512x512',
            'type' => 'image/png',
        ], $manifest['icons']);
        self::assertFileExists(public_path('images/branding/friends-tv-app-icon-512.png'));
    }
}
