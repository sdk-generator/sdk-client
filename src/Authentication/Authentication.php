<?php

declare(strict_types=1);

namespace SDKClient\Authentication;

interface Authentication
{
    public function apply(Credentials $credentials): void;
}
