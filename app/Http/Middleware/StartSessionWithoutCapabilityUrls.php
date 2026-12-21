<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Str;

/**
 * Keeps a capability-bearing URL out of session storage (ADR-022).
 *
 * THE DEFECT. `StartSession::storeCurrentUrl()` records `$request->fullUrl()`
 * under `_previous.url` for every GET that resolves to a route, so that
 * `back()` and the "intended" redirect have somewhere to go. For the external
 * participant form that URL *is* the credential: `/external/forms/{token}`
 * carries the plaintext single-use token, and `SESSION_DRIVER` here is
 * `database`. A recipient opening their link therefore wrote the live token
 * into a `sessions` row, which is the one thing `access_grants` storing only a
 * SHA-256 hash exists to prevent. Observed in an isolated database: the
 * recipient's row carried `_previous.url`, 80 characters, the 43-character
 * token among them.
 *
 * WHY A REPLACEMENT RATHER THAN A ROUTE MIDDLEWARE. `storeCurrentUrl()` runs
 * after the inner pipeline has returned and immediately before the session is
 * saved:
 *
 *     $response = $next($request);     // every route middleware has finished
 *     $this->storeCurrentUrl(...);     // <- the write
 *     $this->addCookieToResponse(...);
 *     $this->saveSession($request);    // <- persisted here
 *
 * There is no point after that write and before the save that a route-scoped
 * middleware can reach, so anything appended to the route group would be
 * overwritten a moment later. The write has to be prevented where it happens.
 * The replacement is therefore installed for the web group, and SCOPED BY
 * ROUTE: for every route but the ones named below it defers to the framework
 * unchanged.
 *
 * WHY SKIPPING IS SAFE HERE. `_previous.url` has exactly two consumers -
 * `back()`/`redirect()->back()` and the intended-URL redirect after a login -
 * and the external form surface uses neither. It renders its own validation
 * state rather than redirecting back (`ExternalFormController::store()`
 * returns the form directly when a required answer is missing), its save path
 * redirects to a named route it builds from the token it was given, and a
 * recipient never logs in, so there is no intended URL to come back to. The
 * framework already skips this write for AJAX, prefetch and precognitive
 * requests, so a GET that does not update the previous URL is an ordinary
 * state for the application to be in.
 *
 * WHAT IT DOES NOT TOUCH. The session still starts, still persists, and still
 * carries the CSRF token, so the form's POST is still protected. Nothing about
 * the grant changes: expiry, single use, revocation and scope are the
 * service's, not this middleware's.
 */
class StartSessionWithoutCapabilityUrls extends StartSession
{
    /**
     * Routes whose URL is itself a credential.
     *
     * By name, not by path: a renamed prefix should not silently reopen this,
     * and `ExternalFormSessionExposureTest` asserts the names resolve.
     *
     * @var array<int, string>
     */
    public const CAPABILITY_ROUTES = [
        'external.forms.show',
        'external.forms.store',
    ];

    /**
     * Store the current URL, unless it is the credential.
     *
     * Also clears an existing grant-bearing previous URL, so that a session
     * which already carries one from before this middleware existed stops
     * carrying it at its next request rather than at its expiry.
     */
    protected function storeCurrentUrl(Request $request, $session)
    {
        if (! $this->isCapabilityRoute($request)) {
            parent::storeCurrentUrl($request, $session);

            return;
        }

        $previous = $session->get('_previous.url');

        if (is_string($previous) && $this->looksLikeACapabilityUrl($previous)) {
            $session->forget('_previous');
        }
    }

    private function isCapabilityRoute(Request $request): bool
    {
        $route = $request->route();

        return $route !== null && in_array((string) $route->getName(), self::CAPABILITY_ROUTES, true);
    }

    /**
     * Whether a stored URL points at one of the capability routes.
     *
     * The prefix is read off the route table rather than written out here, so
     * renaming the prefix cannot leave this looking for a path that no longer
     * exists.
     */
    private function looksLikeACapabilityUrl(string $url): bool
    {
        $path = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');

        foreach (self::CAPABILITY_ROUTES as $name) {
            $route = app('router')->getRoutes()->getByName($name);

            if ($route === null) {
                continue;
            }

            // "external/forms/{token}" -> "/external/forms/"
            $prefix = '/'.ltrim(Str::before($route->uri(), '{'), '/');

            if ($prefix !== '/' && str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
