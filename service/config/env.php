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

/** A required whole number of at least 1 (limits, counts); "0" or "3x" is a deployment error too. */
function envPositiveInt(string $name): int
{
    $value = env($name);
    if (preg_match('/^[1-9]\d{0,8}$/D', $value) !== 1) {
        throw new RuntimeException("Environment variable $name must be a whole number of at least 1");
    }

    return (int) $value;
}
