<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Controller;

use Psr\Http\Message\ResponseInterface;
use Schmidtwebmedia\SepaDonate\Service\DonationForm;
use Schmidtwebmedia\SepaDonate\Service\EndpointPath;
use Schmidtwebmedia\SepaDonate\Service\FormMessages;
use Schmidtwebmedia\SepaDonate\Service\FormTokenService;
use Schmidtwebmedia\SepaDonate\Service\SepaConfigurationProvider;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;

class DonationController extends ActionController
{
    public function __construct(
        private readonly FormTokenService $formTokenService,
        private readonly SepaConfigurationProvider $configurationProvider,
        private readonly FormMessages $messages,
    ) {}

    public function formAction(): ResponseInterface
    {
        $site = $this->request->getAttribute('site');
        $language = $this->request->getAttribute('language');
        $configuration = [];
        try {
            if ($site instanceof Site) {
                $configuration = $this->configurationProvider->forSite($site);
            }
        } catch (\DomainException) {
            // Keep other page content available when site settings are invalid.
        }
        $available = ($configuration['iban'] ?? '') !== '' && ($configuration['recipient'] ?? '') !== '';
        $this->messages->register($language instanceof SiteLanguage ? $language : null);

        $this->view->assignMultiple([
            'formUnavailable' => !$available,
            'emailMode' => $configuration['emailMode'] ?? 'receipt',
            'receiptEnabled' => $configuration['receiptEnabled'] ?? true,
            'privacyLink' => DonationForm::privacyLink($configuration['privacyLink'] ?? ''),
            'amounts' => $configuration['buttonBarAmounts'] ?? [],
            'donationSettings' => [
                'iban' => $configuration['iban'] ?? '',
                'recipient' => $configuration['recipient'] ?? '',
            ],
            'endpointPath' => $site instanceof Site
                ? EndpointPath::forSite($site, $language)
                : EndpointPath::SUFFIX,
            'formToken' => $available && $site instanceof Site ? $this->formTokenService->generate($site) : '',
        ]);

        return $this->htmlResponse();
    }
}
