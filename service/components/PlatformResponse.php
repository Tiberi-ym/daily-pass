<?php

declare(strict_types=1);

namespace app\components;

/** What came back from a platform call, including "nothing came back". */
final class PlatformResponse
{
    /**
     * @param int|null $httpStatus null when no HTTP response was received (timeout, network error)
     * @param array $data the decoded JSON body; [] when the body was missing or not a JSON object
     */
    public function __construct(
        public readonly ?int $httpStatus,
        public readonly array $data,
        public readonly ?string $error = null,
    ) {
    }

    public static function transportError(string $error): self
    {
        return new self(null, [], $error);
    }

    public function statusCode(): ?string
    {
        $code = $this->data['statusCode'] ?? null;

        return is_string($code) ? $code : null;
    }
}
