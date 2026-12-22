<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | The public health check
    |--------------------------------------------------------------------------
    |
    | The Manufacturing Business Health Check 360° is answered from ONE
    | permanent public address, printed on a QR code (ADR-020). Nothing here
    | can widen what that page can reach, because it reaches nothing: a visitor
    | can see a blank form and post one, and no stored record of any kind is
    | readable through it.
    |
    | There is deliberately no "enabled" switch. A printed QR code cannot be
    | recalled, so a flag that turns the page off would turn printed material
    | into a dead link with no way to tell anybody. If the instrument has to be
    | withdrawn, that is a deployment decision, not a config toggle.
    |
    */

    'public_form' => [

        /*
        |----------------------------------------------------------------------
        | Rate limits, per IP, per minute
        |----------------------------------------------------------------------
        |
        | THESE ARE DELIBERATELY HIGH, and the reason is NAT. This form's whole
        | purpose is to be scanned by a queue of people standing in one
        | exhibition hall on one venue's WiFi, which the server sees as one IP
        | address. A limit tuned for "one human, one browser" would turn the
        | fifteenth visitor at a stall into a 429 - and nobody on the stand
        | would ever find out why the leads stopped.
        |
        | Opening is cheaper than submitting and is allowed more often: a
        | visitor reloads, shares the link, or scans twice.
        |
        | This bounds VOLUME only. It is not a security control, because there
        | is nothing here to guess: no token, no id, no record to enumerate.
        |
        */
        'open_per_minute' => (int) env('VISITOR_FORM_OPEN_PER_MINUTE', 120),

        'submit_per_minute' => (int) env('VISITOR_FORM_SUBMIT_PER_MINUTE', 40),

    ],

];
