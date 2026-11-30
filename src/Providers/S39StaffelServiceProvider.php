<?php

namespace S39Staffel\Providers;

use Plenty\Plugin\ServiceProvider;
use Plenty\Plugin\Events\Dispatcher;
use Plenty\Modules\Basket\Events\BasketItem\AfterBasketItemAdd;
use Plenty\Modules\Basket\Events\BasketItem\AfterBasketItemUpdate;
use Plenty\Modules\Basket\Events\BasketItem\AfterBasketItemRemove;
use Plenty\Modules\Basket\Events\BasketItem\BeforeBasketItemAdd;
use Plenty\Modules\Basket\Events\BasketItem\BeforeBasketItemUpdate;
use S39Staffel\Listeners\AfterBasketItemChanged;
use S39Staffel\Listeners\BeforeBasketItemChanged;
use S39Staffel\Listeners\OrderCreatedListener;
use S39Staffel\Listeners\PunkteOrderListener;
use Plenty\Modules\Order\Events\OrderCreated;
use Plenty\Modules\Cron\Services\CronContainer;
use S39Staffel\Crons\AvailabilityCron;
use S39Staffel\Crons\AvailabilityFullCron;
use S39Staffel\Crons\MemberPriceCron;
use S39Staffel\Crons\PunkteCron;

/**
 * Staffelpreise ueber alle Varianten (Groessen) eines Artikels.
 *
 * Funktionsweise:
 *  - Vor dem Speichern einer Warenkorb-Position (Before-Events) wird der Preis
 *    am Modell gesetzt (givenPrice/useGivenPrice), wenn die Gesamtmenge des
 *    Artikels im Warenkorb eine bessere Staffel erreicht.
 *  - Nach jeder Aenderung (After-Events) werden die uebrigen Positionen des
 *    Artikels per Update mit Events nachgezogen.
 */
class S39StaffelServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->getApplication()->register(S39StaffelRouteServiceProvider::class);
    }

    public function boot(Dispatcher $dispatcher, CronContainer $cron)
    {
        // Lieferzeit nach eigenem Lager (siehe AvailabilityService)
        $cron->add(CronContainer::EVERY_FIFTEEN_MINUTES, AvailabilityCron::class);
        $cron->add(CronContainer::DAILY, AvailabilityFullCron::class);

        // Mitgliederpreis Shop (Punktspiel), siehe MemberPriceService
        $cron->add(CronContainer::EVERY_FIFTEEN_MINUTES, MemberPriceCron::class);

        // Punktspiel: Punkte freischalten, abgelaufene Einloese-Codes zuruecknehmen
        $cron->add(CronContainer::EVERY_FIFTEEN_MINUTES, PunkteCron::class);

        $dispatcher->listen(BeforeBasketItemAdd::class, BeforeBasketItemChanged::class);
        $dispatcher->listen(BeforeBasketItemUpdate::class, BeforeBasketItemChanged::class);
        $dispatcher->listen(AfterBasketItemAdd::class, AfterBasketItemChanged::class);
        $dispatcher->listen(AfterBasketItemUpdate::class, AfterBasketItemChanged::class);
        $dispatcher->listen(AfterBasketItemRemove::class, AfterBasketItemChanged::class);
        $dispatcher->listen(OrderCreated::class, OrderCreatedListener::class);
        // Punktspiel: Punkte fuer Auftraege (siehe PunkteService)
        $dispatcher->listen(OrderCreated::class, PunkteOrderListener::class);
    }
}
