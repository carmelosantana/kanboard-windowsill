<?php

namespace Kanboard\Plugin\Windowsill\Model;

use Pimple\Container;

/**
 * The plugin's only outbound transport: HTTPS GET to four fixed Open-Meteo hosts, never following a
 * redirect, bounded in time and size. Every failure is a ProviderException with a fixed message
 * (never the URL), and nothing is logged here: OpenMeteoClient owns the one fixed warning.
 *
 * Test stacks only: with a fixture URL, each allowed request goes to that one server instead, the Open-Meteo host
 * kept as the first path segment (https://api.open-meteo.com/v1/forecast?x becomes <fixture>/api.open-meteo.com/v1/forecast?x).
 * The URL is checked against the four hosts as before; nothing else is reachable through it.
 */
class HttpsFetcher
{
    const ALLOWED_HOSTS = ['api.open-meteo.com', 'geocoding-api.open-meteo.com', 'air-quality-api.open-meteo.com', 'archive-api.open-meteo.com'];
    const TIMEOUT = 5;
    const CONNECT_TIMEOUT = 3;
    const MAX_BYTES = 65536;
    const USER_AGENT = 'Kanboard-Windowsill';
    const FIXTURE_ENV = 'WINDOWSILL_FIXTURE_URL';

    public function __construct(Container $container, private ?string $fixtureUrl = null)
    {
    }

    /**
     * WINDOWSILL_FIXTURE_URL from the process environment only (php-fpm passes it with an env[] line), never from a
     * request or a setting, so only whoever runs the server can turn it on. Null when unset or empty.
     */
    public static function fixtureUrlFromEnvironment(): ?string
    {
        $value = getenv(self::FIXTURE_ENV, true);
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return string the body of an HTTP 200 response
     * @throws ProviderException
     */
    public function get(string $url): string
    {
        // Control characters and whitespace never belong in our URLs; curl rejects a NUL with a ValueError.
        $parts = preg_match('/[\x00-\x20\x7f]/', $url) ? false : parse_url($url);
        if (!is_array($parts) || !$this->isAllowed($parts)) {
            throw new ProviderException('Provider URL is not allowed');
        }
        $fixture = $this->fixtureOrigin();
        if ($fixture === null) {
            return $this->transfer($url, $this->protocols());
        }
        $target = $fixture.'/'.strtolower($parts['host']).($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        return $this->transfer($target, 'http,https', true);
    }

    /**
     * The fixture's scheme, host and port, or null when off. Anything more than an origin fails closed.
     */
    private function fixtureOrigin(): ?string
    {
        if ($this->fixtureUrl === null || $this->fixtureUrl === '') {
            return null;
        }
        $parts = preg_match('/[\x00-\x20\x7f\\\\]/', $this->fixtureUrl) ? false : parse_url($this->fixtureUrl);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '/', ['', '/'], true)) {
            throw new ProviderException('Provider fixture URL is not valid');
        }
        return $scheme.'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    protected function isAllowed(array $parts): bool
    {
        return strtolower($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower($parts['host'] ?? ''), self::ALLOWED_HOSTS, true)
            && !isset($parts['user']) && !isset($parts['pass'])
            && ($parts['port'] ?? 443) === 443;
    }

    /**
     * Comma-separated curl protocol names for the request and any redirect.
     */
    protected function protocols(): string
    {
        return 'https';
    }

    protected function timeout(): int
    {
        return self::TIMEOUT;
    }

    private function transfer(string $url, string $protocols, bool $fixture = false): string
    {
        if (!function_exists('curl_init')) {
            throw new ProviderException('Provider transport is unavailable');
        }

        $body = '';
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_TIMEOUT => $this->timeout(),
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            // Returning fewer bytes than given aborts the transfer.
            CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        self::limitProtocols($curl, $protocols);

        // TLS as core's Client::doRequestWithCurl applies it.
        if (HTTP_VERIFY_SSL_CERTIFICATE === false) {
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
        }
        curl_setopt_array($curl, self::proxyOptionsFor(
            $fixture, HTTP_PROXY_HOSTNAME, HTTP_PROXY_PORT, HTTP_PROXY_EXCLUDE, HTTP_PROXY_USERNAME, HTTP_PROXY_PASSWORD
        ));

        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        unset($curl);

        if ($ok === false) {
            throw new ProviderException('Provider request failed');
        }
        if ($status !== 200) {
            throw new ProviderException('Provider returned an unexpected status');
        }
        return $body;
    }

    /**
     * A fixture request never goes through a proxy, the admin's included: it is meant for one local server only.
     */
    public static function proxyOptionsFor(bool $fixture, string $host, string $port, string $exclude, string $username, string $password): array
    {
        return $fixture
            ? [CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*']
            : self::proxyOptions($host, $port, $exclude, $username, $password);
    }

    /**
     * Only the admin's proxy (Kanboard's HTTP_PROXY_* settings) is ever used. With none configured,
     * every proxy is off: left unset, libcurl reads https_proxy, HTTPS_PROXY and all_proxy from the
     * environment. An empty CURLOPT_PROXY disables them and NOPROXY '*' bypasses any that remain.
     */
    public static function proxyOptions(string $host, string $port, string $exclude, string $username, string $password): array
    {
        if ($host === '') {
            return [CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*'];
        }
        $options = [CURLOPT_PROXY => $host, CURLOPT_PROXYPORT => $port, CURLOPT_NOPROXY => $exclude];
        if ($username !== '') {
            $options[CURLOPT_PROXYAUTH] = CURLAUTH_BASIC;
            $options[CURLOPT_PROXYUSERPWD] = $username.':'.$password;
        }
        return $options;
    }

    /**
     * CURLOPT_*_PROTOCOLS_STR needs curl 7.85; older builds take the CURLPROTO_* bitmask.
     */
    private static function limitProtocols(\CurlHandle $curl, string $protocols): void
    {
        if (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            curl_setopt($curl, CURLOPT_PROTOCOLS_STR, $protocols);
            curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS_STR, $protocols);
            return;
        }
        $mask = 0;
        foreach (explode(',', $protocols) as $name) {
            $mask |= constant('CURLPROTO_'.strtoupper(trim($name)));
        }
        curl_setopt($curl, CURLOPT_PROTOCOLS, $mask);
        curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS, $mask);
    }
}
