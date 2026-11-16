<?php

declare(strict_types=1);

$labels = 'LLL:EXT:sepa_donate/Resources/Private/Language/locallang.xlf:';
return [
    'ctrl' => [
        'title' => $labels . 'backend.title',
        'label' => 'purpose',
        'crdate' => 'crdate',
        'tstamp' => 'tstamp',
        'delete' => 'deleted',
        'hideTable' => true,
        'iconfile' => 'EXT:sepa_donate/Resources/Public/Icons/Extension.svg',
    ],
    // Records are created by the frontend and edited through the announcement module.
    'types' => ['0' => ['showitem' => 'purpose']],
    'columns' => [
        'purpose' => [
            'label' => $labels . 'backend.field.purpose',
            'config' => ['type' => 'none'],
        ],
    ],
];
