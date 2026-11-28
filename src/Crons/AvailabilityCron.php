<?php

namespace S39Staffel\Crons;

use Plenty\Modules\Cron\Contracts\CronHandler;
use S39Staffel\Services\AvailabilityService;

/**
 * Alle 15 Minuten: Lieferzeit nach Bestand im Lager Sport39 nachziehen.
 */
class AvailabilityCron extends CronHandler
{
    public function handle(AvailabilityService $service)
    {
        $service->run();
    }
}
