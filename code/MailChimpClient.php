<?php

namespace Swordfox\UserForms;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A small Mailchimp Marketing API v3 client, covering only the calls this module makes.
 *
 * Replaces drewm/mailchimp-api, which is no longer maintained and calls curl_close(),
 * deprecated in PHP 8.5. Behaves the same way: a call returns the decoded JSON response
 * (or false), never throws, and success() reports whether the last call returned a 2xx status.
 */
class MailChimpClient
{
    use Injectable;

    public const TIMEOUT = 10;

    private string $apiKey;

    private ?string $endpoint = null;

    private bool $requestSuccessful = false;

    private string $lastError = '';

    private ?HttpClientInterface $httpClient;

    public function __construct(?string $apiKey, ?HttpClientInterface $httpClient = null)
    {
        $this->apiKey = (string) $apiKey;
        $this->httpClient = $httpClient;

        // The data centre is the part of the key after the dash, for example "us8".
        if (preg_match('/-([a-z0-9]+)$/i', $this->apiKey, $matches)) {
            $this->endpoint = 'https://' . strtolower($matches[1]) . '.api.mailchimp.com/3.0';
        }
    }

    /**
     * Convert an email address into the subscriber hash Mailchimp uses in member URLs.
     */
    public static function subscriberHash(string $email): string
    {
        return md5(strtolower($email));
    }

    public function success(): bool
    {
        return $this->requestSuccessful;
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function get(string $method, array $args = [], int $timeout = self::TIMEOUT): array|false
    {
        return $this->request('GET', $method, $args, $timeout);
    }

    public function post(string $method, array $args = [], int $timeout = self::TIMEOUT): array|false
    {
        return $this->request('POST', $method, $args, $timeout);
    }

    public function patch(string $method, array $args = [], int $timeout = self::TIMEOUT): array|false
    {
        return $this->request('PATCH', $method, $args, $timeout);
    }

    private function request(string $verb, string $method, array $args, int $timeout): array|false
    {
        $this->requestSuccessful = false;
        $this->lastError = '';

        if (!$this->endpoint) {
            $this->lastError = 'Invalid Mailchimp API key supplied.';
            return false;
        }

        $options = [
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'apikey ' . $this->apiKey,
            ],
            'timeout' => $timeout,
            'max_duration' => $timeout,
        ];
        if ($verb === 'GET') {
            if ($args) {
                $options['query'] = $args;
            }
        } else {
            $options['json'] = $args;
        }

        try {
            $response = $this->getHttpClient()->request($verb, $this->endpoint . '/' . ltrim($method, '/'), $options);
            $status = $response->getStatusCode();
            // false: don't throw on 4xx/5xx, Mailchimp explains errors in the body.
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            $this->lastError = $e->getMessage();
            $this->log($verb, $method, $this->lastError);
            return false;
        }

        $decoded = json_decode($body, true);
        $result = is_array($decoded) ? $decoded : false;

        if ($status >= 200 && $status <= 299) {
            $this->requestSuccessful = true;
            return $result === false ? [] : $result;
        }

        $this->lastError = is_array($result) && isset($result['detail'])
            ? sprintf('%d: %s', $status, $result['detail'])
            : sprintf('HTTP %d from Mailchimp.', $status);

        // A 400 for an existing member is expected and handled by the caller, so isn't logged.
        if (!($status === 400 && is_array($result) && ($result['title'] ?? '') === 'Member Exists')) {
            $this->log($verb, $method, $this->lastError);
        }

        return $result;
    }

    private function getHttpClient(): HttpClientInterface
    {
        if (!$this->httpClient) {
            $this->httpClient = HttpClient::create();
        }
        return $this->httpClient;
    }

    private function log(string $verb, string $method, string $message): void
    {
        // Strip anything after a "?" so query strings never reach the log.
        $path = strtok($method, '?');
        Injector::inst()->get(LoggerInterface::class)->warning(
            sprintf('Mailchimp %s %s failed: %s', $verb, $path, $message)
        );
    }
}
