<?php
declare(strict_types=1);

namespace App\Core;

final class AsyncContext
{
    public const MODE_DOCUMENT = 'document';
    public const MODE_PARTIAL = 'partial';
    public const MODE_JSON = 'json';

    public const HEADER_ASYNC = 'X-PawCarino-Async';
    public const HEADER_TARGET = 'X-PawCarino-Target';
    public const HEADER_CURRENT_URL = 'X-PawCarino-Current-Url';
    public const HEADER_PARTIAL = 'X-PawCarino-Partial';
    public const HEADER_STATS = 'X-PawCarino-Stats';
    public const HEADER_REDIRECT = 'X-PawCarino-Redirect';

    /**
     * Classify the incoming request into one of three explicit modes:
     * - 'partial': X-PawCarino-Async: partial
     * - 'json': X-PawCarino-Async: json OR Accept containing application/json
     * - 'document': default (including bare X-Requested-With: XMLHttpRequest)
     */
    public static function mode(?array $server = null): string
    {
        $srv = $server ?? $_SERVER;
        $asyncHeader = strtolower(trim((string)($srv['HTTP_X_PAWCARINO_ASYNC'] ?? '')));
        if ($asyncHeader === self::MODE_PARTIAL) {
            return self::MODE_PARTIAL;
        }
        if ($asyncHeader === self::MODE_JSON) {
            return self::MODE_JSON;
        }

        $accept = strtolower((string)($srv['HTTP_ACCEPT'] ?? ''));
        if (str_contains($accept, 'application/json')) {
            return self::MODE_JSON;
        }

        return self::MODE_DOCUMENT;
    }

    public static function isPartialMode(?array $server = null): bool
    {
        return self::mode($server) === self::MODE_PARTIAL;
    }

    public static function isJsonMode(?array $server = null): bool
    {
        return self::mode($server) === self::MODE_JSON;
    }

    /**
     * Both partial and json modes expect structured JSON error envelopes for
     * 400/401/403/404/419/500/503 responses rather than full HTML error pages.
     */
    public static function expectsJsonError(?array $server = null): bool
    {
        return self::mode($server) !== self::MODE_DOCUMENT;
    }

    public static function isValidRegionName(string $region): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $region) === 1;
    }

    public static function requestedTarget(?array $server = null): string
    {
        $srv = $server ?? $_SERVER;
        return trim((string)($srv['HTTP_X_PAWCARINO_TARGET'] ?? ''));
    }

    /**
     * Return the validated region name if in partial mode and present in $allowedRegions;
     * otherwise return null.
     *
     * @param list<string> $allowedRegions
     */
    public static function resolveAllowedRegion(array $allowedRegions, ?array $server = null): ?string
    {
        if (!self::isPartialMode($server)) {
            return null;
        }

        $target = self::requestedTarget($server);
        if ($target === '' || !self::isValidRegionName($target)) {
            return null;
        }

        if (!in_array($target, $allowedRegions, true)) {
            return null;
        }

        return $target;
    }

    /**
     * Safely parse query parameters from X-PawCarino-Current-Url (same-origin relative path + query).
     * Rejects external origins, schemes, protocol-relative URLs, and control characters.
     *
     * @return array<string, mixed>
     */
    public static function currentQueryParams(?string $expectedPathPrefix = null, ?array $server = null): array
    {
        $srv = $server ?? $_SERVER;
        $raw = trim((string)($srv['HTTP_X_PAWCARINO_CURRENT_URL'] ?? ''));
        if ($raw === '' || strlen($raw) > 2048) {
            return [];
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $raw) === 1) {
            return [];
        }

        if (!str_starts_with($raw, '/') || str_starts_with($raw, '//')) {
            return [];
        }

        $parts = parse_url($raw);
        if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return [];
        }

        $path = (string)($parts['path'] ?? '');
        if ($path === '' || !str_starts_with($path, '/')) {
            return [];
        }

        if ($expectedPathPrefix !== null && !str_starts_with($path, $expectedPathPrefix)) {
            return [];
        }

        $query = (string)($parts['query'] ?? '');
        if ($query === '') {
            return [];
        }

        $parsed = [];
        parse_str($query, $parsed);
        return is_array($parsed) ? $parsed : [];
    }

    public static function sendNoStoreHeaders(bool $withVary = false): void
    {
        if (headers_sent()) {
            return;
        }
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
        header('Pragma: no-cache');
        if ($withVary) {
            header('Vary: ' . self::HEADER_ASYNC . ', ' . self::HEADER_TARGET . ', Accept');
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $extraHeaders
     */
    public static function emitJson(array $payload, int $status = 200, array $extraHeaders = []): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=UTF-8');
            self::sendNoStoreHeaders(false);
            foreach ($extraHeaders as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo $encoded !== false ? $encoded : '{"ok":false,"code":"encode_error","error":"Unable to encode response."}';
        exit;
    }

    /**
     * @param array<string, mixed> $extraPayload
     * @param array<string, string> $extraHeaders
     */
    public static function emitJsonError(
        string $code,
        string $error,
        int $status,
        array $extraPayload = [],
        array $extraHeaders = []
    ): never {
        self::emitJson(
            array_merge(
                [
                    'ok' => false,
                    'code' => $code,
                    'error' => $error,
                ],
                $extraPayload
            ),
            $status,
            $extraHeaders
        );
    }
}
