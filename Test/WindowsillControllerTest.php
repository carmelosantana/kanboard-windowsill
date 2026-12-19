<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Windowsill\Controller\WindowsillController;
use Kanboard\Plugin\Windowsill\Model\OpenMeteoClient;
use Kanboard\Plugin\Windowsill\Model\ProviderException;
use Kanboard\Plugin\Windowsill\Plugin;
use PHPUnit\Framework\Attributes\DataProvider;

class WindowsillControllerTest extends Base
{
    private int $alice;
    private int $bob;
    private string $html = '';
    private ?string $redirect = null;

    protected function setUp(): void
    {
        parent::setUp();
        WindowsillHarness::loadSchema($this->container);
        $this->container['logger'] = $this->createMock(\Psr\Log\LoggerInterface::class);
        (new Plugin($this->container))->initialize();

        $users = new UserModel($this->container);
        $this->alice = $users->create(['username' => 'alice', 'name' => 'Alice Example']);
        $this->bob = $users->create(['username' => 'bob', 'name' => 'Bob Example']);
        $this->loginAs($this->alice);
    }

    private function loginAs(int $userId): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
        $this->container['memoryCache']->flush();
    }

    private function places(array $places): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->method('searchPlaces')->willReturn($places);
        $this->container['windowsillClient'] = $client;
    }

    private function clientNeverCalled(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->never())->method('searchPlaces');
        $this->container['windowsillClient'] = $client;
    }

    private static function fixturePlaces(): array
    {
        $json = json_decode(file_get_contents(__DIR__.'/fixtures/geocode.json'), true);
        return array_map(fn ($r) => [
            'name' => $r['name'], 'admin1' => $r['admin1'], 'country_code' => $r['country_code'],
            'lat' => $r['latitude'], 'lon' => $r['longitude'],
        ], $json['results']);
    }

    private function call(string $action, ?array $post = null, bool $csrf = true, array $query = [], array $server = []): string
    {
        $this->html = '';
        $this->redirect = null;
        if ($post === null) {
            $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], $query + ['_' => '1'], [], [], []);
        } else {
            if ($csrf) {
                $post['csrf_token'] = $this->container['token']->getCSRFToken();
            }
            $post = $post ?: ['_' => '1'];
            $this->container['request'] = new Request($this->container, $server + ['REQUEST_METHOD' => 'POST'], $query + ['_' => '1'], $post, [], []);
        }
        $resp = $this->createMock(Response::class);
        $resp->method('html')->willReturnCallback(function ($out) { $this->html = (string) $out; });
        $resp->method('redirect')->willReturnCallback(function ($url) { $this->redirect = (string) $url; });
        $this->container['response'] = $resp;
        (new WindowsillController($this->container))->$action();
        return $this->html;
    }

    private function href(string $action): string
    {
        return $this->container['helper']->url->href('WindowsillController', $action, ['plugin' => 'Windowsill']);
    }

    private function assertRedirectedToSettings(): void
    {
        $this->assertSame(
            $this->container['helper']->url->to('WindowsillController', 'settings', ['plugin' => 'Windowsill']),
            $this->redirect
        );
    }

    private function store()
    {
        return $this->container['windowsillLocation'];
    }

    private function dom(string $html): \Dom\HTMLDocument
    {
        return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /** The search answered the settings page itself, with the message on the field and the typed text kept. */
    private function assertSearchError(string $html, string $message, string $typed): void
    {
        $this->assertNull($this->redirect, 'a refused search answers the page, it does not redirect');
        $this->assertNull(session_get('flash')['failure'] ?? null, 'the message is on the field, not in a flash');
        $dom = $this->dom($html);
        $input = $dom->querySelector('[data-windowsill-search] form[method="post"] input[name="q"]');
        $this->assertNotNull($input);
        $this->assertSame($typed, $input->getAttribute('value') ?? '');
        $this->assertSame('true', $input->getAttribute('aria-invalid'));
        $this->assertSame('windowsill-search-desc windowsill-search-error', $input->getAttribute('aria-describedby'));
        $error = $dom->getElementById('windowsill-search-error');
        $this->assertFalse($error->hasAttribute('hidden'));
        $this->assertSame($message, trim($error->textContent));
        $this->assertNull($dom->querySelector('[data-windowsill-results]'));
    }

    private function seedLocation(int $userId): void
    {
        $this->store()->save($userId, ['name' => 'Springfield', 'admin1' => 'Missouri', 'country_code' => 'US', 'lat' => 37.2, 'lon' => -93.3]);
    }

    public function testSettingsRendersSearchFormWithCsrf(): void
    {
        $html = $this->call('settings');

        $this->assertStringContainsString('name="csrf_token"', $html);
        $this->assertStringContainsString('name="q"', $html);
        $this->assertStringContainsString('action="'.$this->href('search').'"', $html);
        $this->assertStringNotContainsString('action="'.$this->href('remove').'"', $html);
        $this->assertStringNotContainsString('action="'.$this->href('units').'"', $html);
    }

    public function testSettingsShowsLocationUnitsAndRemove(): void
    {
        $this->store()->save($this->alice, ['name' => '<b>Town</b>', 'admin1' => '', 'country_code' => 'DE', 'lat' => 52.5, 'lon' => 13.4]);

        $html = $this->call('settings');

        $this->assertStringContainsString('&lt;b&gt;Town&lt;/b&gt;, DE', $html);
        $this->assertStringNotContainsString('<b>Town', $html);
        $this->assertStringContainsString('action="'.$this->href('units').'"', $html);
        $this->assertStringContainsString('action="'.$this->href('remove').'"', $html);
        $this->assertMatchesRegularExpression('/<option value="metric" selected="selected">/', $html);
        $this->assertSame(3, substr_count($html, 'name="csrf_token"'));
    }

    public function testSearchListsPlacesAsPickForms(): void
    {
        $this->places(self::fixturePlaces());

        $html = $this->call('search', ['q' => 'Springfield']);

        $this->assertSame(5, substr_count($html, 'action="'.$this->href('save').'"'));
        $this->assertStringContainsString('name="lat" value="37.21533"', $html);
        $this->assertStringContainsString('Missouri', $html);
        $this->assertStringNotContainsString('name="units"', $html, 'one button per place: units are a setting, not a step');
        $this->assertStringNotContainsString('No places found', $html);
        $this->assertSame('5 places for “Springfield”', trim($this->dom($html)->querySelector('[data-windowsill-results] [role="status"]')->textContent));
    }

    public function testSearchKeepsTheRestOfTheSettingsPage(): void
    {
        $this->seedLocation($this->alice);
        $this->places(self::fixturePlaces());

        $html = $this->call('search', ['q' => 'Springfield']);

        $this->assertStringContainsString('action="'.$this->href('units').'"', $html);
        $this->assertStringContainsString('action="'.$this->href('remove').'"', $html);
        $this->assertSame('Springfield', $this->dom($html)->querySelector('input[name="q"]')->getAttribute('value'));
    }

    public function testAScriptedSearchGetsOnlyTheSearchSection(): void
    {
        $this->seedLocation($this->alice);
        $this->places(self::fixturePlaces());

        $html = $this->call('search', ['q' => 'Springfield'], true, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        $body = $this->dom('<!DOCTYPE html><body>'.$html)->body;
        $this->assertSame(1, $body->childElementCount, 'one element: the section the script swaps in');
        $section = $body->firstElementChild;
        $this->assertSame('SECTION', $section->tagName);
        $this->assertTrue($section->hasAttribute('data-windowsill-search'));
        $this->assertCount(5, $section->querySelectorAll('[data-windowsill-results] [data-part="record"]'));
        $this->assertSame('Springfield', $section->querySelector('input[name="q"]')->getAttribute('value'));
        $this->assertStringNotContainsString($this->href('remove'), $html);
        $this->assertStringNotContainsString('data-settings-form', $html);
    }

    public function testAScriptedSearchGetsItsErrorInTheSameSection(): void
    {
        $this->clientNeverCalled();

        $html = $this->call('search', ['q' => 'a'], true, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        $this->assertStringStartsWith('<section', ltrim($html));
        $this->assertSearchError($html, 'Enter 2 to 100 characters.', 'a');
    }

    public function testAScriptedSearchStillNeedsTheFormToken(): void
    {
        $this->clientNeverCalled();

        $this->expectException(AccessForbiddenException::class);
        $this->call('search', ['q' => 'Springfield'], false, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    public function testOnePlaceIsCountedInTheSingular(): void
    {
        $this->places([['name' => 'Berlin', 'admin1' => 'Land Berlin', 'country_code' => 'DE', 'lat' => 52.52, 'lon' => 13.41]]);

        $html = $this->call('search', ['q' => ' Berlin ']);

        $this->assertSame('1 place for “Berlin”', trim($this->dom($html)->querySelector('[data-windowsill-results] [role="status"]')->textContent));
    }

    public function testSearchEscapesProviderText(): void
    {
        $this->places([['name' => '<img src=x onerror=1>', 'admin1' => '"><script>', 'country_code' => 'US', 'lat' => 1.0, 'lon' => 2.0]]);

        $html = $this->call('search', ['q' => 'img']);

        $this->assertStringContainsString('&lt;img', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('"><script>', $html);
    }

    public function testSearchResultTextHasNoSpaceBeforeCommas(): void
    {
        $this->places([
            ['name' => 'Berlin', 'admin1' => 'State of Berlin', 'country_code' => 'DE', 'lat' => 52.52, 'lon' => 13.41],
            ['name' => 'Zürich', 'admin1' => '', 'country_code' => 'CH', 'lat' => 47.37, 'lon' => 8.55],
        ]);

        $html = $this->call('search', ['q' => 'test']);

        $this->assertStringContainsString('<strong>Berlin</strong>, State of Berlin, DE', $html);
        $this->assertStringContainsString('<strong>Zürich</strong>, CH', $html);
    }

    public function testSearchWithNoResultsSaysSo(): void
    {
        $this->places([]);

        $html = $this->call('search', ['q' => 'Nowhere']);

        $dom = $this->dom($html);
        $this->assertSame('No places found for “Nowhere”. Check the spelling or try a larger town nearby.',
            trim($dom->querySelector('[data-windowsill-results] [role="status"]')->textContent));
        $this->assertNull($dom->querySelector('[data-windowsill-results] [data-slot="record-list"]'));
    }

    public function testSearchQueryOutOfRangeShowsTheErrorOnTheField(): void
    {
        $this->clientNeverCalled();

        $html = $this->call('search', ['q' => 'a']);

        $this->assertSearchError($html, 'Enter 2 to 100 characters.', 'a');
    }

    public function testSearchRefusedByTheProviderClientShowsTheErrorOnTheField(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->method('searchPlaces')->willThrowException(new \InvalidArgumentException('x'));
        $this->container['windowsillClient'] = $client;

        $this->assertSearchError($this->call('search', ['q' => 'Berlin']), 'Enter 2 to 100 characters.', 'Berlin');
    }

    public function testSearchProviderFailureShowsTheErrorOnTheField(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->method('searchPlaces')->willThrowException(new ProviderException('x'));
        $this->container['windowsillClient'] = $client;

        $html = $this->call('search', ['q' => 'Berlin']);

        $this->assertSearchError($html, 'Place search is unavailable right now.', 'Berlin');
    }

    public function testAnOverlongQueryIsEchoedCutToTheFieldsLimit(): void
    {
        $this->clientNeverCalled();

        $html = $this->call('search', ['q' => str_repeat('é', 150)]);

        $this->assertSearchError($html, 'Enter 2 to 100 characters.', str_repeat('é', 100));
    }

    public static function malformedQueries(): array
    {
        return [
            'q array' => [['q' => ['x']]],
            'q missing' => [[]],
            // Bytes that are not UTF-8 are no place name: refused before any budget or lookup, and never echoed.
            'q not UTF-8' => [['q' => "\xff\xfe<b>"]],
        ];
    }

    /**
     * @dataProvider malformedQueries
     */
    #[DataProvider('malformedQueries')]
    public function testMalformedQueriesDoNotCrash(array $post): void
    {
        $this->clientNeverCalled();

        $this->assertSearchError($this->call('search', $post), 'Enter 2 to 100 characters.', '');
    }

    public static function postActions(): array
    {
        return [
            'search' => ['search', ['q' => 'Berlin']],
            'save' => ['save', ['name' => 'Berlin', 'admin1' => '', 'country_code' => 'DE', 'lat' => '52.52', 'lon' => '13.41']],
            'units' => ['units', ['units' => 'metric']],
            'remove' => ['remove', []],
        ];
    }

    /**
     * @dataProvider postActions
     */
    #[DataProvider('postActions')]
    public function testPostsWithoutCsrfAreRejected(string $action, array $post): void
    {
        $this->seedLocation($this->alice);
        $this->clientNeverCalled();
        $before = $this->store()->get($this->alice);

        try {
            $this->call($action, $post, false);
            $this->fail('expected AccessForbiddenException');
        } catch (AccessForbiddenException $e) {
            $this->assertSame($before, $this->store()->get($this->alice));
        }
    }

    public function testSaveStoresForCurrentUserOnly(): void
    {
        $this->call('save', [
            'name' => 'Springfield', 'admin1' => 'Missouri', 'country_code' => 'US',
            'lat' => '37.21533', 'lon' => '-93.29824', 'units' => '', 'user_id' => (string) $this->bob,
        ]);

        $this->assertRedirectedToSettings();
        $this->assertSame('Location saved.', $this->container['flash']->getMessage('success'));
        $this->assertSame(
            ['lat' => 37.22, 'lon' => -93.3, 'label' => 'Springfield, Missouri, US', 'units' => 'us'],
            $this->store()->get($this->alice)
        );
        $this->assertNull($this->store()->get($this->bob));
    }

    public function testSaveHonoursChosenUnits(): void
    {
        $this->call('save', ['name' => 'Springfield', 'admin1' => '', 'country_code' => 'US', 'lat' => '37.2', 'lon' => '-93.3', 'units' => 'metric']);

        $this->assertSame('metric', $this->store()->get($this->alice)['units']);
    }

    public function testPickingANewPlaceKeepsTheUnitsYouChose(): void
    {
        $this->seedLocation($this->alice);
        $this->call('units', ['units' => 'metric']);

        $this->call('save', ['name' => 'Portland', 'admin1' => 'Oregon', 'country_code' => 'US', 'lat' => '45.52', 'lon' => '-122.68']);

        $location = $this->store()->get($this->alice);
        $this->assertSame('Portland, Oregon, US', $location['label']);
        $this->assertSame('metric', $location['units'], 'a US place would default to US units; the choice already made stands');
    }

    public function testAFirstPlaceTakesItsCountrysUnits(): void
    {
        $this->call('save', ['name' => 'Portland', 'admin1' => 'Oregon', 'country_code' => 'US', 'lat' => '45.52', 'lon' => '-122.68']);
        $this->assertSame('us', $this->store()->get($this->alice)['units']);

        $this->loginAs($this->bob);
        $this->call('save', ['name' => 'Berlin', 'admin1' => '', 'country_code' => 'DE', 'lat' => '52.52', 'lon' => '13.41']);
        $this->assertSame('metric', $this->store()->get($this->bob)['units']);
    }

    public function testSaveInvalidFlashesAndStoresNothing(): void
    {
        $this->call('save', ['name' => 'Nowhere', 'admin1' => '', 'country_code' => 'US', 'lat' => '200', 'lon' => '0']);

        $this->assertRedirectedToSettings();
        $this->assertSame('That location is not valid.', $this->container['flash']->getMessage('failure'));
        $this->assertNull($this->store()->get($this->alice));
    }

    public function testUnitsAndRemove(): void
    {
        $this->seedLocation($this->alice);

        $this->call('units', ['units' => 'metric']);
        $this->assertRedirectedToSettings();
        $this->assertSame('metric', $this->store()->get($this->alice)['units']);

        $this->call('units', ['units' => 'kelvin']);
        $this->assertSame('That unit is not valid.', $this->container['flash']->getMessage('failure'));
        $this->assertSame('metric', $this->store()->get($this->alice)['units']);

        $this->call('remove', []);
        $this->assertRedirectedToSettings();
        $this->assertSame('Location removed.', $this->container['flash']->getMessage('success'));
        $this->assertNull($this->store()->get($this->alice));
    }

    public function testSettingsShowsTheCardArtAsAPictureChoice(): void
    {
        $this->seedLocation($this->alice);

        $group = $this->dom($this->call('settings'))->querySelector('form[data-settings-form] [role="radiogroup"]');
        $this->assertNotNull($group);
        $choices = [];
        foreach ($group->querySelectorAll('label') as $label) {
            $radio = $label->querySelector('input[type="radio"][name="art"]');
            $this->assertNotNull($radio);
            $choices[$radio->getAttribute('value')] = [trim($label->textContent), $radio->hasAttribute('checked'), $label->querySelector('img')?->getAttribute('src')];
        }
        $this->assertSame([
            'realistic' => ['Realistic', true, '/plugins/Windowsill/Assets/art/realistic/partly-cloudy-day.webp'],
            'toon' => ['Toon', false, '/plugins/Windowsill/Assets/art/toon/partly-cloudy-day.webp'],
            'none' => ['None', false, null],
        ], $choices);
        foreach ($group->querySelectorAll('img') as $img) {
            $this->assertSame('', $img->getAttribute('alt'), 'the label names the choice; the picture is decoration');
            $this->assertFileExists(dirname(__DIR__).substr($img->getAttribute('src'), strlen('/plugins/Windowsill')));
        }

        $this->store()->setArt($this->alice, 'toon');
        $checked = $this->dom($this->call('settings'))->querySelectorAll('input[name="art"][checked]');
        $this->assertCount(1, $checked);
        $this->assertSame('toon', $checked->item(0)->getAttribute('value'));
    }

    public function testTheSearchFieldTakesFocusOnlyWhenItIsTheNextThingToDo(): void
    {
        $focused = fn (string $html): bool => $this->dom($html)->querySelector('input[name="q"]')->hasAttribute('autofocus');

        $this->assertTrue($focused($this->call('settings')), 'no location yet: searching is the only thing to do');
        $this->clientNeverCalled();
        $this->assertTrue($focused($this->call('search', ['q' => 'a'])), 'a refused search puts you back in the field');

        $this->places(self::fixturePlaces());
        $this->assertFalse($focused($this->call('search', ['q' => 'Springfield'])), 'with places listed, the field is done');
        $this->seedLocation($this->alice);
        $this->assertFalse($focused($this->call('settings')));
    }

    public function testTheIntroLinksToTheDashboardOnceALocationIsSet(): void
    {
        // The URL helper is asked after call() has set the request up.
        $link = fn (string $html) => $this->dom($html)->querySelector(
            '[data-slot="settings-intro"] a[href="'.$this->container['helper']->url->to('DashboardController', 'show').'"]'
        );

        $this->assertNull($link($this->call('settings')));
        $this->seedLocation($this->alice);
        $this->assertSame('See it on your dashboard', trim($link($this->call('settings'))?->textContent ?? ''));
    }

    public function testUnitsFormSavesTheCardArt(): void
    {
        $this->seedLocation($this->alice);

        $this->call('units', ['units' => 'metric', 'art' => 'none']);

        $this->assertRedirectedToSettings();
        $this->assertSame('', (string) $this->container['flash']->getMessage('failure'));
        $this->assertSame('metric', $this->store()->get($this->alice)['units']);
        $this->assertSame('none', $this->store()->art($this->alice));
    }

    public function testUnitsFormWithoutArtKeepsIt(): void
    {
        $this->seedLocation($this->alice);
        $this->store()->setArt($this->alice, 'toon');

        $this->call('units', ['units' => 'metric']);

        $this->assertSame('toon', $this->store()->art($this->alice));
    }

    public static function badArt(): array
    {
        return ['unknown style' => ['neon'], 'empty' => [''], 'array' => [['toon']]];
    }

    /**
     * @dataProvider badArt
     */
    #[DataProvider('badArt')]
    public function testInvalidArtFlashesAndSavesNothing(mixed $art): void
    {
        $this->seedLocation($this->alice);
        $this->store()->setArt($this->alice, 'toon');
        $before = $this->store()->get($this->alice);

        $this->call('units', ['units' => 'metric', 'art' => $art]);

        $this->assertRedirectedToSettings();
        $this->assertSame('That card art is not valid.', $this->container['flash']->getMessage('failure'));
        $this->assertSame($before, $this->store()->get($this->alice), 'units unchanged too');
        $this->assertSame('toon', $this->store()->art($this->alice));
    }

    public function testArtWritesOnlyTheSessionUser(): void
    {
        $this->seedLocation($this->alice);
        $this->seedLocation($this->bob);
        $otherUser = ['user_id' => (string) $this->bob];

        $this->call('units', ['units' => 'us', 'art' => 'none'] + $otherUser, query: $otherUser);

        $this->assertSame('none', $this->store()->art($this->alice));
        $this->assertSame('realistic', $this->store()->art($this->bob));
    }

    public function testSaveWritesOnlyTheSessionUser(): void
    {
        $this->seedLocation($this->alice);
        $this->store()->save($this->bob, [
            'name' => 'Berlin', 'admin1' => '', 'country_code' => 'DE', 'lat' => 52.52, 'lon' => 13.41,
        ], 'us');
        $aliceBefore = $this->store()->get($this->alice);
        $bobBefore = $this->store()->get($this->bob);
        $otherUser = ['user_id' => (string) $this->bob];

        $html = $this->call('settings', query: $otherUser);
        $this->assertStringContainsString($aliceBefore['label'], $html);
        $this->assertStringNotContainsString($bobBefore['label'], $html);

        $this->call('units', ['units' => 'metric'] + $otherUser, query: $otherUser);
        $this->assertSame(array_replace($aliceBefore, ['units' => 'metric']), $this->store()->get($this->alice));
        $this->assertSame($bobBefore, $this->store()->get($this->bob));

        $this->call('remove', $otherUser, query: $otherUser);
        $this->assertNull($this->store()->get($this->alice));
        $this->assertSame($bobBefore, $this->store()->get($this->bob));
    }

    /**
     * A userMetadataModel whose save() reports failure; getAll() answers $rows.
     */
    private function failingMetadata(array $rows = []): void
    {
        $meta = $this->createMock(\Kanboard\Model\UserMetadataModel::class);
        $meta->method('getAll')->willReturn($rows);
        $meta->method('save')->willReturn(false);
        $this->container['userMetadataModel'] = $meta;
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());
        $this->container['logger'] = $logger;
    }

    public function testSaveStorageFailureFlashes(): void
    {
        $this->failingMetadata();

        $this->call('save', ['name' => 'Berlin', 'admin1' => '', 'country_code' => 'DE', 'lat' => '52.52', 'lon' => '13.41']);

        $this->assertRedirectedToSettings();
        $this->assertSame('Your location could not be saved.', $this->container['flash']->getMessage('failure'));
        $this->assertSame('', (string) $this->container['flash']->getMessage('success'));
    }

    public function testUnitsStorageFailureFlashes(): void
    {
        $this->failingMetadata([
            'windowsill_lat' => '52.52', 'windowsill_lon' => '13.41',
            'windowsill_label' => 'Berlin, DE', 'windowsill_units' => 'metric',
        ]);

        $this->call('units', ['units' => 'us']);

        $this->assertRedirectedToSettings();
        $this->assertSame('Your location could not be saved.', $this->container['flash']->getMessage('failure'));
    }

    public function testUnitsWithoutLocationAsksForOne(): void
    {
        $this->call('units', ['units' => 'metric']);

        $this->assertRedirectedToSettings();
        $this->assertSame('Choose a location first.', $this->container['flash']->getMessage('failure'));
    }

    public static function malformedPosts(): array
    {
        $place = ['name' => 'Berlin', 'admin1' => '', 'country_code' => 'DE', 'lat' => '52.52', 'lon' => '13.41'];
        return [
            'lat array' => ['save', ['lat' => ['1']] + $place, 'That location is not valid.'],
            'name missing' => ['save', array_diff_key($place, ['name' => 1]), 'That location is not valid.'],
            'name array' => ['save', ['name' => ['Berlin']] + $place, 'That location is not valid.'],
            'save units array' => ['save', $place + ['units' => ['us']], 'That location is not valid.'],
            'units array' => ['units', ['units' => ['us']], 'Choose a location first.'],
            'units missing' => ['units', [], 'Choose a location first.'],
        ];
    }

    /**
     * @dataProvider malformedPosts
     */
    #[DataProvider('malformedPosts')]
    public function testMalformedPostsDoNotCrash(string $action, array $post, string $flash): void
    {
        $this->clientNeverCalled();

        $this->call($action, $post);

        $this->assertRedirectedToSettings();
        $this->assertSame($flash, $this->container['flash']->getMessage('failure'));
        $this->assertNull($this->store()->get($this->alice));
    }

    public function testSidebarLinkOnlyOnOwnProfile(): void
    {
        $template = $this->container['template'];

        $own = $template->render('Windowsill:user/sidebar', ['user' => ['id' => $this->alice]]);
        $other = $template->render('Windowsill:user/sidebar', ['user' => ['id' => $this->bob]]);

        $this->assertStringContainsString('Weather', $own);
        $this->assertStringContainsString('href="'.$this->href('settings').'"', $own);
        $this->assertSame('', trim($other));
    }

    public function testSidebarHookRegistered(): void
    {
        $this->assertContains('Windowsill:user/sidebar', array_column(
            $this->container['hook']->getListeners('template:user:sidebar:actions'),
            'template'
        ));
    }

    public function testRoutesRegistered(): void
    {
        $this->container['route']->enable();
        (new Plugin($this->container))->initialize();

        foreach (['settings', 'search', 'save', 'units', 'remove', 'widget'] as $action) {
            $this->assertSame(
                'windowsill/'.$action,
                $this->container['route']->findUrl('WindowsillController', $action, ['plugin' => 'Windowsill'])
            );
        }
    }

    public function testEleventhSearchInAMinuteIsRefused(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->exactly(10))->method('searchPlaces')->willReturn([]);
        $this->container['windowsillClient'] = $client;

        for ($i = 0; $i < 10; $i++) {
            $this->call('search', ['q' => 'Springfield']);
            $this->assertNull($this->redirect, "search $i");
        }

        $this->assertSearchError($this->call('search', ['q' => 'Springfield']), 'Too many searches. Try again in a minute.', 'Springfield');
    }

    public function testGlobalMinuteBudgetRefusesAnotherUsersSearch(): void
    {
        $this->clientNeverCalled();
        // Planted for this minute and the next, in case the clock ticks over mid-test.
        foreach ([0, 60] as $ahead) {
            $this->assertTrue($this->container['db']->table(\Kanboard\Model\SettingModel::TABLE)->insert([
                'option' => 'windowsill_budget_global_m_'.intdiv(time() + $ahead, 60), 'value' => '300',
                'changed_by' => 0, 'changed_on' => 0,
            ]));
        }
        $this->loginAs($this->bob);

        $this->assertSearchError($this->call('search', ['q' => 'Springfield']), 'Weather lookups are paused for now. Try again later.', 'Springfield');
    }

    public function testInvalidQueriesSpendNoBudget(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->once())->method('searchPlaces')->willReturn([]);
        $this->container['windowsillClient'] = $client;

        for ($i = 0; $i < 20; $i++) {
            $post = [['q' => 'x'], ['q' => ' '], ['q' => str_repeat('a', 101)], ['q' => ['Paris']]][$i % 4];
            $this->assertStringContainsString('Enter 2 to 100 characters.', $this->call('search', $post), "invalid $i");
            $this->assertNull($this->redirect);
        }
        $this->assertSame(0, $this->container['db']->table(\Kanboard\Model\SettingModel::TABLE)->like('option', 'windowsill_budget_%')->count());

        $this->call('search', ['q' => 'Springfield']);
        $this->assertNull($this->redirect, 'a valid search is still admitted');
    }

    public function testUserDailyBudgetRefusesSearch(): void
    {
        $this->clientNeverCalled();
        foreach ([0, 86400] as $ahead) {
            $this->assertTrue($this->container['db']->table(\Kanboard\Model\SettingModel::TABLE)->insert([
                'option' => 'windowsill_budget_user_'.$this->alice.'_'.intdiv(time() + $ahead, 86400), 'value' => '200',
                'changed_by' => 0, 'changed_on' => 0,
            ]));
        }

        $this->assertSearchError($this->call('search', ['q' => 'Springfield']), 'Weather lookups are paused for now. Try again later.', 'Springfield');
    }
}
