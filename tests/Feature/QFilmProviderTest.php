<?php

namespace Tests\Feature;

use App\Support\MediaResponseUrlValidator;
use App\Support\QFilmProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class QFilmProviderTest extends TestCase
{
    private const CDN_HOST = 'egy70devssdffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc';

    public function test_search_uses_qfilm_browse_form_and_extracts_movie_metadata_and_all_qualities(): void
    {
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card q-film-card" href="/movie/2e4b1526d">The Equalizer</a><a href="/category/action">Action</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response($this->movieHtml(), 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response($this->downloadHtml(), 200),
        ]);

        $results = app(QFilmProvider::class)->search('The Equalizer');

        $this->assertCount(1, $results);
        $this->assertSame('QFilm', $results[0]['provider']);
        $this->assertSame('2e4b1526d', $results[0]['external_id']);
        $this->assertSame('The Equalizer', $results[0]['title']);
        $this->assertSame(2014, $results[0]['year']);
        $this->assertSame('A former intelligence officer.', $results[0]['description']);
        $this->assertSame('https://qfilm.tv/uploads/movies/2e4b1526d.webp', $results[0]['poster_url']);
        $this->assertSame(['Action', 'Crime'], $results[0]['genres']);
        $this->assertSame(['720p', '480p', '360p'], array_column($results[0]['quality_options'], 'quality'));
        $this->assertSame('1.2 GB', $results[0]['quality_options'][0]['displayed_size']);
        $this->assertSame('https://qfilm.tv/download/movie/2e4b1526d', $results[0]['quality_options'][0]['download_page_url']);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return parse_url($request->url(), PHP_URL_PATH) === '/browse.php'
                && ($query['q'] ?? null) === 'The Equalizer';
        });
    }

    public function test_search_does_not_use_promotional_seo_copy_as_a_movie_synopsis(): void
    {
        $seoDescription = 'تحميل ومشاهدة فيلم الدراما الأجنبي The Shawshank Redemption 1994 كامل بجودة عالية HD 720p Blu-ray برابط مباشر للكبار فقط +18 مترجم للعربية أونلاين.';
        $movieHtml = str_replace(
            ['The Equalizer', '2014', 'A former intelligence officer.'],
            ['The Shawshank Redemption', '1994', $seoDescription],
            $this->movieHtml(),
        );
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/kPVvBscE">The Shawshank Redemption</a>', 200),
            'qfilm.tv/movie/kPVvBscE' => Http::response($movieHtml, 200),
            'qfilm.tv/download/movie/kPVvBscE' => Http::response($this->downloadHtml(), 200),
        ]);

        $movie = app(QFilmProvider::class)->search('The Shawshank Redemption')[0];

        $this->assertSame('The Shawshank Redemption', $movie['title']);
        $this->assertSame(1994, $movie['year']);
        $this->assertSame('', $movie['description']);
    }

    public function test_import_resolution_refreshes_download_page_and_accepts_octet_stream_media_on_exact_range_validated_hosts(): void
    {
        Http::fake([
            'qfilm.tv/download/movie/2e4b1526d' => Http::response($this->downloadHtml(), 200),
            'liiivideo.com/dl/a519586o17y5_h' => Http::response('', 302, ['Location' => 'https://'.self::CDN_HOST.'/media.mp4?token=fresh']),
            self::CDN_HOST.'/media.mp4*' => Http::response('', 206, [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="The.Equalizer.720p.mp4"',
                'Content-Range' => 'bytes 0-0/1313400520',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);

        $resolved = app(QFilmProvider::class)->resolveDownload([
            'quality' => '720p',
            'download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
            'title' => 'The Equalizer (2014)',
        ], 'https://qfilm.tv/movie/2e4b1526d', app(MediaResponseUrlValidator::class));

        $this->assertSame(self::CDN_HOST, $resolved['server']);
        $this->assertSame('720p', $resolved['quality']);
        $this->assertSame(1313400520, $resolved['content_length']);
        $this->assertTrue($resolved['supports_range']);
        $this->assertStringContainsString('?token=fresh', $resolved['url']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'liiivideo.com')
            && $request->hasHeader('Range', 'bytes=0-0'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), self::CDN_HOST)
            && $request->hasHeader('Range', 'bytes=0-0'));
    }

    public function test_import_resolution_rejects_a_redirect_to_an_unlisted_host_before_requesting_it(): void
    {
        Http::fake([
            'qfilm.tv/download/movie/2e4b1526d' => Http::response($this->downloadHtml(), 200),
            'liiivideo.com/dl/a519586o17y5_h' => Http::response('', 302, ['Location' => 'https://unlisted.example/media.mp4']),
        ]);

        try {
            app(QFilmProvider::class)->resolveDownload([
                'quality' => '720p',
                'download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
                'title' => 'The Equalizer',
            ], 'https://qfilm.tv/movie/2e4b1526d', app(MediaResponseUrlValidator::class));
            $this->fail('Expected the redirect host to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('A media redirect host is not approved.', $exception->getMessage());
        }

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'unlisted.example'));
    }

    public function test_qfilm_import_resolution_requires_an_actual_partial_content_range_response(): void
    {
        Http::fake([
            'qfilm.tv/download/movie/2e4b1526d' => Http::response($this->downloadHtml(), 200),
            'liiivideo.com/dl/a519586o17y5_h' => Http::response('', 302, ['Location' => 'https://'.self::CDN_HOST.'/media.mp4']),
            self::CDN_HOST.'/media.mp4' => Http::response('', 200, [
                'Content-Type' => 'video/mp4',
                'Content-Length' => '1313400520',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The endpoint did not return a valid movie media response.');
        app(QFilmProvider::class)->resolveDownload([
            'quality' => '720p',
            'download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
            'title' => 'The Equalizer',
        ], 'https://qfilm.tv/movie/2e4b1526d', app(MediaResponseUrlValidator::class));
    }

    private function movieHtml(): string
    {
        return <<<'HTML'
<script type="application/ld+json">{"@graph":[{"@type":"Movie","name":"The Equalizer","dateCreated":"2014","description":"A former intelligence officer.","image":"https://qfilm.tv/uploads/movies/2e4b1526d.webp","genre":["Action","Crime"],"duration":"PT2H12M2S"}]}</script>
HTML;
    }

    private function downloadHtml(): string
    {
        return <<<'HTML'
<a href="https://liiivideo.com/dl/a519586o17y5_h">720p 1280x544 · 1.2 GB تحميل مباشر</a>
<a href="https://liiivideo.com/dl/a519586o17y5_n">480p 1128x480 · 773.4 MB تحميل مباشر</a>
<a href="https://liiivideo.com/dl/a519586o17y5_l">360p 848x360 · 527.0 MB تحميل مباشر</a>
HTML;
    }
}
