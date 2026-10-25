<?php

use Anvil\Platform\PlatformServiceProvider;
use Anvil\Ui\UiServiceProvider;
use App\Providers\AppServiceProvider;

// The shared platform's packages come after the application's own provider
// (see docs/shared-platform.md).
return [
    AppServiceProvider::class,
    UiServiceProvider::class,
    PlatformServiceProvider::class,
];
