<?php

namespace Tests\Feature;

use App\Support\MediaResponseUrlValidator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MediaResponseUrlValidatorTest extends TestCase
{
    public function test_redirects_are_checked_one_hop_at_a_time_and_cookies_stay_on_their_host(): void
    {
        config(['movie_imports.authorized_media_hosts' => ['af2.dl365s.com', 'cdn-video.xyz']]);
        Http::fake([
            'af2.dl365s.com/*' => Http::response('', 302, ['Location' => 'https://cdn-video.xyz/joker.mp4']),
            'cdn-video.xyz/*' => Http::response('', 206, [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="joker.mp4"',
                'Content-Length' => '1',
                'Content-Range' => 'bytes 0-0/822203346',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);

        $variant = app(MediaResponseUrlValidator::class)->validate([
            'url' => 'https://af2.dl365s.com/start?token=temporary',
            'quality' => '720p',
            'server' => 'af2.dl365s.com',
            'referer' => 'https://aflaam.com/download/6120/920/joker',
            'user_agent' => 'Oracle test browser',
            'cookie' => 'aflaam-session=scoped',
            'cookie_host' => 'af2.dl365s.com',
        ], 'https://aflaam.com/movie/920/joker');

        $this->assertSame('https://cdn-video.xyz/joker.mp4', $variant['url']);
        $this->assertSame('cdn-video.xyz', $variant['server']);
        $this->assertSame(822203346, $variant['content_length']);
        $this->assertTrue($variant['supports_range']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'af2.dl365s.com')
            && $request->hasHeader('Cookie', 'aflaam-session=scoped')
            && $request->hasHeader('Range', 'bytes=0-0'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'cdn-video.xyz')
            && ! $request->hasHeader('Cookie')
            && $request->hasHeader('Range', 'bytes=0-0'));
    }

    public function test_unapproved_redirect_hosts_are_rejected_before_a_request_is_sent_to_them(): void
    {
        config(['movie_imports.authorized_media_hosts' => ['af2.dl365s.com']]);
        Http::fake([
            'af2.dl365s.com/*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/private']),
        ]);

        try {
            app(MediaResponseUrlValidator::class)->validate([
                'url' => 'https://af2.dl365s.com/start',
            ], 'https://aflaam.com/movie/920/joker');
            $this->fail('Expected the private redirect to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('A media redirect host is not approved.', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_http_success_with_html_is_not_accepted_as_a_media_response(): void
    {
        config(['movie_imports.authorized_media_hosts' => ['af2.dl365s.com']]);
        Http::fake([
            'af2.dl365s.com/*' => Http::response('<html>preparing download</html>', 200, [
                'Content-Type' => 'text/html',
                'Content-Length' => '822203346',
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The endpoint did not return a valid movie media response.');
        app(MediaResponseUrlValidator::class)->validate([
            'url' => 'https://af2.dl365s.com/start',
        ], 'https://aflaam.com/movie/920/joker');
    }

    public function test_redirect_cycles_and_unapproved_initial_hosts_are_rejected(): void
    {
        config(['movie_imports.authorized_media_hosts' => ['af2.dl365s.com']]);

        $this->expectException(RuntimeException::class);
        app(MediaResponseUrlValidator::class)->validate([
            'url' => 'http://af2.dl365s.com/start',
        ], 'https://aflaam.com/movie/920/joker');
    }
}
