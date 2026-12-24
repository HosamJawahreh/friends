<?php

namespace Tests\Feature;

use App\Support\MediaResponseUrlValidator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class MediaResponseUrlValidatorTest extends TestCase
{
    public function test_redirects_are_checked_one_hop_at_a_time_and_cookies_stay_on_their_host(): void
    {
        config(['movie_imports.authorized_media_hosts' => ['liiivideo.com', 'cdn-video.test']]);
        Http::fake([
            'liiivideo.com/*' => Http::response('', 302, ['Location' => 'https://cdn-video.test:443/joker.mp4']),
            'cdn-video.test/*' => Http::response('', 206, [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="joker.mp4"',
                'Content-Length' => '1',
                'Content-Range' => 'bytes 0-0/822203346',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);

        $variant = app(MediaResponseUrlValidator::class)->validate([
            'url' => 'https://liiivideo.com/start?token=temporary',
            'quality' => '720p',
            'server' => 'liiivideo.com',
            'referer' => 'https://qfilm.tv/download/movie/2e4b1526d',
            'user_agent' => 'QFilm test client',
            'cookie' => 'qfilm-session=scoped',
            'cookie_host' => 'liiivideo.com',
        ], 'https://qfilm.tv/movie/2e4b1526d');

        $this->assertSame('https://cdn-video.test:443/joker.mp4', $variant['url']);
        $this->assertSame('cdn-video.test', $variant['server']);
        $this->assertSame(822203346, $variant['content_length']);
        $this->assertTrue($variant['supports_range']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'liiivideo.com')
            && $request->hasHeader('Cookie', 'qfilm-session=scoped')
            && $request->hasHeader('Range', 'bytes=0-0'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'cdn-video.test')
            && ! $request->hasHeader('Cookie')
            && $request->hasHeader('Range', 'bytes=0-0'));
    }

    public function test_rotating_qfilm_cdn_hosts_match_the_observed_strict_host_pattern(): void
    {
        $cdnHosts = [
            'egy32cccddddffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc',
            'egy32ccddddffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc',
            'egy29ddddffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc',
            'egyy41dffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc',
            'egy45dffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc',
            'egy70devssdffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc',
        ];
        $cdnHost = $cdnHosts[0];

        Http::fake(function (Request $request) use (&$cdnHost) {
            if (parse_url($request->url(), PHP_URL_HOST) === 'liiivideo.com') {
                return Http::response('', 302, ['Location' => 'https://'.$cdnHost.'/media.mp4?token=temporary']);
            }

            return Http::response('', 206, [
                'Content-Type' => 'video/mp4',
                'Content-Length' => '1',
                'Content-Range' => 'bytes 0-0/1200000000',
                'Accept-Ranges' => 'bytes',
            ]);
        });

        foreach ($cdnHosts as $cdnHost) {
            $resolved = app(MediaResponseUrlValidator::class)->validate([
                'url' => 'https://liiivideo.com/dl/fixture',
                'quality' => '720p',
            ], 'https://qfilm.tv/download/movie/kPVvBscE', ['liiivideo.com'], true);

            $this->assertSame($cdnHost, $resolved['server']);
            $this->assertSame(1_200_000_000, $resolved['content_length']);
            $this->assertTrue($resolved['supports_range']);
        }
    }

    public function test_unapproved_redirect_hosts_are_rejected_before_a_request_is_sent_to_them(): void
    {
        config(['movie_imports.authorized_media_hosts' => ['liiivideo.com']]);
        Log::spy();
        Http::fake([
            'liiivideo.com/*' => Http::response('', 302, ['Location' => 'https://redirect.cdn.test/private?token=temporary-secret']),
        ]);

        try {
            app(MediaResponseUrlValidator::class)->validate([
                'url' => 'https://liiivideo.com/start',
            ], 'https://qfilm.tv/movie/2e4b1526d', importId: 17);
            $this->fail('Expected the private redirect to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('A media redirect host is not approved.', $exception->getMessage());
        }

        Http::assertSentCount(1);
        Log::shouldHaveReceived('notice')->once()->with(
            'Movie media redirect rejected by exact host policy.',
            \Mockery::on(fn (array $context): bool => $context['import_id'] === 17
                && $context['redirect_host'] === 'redirect.cdn.test'
                && $context['redirect_status'] === 302
                && $context['source_host'] === 'liiivideo.com'
                && ! array_key_exists('url', $context)),
        );
    }

    public function test_qfilm_host_family_rule_does_not_authorize_a_nearby_unobserved_hostname(): void
    {
        Http::fake([
            'liiivideo.com/*' => Http::response('', 302, [
                'Location' => 'https://egy32ccdddddffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc/media.mp4',
            ]),
        ]);

        try {
            app(MediaResponseUrlValidator::class)->validate([
                'url' => 'https://liiivideo.com/dl/fixture',
                'quality' => '720p',
            ], 'https://qfilm.tv/download/movie/kPVvBscE', ['liiivideo.com'], true);
            $this->fail('Expected the unobserved CDN hostname to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('A media redirect host is not approved.', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_expired_and_rate_limited_media_responses_have_specific_sanitized_errors(): void
    {
        $responseStatus = 419;
        Log::spy();
        Http::fake(function () use (&$responseStatus) {
            return Http::response('temporary provider response', $responseStatus, ['Content-Type' => 'text/html']);
        });

        foreach ([
            419 => 'The download link expired. Search again and retry this quality.',
            429 => 'The source is temporarily rate limiting this download. Wait a moment or choose another quality.',
        ] as $status => $message) {
            $responseStatus = $status;

            try {
                app(MediaResponseUrlValidator::class)->validate([
                    'url' => 'https://liiivideo.com/dl/fixture?token=temporary-secret',
                    'quality' => '720p',
                ], 'https://qfilm.tv/download/movie/kPVvBscE', ['liiivideo.com'], true, 42);
                $this->fail('Expected QFilm HTTP '.$status.' to be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }

        Http::assertSentCount(2);
        Log::shouldHaveReceived('notice')->twice()->with(
            'Movie media endpoint returned an error response.',
            \Mockery::on(fn (array $context): bool => in_array($context['http_status'] ?? null, [419, 429], true)
                && $context['media_host'] === 'liiivideo.com'
                && $context['import_id'] === 42
                && ! array_key_exists('url', $context)
                && ! array_key_exists('cookie', $context)),
        );
    }

    public function test_http_success_with_html_is_not_accepted_as_a_media_response(): void
    {
        config(['movie_imports.authorized_media_hosts' => ['liiivideo.com']]);
        Http::fake([
            'liiivideo.com/*' => Http::response('<html>preparing download</html>', 200, [
                'Content-Type' => 'text/html',
                'Content-Length' => '822203346',
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The endpoint did not return a valid movie media response.');
        app(MediaResponseUrlValidator::class)->validate([
            'url' => 'https://liiivideo.com/start',
        ], 'https://qfilm.tv/movie/2e4b1526d');
    }

    public function test_redirect_cycles_and_unapproved_initial_hosts_are_rejected(): void
    {
        config(['movie_imports.authorized_media_hosts' => ['liiivideo.com']]);

        $this->expectException(RuntimeException::class);
        app(MediaResponseUrlValidator::class)->validate([
            'url' => 'http://liiivideo.com/start',
        ], 'https://qfilm.tv/movie/2e4b1526d');
    }
}
