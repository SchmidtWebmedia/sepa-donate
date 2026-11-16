<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Command;

use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementCleanup;
use Schmidtwebmedia\SepaDonate\Service\SepaConfigurationProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Site\SiteFinder;

final class CleanupCommand extends Command
{
    public function __construct(
        private readonly SiteFinder $sites,
        private readonly SepaConfigurationProvider $configuration,
        private readonly AnnouncementCleanup $cleanup,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Remove expired unconfirmed donation announcements')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Limit cleanup to this site identifier')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count matches without deleting them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $sites = $this->sites->getAllSites();
        $filter = $input->getOption('site');
        if (is_string($filter)) {
            if (!isset($sites[$filter])) {
                $output->writeln('<error>Unknown TYPO3 site.</error>');
                return self::INVALID;
            }
            $sites = [$filter => $sites[$filter]];
        }

        $dryRun = (bool)$input->getOption('dry-run');
        $failed = false;
        foreach ($sites as $site) {
            $identifier = $site->getIdentifier();
            try {
                $settings = $this->configuration->forSite($site);
                $count = $this->cleanup->run($site, $settings['storagePid'], $settings['retentionDays'], $dryRun);
                $output->writeln(sprintf(
                    $dryRun ? '%s: %d eligible announcement(s).' : '%s: %d announcement(s) removed.',
                    $identifier,
                    $count,
                ), OutputInterface::OUTPUT_RAW);
            } catch (\Exception) {
                $failed = true;
                $output->writeln(sprintf('%s: cleanup failed. Check the site settings and database.', $identifier),
                    OutputInterface::OUTPUT_RAW);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
