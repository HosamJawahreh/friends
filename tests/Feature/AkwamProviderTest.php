<?php

namespace Tests\Feature;

use App\Support\AkwamProvider;
use App\Support\MediaResponseUrlValidator;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AkwamProviderTest extends TestCase
{
    private const MEDIA_HOST = 'aflm-srv1-lkf.cdnz.quest';

    public function test_search_extracts_normalized_movie_metadata_and_primary_mp4_qualities(): void
    {
        Http::fake([
            'as.akwam.tube/?*' => Http::response($this->searchHtml(), 200),
            'as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/' => Http::response($this->detailHtml(), 200),
            'as.akwam.tube/embed/15227/' => Http::response($this->embedHtml(), 200),
            'w.aflamy.pro/albaplayer/12-angry-men-1957' => Http::response($this->albaPlayerHtml(), 200),
            'mp4plus.cyou/embed-m9hv8jz8rse7.html' => Http::response($this->mp4PlayerHtml(), 200),
            'v3-cinemeta.strem.io/catalog/movie/top/*' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();

        $results = app(AkwamProvider::class)->search('12 Angry Men');

        $this->assertCount(1, $results);
        $this->assertSame('Akwam', $results[0]['provider']);
        $this->assertSame('15227', $results[0]['external_id']);
        $this->assertSame('12 Angry Men 1957', $results[0]['title']);
        $this->assertSame(1957, $results[0]['year']);
        $this->assertSame('PT1H35M24S', $results[0]['duration']);
        $this->assertSame(['480p', '320p'], array_column($results[0]['quality_options'], 'quality'));
        $this->assertSame(
            'https://mp4plus.cyou/embed-m9hv8jz8rse7.html',
            $results[0]['quality_options'][0]['download_page_url'],
        );
    }

    public function test_import_resolution_re_fetches_primary_player_and_validates_exact_media_host_range(): void
    {
        Http::fake([
            'mp4plus.cyou/embed-m9hv8jz8rse7.html' => Http::response($this->mp4PlayerHtml(), 200),
            self::MEDIA_HOST.'/media-480p.mp4' => Http::response('', 206, [
                'Content-Type' => 'video/mp4',
                'Content-Range' => 'bytes 0-0/484834318',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);
        Http::preventStrayRequests();

        $resolved = app(AkwamProvider::class)->resolveDownload([
            'quality' => '480p',
            'download_page_url' => 'https://mp4plus.cyou/embed-m9hv8jz8rse7.html',
            'title' => '12 Angry Men (1957)',
        ], 'https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/', app(MediaResponseUrlValidator::class));

        $this->assertSame('480p', $resolved['quality']);
        $this->assertSame(self::MEDIA_HOST, $resolved['server']);
        $this->assertSame(484834318, $resolved['content_length']);
        $this->assertTrue($resolved['supports_range']);
        $this->assertSame('https://'.self::MEDIA_HOST.'/media-480p.mp4', $resolved['url']);
    }

    public function test_import_resolution_rejects_a_non_allowlisted_media_host(): void
    {
        Http::fake([
            'mp4plus.cyou/embed-m9hv8jz8rse7.html' => Http::response(str_replace(
                'https://'.self::MEDIA_HOST.'/media-480p.mp4',
                'https://unlisted.example/media-480p.mp4',
                $this->mp4PlayerHtml(),
            ), 200),
        ]);
        Http::preventStrayRequests();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The selected Akwam quality is no longer available.');

        app(AkwamProvider::class)->resolveDownload([
            'quality' => '480p',
            'download_page_url' => 'https://mp4plus.cyou/embed-m9hv8jz8rse7.html',
            'title' => '12 Angry Men',
        ], 'https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/', app(MediaResponseUrlValidator::class));
    }

    public function test_import_resolution_accepts_the_observed_jab_we_met_media_host(): void
    {
        $host = 'aflam-store1-lfd.cdnz.quest';
        Http::fake([
            'mp4plus.cyou/embed-nnfhqlx0h9hv.html' => Http::response(str_replace(
                'https://'.self::MEDIA_HOST.'/media-480p.mp4',
                'https://'.$host.'/media-480p.mp4',
                $this->mp4PlayerHtml(),
            ), 200),
            $host.'/media-480p.mp4' => Http::response('', 206, [
                'Content-Type' => 'video/mp4',
                'Content-Range' => 'bytes 0-0/947326885',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);
        Http::preventStrayRequests();

        $resolved = app(AkwamProvider::class)->resolveDownload([
            'quality' => '480p',
            'download_page_url' => 'https://mp4plus.cyou/embed-nnfhqlx0h9hv.html',
            'title' => 'Jab We Met',
        ], 'https://as.akwam.tube/ar/video/watch-jab-we-met-2007-translated-online-akoam-64807/', app(MediaResponseUrlValidator::class));

        $this->assertSame($host, $resolved['server']);
        $this->assertSame(947326885, $resolved['content_length']);
    }

    public function test_import_resolution_accepts_the_observed_rotating_interstellar_host_family(): void
    {
        $host = 'aflm-s7-qzy.cdnz.quest';
        Http::fake([
            'mp4plus.cyou/embed-97cxjeh1d7h0.html' => Http::response(str_replace(
                'https://'.self::MEDIA_HOST.'/media-480p.mp4',
                'https://'.$host.'/media-480p.mp4',
                $this->mp4PlayerHtml(),
            ), 200),
            $host.'/media-480p.mp4' => Http::response('', 206, [
                'Content-Type' => 'video/mp4',
                'Content-Range' => 'bytes 0-0/1090651934',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);
        Http::preventStrayRequests();

        $resolved = app(AkwamProvider::class)->resolveDownload([
            'quality' => '480p',
            'download_page_url' => 'https://mp4plus.cyou/embed-97cxjeh1d7h0.html',
            'title' => 'Interstellar',
        ], 'https://as.akwam.tube/ar/video/watch-interstellar-2014-translated-online-akoam-27969/', app(MediaResponseUrlValidator::class));

        $this->assertSame($host, $resolved['server']);
        $this->assertSame(1090651934, $resolved['content_length']);
    }

    private function searchHtml(): string
    {
        return <<<'HTML'
<li class="video-grid">
  <div class="thumb">
    <a href="https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/">
      <div class="duration">01:35:24</div>
    </a>
  </div>
  <div class="data"><h2 class="title lineclamp"><a href="https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/">مشاهدة فيلم 12 Angry Men 1957 مترجم</a></h2></div>
</li>
HTML;
    }

    private function detailHtml(): string
    {
        return <<<'HTML'
<meta property="og:title" content="مشاهدة فيلم 12 Angry Men 1957 مترجم – اكوام">
<meta property="og:image" content="https://as.akwam.tube/wp-content/uploads/2022/04/12-Angry-Men-1957.jpg">
<meta property="og:video:url" content="https://as.akwam.tube/embed/15227/">
<meta name="description" content="افضل موقع لمشاهدة الافلام المترجمة">
HTML;
    }

    private function embedHtml(): string
    {
        return '<iframe src="https://w.aflamy.pro/albaplayer/12-angry-men-1957"></iframe>';
    }

    private function albaPlayerHtml(): string
    {
        return '<iframe src="https://mp4plus.cyou/embed-m9hv8jz8rse7.html"></iframe>';
    }

    private function mp4PlayerHtml(): string
    {
        return <<<'HTML'
<script>
jwplayer("vplayer").setup({
  sources: [
    {file:"https://aflm-srv1-lkf.cdnz.quest/media-480p.mp4",label:"480p"},
    {file:"https://aflm-srv1-lkf.cdnz.quest/media-320p.mp4",label:"320p"}
  ]
});
</script>
HTML;
    }
}
