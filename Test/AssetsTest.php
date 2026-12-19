<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\Loader;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\DataProvider;

class AssetsTest extends Base
{
    private const CSS = __DIR__.'/../Assets/css/windowsill.css';
    private const JS = __DIR__.'/../Assets/js/windowsill.js';

    private static function files(string $dir, array $extensions): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../'.$dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (in_array($file->getExtension(), $extensions, true)) {
                $out[] = $file->getPathname();
            }
        }
        sort($out);
        return $out;
    }

    public function testAssetFilesAreFilled(): void
    {
        $this->assertNotSame('', trim((string) @file_get_contents(self::CSS)));
        $this->assertStringContainsString('window.KBWindowsill', (string) @file_get_contents(self::JS));
    }

    public static function assetRoutes(): array
    {
        return [
            'project page' => ['ProjectViewController', 'show', '', false],
            'dashboard widget' => ['DashboardController', 'show', '', true],
            'dashboard action casing' => ['DashboardController', 'SHOW', '', true],
            'dashboard tasks' => ['DashboardController', 'tasks', '', false],
            'plugin dashboard' => ['DashboardController', 'show', 'OtherPlugin', false],
            'weather settings' => ['WindowsillController', 'settings', 'Windowsill', true, true],
            'place search' => ['WindowsillController', 'search', 'Windowsill', true, true],
            'widget refresh' => ['WindowsillController', 'widget', 'Windowsill', true, false],
            'other plugin controller' => ['WindowsillController', 'settings', 'OtherPlugin', false],
            'other Windowsill controller' => ['OtherController', 'show', 'Windowsill', false],
        ];
    }

    /** @dataProvider assetRoutes */
    #[DataProvider('assetRoutes')]
    public function testAssetsLoadOnlyOnOwnRoutes(
        string $controller,
        string $action,
        string $plugin,
        bool $expected,
        bool $settings = false
    ): void {
        unset($this->container['request']);
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET'],
            compact('controller', 'action', 'plugin'),
            [],
            [],
            []
        );
        (new Loader($this->container))->initializePlugin('Windowsill');
        $this->container['router']->dispatch();
        $this->dispatcher->dispatch(new Event(), 'app.bootstrap');

        foreach (['css', 'js'] as $type) {
            $assets = $this->container['helper']->hook->asset($type, 'template:layout:'.$type);
            $path = 'plugins/Windowsill/Assets/'.$type.'/windowsill.'.$type;
            $this->assertSame($expected, str_contains($assets, $path), $path.' on '.$controller.'::'.$action);
        }
        // The forms script belongs to the settings pages; the dashboard never loads it.
        $this->assertSame($settings, str_contains(
            $this->container['helper']->hook->asset('js', 'template:layout:js'),
            'plugins/Windowsill/Assets/js/windowsill-settings.js'
        ), 'windowsill-settings.js on '.$controller.'::'.$action);
    }

    public function testTheSettingsScriptIsAFileThatDeclaresItsEntryPoints(): void
    {
        $this->assertStringContainsString('window.KBWindowsillSettings', (string) @file_get_contents(__DIR__.'/../Assets/js/windowsill-settings.js'));
    }

    public function testTheSearchFormCarriesTheWordsTheScriptShowsForAnUnsearchableText(): void
    {
        $search = file_get_contents(__DIR__.'/../Template/settings/search.php');
        $this->assertStringContainsString("data-windowsill-invalid=\"<?= \$this->text->e(t('Enter 2 to 100 characters.')) ?>\"", $search);
    }

    public function testTemplatesHaveNoScriptOrInlineHandlers(): void
    {
        $templates = self::files('Template', ['php']);
        $this->assertNotEmpty($templates);
        foreach ($templates as $path) {
            $src = file_get_contents($path);
            $this->assertStringNotContainsStringIgnoringCase('<script', $src, $path);
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $src, $path);
        }
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        (new Loader($this->container))->initializePlugin('Windowsill');
        foreach ([
            ['WindowsillController', 'settings', 'Windowsill', ['settings']],
            ['WindowsillController', 'search', 'Windowsill', ['settings']],
            ['WindowsillController', 'widget', 'Windowsill', []],
            ['WindowsillController', 'units', 'Windowsill', []],
            ['DashboardController', 'show', '', []],
            ['OtherController', 'settings', 'Windowsill', []],
            ['WindowsillController', 'settings', 'OtherPlugin', []],
        ] as [$controller, $action, $plugin, $expected]) {
            unset($this->container['request']);
            $this->container['request'] = new Request(
                $this->container, ['REQUEST_METHOD' => 'GET'], compact('controller', 'action', 'plugin'), [], [], []
            );
            $router = $this->container['router'];
            $router->dispatch();
            $requested = [];
            $this->container['hook']->merge('kit:modules', $requested, [
                $router->getController(), $router->getPlugin() ?: null,
            ]);
            $this->assertSame($expected, $requested, $controller.'::'.$action.' ('.$plugin.')');
        }
    }

    public function testOnlyExternalUrlIsTheAttributionLink(): void
    {
        $files = array_merge(self::files('Template', ['php']), self::files('Assets', ['css', 'js']));
        $this->assertGreaterThanOrEqual(3, count($files));
        foreach ($files as $path) {
            $src = file_get_contents($path);
            $all = preg_match_all('#https?://#i', $src);
            $allowed = preg_match_all('#href="https://open-meteo\.com/"#', $src);
            $this->assertSame($allowed, $all, $path);
        }
    }

    public function testCssIsSelfContainedAndResponsive(): void
    {
        $css = file_get_contents(self::CSS);
        $this->assertStringNotContainsString('@import', $css);
        $this->assertDoesNotMatchRegularExpression('/url\(\s*[\'"]?\s*(https?:)?\/\//i', $css);
        $this->assertMatchesRegularExpression('/var\(--color-[a-z-]+,\s*[^)]+\)/', $css);
        $this->assertStringContainsString('prefers-reduced-motion', $css);
        $this->assertStringContainsString('flex-wrap: wrap', $css);
    }

    public function testJsStaysSameOriginAndNeverParsesIntoTheLivePage(): void
    {
        $js = file_get_contents(self::JS);
        $this->assertStringContainsString("'same-origin'", $js);
        $this->assertStringContainsString('location.origin', $js);
        $this->assertStringContainsString("createElement('template')", $js);
        // The only innerHTML assignment is into the detached <template> used to parse the fragment.
        $this->assertSame(1, preg_match_all('/innerHTML\s*=/', $js));
        $this->assertMatchesRegularExpression('/tpl\.innerHTML\s*=/', $js);
        $this->assertDoesNotMatchRegularExpression('/\b(eval|document\.write|insertAdjacentHTML|outerHTML)\b/', $js);
    }

    // Found in the live check: the 24-hour strip stretched the dashboard column (628 px of page scroll at 1280),
    // and the hours' screen-reader text, positioned against an ancestor outside the strip, widened the page.
    public function testTheHourlyStripCannotWidenThePage(): void
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/windowsill.css');

        $this->assertMatchesRegularExpression('/\n\.windowsill \{[^}]*\bcontain: inline-size;/', $css);
        $this->assertMatchesRegularExpression('/\n\.windowsill-hours \{[^}]*\boverflow-x: auto;/', $css);
        $this->assertMatchesRegularExpression('/\n\.windowsill-hour \{[^}]*\bposition: relative;/', $css);
    }

    // Found in the live check without Harbor: core styles every <header> (padding, border, white background), which
    // put the place name, white text, on a white box over the art.
    public function testTheCardHeaderUndoesCoresHeaderBox(): void
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/windowsill.css');
        $this->assertSame(1, preg_match('/\n\.windowsill-header \{([^}]*)\}/', $css, $m));

        foreach (['padding: 0;', 'margin: 0;', 'border: 0;', 'background: none;'] as $rule) {
            $this->assertStringContainsString($rule, $m[1]);
        }
    }

    // Found in the live check without Harbor: core's dark theme sets --color-lighter to #efefef (a text colour), so
    // tiles and row lines that fell back to it turned near-white under pale text. Fallbacks tint currentColor instead.
    public function testFallbacksNeverUseCoresLighterColour(): void
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/windowsill.css');

        $this->assertStringNotContainsString('--color-lighter', $css);
    }

    public function testEveryAnimationStopsForReducedMotion(): void
    {
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents(self::CSS));
        $this->assertSame(1, preg_match('~@media \(prefers-reduced-motion: reduce\)\s*\{((?:[^{}]*\{[^{}]*\})*)\s*\}~', $css, $reduced));
        $rest = str_replace($reduced[0], '', $css);

        foreach (['windowsill-pulse', 'windowsill-fade', 'windowsill-spin'] as $name) {
            $this->assertStringContainsString('@keyframes '.$name, $rest);
        }
        $this->assertGreaterThanOrEqual(3, preg_match_all('~([^{}]+)\{[^{}]*\banimation:\s*windowsill-[a-z]+~', $rest, $animated));
        foreach ($animated[1] as $selector) {
            $selector = trim($selector);
            $this->assertMatchesRegularExpression(
                '~'.preg_quote($selector, '~').'[^{}]*\{[^{}]*animation: none~',
                $reduced[1],
                $selector.' keeps moving under reduced motion'
            );
        }
        $this->assertDoesNotMatchRegularExpression('~transition:\s*+(?!none)~', $reduced[1]);
    }

    public function testKeyboardFocusShowsOnTheHoursAndTheArtChoice(): void
    {
        $css = file_get_contents(self::CSS);
        $this->assertMatchesRegularExpression('~\.windowsill-hours:focus-visible\s*\{[^}]*outline:~', $css);
        $this->assertMatchesRegularExpression('~\.windowsill-art-choice:has\(input:focus-visible\)\s*\{[^}]*outline:~', $css);
        $this->assertMatchesRegularExpression('~\.windowsill-art-choice:has\(input:checked\)\s*\{[^}]*border-color:~', $css);
    }

    // The settings kit styles the page when Harbor is there. Our rules for its slots carry no weight of their
    // own, so the kit always wins; only Windowsill's own classes are styled at full weight.
    public function testRulesForKitSlotsNeverOutrankTheKit(): void
    {
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents(self::CSS));
        preg_match_all('~(?:^|\})\s*([^{}@]+)\{~', $css, $rules);
        $slotRules = 0;
        foreach ($rules[1] as $selectors) {
            foreach (explode(',', $selectors) as $selector) {
                $selector = trim($selector);
                if (!str_contains($selector, 'data-slot=') && !str_contains($selector, 'data-part=')) {
                    continue;
                }
                $slotRules++;
                $this->assertStringStartsWith(':where(.windowsill-settings', $selector);
                $outside = preg_replace('~:where\((?:[^()]++|\((?:[^()]++)*\))*\)~', '', $selector);
                $this->assertDoesNotMatchRegularExpression('~[.\[#:]~', $outside, $selector.' has weight outside :where()');
            }
        }
        $this->assertGreaterThan(0, $slotRules);
        $this->assertStringContainsString('class="windowsill-settings"', file_get_contents(__DIR__.'/../Template/settings/show.php'));
    }
}
