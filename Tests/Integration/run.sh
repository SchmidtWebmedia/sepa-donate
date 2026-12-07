#!/usr/bin/env bash
# Run in an environment with PHP, SQLite and a local TYPO3 Composer dependency tree.
set -euo pipefail

source_project=$(cd "${1:?Specify the path to a local TYPO3 Composer project}" && pwd)
repo=$(cd "$(dirname "$0")/../.." && pwd)
php_bin=${PHP_BIN:-php}
scratch=$(mktemp -d)
trap 'rm -rf "$scratch"' EXIT

cp -a "$source_project/vendor" "$source_project/composer.json" "$scratch/"
cd "$scratch"
mkdir -p config/system config/sites/annual config/sites/other public var vendor/test
if [ -L vendor/test/sitepackage ]; then
    rm vendor/test/sitepackage
    mkdir vendor/test/sitepackage
fi
if [ -L vendor/schmidtwebmedia/sepa-donate ]; then
    rm vendor/schmidtwebmedia/sepa-donate
elif [ -d vendor/schmidtwebmedia/sepa-donate ]; then
    mv vendor/schmidtwebmedia/sepa-donate "$scratch/previous-extension"
fi
ln -s "$repo" vendor/schmidtwebmedia/sepa-donate
cp "$repo/Tests/Integration/RecordingTransport.php" config/system/
cat > config/system/additional.php <<'PHP'
<?php
require_once __DIR__ . '/RecordingTransport.php';
PHP
cat > config/system/settings.php <<'PHP'
<?php
return [
    'SYS' => [
        'encryptionKey' => 'sepa-donate-integration-test-only',
    ],
    'DB' => ['Connections' => ['Default' => [
        'driver' => 'pdo_sqlite',
        'path' => __DIR__ . '/../../var/test.sqlite',
    ]]],
    'MAIL' => [
        'transport' => 'RecordingTransport',
        'defaultMailFromAddress' => 'test@example.org',
    ],
];
PHP

cat > config/sites/annual/config.yaml <<'YAML'
rootPageId: 1
base: 'https://example.org/support/'
dependencies:
  - schmidtwebmedia/sepa-donate
languages:
  - languageId: 0
    title: English
    enabled: true
    base: /
    locale: en_US.UTF-8
  - languageId: 1
    title: Deutsch
    enabled: true
    base: /de/
    locale: de_DE.UTF-8
  - languageId: 2
    title: Français
    enabled: true
    base: /fr/
    locale: fr_FR.UTF-8
settings:
  sepaDonate:
    iban: DE89370400440532013000
    recipient: 'Example & <Association>'
    form:
      emailMode: optional
    storage:
      enabled: true
      pid: 2
      retentionDays: 1
    mail:
      to: test-operator@example.org
      donorEnabled: true
YAML
cat > config/sites/other/config.yaml <<'YAML'
rootPageId: 3
base: 'https://other.example.org/'
dependencies:
  - schmidtwebmedia/sepa-donate
languages:
  - languageId: 0
    title: English
    enabled: true
    base: /
    locale: en_US.UTF-8
YAML

# Optionally use a downloaded TYPO3 language pack for localization assertions.
if [ -n "${SEPA_TEST_LANGUAGE_PACK:-}" ]; then
    mkdir -p var/labels/de
    unzip -q "$SEPA_TEST_LANGUAGE_PACK" -d var/labels/de
fi

export TYPO3_CONTEXT=Development TYPO3_PATH_ROOT="$scratch/public" TYPO3_PATH_APP="$scratch"
"$php_bin" vendor/bin/typo3 database:updateschema '*.add'
"$php_bin" vendor/bin/typo3 sepa-donate:cleanup --site other --dry-run
"$php_bin" "$repo/Tests/Integration/Workflow.php"
