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
        $response = $next($request);
        $path = $request->getPathInfo();

        if ($path === '/' || ! str_ends_with($path, '/') || $response->getStatusCode() !== 200) {
            return $response;
        }

        // Flash data lives one request: this one shows nothing, so it is kept for the page the visitor will see (#718).
        if ($request->hasSession()) {
            $request->session()->reflash();
        }

        $site = Site::current();
        // As sent: Symfony's getQueryString() would reorder it.
        $query = $request->server->getString('QUERY_STRING');

        // Under the Site's URL, as a Redirect to an Entry is: never the request's own host.
        return redirect()->away($site->url($site->currentLocale(), Path::requested($request)) . ($query === '' ? '' : "?{$query}"), 301);
    }
}
