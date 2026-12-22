<?php

declare(strict_types=1);

namespace SDKClient\Authentication;

use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

final readonly class ApiKey implements Authentication
{
    private string $name;
    private SensitiveParameterValue $key;

    /** @param 'header'|'query'|'cookie' $location */
    private function __construct(
        private string $location,
        string $name,
        #[SensitiveParameter] string $key,
    ) {
        if ($name === '' || $key === '' || preg_match('/[\x00-\x1f\x7f]/', $name . $key)) {
            throw new InvalidArgumentException('Invalid API key name or value.');
        }

        if ($location === 'header' && (!preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", $name)
            || in_array(strtolower($name), ['host', 'content-length', 'transfer-encoding', 'proxy-authorization'], true))) {
            throw new InvalidArgumentException('Invalid API key header.');
        }
        if ($location !== 'header') {
            $name = rawurlencode($name);
            $key = rawurlencode($key);
        }

        $this->name = $name;
        $this->key = new SensitiveParameterValue($key);
    }

    public static function header(string $name, #[SensitiveParameter] string $key): self
    {
        return new self('header', $name, $key);
    }

    public static function query(string $name, #[SensitiveParameter] string $key): self
    {
        return new self('query', $name, $key);
    }

    public static function cookie(string $name, #[SensitiveParameter] string $key): self
    {
        return new self('cookie', $name, $key);
    }

    public function apply(#[SensitiveParameter] Credentials $credentials): void
    {
        $key = $this->key->getValue();
        match ($this->location) {
            'header' => $credentials->header($this->name, $key),
            'query' => $credentials->query($this->name, $key),
            'cookie' => $credentials->cookie($this->name, $key),
        };
    }
}
