<?php

declare(strict_types=1);

use Schmidtwebmedia\SepaDonate\Backend\AnnouncementsController;
use TYPO3\CMS\Core\Information\Typo3Version;

$labels = 'LLL:EXT:sepa_donate/Resources/Private/Language/locallang.xlf:';
return [
    'web_sepa_donate' => [
        'parent' => (new Typo3Version())->getMajorVersion() >= 14 ? 'content' : 'web',
        'access' => 'user',
        'path' => '/module/web/sepa-donate',
        'iconIdentifier' => 'sepa-donate-announcements',
        'labels' => [
            'title' => $labels . 'backend.title',
            'description' => $labels . 'backend.description',
            'shortDescription' => $labels . 'backend.description',
        ],
        'routes' => [
            '_default' => ['target' => AnnouncementsController::class . '::index', 'methods' => ['GET']],
            'export' => ['target' => AnnouncementsController::class . '::export', 'methods' => ['GET']],
            'change' => ['target' => AnnouncementsController::class . '::change', 'methods' => ['POST']],
        ],
    ],
];
