<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Larp;
use App\Entity\Page;
use App\Entity\PageBlock;
use App\Import\GoogleSites\GoogleSitesImporter;
use App\Import\GoogleSites\ImportAction;
use App\Import\GoogleSites\SitePage;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GoogleSitesImportTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private GoogleSitesImporter $importer;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(Connection::class)->beginTransaction();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->importer = self::getContainer()->get(GoogleSitesImporter::class);
    }

    protected function tearDown(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    public function testCreatesPageAndReplacesItOnSecondRun(): void
    {
        $source = self::source('inne/test-import-nowa', 'Nowa strona', 'Pierwsza wersja');
        $plan = $this->importer->plan([self::source('', 'Start', 'x'), $source]);

        self::assertSame(ImportAction::SKIP, $plan[0]->action, 'front page is skipped');
        self::assertSame(ImportAction::CREATE, $plan[1]->action);
        self::assertSame('/test-import-nowa', $plan[1]->target());
        $this->importer->apply($plan);

        $page = $this->page('test-import-nowa');
        self::assertSame('Nowa strona', $page->getTitle());
        self::assertFalse($page->isPublished(), 'created as a draft');
        self::assertSame(1, $page->getBlockCount());

        $plan = $this->importer->plan([self::source('inne/test-import-nowa', 'Nowa strona', 'Druga wersja')]);
        self::assertSame(ImportAction::REPLACE, $plan[0]->action);
        $this->importer->apply($plan);
        $this->em->clear();

        $blocks = $this->page('test-import-nowa')->getBlocks()->toArray();
        self::assertCount(1, $blocks);
        self::assertStringContainsString('Druga wersja', (string) $blocks[0]->getSettings()['content']);
    }

    public function testKeepsPagesWithOwnBlocksUnlessForced(): void
    {
        $page = (new Page())->setTitle('Własna')->setSlug('test-import-wlasna')->setPublished(true);
        $page->addBlock((new PageBlock('rich_text', ['title' => '', 'content' => '<p>Moje</p>', 'width' => 'narrow']))->setPosition(3));
        $this->em->persist($page);
        $this->em->flush();

        $source = self::source('test-import-wlasna', 'Własna', 'Z Google');
        self::assertSame(ImportAction::SKIP, $this->importer->plan([$source])[0]->action);

        $plan = $this->importer->plan([$source], [], true);
        self::assertSame(ImportAction::APPEND, $plan[0]->action);
        $this->importer->apply($plan);
        $this->em->clear();

        $blocks = $this->page('test-import-wlasna')->getBlocks()->toArray();
        self::assertCount(2, $blocks);
        self::assertSame('<p>Moje</p>', $blocks[0]->getSettings()['content'], 'own block kept first');
        self::assertSame(4, $blocks[1]->getPosition());
    }

    public function testFillsLarpDescriptionOnlyWhenEmptyOrImported(): void
    {
        $empty = (new Larp())->setName('Import pusty')->setSlug('test-import-pusty');
        $own = (new Larp())->setName('Import własny')->setSlug('test-import-wlasny')->setDescription('<p>Opis organizatorów</p>');
        $this->em->persist($empty);
        $this->em->persist($own);
        $this->em->flush();

        $plan = $this->importer->plan([
            self::source('nasze-larpy/test-import-pusty', 'Pusty', 'Tekst z Google'),
            self::source('nasze-larpy/test-import-wlasny', 'Własny', 'Inny tekst z Google'),
        ]);
        self::assertSame(['set', 'skip'], array_map(static fn (ImportAction $a): string => $a->action, $plan));
        self::assertSame('/larp/test-import-pusty', $plan[0]->target());
        $this->importer->apply($plan);

        self::assertStringContainsString('Tekst z Google', (string) $empty->getDescription());
        self::assertSame('<p>Opis organizatorów</p>', $own->getDescription());

        $again = $this->importer->plan([self::source('nasze-larpy/test-import-pusty', 'Pusty', 'Nowy')]);
        self::assertSame(ImportAction::REPLACE, $again[0]->action);
    }

    public function testMapAndReservedSlugs(): void
    {
        $plan = $this->importer->plan(
            [self::source('a', 'A', 'x'), self::source('b', 'B', 'y'), self::source('larpy', 'Larpy', 'z')],
            ['a' => 'page:test-import-mapa', 'b' => 'skip'],
        );

        self::assertSame(['/test-import-mapa', '—', '/larpy'], array_map(static fn (ImportAction $a): string => $a->target(), $plan));
        self::assertSame(['create', 'skip', 'skip'], array_map(static fn (ImportAction $a): string => $a->action, $plan));
    }

    private static function source(string $path, string $title, string $text): SitePage
    {
        return new SitePage($path, 'https://sites.google.com/x/'.$path, $title, [['type' => 'html', 'html' => '<p>'.$text.'</p>']]);
    }

    private function page(string $slug): Page
    {
        $page = $this->em->getRepository(Page::class)->findOneBy(['slug' => $slug]);
        self::assertNotNull($page);

        return $page;
    }
}
