<?php

declare(strict_types=1);

require_once __DIR__ . '/../Classes/Backend/AnnouncementCsv.php';

use Schmidtwebmedia\SepaDonate\Backend\AnnouncementCsv;

$values = [" 	=1+1", "+123", "-run", "@sum", "\tplain", "＝1", '12.34',
    'Müller, "Jr."', "multi\nline"];
$stream = fopen('php://temp', 'w+b');
AnnouncementCsv::line($stream, $values);
rewind($stream);
$expected = [...array_map(static fn(string $value): string => "'" . $value, array_slice($values, 0, 6)),
    ...array_slice($values, 6)];
if (fgetcsv($stream, null, ',', '"', '') !== $expected) {
    throw new RuntimeException('Unexpected CSV escaping or formula protection.');
}
echo "CSV checks passed\n";
