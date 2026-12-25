<?php

namespace Kanboard\Plugin\Windowsill\Api;

use JsonRPC\Exception\AccessDeniedException;
use Pimple\Container;

/**
 * JSON-RPC for agents and apps (spec R8): the signed-in user's own weather card.
 * Registered as callbacks, so only the methods named in Plugin are callable.
 */
final class WeatherProcedure
{
    public function __construct(private readonly Container $container)
    {
    }

    /** The card from the cache. Never calls the weather provider. */
    public function getMyWeather(): array
    {
        return $this->card($this->container['windowsillService']->cached($this->userId()));
    }

    /**
     * The same card, first fetched again when it is due. The dashboard's own limits decide when that is, so
     * asking more often costs the provider nothing.
     */
    public function refreshMyWeather(): array
    {
        return $this->card($this->container['windowsillService']->refresh($this->userId()));
    }

    /** Refuses the application token, which has no user of its own, even when a session is also present. */
    private function userId(): int
    {
        if ($this->container['api']->getUsername() === 'jsonrpc') {
            throw new AccessDeniedException();
        }
        $userId = (int) $this->container['userSession']->getId();
        if ($userId <= 0) {
            throw new AccessDeniedException();
        }

        return $userId;
    }

    /** Leaves out the coordinates. */
    private function card(array $view): array
    {
        $location = $view['location'];

        return [
            'state' => $view['state'],
            'label' => $location['label'] ?? null,
            'units' => $location['units'] ?? null,
            'art' => $view['art'],
            'fetched_at' => $view['fetched_at'],
            'forecast' => $view['forecast'],
            'almanac' => $view['almanac'],
        ];
    }
}
