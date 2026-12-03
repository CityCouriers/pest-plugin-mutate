<?php

declare(strict_types=1);

namespace Pest\Mutate;

/**
 * The clock MutationTest reads, which calls microtime() unqualified in this namespace. While a test
 * has readings in $GLOBALS['mutationClock'], microtime(true) returns them in order; otherwise it is
 * PHP's own. Declared before any test runs (tests/Helpers.php requires it), so every call resolves here.
 */
function microtime(bool $asFloat = false): string|float
{
    if ($asFloat && isset($GLOBALS['mutationClock']) && is_array($GLOBALS['mutationClock']) && $GLOBALS['mutationClock'] !== []) {
        return (float) array_shift($GLOBALS['mutationClock']);
    }

    return \microtime($asFloat);
}
