<?php

declare(strict_types=1);

namespace App\Command;

use App\Import\GoogleSites\GoogleSitesCrawler;
use App\Import\GoogleSites\GoogleSitesImporter;
use App\Import\GoogleSites\ImportAction;
use App\Import\GoogleSites\SitePage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:import:google-sites', description: 'Copies the text of a Google Sites website into pages and LARP descriptions (preview unless --apply)')]
final class ImportGoogleSitesCommand extends Command
{
    public const DEFAULT_URL = 'https://sites.google.com/lastajemnic.org/lastajemnic';

    public function __construct(
        private readonly GoogleSitesCrawler $crawler,
        private readonly GoogleSitesImporter $importer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('url', InputArgument::OPTIONAL, 'Address of the Google Site', self::DEFAULT_URL)
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the changes (without it, only shows what would happen)')
            ->addOption('map', 'm', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Where a Google page goes: "path=page:slug", "path=larp:slug" or "path=skip" (path as listed in the preview)')
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Publish the pages it creates (they are created as drafts by default)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Also fill pages that have their own blocks (adds below them) and replace LARP descriptions')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of pages to download', '100')
            ->setHelp(<<<'HELP'
                Downloads every page of the Google Site and shows where its text would go:

                  <info>php bin/console app:import:google-sites</info>

                A page whose address ends like a LARP's (…/nasze-larpy/vault-47 → LARP "vault-47")
                fills that LARP's description; any other page becomes a page with the same
                address ending (…/kontakt → /kontakt). Nothing written here by hand is overwritten
                unless --force is given. Images are not copied (the preview lists them with -v).

                Change a destination or leave a page out:

                  <info>php bin/console app:import:google-sites -m "strona-główna/stowarzyszenie=page:czlonkowie-stowarzyszenia" -m "kontakt=skip"</info>

                Then write it:

                  <info>php bin/console app:import:google-sites --apply</info>

                Running it again replaces what an earlier run imported.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $map = [];
        foreach ((array) $input->getOption('map') as $entry) {
            $at = strrpos((string) $entry, '=');
            if (false === $at) {
                $io->error(\sprintf('--map "%s": expected path=page:slug, path=larp:slug or path=skip.', $entry));

                return Command::INVALID;
            }
            $path = trim(rawurldecode(substr((string) $entry, 0, $at)), '/');
            $target = substr((string) $entry, $at + 1);
            if ('skip' !== $target) {
                try {
                    GoogleSitesImporter::parseTarget($target);
                } catch (\InvalidArgumentException $e) {
                    $io->error($e->getMessage());

                    return Command::INVALID;
                }
            }
            $map[$path] = $target;
        }

        $url = (string) $input->getArgument('url');
        $io->text(\sprintf('Downloading <info>%s</info>…', $url));
        try {
            $sources = $this->crawler->crawl($url, max(1, (int) $input->getOption('limit')), static function (string $fetched) use ($io): void {
                $io->writeln('  '.rawurldecode($fetched), OutputInterface::VERBOSITY_VERBOSE);
            });
        } catch (\Throwable $e) {
            $io->error('Could not download the site: '.$e->getMessage());

            return Command::FAILURE;
        }
        if ([] === $sources) {
            $io->error('No pages found.');

            return Command::FAILURE;
        }

        $actions = $this->importer->plan($sources, $map, (bool) $input->getOption('force'));
        $unknown = array_diff(array_keys($map), array_map(static fn (SitePage $s): string => $s->path, $sources));
        foreach ($unknown as $path) {
            $io->warning(\sprintf('--map: no page "%s" on the Google Site.', $path));
        }

        $rows = [];
        foreach ($actions as $action) {
            $source = $action->source;
            $rows[] = [
                '' === $source->path ? '(front page)' : $source->path,
                $action->target(),
                $action->writes() ? '<info>'.self::label($action).'</info>' : '<comment>skip</comment>: '.$action->reason,
                $action->writes() ? ('larp' === $action->targetType ? 'description' : \count(GoogleSitesImporter::blocks($source)).' blocks') : '',
                \count($source->imageUrls()) ?: '',
            ];
        }
        $io->table(['Google page', 'Goes to', 'Action', 'Content', 'Images (not copied)'], $rows);

        if ($output->isVerbose()) {
            foreach ($actions as $action) {
                if (!$action->writes()) {
                    continue;
                }
                $io->section($action->source->title.' → '.$action->target());
                $io->writeln(htmlspecialchars_decode(strip_tags(
                    'larp' === $action->targetType
                        ? str_replace('</p>', "</p>\n", GoogleSitesImporter::descriptionHtml($action->source))
                        : implode("\n\n", array_map(static fn (array $b): string => ('' !== $b['settings']['title'] ? '## '.$b['settings']['title']."\n" : '').($b['settings']['content'] ?? '▶ '.$b['settings']['url']), GoogleSitesImporter::blocks($action->source))),
                    '<br><br/>',
                )));
                foreach ($action->source->imageUrls() as $image) {
                    $io->writeln('  image: '.$image);
                }
            }
        }

        $writes = array_values(array_filter($actions, static fn (ImportAction $a): bool => $a->writes()));
        if ([] === $writes) {
            $io->success('Nothing to import.');

            return Command::SUCCESS;
        }
        if (!$input->getOption('apply')) {
            $io->note('This was a preview: nothing has been saved. Add --apply to import (-v shows the text).');

            return Command::SUCCESS;
        }

        $this->importer->apply($writes, (bool) $input->getOption('publish'));
        $io->success(\sprintf('Imported %d page(s).%s', \count($writes), $input->getOption('publish') ? '' : ' New pages are drafts: publish them in the admin panel.'));

        return Command::SUCCESS;
    }

    private static function label(ImportAction $action): string
    {
        return match ($action->action) {
            ImportAction::CREATE => 'create page',
            ImportAction::SET => 'larp' === $action->targetType ? 'fill description' : 'fill empty page',
            ImportAction::REPLACE => 'replace earlier import',
            ImportAction::APPEND => 'add below own blocks',
            default => $action->action,
        };
    }
}
