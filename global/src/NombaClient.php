<?php

declare(strict_types=1);

namespace Nomba\GlobalExample;

use Nomba\GlobalExample\Config\Env;

final class NombaClient
{
    public static function make(Env $env): \Nomba\Nomba
    {
        return new \Nomba\Nomba(
            clientId: $env->nombaClientId,
            clientSecret: $env->nombaClientSecret,
            accountId: $env->nombaAccountId,
            environment: $env->nombaEnvironment,
        );
    }
}
