<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Domain\Access\IssuedLink;

/**
 * Hands a freshly issued form link to the operator who issued it, and to
 * nobody and nothing else.
 *
 * WHY THIS IS NOT A SESSION FLASH, which is what it used to be. A flash is
 * written to the session store, and `SESSION_DRIVER` here is `database`. On
 * the customer-creation path the flash had to survive a redirect, so the URL
 * - the whole 43-character single-use token with it - was written into a
 * `sessions` row and stayed there until the operator's next request consumed
 * it. An operator who closed the tab, lost the connection or simply never
 * arrived left it there until the session was garbage-collected, which is up
 * to `SESSION_LIFETIME` minutes. Verified by observation, not by reading:
 * holding the redirect showed the row carrying the URL, and abandoning the
 * redirect showed it still carrying it with no further request made.
 *
 * It did not show up in a `LIKE '%/external/forms/%'` search of the column,
 * which is how it went unnoticed: the payload is JSON inside base64, and
 * json_encode escapes the slashes, so the literal route never appears in the
 * stored text.
 *
 * WHY A PROTECTED PROPERTY. Livewire serialises public properties into the
 * component snapshot and sends them to the browser on every subsequent
 * update, so a public property would mean the token travelling back and forth
 * for as long as the page stayed open. Protected properties are not
 * serialised and do not survive the request, which is exactly the lifetime
 * the plaintext should have: it is rendered into the response that issued it,
 * and then it is gone.
 *
 * The consequence for the screens that use this is that a link must be shown
 * by the SAME response that issues it. A component that redirects first has
 * nowhere to put the URL except a store, and every store outlives the
 * response.
 */
trait HandsOverIssuedLink
{
    /**
     * Not public, and not #[Locked] public either: see the class docblock.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $issuedLink = null;

    /**
     * Hold the link for this response only.
     */
    protected function handOver(IssuedLink $link, string $formName): void
    {
        $this->issuedLink = [
            'url' => $link->url,
            'form' => $formName,
            'contact' => (string) ($link->contact?->email ?? ''),
            'expires_at' => $link->expiresAt()?->format('d M Y'),
            'delivered' => $link->delivered,
        ];
    }

    /**
     * What the view renders, or null when nothing was issued in this request.
     *
     * @return array<string, mixed>|null
     */
    protected function issuedLinkForView(): ?array
    {
        return $this->issuedLink;
    }
}
