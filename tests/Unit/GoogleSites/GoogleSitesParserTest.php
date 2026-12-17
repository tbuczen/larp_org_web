<?php

declare(strict_types=1);

namespace App\Tests\Unit\GoogleSites;

use App\Import\GoogleSites\GoogleSitesCrawler;
use App\Import\GoogleSites\GoogleSitesImporter;
use App\Import\GoogleSites\GoogleSitesParser;
use App\Import\GoogleSites\SitePage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GoogleSitesParserTest extends TestCase
{
    /** Trimmed-down markup in the shape Google Sites publishes. */
    private const HTML = <<<'HTML'
        <html><head><title>Las Tajemnic - Vault 47</title></head><body>
        <ul><li><a href="/lastajemnic.org/lastajemnic/kontakt">Kontakt</a></li></ul>
        <section><h1 class="zfr3Q"><span>Larp Vault 47</span></h1></section>
        <section>
          <h2 class="zfr3Q"><span>Fabuła</span></h2>
          <p class="zfr3Q"><span class="C9DxTc">Walcz o </span><span class="C9DxTc" style="font-weight:700">New Eden</span><span class="C9DxTc">.</span></p>
          <p class="zfr3Q"><span class="C9DxTc">Broń się &amp; przetrwaj.</span></p>
          <img src="https://sites.google.com/sitesv-images-rt/PHOTO" alt="">
          <p class="zfr3Q"><span class="C9DxTc" style="font-style:italic">Zdobywaj "loot".</span></p>
          <p class="zfr3Q"><span>Zapisy: <a href="https://www.google.com/url?q=https://forms.gle/abc%3Ffbclid%3Dx&amp;sa=D">formularz</a></span></p>
          <img src="https://www.gstatic.com/icon.png" alt="">
        </section>
        <section>
          <iframe src="https://www.youtube.com/embed/TVZ66vMSICg?embed_config=%7B%7D"></iframe>
          <a href="https://docs.google.com/document/d/1AbCdEfGhIjKlMnOpQrStUv/edit">Podręcznik</a>
          <a href="https://drive.google.com/open?id=1AbCdEfGhIjKlMnOpQrStUv">Podręcznik (Drive)</a>
          <a href="javascript:alert(1)">Zły link</a>
        </section>
        <section>
          <a href="https://www.google.com/url?q=https://www.facebook.com/larpvault47"><img src="https://sites.google.com/sitesv-images-rt/FB" alt=""></a>
          <h2 class="zfr3Q">Fanpage</h2>
          <script>var x = "<p>nie</p>";</script>
        </section>
        <section class="yaqOZd lQAHbd"><p>Stopka</p></section>
        </body></html>
        HTML;

    public function testParsesContent(): void
    {
        $page = (new GoogleSitesParser())->parse(self::HTML, 'https://x', 'nasze-larpy/vault-47');

        self::assertSame('Vault 47', $page->title);
        self::assertSame([
            ['type' => 'heading', 'level' => 2, 'text' => 'Fabuła'],
            ['type' => 'html', 'html' => '<p>Walcz o <strong>New Eden</strong>.<br>Broń się &amp; przetrwaj.<br><em>Zdobywaj "loot".</em><br>Zapisy: <a href="https://forms.gle/abc">formularz</a></p>'],
            ['type' => 'video', 'url' => 'https://www.youtube.com/watch?v=TVZ66vMSICg'],
            ['type' => 'link', 'label' => 'Podręcznik', 'url' => 'https://docs.google.com/document/d/1AbCdEfGhIjKlMnOpQrStUv/edit'],
            ['type' => 'heading', 'level' => 2, 'text' => 'Fanpage'],
            ['type' => 'link', 'label' => 'Facebook', 'url' => 'https://www.facebook.com/larpvault47'],
        ], $page->contentItems(), 'title heading dropped, short lines joined, footer/script/unsafe links skipped, icon link named and moved under its heading');
        self::assertSame(['https://sites.google.com/sitesv-images-rt/PHOTO'], $page->imageUrls(), 'icons inside links are not counted');
    }

    public function testBuildsBlocksAndDescription(): void
    {
        $page = new SitePage('x', 'https://x', 'X', [
            ['type' => 'heading', 'level' => 2, 'text' => 'Filmy'],
            ['type' => 'video', 'url' => 'https://www.youtube.com/watch?v=TVZ66vMSICg'],
            ['type' => 'html', 'html' => '<p>Opis</p>'],
            ['type' => 'heading', 'level' => 2, 'text' => 'O nas'],
            ['type' => 'heading', 'level' => 2, 'text' => 'Zarząd'],
            ['type' => 'link', 'label' => 'A & B', 'url' => 'https://example.com/?a=1&b=2'],
        ]);

        self::assertSame([
            ['type' => 'embed', 'settings' => ['title' => 'Filmy', 'url' => 'https://www.youtube.com/watch?v=TVZ66vMSICg', 'caption' => '']],
            ['type' => 'rich_text', 'settings' => ['title' => '', 'content' => '<p>Opis</p>', 'width' => 'narrow']],
            ['type' => 'rich_text', 'settings' => ['title' => 'O nas', 'content' => "<h3>Zarząd</h3>\n<p><a href=\"https://example.com/?a=1&amp;b=2\">A &amp; B</a></p>", 'width' => 'narrow']],
        ], GoogleSitesImporter::blocks($page));

        $description = GoogleSitesImporter::descriptionHtml($page);
        self::assertStringStartsWith(GoogleSitesImporter::LARP_MARKER, $description);
        self::assertStringContainsString('<h2>Filmy</h2>', $description);
        self::assertStringContainsString('Film na YouTube #1', $description);
    }

    public function testCrawlsSitePages(): void
    {
        $root = 'https://sites.google.com/lastajemnic.org/lastajemnic';
        $pages = [
            $root => '<title>Las - Start</title><section><p>Start</p></section><a href="/lastajemnic.org/lastajemnic/strona-g%C5%82%C3%B3wna/stowarzyszenie">S</a><a href="/other/site/x">o</a><a data-url="/lastajemnic.org/lastajemnic/kontakt">K</a>',
            $root.'/strona-g%C5%82%C3%B3wna/stowarzyszenie' => '<title>Las - Stowarzyszenie</title><section><p>O nas</p></section><a href="/lastajemnic.org/lastajemnic">home</a>',
            $root.'/kontakt' => '<title>Las - Kontakt</title><section><p>Pisz</p></section>',
        ];
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use ($pages, &$requested): MockResponse {
            $requested[] = $url;

            return new MockResponse($pages[$url] ?? '', ['http_code' => isset($pages[$url]) ? 200 : 404]);
        });

        $result = (new GoogleSitesCrawler($client, new GoogleSitesParser()))->crawl($root.'/');

        self::assertSame(['', 'strona-główna/stowarzyszenie', 'kontakt'], array_map(static fn (SitePage $p): string => $p->path, $result));
        self::assertCount(3, $requested);
        self::assertSame('Stowarzyszenie', $result[1]->title);
    }
}
