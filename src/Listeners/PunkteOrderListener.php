<?php

namespace S39Staffel\Listeners;

use Plenty\Modules\Order\Events\OrderCreated;
use Plenty\Plugin\Log\Loggable;
use S39Staffel\Services\PunkteService;

/** Punktspiel: Punkte fuer neue Auftraege vormerken bzw. bei Gutschriften abziehen. */
class PunkteOrderListener
{
    use Loggable;

    public function handle(OrderCreated $event)
    {
        try {
            $order = $event->getOrder();
            /** @var PunkteService $service */
            $service = pluginApp(PunkteService::class);
            $res = $service->onOrderCreated((int)$order->id);
            // Immer protokollieren, auch Gruende fuer "nicht gebucht" (z. B. Kassenauftraege)
            $this->getLogger('S39Staffel')->info('S39Staffel::log.punkte', array_merge(['orderId' => (int)$order->id], $res));
            // Ersatz fuer den Cron (Plugin-Crons starten in Set 37 nicht): Lauf bei jedem Auftrag, hoechstens alle 5 Minuten
            try {
                $service->lauf('auftrag');
            } catch (\Throwable $x) {
            }
        } catch (\Throwable $e) {
            try {
                $this->getLogger('S39Staffel')->error('S39Staffel::log.error', ['where' => 'punkte.listener', 'msg' => $e->getMessage()]);
            } catch (\Throwable $x) {
            }
        }
    }
}
