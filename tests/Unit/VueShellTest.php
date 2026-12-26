<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Inertia\VersionedInertiaFactory;
use App\Http\Inertia\ViteBuild;
use App\Latte\LacExtension;
use App\Services\FontAwesomeManager;
use Latte\Engine;
use Lsr\Core\App;
use Lsr\Inertia\Factory\InertiaFactory;
use Lsr\Inertia\Services\InertiaOptions;
use Lsr\Interfaces\TemplateParametersInterface;
use Lsr\Interfaces\ViewFactoryInterface;
use Nette\Assets\Registry;
use Nette\Assets\ViteMapper;
use Nette\Bridges\AssetsLatte\LatteExtension;
use Nette\Utils\FileSystem;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Serializer;

/**
 * The shell templates/inertia.latte of the Vue pages: the version of the build, its asset tags and the page's data.
 */
final class VueShellTest extends TestCase
{
    private const array SHELL = ['appName' => 'LAC', 'locale' => 'cs_CZ', 'theme' => 'light'];

    private string $build;
    private VersionedInertiaFactory $factory;

    protected function setUp(): void {
        parent::setUp();
        $this->build = sys_get_temp_dir() . '/lac-vite-' . bin2hex(random_bytes(6));
        $this->rebuild('app-OLD.js');

        $registry = new Registry();
        $registry->addMapper('default', new ViteMapper('/dist/vite', $this->build));
        $this->factory = $this->factory($registry);
    }

    protected function tearDown(): void {
        FileSystem::delete($this->build);
        parent::tearDown();
    }

    #[Test]
    public function the_version_and_the_asset_tags_follow_the_same_manifest_after_a_rebuild(): void {
        $before = $this->page();
        self::assertStringContainsString('/dist/vite/app-OLD.js', $before);

        $this->rebuild('app-NEW.js');
        $after = $this->page();

        self::assertNotSame(self::data($before)['version'], self::data($after)['version']);
        self::assertStringContainsString('/dist/vite/app-NEW.js', $after);
        self::assertStringNotContainsString('app-OLD.js', $after);
    }

    #[Test]
    public function the_page_and_its_texts_are_fetched_with_the_shell_not_after_the_app_ran(): void {
        $html = $this->page(['shell' => ['locale' => 'de_DE'] + self::SHELL]);

        foreach (['games-OLD.js', 'shared-OLD.js', 'texts-de-OLD.js'] as $module) {
            self::assertStringContainsString('<link rel="modulepreload" href="/dist/vite/' . $module . '">', $html);
        }
        foreach (['games.css', 'shared.css'] as $style) {
            self::assertStringContainsString('<link rel="stylesheet" href="/dist/vite/' . $style . '">', $html);
        }
        self::assertStringNotContainsString('texts-fr', $html);
        self::assertStringNotContainsString('other.js', $html);
    }

    #[Test]
    public function a_rebuild_in_progress_leaves_the_last_build_served(): void {
        $before = self::data($this->page())['version'];

        foreach ([null, '{"assets/js/app.ts":{"fi'] as $manifest) {
            FileSystem::delete($this->build . '/.vite/manifest.json');
            if ($manifest !== null) {
                FileSystem::write($this->build . '/.vite/manifest.json', $manifest);
            }
            $during = $this->page();

            self::assertSame($before, self::data($during)['version']);
            self::assertStringContainsString('/dist/vite/app-OLD.js', $during);
        }

        $this->rebuild('app-NEW.js');
        self::assertStringContainsString('/dist/vite/app-NEW.js', $this->page());
    }

    #[Test]
    public function a_name_that_opens_a_script_comment_stays_inside_the_page_data(): void {
        $name = '<!--<script>';
        $html = $this->page(['name' => $name]);

        preg_match('~type="application/json">(.*?)</script>~s', $html, $script);
        self::assertStringNotContainsString('<', $script[1] ?? '<');
        self::assertSame($name, self::data($html)['props']['name']);
    }

    private function factory(Registry $registry): VersionedInertiaFactory {
        $psr17 = new Psr17Factory();
        $engine = new Engine();
        $engine->setTempDirectory(ROOT . 'temp/latte');
        $build = new ViteBuild($registry);
        $engine->addExtension(
            new LacExtension(new Serializer(), App::getServiceByType(FontAwesomeManager::class), $build),
        );
        $engine->addExtension(new LatteExtension($registry));
        $view = new class ($engine) implements ViewFactoryInterface {
            public function __construct(private readonly Engine $engine) {
            }

            public function view(string $template, array|TemplateParametersInterface $params = []): void {
                echo $this->viewToString($template, $params);
            }

            public function viewToString(string $template, array|TemplateParametersInterface $params = []): string {
                return $this->engine->renderToString(ROOT . 'templates/' . $template . '.latte', $params);
            }

            public function setLocale(?string $locale): static {
                return $this;
            }
        };

        $options = App::getService('inertia.options');
        assert($options instanceof InertiaOptions);
        $inertia = new InertiaFactory($psr17, $psr17, $view, App::getServiceByType(Serializer::class), options: $options);

        return new VersionedInertiaFactory($inertia, $build);
    }

    private function rebuild(string $file): void {
        FileSystem::write(
            $this->build . '/.vite/manifest.json',
            json_encode([
                'assets/js/app.ts'            => ['file' => $file, 'isEntry' => true],
                'assets/css/app.css'          => ['file' => 'app.css', 'isEntry' => true],
                'assets/js/pages/Games.vue'   => ['file' => 'games-OLD.js', 'imports' => ['_shared.js'], 'css' => ['games.css']],
                'assets/js/pages/Other.vue'   => ['file' => 'other.js'],
                '_shared.js'                  => ['file' => 'shared-OLD.js', 'css' => ['shared.css']],
                'temp/texts/texts/a.de_DE.ts' => ['file' => 'texts-de-OLD.js'],
                'temp/texts/texts/a.fr_FR.ts' => ['file' => 'texts-fr.js'],
            ], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * The HTML of a first visit.
     *
     * @param array<string, mixed> $props
     */
    private function page(array $props = []): string {
        return (string) $this->factory
            ->fromRequest(new ServerRequest('GET', 'http://lac/games'))
            ->render('Games', ['shell' => self::SHELL, ...$props], '/games', 'inertia')
            ->getBody();
    }

    /**
     * @return array{version: string|null, props: array<string, mixed>}
     */
    private static function data(string $html): array {
        preg_match('~type="application/json">(.*?)</script>~s', $html, $script);
        /** @var array{version: string|null, props: array<string, mixed>} $data */
        $data = json_decode($script[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        return $data;
    }
}
