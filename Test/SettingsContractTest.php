<?php

require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use Dom\Element;
use Dom\HTMLDocument;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Windowsill\Controller\WindowsillController;
use Kanboard\Plugin\Windowsill\Model\OpenMeteoClient;
use Kanboard\Plugin\Windowsill\Plugin;
use KanboardTests\units\Base;

final class SettingsContractTest extends Base
{
    private const CONTENT = '#user-section .sidebar-content';

    protected function setUp(): void
    {
        parent::setUp();
        WindowsillHarness::loadSchema($this->container);
        (new Plugin($this->container))->initialize();
        $userId = $this->container['userModel']->create(['username' => 'alice']);
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
    }

    public function testSettingsWithALocationRendersTheScopedSettingsContract(): void
    {
        $this->container['windowsillLocation']->save($this->container['userSession']->getId(), [
            'name' => 'Springfield', 'admin1' => 'Missouri', 'country_code' => 'US', 'lat' => 37.2, 'lon' => -93.3,
        ], 'metric');
        $html = $this->render('settings');
        $this->assertSettingsContract($html, 'split', self::CONTENT, 'user');
        $page = $this->page($html);

        $this->assertStringContainsString('Springfield, Missouri, US', $page->querySelector('[data-slot="settings-intro"]')->textContent);
        $this->assertSame(['Dashboard card', 'Find a place', 'Remove location'], $this->sectionTitles($page));

        $form = $page->querySelector('form[data-settings-form]');
        $this->assertPostForm($form, 'units');
        $card = $form->querySelector('[data-slot="settings-section"]');
        $this->assertCount(1, $form->querySelectorAll('[data-slot="settings-section"]'));
        $this->assertField($card, 'units', 'sm', 'How the dashboard widget shows temperature and wind.');
        $this->assertNotNull($form->querySelector('select[name="units"] option[value="metric"][selected]'));

        $art = $card->querySelector('[data-slot="setting"][data-kind="radio"][data-width="full"]');
        $this->assertNotNull($art);
        $group = $art->querySelector('[data-part="control"] [role="radiogroup"]');
        $this->assertNotNull($group);
        $label = $art->querySelector('[data-part="label"]');
        $desc = $art->querySelector('[data-part="desc"].form-help');
        $this->assertSame('Card art', trim($label->textContent));
        $this->assertSame('The pictures behind the dashboard card. None shows a plain card.', trim($desc->textContent));
        $this->assertSame($label->id, $group->getAttribute('aria-labelledby'));
        $this->assertSame($desc->id, $group->getAttribute('aria-describedby'));
        $this->assertCount(3, $group->querySelectorAll('label > input[type="radio"][name="art"]'));
        $this->assertNotNull($group->querySelector('input[name="art"][value="realistic"][checked]'));
        $this->assertNotNull($art->querySelector('[data-part="control"] > [data-part="error"][hidden][id]'));
        $this->assertSame('All changes saved', trim($form->querySelector('[data-part="state"][role="status"]')->textContent));
        $this->assertSame('Discard', trim($form->querySelector('button[data-action="discard"]')->textContent));
        $this->assertSearch($page, '');

        $remove = $page->querySelectorAll('[data-slot="settings-section"]')->item(2);
        $this->assertTrue($remove->hasAttribute('data-own-actions'));
        $this->assertFalse($remove->hasAttribute('data-tone'));
        $this->assertFalse($form->contains($remove));
        $row = $remove->querySelector('[data-slot="setting"][data-kind="action"]');
        $this->assertNotNull($row);
        $this->assertSame('The dashboard stops showing the weather until you pick a place again.',
            trim($row->querySelector('[data-part="desc"]')->textContent));
        $removeForm = $row->querySelector('[data-part="control"] form');
        $this->assertPostForm($removeForm, 'remove');
        $this->assertSame('Remove location', trim($removeForm->querySelector('button[type="submit"]')->textContent));
        $this->assertNull($removeForm->querySelector('input[name="confirmed"]'));
        $this->assertStringContainsString('href="https://open-meteo.com/"', $html);
    }

    public function testSettingsWithoutALocationIsANoStorePage(): void
    {
        $html = $this->render('settings');
        $this->assertSettingsContract($html, 'split', self::CONTENT, 'user', false);
        $page = $this->page($html);

        $this->assertStringContainsString('No location set.', $page->querySelector('[data-slot="settings-intro"]')->textContent);
        $this->assertSame(['Find a place'], $this->sectionTitles($page));
        $this->assertSearch($page, '');
    }

    public function testResultsRenderInsideTheFindAPlaceSection(): void
    {
        $places = [
            ['name' => 'Berlin', 'admin1' => '', 'country_code' => 'DE', 'lat' => 52.52, 'lon' => 13.41],
            ['name' => 'Potsdam', 'admin1' => 'Brandenburg', 'country_code' => 'DE', 'lat' => 52.40, 'lon' => 13.06],
        ];
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->once())->method('searchPlaces')->with('Berlin')->willReturn($places);
        $this->container['windowsillClient'] = $client;

        $html = $this->render('search', ['q' => 'Berlin']);
        $this->assertSettingsContract($html, 'split', self::CONTENT, 'user', false);
        $page = $this->page($html);

