<?php

declare(strict_types=1);

namespace TAW\CLI;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TAW\Core\Studio\Pages;

/**
 * Pages that TAW Studio wrote a template for, and the site doesn't have yet. The admin's notice does the same.
 *
 *   taw studio:pages             # which are missing
 *   taw studio:pages --create    # create and publish them
 */
final class StudioPagesCommand extends Command
{
    public function __construct(private readonly string $themeDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('studio:pages')
            ->setDescription('List the pages a TAW Studio theme has a design for but the site lacks, or create them')
            ->addOption('create', null, InputOption::VALUE_NONE, 'Create and publish the missing pages')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the result as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $wpLoad = WpLoader::locate($this->themeDir);
        if ($wpLoad === null) {
            $io->error('Could not locate wp-load.php by walking up from the theme directory.');

            return Command::FAILURE;
        }
        if (!defined('WP_USE_THEMES')) {
            define('WP_USE_THEMES', false);
        }
        WpLoader::autoConfigureLocalSocket($this->themeDir);
        require_once $wpLoad;

        $missing = Pages::missing();
        $failed = $input->getOption('create') ? Pages::create() : [];
        $created = $input->getOption('create') ? array_diff_key($missing, $failed) : [];

        if ($input->getOption('json')) {
            $output->writeln((string) json_encode([
                'missing' => (object) array_diff_key($missing, $created),
                'created' => (object) $created,
                'failed' => (object) $failed,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $failed === [] ? Command::SUCCESS : Command::FAILURE;
        }
        foreach ($missing as $slug => $title) {
            $state = isset($failed[$slug]) ? 'failed   ' : (isset($created[$slug]) ? 'created  ' : 'missing  ');
            $io->writeln($state . "/{$slug}/  {$title}" . (isset($failed[$slug]) ? "\n           {$failed[$slug]}" : ''));
        }
        if ($missing === []) {
            $io->writeln('No page is missing.');
        } elseif (!$input->getOption('create')) {
            $io->writeln('Create and publish them with: taw studio:pages --create');
        }

        return $failed === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
