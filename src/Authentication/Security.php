<?php

declare(strict_types=1);

namespace SDKClient\Authentication;

use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;

/** Named credentials available to a client. Only the selected alternative is sent. */
final readonly class Security
{
    /** @param array<string, Authentication> $schemes */
    public function __construct(#[\SensitiveParameter] private array $schemes = []) {}

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    /**
     * @internal Called only after the destination has been approved.
     * @param list<array<string, list<string>>> $requirements Alternatives in order. All schemes in one entry must match.
     */
    public function credentials(RequestInterface $request, array $requirements): ?Credentials
    {
        if (!$requirements) {
            return null;
        }
        foreach ($requirements as $required) {
            if (!$required) {
                return null;
            }

            $selected = array_intersect_key($this->schemes, $required);
            if (count($selected) !== count($required)) {
                continue;
            }

            // Several alternatives may ask the same token for different scopes.
            foreach ($selected as $name => $scheme) {
                if ($scheme instanceof Bearer) {
                    $credentials = $resolved[spl_object_id($scheme)] ??= new Credentials($request, [$scheme]);
                    if (!$credentials->allows($required[$name])) {
                        continue 2;
                    }
                    unset($selected[$name]);
                    $credentials->add($selected);
                    return $credentials;
                }
            }
            return new Credentials($request, $selected);
        }

        throw new InvalidArgumentException('No configured credentials satisfy the required schemes and scopes.');
    }
}
