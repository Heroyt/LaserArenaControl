<?php

declare(strict_types=1);

namespace App\Services\Mercure;

use CurlHandle;
use Lsr\Core\Config;
use Psr\Log\LoggerInterface;
use Redis;
use SensitiveParameter;
use Throwable;

/**
 * Publishes updates to the Mercure hub of the arena, which sends them on to the browsers (LAC-23, D-35).
 *
 * An update is never worth a request or an import: {@see publish()} does not throw and gives up quickly. After a
 * failure the hub is left alone for a few seconds by all workers (a mark in Redis), separately for the live topics and
 * the rest, so a hub that hangs delays at most one publish of each in that time.
 *
 * Configuration (environment): `MERCURE_PUBLISHER_JWT_KEY` (the hub's key; without it nothing is published, there is
 * no default), `MERCURE_URL` (the hub as LAC reaches it), `MERCURE_PUBLIC_URL` (the hub as browsers reach it).
 */
class MercureHub
{
    /** `MERCURE_TRUSTED_ISSUERS` of the hub */
    public const string ISSUER = 'urn:laser-arena-control';
    /** `resource_identifier` of the hub; only an identifier, nothing is ever requested from it */
    public const string AUDIENCE = 'https://laser-arena-control.invalid/mercure';
    public const string DEFAULT_URL = 'http://mercure/.well-known/mercure';
    public const string DEFAULT_PUBLIC_URL = '/.well-known/mercure';

    private const string UNAVAILABLE_KEY = 'mercure-unavailable';
    private const string NOT_CONFIGURED_KEY = 'mercure-not-configured';
    private const int PAUSE_SECONDS = 10;
    private const int CONNECT_TIMEOUT_MS = 100;
    private const int TIMEOUT_MS = 250;

    /** Kept for the connection reuse: a batch of live events publishes many updates. */
    private ?CurlHandle $curl = null;

    public function __construct(
        private readonly Config          $config,
        private readonly Redis           $redis,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The URL a browser subscribes to for a topic.
     */
    public function subscribeUrl(string $topic): string {
        $url = $this->env('MERCURE_PUBLIC_URL', self::DEFAULT_PUBLIC_URL);

        return $url . (str_contains($url, '?') ? '&' : '?') . 'match=' . rawurlencode($topic);
    }

    /**
     * @param array<string, mixed> $data Sent as JSON
     *
     * @return bool Whether the hub took the update
     */
    public function publish(string $topic, array $data): bool {
        try {
            $key = $this->env('MERCURE_PUBLISHER_JWT_KEY', '');
            if ($key === '') {
                if ($this->redis->set(self::NOT_CONFIGURED_KEY, '1', ['nx', 'ex' => 3600])) {
                    $this->logger->warning('Mercure: MERCURE_PUBLISHER_JWT_KEY is not set, events are not published.');
                }
                return false;
            }
            // The live hits and the events of the arena pause apart: a slow hit must not silence a `game-imported`.
            $pauseKey = self::UNAVAILABLE_KEY . (str_starts_with($topic, 'lac/live/') ? '-live' : '');
            if ($this->redis->get($pauseKey) !== false) {
                return false;
            }

            $error = $this->post(
                $this->env('MERCURE_URL', self::DEFAULT_URL),
                $this->token($key),
                http_build_query([
                    'topic' => $topic,
                    'data'  => json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                ]),
            );
            if ($error === null) {
                return true;
            }

            $this->redis->setex($pauseKey, self::PAUSE_SECONDS, '1');
            $this->logger->warning('Mercure: the hub did not take an update.', ['topic' => $topic, 'error' => $error]);
        } catch (Throwable $e) {
            $this->logger->warning('Mercure: failed to publish an update.', ['topic' => $topic, 'exception' => $e]);
        }

        return false;
    }

    /**
     * @param non-empty-string $url
     *
     * @return string|null What went wrong, null when the hub accepted the update
     */
    private function post(string $url, #[SensitiveParameter] string $token, string $body): ?string {
        $this->curl ??= curl_init();
        curl_setopt_array($this->curl, [
            CURLOPT_URL               => $url,
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => $body,
            CURLOPT_HTTPHEADER        => ['Authorization: Bearer ' . $token, 'Expect:'],
            CURLOPT_RETURNTRANSFER    => true,
            // The hub is in the arena: never through a proxy of the environment.
            CURLOPT_PROXY             => '',
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_CONNECTTIMEOUT_MS => self::CONNECT_TIMEOUT_MS,
            CURLOPT_TIMEOUT_MS        => self::TIMEOUT_MS,
        ]);

        if (curl_exec($this->curl) === false) {
            return curl_error($this->curl);
        }
        $status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);

        return $status >= 200 && $status < 300 ? null : 'HTTP ' . $status;
    }

    /**
     * A short-lived access token (RFC 9068), signed with the publisher key, that may publish any topic.
     */
    private function token(#[SensitiveParameter] string $key): string {
        $now = time();
        $unsigned = $this->base64Url(json_encode(['alg' => 'HS256', 'typ' => 'at+jwt'], JSON_THROW_ON_ERROR))
            . '.' . $this->base64Url(
                json_encode([
                    'iss'                   => self::ISSUER,
                    'sub'                   => self::ISSUER,
                    'client_id'             => self::ISSUER,
                    'aud'                   => self::AUDIENCE,
                    'iat'                   => $now,
                    'exp'                   => $now + 60,
                    'jti'                   => bin2hex(random_bytes(16)),
                    'authorization_details' => [
                        [
                            'type'    => 'https://mercure.rocks/authorization-detail',
                            'actions' => ['publish'],
                            'topics'  => [['match' => '*']],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
            );

        return $unsigned . '.' . $this->base64Url(hash_hmac('sha256', $unsigned, $key, true));
    }

    private function base64Url(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @template T of string
     *
     * @param T $default
     *
     * @return non-empty-string|T
     */
    private function env(string $name, string $default): string {
        $value = $this->config->getConfig('ENV')[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
