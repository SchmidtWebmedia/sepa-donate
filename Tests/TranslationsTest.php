<?php

declare(strict_types=1);

function units(string $file): array
{
    $xml = simplexml_load_file(__DIR__ . '/../Resources/Private/Language/' . $file);
    $units = [];
    foreach ($xml->file->body->{'trans-unit'} as $unit) {
        $id = (string)$unit['id'];
        if (isset($units[$id])) {
            throw new RuntimeException('Duplicate translation key: ' . $id);
        }
        $units[$id] = [(string)$unit->source, (string)$unit->target];
    }
    return $units;
}

$english = units('locallang.xlf');
$german = units('de.locallang.xlf');
if (array_keys($english) !== array_keys($german)) {
    throw new RuntimeException('Translation keys differ between English and German.');
}
foreach ($english as $id => [$source]) {
    if ($source === '' || $source !== $german[$id][0] || $german[$id][1] === '') {
        throw new RuntimeException('Incomplete English or German text: ' . $id);
    }
    preg_match_all('/%(?:\d+\$)?[ds]/', $source, $sourceVariables);
    preg_match_all('/%(?:\d+\$)?[ds]/', $german[$id][1], $targetVariables);
    if ($sourceVariables[0] !== $targetVariables[0]) {
        throw new RuntimeException('Translation placeholders differ: ' . $id);
    }
}
echo "English and German translation catalogs match\n";
