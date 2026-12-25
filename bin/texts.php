<?php

/**
 * The texts of the Vue pages (`lsr/text-catalog`): NEON source in texts/catalog (Czech), translations in
 * texts/languages/<locale>/LC_MESSAGES/vue.po. The application does not boot, so the build needs no database.
 *
 *     php bin/texts.php compile                 what `vite build` runs: fails unless all languages are complete
 *     php bin/texts.php import <context>...     for a page moved from Latte: fills the missing translations from the
 *                                               gettext files of languages/ (same Czech text; the given msgctxt
 *                                               first) and lists what is left to translate
 */

declare(strict_types=1);

use Gettext\Generator\PoGenerator;
use Gettext\Loader\PoLoader;
use Gettext\Translation;
use Gettext\Translations;
use Lsr\TextCatalog\CatalogConfig;
use Lsr\TextCatalog\TextCatalogCompiler;
use Lsr\TextCatalog\TextCatalogLoader;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
// The locales of the application (config/di/extensions/lsr.neon); Czech is the source.
$config = new CatalogConfig(
    sourceDirectory: $root . '/texts/catalog',
    cacheFile: $root . '/temp/texts/catalog.php',
    languageDirectory: $root . '/texts/languages',
    sourceRoot: $root,
    domain: 'vue',
    locales: ['cs_CZ', 'sk_SK', 'en_US', 'de_DE', 'fr_FR', 'es_ES', 'uk_UA'],
    sourceLocale: 'cs_CZ',
    frontendDirectory: $root . '/temp/texts',
);
$loader = new TextCatalogLoader($config->sourceDirectory);

$command = $argv[1] ?? '';
if ($command === 'compile') {
    new TextCatalogCompiler($loader, $config)->compile();
    exit(0);
}
if ($command !== 'import') {
    fwrite(STDERR, "Usage: php bin/texts.php compile | import <context>...\n");
    exit(1);
}

$preferred = array_slice($argv, 2);
$definition = $loader->load();
$pluralSources = [];
foreach ($definition->plurals as $context => $keys) {
    $pluralSources[$context] = [$definition->text($keys['one']), $definition->text($keys['plural']), $keys];
}
$pluralKeys = array_merge([], ...array_values(array_map(static fn (array $p): array => array_values($p[2]), $pluralSources)));

foreach ($config->locales as $locale) {
    if ($locale === $config->sourceLocale) {
        continue;
    }
    // The gettext translations of the Latte pages, by msgid; a preferred context wins.
    $old = [];
    foreach (glob($root . '/languages/' . $locale . '/LC_MESSAGES/*.po') ?: [] as $file) {
        foreach (new PoLoader()->loadFile($file) as $translation) {
            if ( ! $translation->isTranslated() || $translation->getFlags()->has('fuzzy')) {
                continue;
            }
            $rank = array_search($translation->getContext(), $preferred, true);
            $rank = $rank === false ? count($preferred) : $rank;
            $id = $translation->getOriginal();
            if ( ! isset($old[$id]) || $rank < $old[$id][0]) {
                $old[$id] = [$rank, $translation];
            }
        }
    }

    $path = $root . '/texts/languages/' . $locale . '/LC_MESSAGES/' . $config->domain . '.po';
    $translations = is_file($path) ? new PoLoader()->loadFile($path) : Translations::create($config->domain, $locale);
    $translations->setDomain($config->domain);
    $missing = [];
    foreach ($definition->texts as $key => $source) {
        if (in_array($key, $pluralKeys, true) || $translations->find($key, $source)?->isTranslated()) {
            continue;
        }
        $from = $old[$source][1] ?? null;
        if ($from === null) {
            $missing[] = $key;
            continue;
        }
        $entry = Translation::create($key, $source)->translate((string) $from->getTranslation());
        $translations->addOrMerge($entry);
    }
    foreach ($pluralSources as $context => [$one, $plural]) {
        if ($translations->find($context, $one)?->isTranslated()) {
            continue;
        }
        $from = $old[$one][1] ?? null;
        if ($from === null || $from->getPlural() !== $plural) {
            $missing[] = $context . ' (plural)';
            continue;
        }
        $translations->addOrMerge(
            Translation::create($context, $one)
                ->setPlural($plural)
                ->translate((string) $from->getTranslation())
                ->translatePlural(...$from->getPluralTranslations()),
        );
    }
    if ( ! is_dir(dirname($path))) {
        mkdir(dirname($path), 0o777, true);
    }
    new PoGenerator()->generateFile($translations, $path);
    echo $locale . ': ' . ($missing === [] ? 'complete' : 'missing ' . implode(', ', $missing)) . "\n";
}
