<?php

declare(strict_types=1);

/**
 * Reads a required setting from the environment.
 * Fails fast: a missing variable is a deployment error, not something to default in code.
 * The exception names the variable only, never a value.
 */
function env(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException("Missing required environment variable: $name");
    }

    return $value;
}
