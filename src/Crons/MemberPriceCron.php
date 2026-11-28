<?php

namespace S39Staffel\Crons;

use Plenty\Modules\Cron\Contracts\CronHandler;
use S39Staffel\Services\MemberPriceService;

/**
 * Alle 15 Minuten: Mitgliederpreis Shop (Punktspiel) nachziehen.
 */
class MemberPriceCron extends CronHandler
{
    public function handle(MemberPriceService $service)
    {
        $service->run();
    }
}
