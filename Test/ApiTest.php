<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Windowsill\Model\ForecastCache;
use Kanboard\Plugin\Windowsill\Model\OpenMeteoClient;
use Kanboard\Plugin\Windowsill\Plugin;
use KanboardTests\units\Base;

// Spec R8: getMyWeather, through the registered JSON-RPC procedure, answers the signed-in user's card from the cache.
class ApiTest extends Base
{
    private const KEYS = ['state', 'label', 'units', 'art', 'fetched_at', 'forecast', 'almanac'];
    private const BERLIN = ['name' => 'Berlin', 'admin1' => 'Land Berlin', 'country_code' => 'DE', 'lat' => 52.52, 'lon' => 13.41];
    private const BOSTON = ['name' => 'Boston', 'admin1' => 'Massachusetts', 'country_code' => 'US', 'lat' => 42.36, 'lon' => -71.06];

    private string $apiUsername = 'alice';
    private int $alice;
    private int $bob;
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        WindowsillHarness::loadSchema($this->container);
        $this->container['logger'] = $this->createMock(\Psr\Log\LoggerInterface::class);
        $api = $this->createMock(Server::class);
        $api->method('getUsername')->willReturnCallback(fn () => $this->apiUsername);
        $api->method('getProcedureHandler')->willReturn((new Server())->getProcedureHandler());
        $this->container['api'] = $api;

        (new Plugin($this->container))->initialize();

