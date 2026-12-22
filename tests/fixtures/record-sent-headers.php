<?php

/**
 * Records each header() call Jagua makes, in place of sending it
 *
 * Jagua calls header() unqualified, so PHP looks for it in the Matecat\Jagua namespace first. Require this file only
 * in a test that runs in a separate process: the function stays defined until the process ends.
 */

declare(strict_types=1);

namespace Matecat\Jagua;

function header(string $line, bool $replace = true): void
{
    $GLOBALS['jagua_sent_headers'][] = [$line, $replace];
}
