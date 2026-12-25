<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The deployment screen is a door to the server from inside the product, so it stays nonexistent —
 * not forbidden — until DEPLOY_UI_ENABLED is set. The 404 is deliberate: it does not tell whoever
 * is trying doors that there is one here at all.
 *
 * Hiding is pointless if a search engine's index undoes it: a page open without an account gets
 * crawled and indexed, turning the hidden door into a search result for the site's name. So every
 * response of these routes is stamped with X-Robots-Tag.
 */
class EnsureDeployUiEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('deploy.ui.enabled'), 404);

        $response = $next($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        return $response;
    }
}
