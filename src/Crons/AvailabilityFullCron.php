<?php

namespace S39Staffel\Crons;

use Plenty\Modules\Cron\Contracts\CronHandler;
use S39Staffel\Services\AvailabilityService;

/**
 * Taeglich: Volllauf ueber alle Varianten anstossen.
 */
class AvailabilityFullCron extends CronHandler
{
    public function handle(AvailabilityService $service)
    {
        $service->startFull();
    }
}