        // Reading the card never calls the provider. The refresh tests put their own client here.
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->never())->method($this->anything());
        $this->container['windowsillClient'] = $client;

        $users = new UserModel($this->container);
        $this->alice = $users->create(['username' => 'alice']);
        $this->bob = $users->create(['username' => 'bob']);
        $this->now = time();
    }

    private function loginAs(int $userId): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
    }

    private function populate(int $userId, array $place, string $units, float $temp): array
    {
        $location = $this->container['windowsillLocation']->save($userId, $place, $units);
        $key = ForecastCache::keyFor($location);
        $date = gmdate('Y-m-d', $this->now + 3600);
        $forecast = WindowsillHarness::forecast($date, temp: $temp);
        $this->assertTrue($this->container['windowsillCache']->write($userId, $forecast, $this->now - 60, $key));
        $this->assertTrue($this->container['windowsillCache']->writeAlmanac($userId, WindowsillHarness::almanac($date), $this->now - 60, $key));
        return $forecast;
    }

    private function rpc(array $params = [], string $method = 'getMyWeather'): mixed
    {
        return $this->container['api']->getProcedureHandler()->executeProcedure($method, $params);
    }

    public function testARefreshFetchesADueForecastOnceAndAnswersLikeARead(): void
    {
        $this->container['windowsillLocation']->save($this->alice, self::BERLIN, 'metric');
        $forecast = WindowsillHarness::forecast(gmdate('Y-m-d', $this->now + 3600), temp: 9.5);
        unset($this->container['windowsillClient']);
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->once())->method('forecast')->willReturn($forecast);
        $this->container['windowsillClient'] = $client;
        $this->loginAs($this->alice);

        $this->assertSame('pending', $this->rpc()['state']);
        $answer = $this->rpc(method: 'refreshMyWeather');
        $this->assertSame(self::KEYS, array_keys($answer));
        $this->assertSame('fresh', $answer['state']);
        $this->assertSame(9.5, $answer['forecast']['current']['temp']);
        $this->assertStringNotContainsString('52.52', json_encode($answer));
        $this->assertSame($answer, $this->rpc(method: 'refreshMyWeather'));
    }

    public function testARefreshIsRefusedToTheApplicationToken(): void
    {
        $this->loginAs($this->alice);
        $this->apiUsername = 'jsonrpc';

        $this->expectException(AccessDeniedException::class);
        $this->rpc(method: 'refreshMyWeather');
    }

    public function testItAnnouncesItselfToBeigeCode(): void
    {
        $announced = array_map(fn ($listener) => $listener(), $this->container['hook']->getListeners('beige:addons'));

        $this->assertSame([[['id' => 'weather', 'api' => 1, 'scope' => 'account']]], $announced);
    }

    public function testEachUserGetsOnlyTheirOwnCard(): void
    {
        $aliceForecast = $this->populate($this->alice, self::BERLIN, 'metric', 3.5);
        $bobForecast = $this->populate($this->bob, self::BOSTON, 'us', 28.0);
        $this->container['windowsillLocation']->setArt($this->bob, 'toon');

        $this->loginAs($this->alice);
        $alice = $this->rpc();
        $this->assertSame(self::KEYS, array_keys($alice));
        $this->assertSame('fresh', $alice['state']);
        $this->assertSame('Berlin, Land Berlin, DE', $alice['label']);
        $this->assertSame('metric', $alice['units']);
        $this->assertSame('realistic', $alice['art']);
        $this->assertSame($this->now - 60, $alice['fetched_at']);
        $this->assertSame($aliceForecast, $alice['forecast']);
        $this->assertSame(gmdate('Y-m-d', $this->now + 3600), $alice['almanac']['date']);

        $this->apiUsername = 'bob';
        $this->loginAs($this->bob);
        $bob = $this->rpc();
        $this->assertSame(self::KEYS, array_keys($bob));
        $this->assertSame('Boston, Massachusetts, US', $bob['label']);
        $this->assertSame('us', $bob['units']);
        $this->assertSame('toon', $bob['art']);
        $this->assertSame($bobForecast, $bob['forecast']);
        $this->assertStringNotContainsString('Berlin', json_encode($bob));
    }

    public function testNoCoordinatesInTheAnswer(): void
    {
        $this->populate($this->alice, self::BERLIN, 'metric', 3.5);
        $this->loginAs($this->alice);

        $json = json_encode($this->rpc());

        foreach (['"lat"', '"lon"', 'latitude', 'longitude', '52.52', '13.41'] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }
    }

    public function testTheApplicationTokenIsRefusedEvenWithASession(): void
    {
        $this->populate($this->alice, self::BERLIN, 'metric', 3.5);
        $this->loginAs($this->alice);
        $this->apiUsername = 'jsonrpc';

        $this->expectException(AccessDeniedException::class);
        $this->rpc();
    }

    public function testNoSignedInUserIsRefused(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->rpc();
    }

    public function testNoLocationAnswersUnset(): void
    {
        $this->loginAs($this->alice);

        $this->assertSame(
            ['state' => 'unset', 'label' => null, 'units' => null, 'art' => 'realistic', 'fetched_at' => null, 'forecast' => null, 'almanac' => null],
            $this->rpc()
        );
    }

    public function testAStaleCacheIsPendingAndStillShown(): void
    {
        $this->populate($this->alice, self::BERLIN, 'metric', 3.5);
        $this->container['windowsillCache']->store($this->alice, 'forecast', $this->now - 7200,
            ForecastCache::keyFor($this->container['windowsillLocation']->get($this->alice)),
            json_encode(WindowsillHarness::forecast(gmdate('Y-m-d', $this->now + 3600)), JSON_PRESERVE_ZERO_FRACTION));
        $this->loginAs($this->alice);

        $answer = $this->rpc();

        $this->assertSame('pending', $answer['state'], 'a refresh is due; the API never fetches it');
        $this->assertSame($this->now - 7200, $answer['fetched_at']);
        $this->assertNotNull($answer['forecast']);
    }

    public function testParametersAreRefused(): void
    {
        $this->populate($this->bob, self::BOSTON, 'us', 28.0);
        $this->loginAs($this->alice);

        foreach ([['user_id' => $this->bob], [$this->bob]] as $params) {
            try {
                $this->rpc($params);
                $this->fail('expected the extra parameter to be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Too many arguments', $e->getMessage());
            }
        }
    }

    public function testManifestDeclaresOneReadOnlyTool(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), false, 16, JSON_THROW_ON_ERROR);
        $plugin = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);

        $this->assertSame('Windowsill', $manifest->plugin);
        $this->assertSame($plugin['version'], $manifest->version);
        $this->assertEquals(new \stdClass(), $manifest->errors);
        $this->assertCount(1, $manifest->tools);
        $tool = $manifest->tools[0];
        $this->assertSame('windowsill_weather', $tool->name);
        $this->assertNotSame('', trim($tool->description));
        $this->assertSame(['full'], $tool->profiles);
        $this->assertEquals((object) ['readOnlyHint' => true], $tool->annotations);
        $this->assertFalse(isset($tool->argumentSchemas) && (array) $tool->argumentSchemas !== []);
        $this->assertCount(1, $tool->actions);
        $action = $tool->actions[0];
        $this->assertSame('read', $action->name);
        $this->assertSame('getMyWeather', $action->procedure);
        $this->assertFalse(isset($action->handler));
        $this->assertSame([], $action->params->required);
        $this->assertSame([], $action->params->optional);
        $this->assertSame([], $action->errors);
    }

    public function testManifestParsesUnderMcpServerWhenPresent(): void
    {
        $autoload = PLUGINS_DIR.'/McpServer/vendor-mcp-server/autoload.php';
        if (!class_exists(\Kanboard\Plugin\McpServer\Tools\Providers::class) || !is_file($autoload)) {
            $this->markTestSkipped('McpServer is not installed');
        }
        require_once $autoload;
        $registry = new \McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry();
        $caller = (new \ReflectionClass(\Kanboard\Plugin\McpServer\Mcp\ProcedureCaller::class))->newInstanceWithoutConstructor();
        $specs = new \ReflectionMethod(\Kanboard\Plugin\McpServer\Tools\Providers::class, 'specs');

        $result = $specs->invoke(null, json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), flags: JSON_THROW_ON_ERROR), $registry, $caller, [], new \Psr\Log\NullLogger(), 'Windowsill');

        $this->assertCount(1, $result);
    }
}
