<?php

namespace Kanboard\Plugin\Windowsill\Api;

use JsonRPC\Exception\AccessDeniedException;
use Pimple\Container;

/**
 * JSON-RPC for agents (spec R8): the signed-in user's own weather card, read from the cache.
 * Registered as callbacks, so only the methods named in Plugin are callable.
 */
final class WeatherProcedure
{
    public function __construct(private readonly Container $container)
    {
    }

    /**
     * Never calls the weather provider and never returns coordinates. Refuses the application token, which
     * has no user of its own, even when a session is also present.
     */
    public function getMyWeather(): array
    {
        if ($this->container['api']->getUsername() === 'jsonrpc') {
            throw new AccessDeniedException();
        }
        $userId = (int) $this->container['userSession']->getId();
        if ($userId <= 0) {
            throw new AccessDeniedException();
        }

        $view = $this->container['windowsillService']->cached($userId);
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
