<?php

declare(strict_types=1);

namespace DeltaQa\Vision;

/**
 * The Vision gate of one Delta-QA server: one method per route of openapi/v1.yaml the SDK calls — the gate of every
 * Vision SDK. The key leaves only in the Authorization header, taken out of every text an error shows.
 *
 * @internal
 */
final class VisionGate
{
    public const API_PATH = '/api/vision/v1';
    public const API_KEY_VARIABLE = 'DELTAQA_API_KEY';
    public const SERVER_URL_VARIABLE = 'DELTAQA_SERVER_URL';
    public const SAAS_SERVER_URL = 'https://api.delta-qa.com';
    private const KEY_SHOWN_AS = '[API key]';

    private function __construct(public readonly string $serverUrl, private readonly string $apiKey)
    {
    }

    /** @param array<string, string> $env */
    public static function fromEnvironment(array $env): self
    {
        return new self(self::serverUrlOf($env), self::apiKeyOf($env));
    }

    /** @param array<string, string> $env */
    public static function apiKeyOf(array $env): string
    {
        $variable = self::API_KEY_VARIABLE;
        if (!array_key_exists($variable, $env)) {
            throw new DeltaQaConfigurationException("No Delta-QA API key: set $variable to an API key of your workspace — Settings → Workspace → API keys in Delta-QA", $variable);
        }
        $key = $env[$variable];
        if ($key === '') {
            throw new DeltaQaConfigurationException("$variable is set but empty: give it an API key of your workspace", $variable);
        }
        if (preg_match('/^[\x21-\x7e]+$/', $key) !== 1) {
            throw new DeltaQaConfigurationException("$variable holds a character an HTTP header cannot carry (a space, a line break…): give it the key alone", $variable);
        }
        return $key;
    }

    /** @param array<string, string> $env */
    public static function serverUrlOf(array $env): string
    {
        if (!array_key_exists(self::SERVER_URL_VARIABLE, $env)) {
            return self::SAAS_SERVER_URL;
        }
        $value = $env[self::SERVER_URL_VARIABLE];
        $parsed = parse_url($value);
        if (!is_array($parsed) || !in_array($parsed['scheme'] ?? '', ['http', 'https'], true) || ($parsed['host'] ?? '') === '') {
            throw new DeltaQaConfigurationException(sprintf('%s is not an http(s) address: "%s" — give the root of the Delta-QA server, e.g. %s',
                self::SERVER_URL_VARIABLE, $value, self::SAAS_SERVER_URL), self::SERVER_URL_VARIABLE);
        }
        return rtrim($value, '/');
    }

    public function __toString(): string
    {
        return "VisionGate({$this->serverUrl})";
    }

    /** The key never shows in a dump of the gate. */
    public function __debugInfo(): array
    {
        return ['serverUrl' => $this->serverUrl];
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function openLaunch(array $request): array
    {
        return $this->json(...$this->call('POST', '/launches', Json::encode($request), 'application/json'));
    }

    /** @param list<string> $sha256 @return list<string> */
    public function declareResources(array $sha256): array
    {
        return $this->json(...$this->call('POST', '/resources/missing', Json::encode(['sha256' => $sha256]), 'application/json'))['sha256'];
    }

    public function sendResource(string $sha256, string $contentType, string $data, string $url): void
    {
        $this->call('PUT', '/resources/' . rawurlencode($sha256), $data, $contentType, "the resource $url");
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function addCheck(string $launchId, array $request): array
    {
        return $this->json(...$this->call('POST', '/launches/' . rawurlencode($launchId) . '/checks', Json::encode($request), 'application/json'));
    }

    public function closeLaunch(string $launchId): void
    {
        $this->call('POST', '/launches/' . rawurlencode($launchId) . '/close', null, null);
    }

    /** @return array<string, mixed> */
    public function readLaunch(string $launchId, float $timeoutS): array
    {
        return $this->json(...$this->call('GET', '/launches/' . rawurlencode($launchId), null, null, null, $timeoutS));
    }

    /** @return array{string, string, int, string} */
    private function call(string $method, string $path, ?string $body, ?string $contentType, ?string $subject = null, float $timeoutS = 300.0): array
    {
        $url = $this->serverUrl . self::API_PATH . $path;
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->apiKey, 'Expect:'];
        if ($contentType !== null) {
            $headers[] = "Content-Type: $contentType";
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT_MS => (int) ($timeoutS * 1000),
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $text = curl_exec($curl);
        if ($text === false) {
            throw new DeltaQaUnreachableException($this->shown("Delta-QA unreachable: $method $url — " . curl_error($curl)));
        }
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $shownPath = (string) parse_url($url, PHP_URL_PATH);
        if ($status < 200 || $status >= 300) {
            throw $this->refusal($method, $shownPath, $status, $text, $subject);
        }
        return [$method, $shownPath, $status, $text];
    }

    /** @return array<string, mixed> */
    private function json(string $method, string $path, int $status, string $text): array
    {
        try {
            $read = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // The parsing error quotes nothing of the body; the message shows the body, the key taken out.
            throw new DeltaQaApiException($this->shown("Delta-QA answered $method $path with HTTP $status and a body that is not JSON — $text"), $status);
        }
        if (!is_array($read)) {
            throw new DeltaQaApiException($this->shown("Delta-QA answered $method $path with HTTP $status and a body that is not a JSON object — $text"), $status);
        }
        return $read;
    }

    public function refusal(string $method, string $path, int $status, string $text, ?string $subject): DeltaQaApiException
    {
        $about = $subject === null ? '' : " ($subject)";
        $prefix = "Delta-QA refused $method $path$about: HTTP $status";
        $body = json_decode($text, true);
        if (!is_array($body) || !is_string($body['code'] ?? null)) {
            return new DeltaQaApiException($this->shown("$prefix — $text"), $status);
        }
        $params = is_array($body['params'] ?? null) ? $body['params'] : [];
        $details = $params === [] ? '' : ' ' . Json::encode($params);
        $meaning = isset($body['message']) ? " — {$body['message']}" : '';
        $ticket = isset($body['ticket']) ? " (ticket {$body['ticket']})" : '';
        return new DeltaQaApiException($this->shown("$prefix {$body['code']}$meaning$details$ticket"), $status, $body['code'], $body['ticket'] ?? null, $params);
    }

    private function shown(string $text): string
    {
        return str_replace($this->apiKey, self::KEY_SHOWN_AS, $text);
    }
}

/** @internal JSON as every SDK writes it: texts and slashes as they are. */
final class Json
{
    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
