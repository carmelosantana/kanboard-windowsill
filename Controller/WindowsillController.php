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
        $this->renderSettings();
    }

    /**
     * Answers the settings page with the places found, or with the reason on the field and the typed text kept.
     */
    public function search(): void
    {
        $this->checkCSRFForm();
        $query = $this->request->getValues()['q'] ?? null;
        $typed = is_string($query) && mb_check_encoding($query, 'UTF-8') ? mb_substr(trim($query), 0, 100, 'UTF-8') : '';
        // Validated before any budget is taken, so malformed posts spend nothing.
        if (!OpenMeteoClient::isValidQuery($query)) {
            $this->renderSettings($typed, null, t('Enter 2 to 100 characters.'));
            return;
        }

        $userId = $this->userSession->getId();
        $now = time();
        if (!$this->windowsillBudget->take('search_'.$userId, Budget::USER_SEARCH, 60, $now)) {
            $this->renderSettings($typed, null, t('Too many searches. Try again in a minute.'));
            return;
        }
        if (!$this->windowsillBudget->takeProviderCall($userId, $now)) {
            $this->renderSettings($typed, null, t('Weather lookups are paused for now. Try again later.'));
            return;
        }

        try {
            $places = $this->windowsillClient->searchPlaces($query);
        } catch (\InvalidArgumentException $e) {
            $this->renderSettings($typed, null, t('Enter 2 to 100 characters.'));
            return;
        } catch (ProviderException $e) {
            $this->renderSettings($typed, null, t('Place search is unavailable right now.'));
            return;
        }

        $this->renderSettings($typed, $places);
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

    /**
     * The settings page, with the state of a place search when one was just made; a scripted search gets the
     * search section alone.
     */
    private function renderSettings(string $query = '', ?array $places = null, ?string $searchError = null): void
    {
        // The page's script posts the search itself and swaps this section in; everything else gets the page.
        if ($this->request->isAjax() && $this->request->isPost()) {
            $this->response->html($this->template->render('Windowsill:settings/search', [
                'query' => $query, 'places' => $places, 'search_error' => $searchError, 'autofocus' => false,
            ]));
            return;
        }

        $userId = $this->userSession->getId();
        $this->response->html($this->helper->layout->user('Windowsill:settings/show', [
            'user' => $this->currentUser(),
            'location' => $this->windowsillLocation->get($userId),
            'art' => $this->windowsillLocation->art($userId),
            'art_options' => [
                'realistic' => t('Realistic'),
                'toon' => t('Toon'),
                'none' => t('None'),
            ],
            'unit_options' => [
                'us' => t('US (°F, mph)'),
                'metric' => t('Metric (°C, km/h)'),
            ],
            'query' => $query,
            'places' => $places,
            'search_error' => $searchError,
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
