<?php

namespace Kanboard\Plugin\Windowsill\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Windowsill\Model\Budget;
use Kanboard\Plugin\Windowsill\Model\LocationStore;
use Kanboard\Plugin\Windowsill\Model\OpenMeteoClient;
use Kanboard\Plugin\Windowsill\Model\ProviderException;

/**
 * Weather settings: pick a place (searched server-side), choose units and card art, remove it.
 * Every action acts on the logged-in user; none accepts a user_id.
 */
class WindowsillController extends BaseController
{
    public function settings(): void
    {
        $this->renderSettings('Windowsill:settings/show', [
            'location' => $this->windowsillLocation->get($this->userSession->getId()),
            'art' => $this->windowsillLocation->art($this->userSession->getId()),
            'art_options' => [
                'realistic' => t('Realistic'),
                'toon' => t('Toon'),
                'none' => t('None'),
            ],
        ]);
    }

    public function search(): void
    {
        $this->checkCSRFForm();
        $query = $this->request->getValues()['q'] ?? null;
        // Validated before any budget is taken, so malformed posts spend nothing.
        if (!OpenMeteoClient::isValidQuery($query)) {
            $this->flash->failure(t('Enter 2 to 100 characters.'));
            $this->redirectToSettings();
            return;
        }

        $userId = $this->userSession->getId();
        $now = time();
        if (!$this->windowsillBudget->take('search_'.$userId, Budget::USER_SEARCH, 60, $now)) {
            $this->flash->failure(t('Too many searches. Try again in a minute.'));
            $this->redirectToSettings();
            return;
        }
        if (!$this->windowsillBudget->takeProviderCall($userId, $now)) {
            $this->flash->failure(t('Weather lookups are paused for now. Try again later.'));
            $this->redirectToSettings();
            return;
        }

        try {
            $places = $this->windowsillClient->searchPlaces($query);
        } catch (\InvalidArgumentException $e) {
            $this->flash->failure(t('Enter 2 to 100 characters.'));
            $this->redirectToSettings();
            return;
        } catch (ProviderException $e) {
            $this->flash->failure(t('Place search is unavailable right now.'));
            $this->redirectToSettings();
            return;
        }

        $this->renderSettings('Windowsill:settings/results', [
            'query' => trim($query),
            'places' => $places,
        ]);
    }

    public function save(): void
    {
        $this->checkCSRFForm();
        $values = $this->request->getValues();
        $units = $values['units'] ?? null;

        try {
            if ($units !== null && !is_string($units)) {
                throw new \InvalidArgumentException('Units must be a string.');
            }
            $place = array_intersect_key($values, array_flip(['name', 'admin1', 'country_code', 'lat', 'lon']));
            $this->windowsillLocation->save($this->userSession->getId(), $place, $units === '' ? null : $units);
            $this->flash->success(t('Location saved.'));
        } catch (\InvalidArgumentException $e) {
            $this->flash->failure(t('That location is not valid.'));
        } catch (\RuntimeException $e) {
            $this->flash->failure(t('Your location could not be saved.'));
        }

        $this->redirectToSettings();
    }

    /**
     * The settings form: units, and the card art when posted. Both are checked before either is saved.
     */
    public function units(): void
    {
        $this->checkCSRFForm();
        $values = $this->request->getValues();
        $units = $values['units'] ?? null;
        $art = $values['art'] ?? null;
        $userId = $this->userSession->getId();

        if (array_key_exists('art', $values) && !in_array($art, LocationStore::ARTS, true)) {
            $this->flash->failure(t('That card art is not valid.'));
            $this->redirectToSettings();
            return;
        }

        try {
            $this->windowsillLocation->setUnits($userId, is_string($units) ? $units : '');
            if ($art !== null) {
                $this->windowsillLocation->setArt($userId, $art);
            }
        } catch (\InvalidArgumentException $e) {
            $this->flash->failure($this->windowsillLocation->get($userId) === null
                ? t('Choose a location first.')
                : t('That unit is not valid.'));
        } catch (\RuntimeException $e) {
            $this->flash->failure(t('Your location could not be saved.'));
        }

        $this->redirectToSettings();
    }

    public function remove(): void
    {
        $this->checkCSRFForm();
        $this->windowsillLocation->clear($this->userSession->getId());
        $this->flash->success(t('Location removed.'));
        $this->redirectToSettings();
    }

    /**
     * The dashboard widget's refresh: GET with the reusable CSRF token, answers the widget fragment.
     */
    public function widget(): void
    {
        $this->checkReusableGETCSRFParam();
        $this->response->html($this->template->render('Windowsill:dashboard/widget', [
            'windowsill' => $this->windowsillService->refresh($this->userSession->getId()),
            'windowsill_refresh_url' => $this->windowsillService->refreshUrl(),
        ]));
    }

    private function renderSettings(string $template, array $params): void
    {
        $this->response->html($this->helper->layout->user($template, $params + [
            'user' => $this->currentUser(),
            'unit_options' => [
                'us' => t('US (°F, mph)'),
                'metric' => t('Metric (°C, km/h)'),
            ],
        ]));
    }

    private function currentUser(): array
    {
        return $this->userModel->getById($this->userSession->getId());
    }

    private function redirectToSettings(): void
    {
        $this->response->redirect($this->helper->url->to('WindowsillController', 'settings', ['plugin' => 'Windowsill']));
    }
}
