<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Service;

use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class FormMessages
{
    private const KEYS = [
        'site_missing', 'method_invalid', 'origin_invalid', 'request_invalid', 'token_invalid', 'rate_limited',
        'amount_invalid', 'invalid_configuration', 'address_invalid', 'email_invalid', 'email_required',
        'processing_failed', 'operation_conflict', 'generic', 'copy_failed', 'prepared', 'template_invalid',
    ];

    public function __construct(
        private readonly LanguageServiceFactory $languages,
        private readonly AssetCollector $assets,
    ) {}

    public function register(?SiteLanguage $language): void
    {
        $translator = $language === null ? $this->languages->create('en') : $this->languages->createFromSiteLanguage($language);
        $prefix = 'LLL:EXT:sepa_donate/Resources/Private/Language/locallang.xlf:form.message.';
        $messages = [];
        foreach (self::KEYS as $key) {
            $messages[$key] = $translator->sL($prefix . $key);
        }

        $this->assets->addInlineJavaScript(
            'sepa-donate-messages',
            json_encode($messages, JSON_THROW_ON_ERROR | JSON_HEX_TAG),
            ['id' => 'sepa-donate-messages', 'type' => 'application/json'],
        );
    }
}