        $this->assertStringContainsString('No location set.', $page->querySelector('[data-slot="settings-intro"]')->textContent);
        $this->assertSame(['Find a place'], $this->sectionTitles($page));
        $this->assertSearch($page, 'Berlin');

        $results = $page->querySelector('[data-slot="settings-section"][data-windowsill-search] > [data-part="body"][data-windowsill-results]');
        $this->assertNotNull($results, 'results sit in the section that searched, under the field');
        $this->assertSame('2 places for “Berlin”', trim($results->querySelector('[role="status"]')->textContent));
        $records = $results->querySelectorAll('[data-slot="record-list"] > [data-part="record"]');
        $this->assertCount(count($places), $records);
        foreach ($records as $i => $record) {
            $place = $places[$i];
            $this->assertStringContainsString($place['name'], trim($record->querySelector('[data-part="title"]')->textContent));
            $pick = $record->querySelector('[data-part="actions"] form');
            $this->assertPostForm($pick, 'save');
            $this->assertCount(0, $pick->querySelectorAll('select'));
            $this->assertSame('Use this place', trim($pick->querySelector('button[type="submit"]')->textContent));
            foreach ($place as $name => $value) {
                $this->assertSame((string) $value, $pick->querySelector('input[type="hidden"][name="'.$name.'"]')->getAttribute('value'));
            }
        }
    }

    private function render(string $action, ?array $post = null): string
    {
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => $post === null ? 'GET' : 'POST'],
            ['controller' => 'WindowsillController', 'action' => $action, 'plugin' => 'Windowsill'],
            $post === null ? [] : $post + ['csrf_token' => $this->container['token']->getCSRFToken()],
            [],
            []
        );
        $this->container['router']->dispatch();
        $html = '';
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->willReturnCallback(function ($body) use (&$html): void {
            $html = $body;
        });
        $this->container['response'] = $response;
        (new WindowsillController($this->container))->$action();
        return $html;
    }

    private function page(string $html): Element
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR)
            ->querySelector(self::CONTENT.' [data-slot="settings-page"]');
    }

    private function sectionTitles(Element $page): array
    {
        $titles = [];
        foreach ($page->querySelectorAll('[data-slot="settings-section"] header h3') as $heading) {
            $titles[] = trim($heading->textContent);
        }
        return $titles;
    }

    private function assertPostForm(?Element $form, string $action): void
    {
        $this->assertNotNull($form);
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertSame(
            $this->container['helper']->url->to('WindowsillController', $action, ['plugin' => 'Windowsill']),
            $form->getAttribute('action')
        );
        $this->assertNotNull($form->querySelector('input[type="hidden"][name="csrf_token"]'));
    }

    private function assertSearch(Element $page, string $query): void
    {
        $section = $page->querySelector('[data-slot="settings-section"][data-own-actions][data-windowsill-search]');
        $this->assertNotNull($section);
        $form = $section->querySelector('form');
        $this->assertNull($section->closest('form[data-settings-form]'));
        $this->assertPostForm($form, 'search');
        $this->assertField($section, 'q', 'md', 'Search by name, then pick from the places found.');
        $this->assertSame($query, $form->querySelector('input[name="q"]')->getAttribute('value') ?? '');
        $row = $form->querySelector('[data-part="control"] > .windowsill-search-row');
        $this->assertNotNull($row, 'the field and its button share one line');
        $this->assertNotNull($row->querySelector('input[name="q"]'));
        $this->assertSame('Search', trim($row->querySelector('button[type="submit"]')->textContent));
    }

    private function assertField(Element $section, string $name, string $width, string $description): void
    {
        $row = $section->querySelector('[data-slot="setting"]');
        $this->assertNotNull($row);
        $this->assertSame($width, $row->getAttribute('data-width'));
        $desc = $row->querySelector('[data-part="desc"].form-help');
        $this->assertNotNull($desc);
        $this->assertSame($description, trim($desc->textContent));
        $field = $row->querySelector('[data-part="control"] [name="'.$name.'"]');
        $this->assertNotNull($field);
        $this->assertNotSame('', $field->id);
        $this->assertNotSame('', $desc->id);
        $this->assertSame($field->id, $row->querySelector('label[for]')->getAttribute('for'));
        $this->assertSame($desc->id, $field->getAttribute('aria-describedby'));
        $error = $row->querySelector('[data-part="error"][hidden][id]');
        $this->assertNotNull($error);
        $this->assertSame('', trim($error->textContent));
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector, ?string $scope = null, bool $stores = true): void
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages, 'Expected one settings-page');
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));
        if ($scope === null) {
            $this->assertFalse($page->hasAttribute('data-scope'));
        } else {
            $this->assertSame($scope, $page->getAttribute('data-scope'));
        }

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount($stores ? 1 : 0, $forms);
        $this->assertCount($stores ? 1 : 0, $bars);
        if ($stores) {
            $form = $forms->item(0);
            $bar = $bars->item(0);
            $this->assertTrue($page->contains($form));
            $this->assertTrue($form->contains($bar));
            $this->assertTrue($bar->classList->contains('form-actions'));
            $submit = $bar->querySelector('button[type="submit"]');
            $this->assertNotNull($submit);
            $this->assertSame('Save', trim($submit->textContent));
        }

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting '.$id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
