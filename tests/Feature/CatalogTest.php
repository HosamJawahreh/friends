<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_authenticated_user_sees_an_empty_library_until_real_files_are_indexed(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Choose a season')
            ->assertSee('Search the library')
            ->assertSee('No video files are indexed yet.')
            ->assertSee('Season 10')
            ->assertSee('images/hero/central-perk-cafe.webp')
            ->assertDontSee('images/hero/friends-fountain.webp');

        foreach (range(1, 10) as $season) {
            $response->assertSee('images/seasons/season-'.str_pad((string) $season, 2, '0', STR_PAD_LEFT).'.jpg');
        }
    }

    public function test_an_authenticated_user_can_browse_each_empty_season_without_fake_episodes(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('seasons.show', 5))
            ->assertOk()
            ->assertSee('Season 05')
            ->assertSee('images/hero/central-perk-cafe.webp')
            ->assertSee('images/seasons/season-05.jpg')
            ->assertDontSee('images/hero/friends-fountain.webp')
            ->assertSee('This season is waiting for its episodes.');

        $this->get('/seasons/11')->assertNotFound();
    }
}
