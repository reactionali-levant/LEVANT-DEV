<?php

declare(strict_types=1);
use App\Modules\StarlinkHelper\ModuleServiceProvider;
use App\Platform\PlatformServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    PlatformServiceProvider::class,
    ModuleServiceProvider::class,
    App\Modules\ExcelLab\ModuleServiceProvider::class,
    App\Modules\StarlinkIntake\ModuleServiceProvider::class,
    App\Modules\Accounts\ModuleServiceProvider::class,
    App\Modules\TelegramAccountLookup\ModuleServiceProvider::class,
];
