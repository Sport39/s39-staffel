<?php

namespace S39Staffel\Crons;

use Plenty\Modules\Cron\Contracts\CronHandler;
use S39Staffel\Services\PunkteService;

/**
 * Alle 15 Minuten: Punktspiel-Lauf (siehe PunkteService::lauf).
 * - faellige vorgemerkte Kaufpunkte freischalten (bzw. bei Storno ausbuchen)
 * - abgelaufene, ungenutzte Einloese-Codes sperren und Punkte zurueckgeben
 */
class PunkteCron extends CronHandler
{
    public function handle(PunkteService $punkte)
    {
        try {
            $punkte->lauf('cron');
        } catch (\Throwable $e) {
        }
    }
}
