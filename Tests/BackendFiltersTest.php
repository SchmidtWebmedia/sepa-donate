<?php

declare(strict_types=1);

require_once __DIR__ . '/../Classes/Backend/AnnouncementList.php';

use Schmidtwebmedia\SepaDonate\Backend\AnnouncementList;

$filters = AnnouncementList::filters([
    'search' => '  Person ',
    'site' => ['invalid'],
    'from' => '2026-02-29',
    'until' => '2028-02-29',
]);
if ($filters['search'] !== 'Person' || $filters['site'] !== '' || $filters['from'] !== ''
    || $filters['until'] !== '2028-02-29' || AnnouncementList::day('1970-01-02') !== 86400
) {
    throw new RuntimeException('Unexpected backend filters or UTC date handling.');
}
echo "Backend filters checks passed\n";
