<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        // All timestamps are stored in UTC (database columns carry no time zone);
        // presentation converts to the tenant's time zone.
        date_default_timezone_set('UTC');
        parent::boot();
    }
}
