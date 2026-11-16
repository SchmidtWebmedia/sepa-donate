<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Command;

use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementCleanup;
use Schmidtwebmedia\SepaDonate\Service\SepaConfigurationProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;

final class CleanupCommand extends Command
{
    public function __construct(
        private readonly SiteFinder $sites,
        private readonly SepaConfigurationProvider $configuration,
        private readonly AnnouncementCleanup $cleanup,
        private readonly LanguageServiceFactory $languages,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $language = $this->language();
        $this->setDescription($this->label($language, 'description'))
            ->addOption('site', null, InputOption::VALUE_REQUIRED, $this->label($language, 'option.site'))
            ->addOption('dry-run', null, InputOption::VALUE_NONE, $this->label($language, 'option.dryRun'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $language = $this->language();
        $sites = $this->sites->getAllSites();
        $filter = $input->getOption('site');
        if (is_string($filter)) {
            if (!isset($sites[$filter])) {
                $output->writeln($this->label($language, 'siteUnknown'), OutputInterface::OUTPUT_RAW);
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
                    $this->label($language, $dryRun ? 'preview' : 'removed'),
                    $identifier,
                    $count,
                ), OutputInterface::OUTPUT_RAW);
            } catch (\Exception) {
                $failed = true;
                $output->writeln(sprintf($this->label($language, 'failed'), $identifier),
                    OutputInterface::OUTPUT_RAW);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function language(): LanguageService
    {
        return $this->languages->createFromUserPreferences($GLOBALS['BE_USER'] ?? null);
    }

    private function label(LanguageService $language, string $key): string
    {
        return $language->sL('LLL:EXT:sepa_donate/Resources/Private/Language/locallang.xlf:cleanup.' . $key);
    }
}
