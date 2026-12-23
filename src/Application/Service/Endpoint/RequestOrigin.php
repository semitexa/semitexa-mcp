<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Application\Service\Endpoint;

/**
 * Whether the page a browser sends a message from may talk to POST /mcp
 * (Streamable HTTP: an invalid Origin is answered 403, against DNS rebinding).
 *
 * An agent that is no browser sends no Origin and is not concerned. A page may
 * when it is
 *  - one CORS_ALLOW_ORIGIN names; its default `*` names nobody;
 *  - on APP_URL's origin;
 *  - on the very host it calls, over https, or on a name that never leaves the
 *    machine. Over plain http any other name may have been pointed here by
 *    whoever owns it, and Host then says that name too. A script on an https
 *    page reaches https only, and there such a name has no certificate; a form
 *    may still post to http, but carries no Authorization, without which
 *    nothing here is answered.
 *
 * The scheme is the one in Origin, which the browser writes and a page cannot.
 * How the request itself arrived says nothing: behind a proxy it is plain http.
 * A `.test` name is no exception, a private DNS may send it to another machine.
 */
final class RequestOrigin
{
    public static function isAllowed(string $origin, string $host, string $appUrl, string $corsAllowOrigin): bool
    {
        $page = self::parse($origin);
        if ($page === null) {
            return false; // `null` and the like: a page without an origin of its own
        }
        foreach ([$appUrl, ...explode(',', $corsAllowOrigin)] as $named) {
            if (self::parse($named) === $page) {
                return true;
            }
        }
        [$scheme, $name] = $page;

        return ($scheme === 'https' || self::staysOnTheMachine($name))
            && self::parse($scheme . '://' . trim($host)) === $page;
    }

    /** @return array{string, string, int}|null scheme, host and port of an http(s) address */
    private static function parse(string $url): ?array
    {
        $url = strtolower(trim($url));
        // No user, no space: `https://site.example@evil.example` is evil.example's.
        if (preg_match('/[\s@\\\\]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }

        return [$parts['scheme'], $parts['host'], $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)];
    }

    private static function staysOnTheMachine(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.localhost');
    }
}
