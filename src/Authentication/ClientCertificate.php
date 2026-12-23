<?php

declare(strict_types=1);

namespace SDKClient\Authentication;

use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

/** PEM identity for an HTTPS request. The key may be in the certificate file. */
final readonly class ClientCertificate implements Authentication
{
    private ?SensitiveParameterValue $password;

    public function __construct(
        private string $certificate,
        private ?string $privateKey = null,
        #[SensitiveParameter] ?string $password = null,
    ) {
        foreach ([$certificate, $privateKey] as $path) {
            if ($path !== null && ($path === '' || strpbrk($path, "\0\r\n") !== false)) {
                throw new InvalidArgumentException('Invalid certificate or key path.');
            }
        }
        $this->password = $password === null ? null : new SensitiveParameterValue($password);
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    public function apply(Credentials $credentials): void
    {
        $credentials->certificate($this);
    }

    /**
     * @internal
     * @return array<int, string>
     */
    public function options(): array
    {
        $options = [CURLOPT_SSLCERT => $this->certificate];
        if ($this->privateKey !== null) {
            $options[CURLOPT_SSLKEY] = $this->privateKey;
        }
        if ($this->password !== null) {
            $options[CURLOPT_KEYPASSWD] = $this->password->getValue();
        }
        return $options;
    }
}
