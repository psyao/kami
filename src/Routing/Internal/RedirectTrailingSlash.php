<?php

declare(strict_types=1);

namespace Psyao\Kami\Routing\Internal;

use Closure;
use Illuminate\Http\Request;
use Psyao\Kami\Sites\Internal\Site;
use Symfony\Component\HttpFoundation\Response;

/**
 * One 301 from an address Kami answers 200, sent with a trailing slash, to its canonical form (ADR 0008).
 * Once the page has answered: a Redirect, a 410 and a 404 stay what they are, so a slash never reveals a hidden Entry's address. After the `kami` group on the Entry and Feed routes alone, both GET, so the 301 carries the front's headers and `CachePages`, which stores 200s alone, never keeps a slashed address.
 *
 * @internal
 */
final class RedirectTrailingSlash
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->getPathInfo();

        if ($path === '/' || ! str_ends_with($path, '/')) {
            return $next($request);
        }

        // Flash data lives one request, and this one shows nothing: read before the page, which may pull it as Inertia does, and flashed again for the page the visitor will see (#718).
        $flash = [];

        foreach (array_filter($request->hasSession() ? (array) $request->session()->get('_flash.old') : [], is_string(...)) as $key) {
            $flash[$key] = $request->session()->get($key);
        }

        $response = $next($request);

        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        foreach ($flash as $key => $value) {
            $request->session()->flash($key, $value);
        }

        $site = Site::current();
        // As sent: Symfony's getQueryString() would reorder it.
        $query = $request->server->getString('QUERY_STRING');

        // Under the Site's URL, as a Redirect to an Entry is: never the request's own host.
        return redirect()->away($site->url($site->currentLocale(), Path::requested($request)) . ($query === '' ? '' : "?{$query}"), 301);
    }
}
