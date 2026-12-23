<?php

declare(strict_types=1);

namespace SDKClient\Authentication;

use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

final readonly class Basic implements Authentication
{
    private SensitiveParameterValue $authorization;

    public function __construct(#[SensitiveParameter] string $username, #[SensitiveParameter] string $password)
    {
        $credentials = $username . ':' . $password;
        if (str_contains($username, ':') || preg_match('/[\x00-\x1f\x7f]/', $credentials)) {
            throw new InvalidArgumentException('Invalid HTTP Basic credentials.');
        }

        $this->authorization = new SensitiveParameterValue($credentials);
    }

    public function apply(#[SensitiveParameter] Credentials $credentials): void
    {
        $credentials->basic($this->authorization->getValue());
    }
}
