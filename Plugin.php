<?php
namespace Kanboard\Plugin\Windowsill;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Windowsill\Api\WeatherProcedure;
use Kanboard\Plugin\Windowsill\Helper\WindowsillHelper;
use Kanboard\Plugin\Windowsill\Model\Budget;
use Kanboard\Plugin\Windowsill\Model\ForecastCache;
use Kanboard\Plugin\Windowsill\Model\HttpsFetcher;
use Kanboard\Plugin\Windowsill\Model\LocationStore;
use Kanboard\Plugin\Windowsill\Model\OpenMeteoClient;
use Kanboard\Plugin\Windowsill\Model\Throttle;
use Kanboard\Plugin\Windowsill\Model\WeatherService;

class Plugin extends Base
{
    public function initialize(): void
    {
        // Our own transport, not core's Client: no redirects, four fixed hosts, bounded time and size.
        $this->container['windowsillHttp'] = function ($c) {
            return new HttpsFetcher($c, HttpsFetcher::fixtureUrlFromEnvironment());
        };
        $this->container['windowsillClient'] = function ($c) {
            return new OpenMeteoClient($c);
        };
        $this->container['windowsillLocation'] = function ($c) {
            return new LocationStore($c);
        };
        $this->container['windowsillCache'] = function ($c) {
            return new ForecastCache($c);
        };
        $this->container['windowsillService'] = function ($c) {
            return new WeatherService($c);
        };
        $this->container['windowsillThrottle'] = function ($c) {
            return new Throttle($c);
        };
        $this->container['windowsillBudget'] = function ($c) {
            return new Budget($c);
        };

        $this->helper->register('windowsill', WindowsillHelper::class);

        // JSON-RPC for agents: named callbacks, so nothing else on the class is callable. Kanboard always has
        // its JSON-RPC server; only a bare test container lacks one.
        if (isset($this->container['api'])) {
            $procedure = new WeatherProcedure($this->container);
            $this->container['api']->getProcedureHandler()->withCallback('getMyWeather', $procedure->getMyWeather(...));
            $this->container['api']->getProcedureHandler()->withCallback('refreshMyWeather', $procedure->refreshMyWeather(...));
        }

        foreach (['settings', 'search', 'save', 'units', 'remove', 'widget'] as $action) {
            $this->route->addRoute('windowsill/'.$action, 'WindowsillController', $action, 'Windowsill');
        }
        $this->hook->on('template:user:sidebar:actions', ['template' => 'Windowsill:user/sidebar']);
        $this->hook->on('kit:modules', fn (string $controller, ?string $plugin): array =>
            $controller === 'WindowsillController' && $plugin === 'Windowsill'
                && in_array(strtolower($this->router->getAction()), ['settings', 'search'], true) ? ['settings'] : []
        );
        // Tells Beige Code what it can show for this account.
        $this->hook->on('beige:addons', static fn (): array => [['id' => 'weather', 'api' => 1, 'scope' => 'account']]);
        $this->hook->on('template:dashboard:show:before-filter-box', [
            'template' => 'Windowsill:dashboard/widget',
            // Only on your own dashboard: an admin viewing someone else's never sees their location.
            'callable' => fn (array $user) => [
                'windowsill' => $user['id'] == $this->userSession->getId() ? $this->windowsillService->cached((int) $user['id']) : null,
                'windowsill_refresh_url' => $this->windowsillService->refreshUrl(),
            ],
        ]);
    }

    public function onStartup(): void
    {
        $plugin = $this->router->getPlugin();
        $controller = $this->router->getController();
        $isDashboard = $plugin === ''
            && strcasecmp($controller, 'DashboardController') === 0
            && strcasecmp($this->router->getAction(), 'show') === 0;
        $isWindowsill = $plugin === 'Windowsill' && strcasecmp($controller, 'WindowsillController') === 0;

        if (!$isDashboard && !$isWindowsill) {
            return;
        }

        $this->hook->on('template:layout:css', ['template' => 'plugins/Windowsill/Assets/css/windowsill.css']);
        $this->hook->on('template:layout:js', ['template' => 'plugins/Windowsill/Assets/js/windowsill.js']);
        // The forms script is for the pages with forms; the widget's own refresh request renders no layout.
        if ($isWindowsill && in_array(strtolower($this->router->getAction()), ['settings', 'search'], true)) {
            $this->hook->on('template:layout:js', ['template' => 'plugins/Windowsill/Assets/js/windowsill-settings.js']);
        }
    }

    public function getPluginName(): string        { return 'Windowsill'; }
    public function getPluginDescription(): string { return t('A per-user weather widget on the Kanboard dashboard: current conditions, hourly and 7-day forecasts, air quality, an almanac of past years and weather art.'); }
    public function getPluginAuthor(): string      { return 'Carmelo Santana'; }
    public function getPluginVersion(): string     { return '0.5.0'; }
    public function getPluginHomepage(): string    { return 'https://github.com/carmelosantana/kanboard-windowsill'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
