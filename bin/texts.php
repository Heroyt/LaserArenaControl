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

// Translated in every form its catalog's Plural-Forms asks for, and not marked for review.
$complete = static fn (Translation $translation, int $forms): bool => $translation->isTranslated()
    && ! $translation->getFlags()->has('fuzzy')
    && ($translation->getPlural() === null || ! in_array('', $translation->getPluralTranslations($forms - 1), true));
// The compiler allows one entry per msgctxt: the new one takes its place, also when the source text has changed.
$replace = static function (Translations $catalog, Translation $entry): void {
    foreach ($catalog as $other) {
        if ($other->getContext() === $entry->getContext()) {
            $catalog->remove($other);
        }
    }
    $catalog->add($entry);
};

foreach ($config->locales as $locale) {
    if ($locale === $config->sourceLocale) {
        continue;
    }
    // The gettext translations of the Latte pages, by msgid; a preferred context wins.
    $old = [];
    foreach (glob($root . '/languages/' . $locale . '/LC_MESSAGES/*.po') ?: [] as $file) {
        $catalog = new PoLoader()->loadFile($file);
        $forms = $catalog->getHeaders()->getPluralForm()[0] ?? 2;
        foreach ($catalog as $translation) {
            if ( ! $complete($translation, $forms)) {
                continue;
            }
            $rank = array_search($translation->getContext(), $preferred, true);
            $rank = $rank === false ? count($preferred) : $rank;
            $id = $translation->getOriginal();
            if ( ! isset($old[$id]) || $rank < $old[$id][0]) {
                $old[$id] = [$rank, $translation, $forms];
            }
        }
    }

    $path = $root . '/texts/languages/' . $locale . '/LC_MESSAGES/' . $config->domain . '.po';
    $translations = is_file($path) ? new PoLoader()->loadFile($path) : Translations::create($config->domain, $locale);
    $translations->setDomain($config->domain);
    $forms = $translations->getHeaders()->getPluralForm()[0] ?? 2;
    $current = [];
    foreach ($translations as $entry) {
        if ( ! $entry->isDisabled()) {
            $current[(string) $entry->getContext()] = $entry;
        }
    }
    $missing = [];
    foreach ($definition->texts as $key => $source) {
        $entry = $current[$key] ?? null;
        if (in_array($key, $pluralKeys, true) || ($entry?->getOriginal() === $source && $complete($entry, $forms))) {
            continue;
        }
        $from = $old[$source][1] ?? null;
        if ($from === null) {
            $missing[] = $key;
            continue;
        }
        $replace($translations, Translation::create($key, $source)->translate((string) $from->getTranslation()));
    }
    foreach ($pluralSources as $context => [$one, $plural]) {
        $entry = $current[$context] ?? null;
        if ($entry?->getOriginal() === $one && $entry->getPlural() === $plural && $complete($entry, $forms)) {
            continue;
        }
        [, $from, $fromForms] = $old[$one] ?? [null, null, null];
        // With another number of forms they do not correspond one to one: left to translate by hand.
        if ($from === null || $from->getPlural() !== $plural || $fromForms !== $forms) {
            $missing[] = $context . ' (plural)';
            continue;
        }
        $replace(
            $translations,
            Translation::create($context, $one)
                ->setPlural($plural)
                ->translate((string) $from->getTranslation())
                ->translatePlural(...$from->getPluralTranslations($forms - 1)),
        );
    }
    if ( ! is_dir(dirname($path))) {
        mkdir(dirname($path), 0o777, true);
    }
    new PoGenerator()->generateFile($translations, $path);
    echo $locale . ': ' . ($missing === [] ? 'complete' : 'missing ' . implode(', ', $missing)) . "\n";
}
