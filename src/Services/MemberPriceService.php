<?php

namespace S39Staffel\Services;

use Plenty\Modules\Authorization\Services\AuthHelper;
use Plenty\Modules\Item\SalesPrice\Contracts\SalesPriceSearchRepositoryContract;
use Plenty\Modules\Item\SalesPrice\Models\SalesPriceSearchRequest;
use Plenty\Modules\Item\VariationSalesPrice\Contracts\VariationSalesPriceRepositoryContract;
use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;
use Plenty\Plugin\Application;
use Plenty\Plugin\ConfigRepository;
use Plenty\Plugin\Log\Loggable;

/**
 * Mitgliederpreis Shop (Punktspiel).
 *
 * Problem (Test 28.11.2026): Fuer die Kundenklasse Punktspiel-Mitglied nimmt
 * Plenty immer den Mitgliederpreis (VK 19 = UVP x 0,8), auch wenn der normale
 * Shop-Preis guenstiger ist (z. B. FCM-Shorts: Preis 22,48 EUR, Mitgliederpreis
 * 35,96 EUR -> Mitglied sah 35,96 EUR).
 *
 * Loesung:
 *  - VK 19 gilt nur noch an der Kasse (Einstellung in Plenty, nicht hier).
 *  - Fuer den Shop pflegt dieses Plugin einen eigenen Verkaufspreis
 *    "Mitgliederpreis Shop" (nur Klasse Punktspiel-Mitglied, Herkunft Shop):
 *      VK 19 guenstiger als der normale Shop-Preis -> Mitgliederpreis Shop = VK 19
 *      sonst                                        -> Mitgliederpreis Shop loeschen
 *    Der normale Shop-Preis wird so ermittelt, wie ihn ein Gast sieht
 *    (Plenty-Preissuche mit Vergleichs-Kundenklasse, Menge 1), d. h. inklusive
 *    Aktions-/Sale-Preisen.
 *
 * Ablauf (Cron alle 15 Minuten):
 *  - Phase "quelle": alle Varianten mit VK 19 seitenweise durchgehen und pruefen.
 *  - Phase "aufraeumen": alle Varianten mit Mitgliederpreis Shop durchgehen und
 *    Eintraege ohne VK 19 loeschen.
 *  - Danach beginnt der naechste Durchgang von vorn (Preise und Sale-Aktionen
 *    aendern sich laufend). Jeder Lauf ist auf eine Seitenzahl begrenzt; der
 *    Stand liegt im Plugin-Speicher.
 */
class MemberPriceService
{
    use Loggable;

    const PLUGIN = 'S39Staffel';
    const STATE_KEY = 'mitgliederpreis/stand.json';
    const PER_PAGE = 100; // Plenty liefert hoechstens 100 je Seite

    /** @var array Zaehler fuer das Protokoll */
    private $stats = [];

    /** @var int Seiten fuer diesen Lauf (0 = Einstellung) */
    private $pagesOverride = 0;

    /** @var array|null Vergleichs-Kontext fuer die Preissuche */
    private $ctx = null;

    private $config;
    private $prices;
    private $search;
    private $storage;
    private $auth;

    public function __construct(
        ConfigRepository $config,
        VariationSalesPriceRepositoryContract $prices,
        SalesPriceSearchRepositoryContract $search,
        StorageRepositoryContract $storage,
        AuthHelper $auth
    ) {
        $this->config = $config;
        $this->prices = $prices;
        $this->search = $search;
        $this->storage = $storage;
        $this->auth = $auth;
    }

    /* ---------------- Konfiguration ---------------- */

    private function cfg(string $key, $default = null)
    {
        $v = $this->config->get('S39Staffel.settings.' . $key);
        if ($v === null || $v === '') {
            $v = $this->config->get('S39Staffel.' . $key);
        }
        return ($v === null || $v === '') ? $default : $v;
    }

    /** @return string aus | pruefen | umstellen */
    public function mode(): string
    {
        $m = (string)$this->cfg('mpMode', 'aus');
        return in_array($m, ['aus', 'pruefen', 'umstellen'], true) ? $m : 'aus';
    }

    /** Quelle: Mitgliederpreis (UVP x 0,8, per Preiskalkulation) */
    private function sourceId(): int
    {
        return (int)$this->cfg('mpSourcePriceId', 19);
    }

    /** Ziel: Mitgliederpreis Shop (muss in Plenty angelegt sein) */
    private function targetId(): int
    {
        return (int)$this->cfg('mpShopPriceId', 0);
    }

    private function maxPages(): int
    {
        if ($this->pagesOverride > 0) {
            return $this->pagesOverride;
        }
        return max(1, (int)$this->cfg('mpPagesPerRun', 10));
    }

    private function ready(): bool
    {
        return $this->mode() !== 'aus' && $this->sourceId() > 0 && $this->targetId() > 0
            && $this->sourceId() !== $this->targetId();
    }

    /* ---------------- Einstieg (Cron) ---------------- */

    public function run()
    {
        $this->execute();
    }

    /**
     * Manueller Lauf (Route /rest/s39staffel/mitgliederpreis/lauf), falls der Cron nicht startet.
     * Nur wenn der Modus nicht "aus" ist, hoechstens 4 Seiten, frueher als 20 Sekunden nach dem
     * letzten Lauf wird abgelehnt.
     */
    public function runManual(int $pages): array
    {
        if (!$this->ready()) {
            return ['ok' => false, 'grund' => 'Modus aus oder Preis-IDs fehlen'];
        }
        $state = $this->loadState();
        $last = (int)($state['letzterLauf'] ?? 0);
        if ($last > 0 && time() - $last < 20) {
            return ['ok' => false, 'grund' => 'zu frueh, bitte 20 Sekunden warten'];
        }
        $this->pagesOverride = min(4, max(1, $pages));
        $start = time();
        $this->execute();
        return ['ok' => true, 'sekunden' => time() - $start, 'zahlen' => $this->stats, 'stand' => $this->loadState()];
    }

    private function execute()
    {
        if (!$this->ready()) {
            return;
        }
        $this->stats = [
            'seiten' => 0, 'geprueft' => 0, 'anlegen' => 0, 'aendern' => 0, 'loeschen' => 0,
            'ok' => 0, 'ohneVergleich' => 0, 'fehler' => 0,
        ];
        $state = $this->loadState();

        try {
            $this->auth->processUnguarded(function () use (&$state) {
                $this->step($state);
            });
        } catch (\Throwable $e) {
            $this->stats['fehler']++;
            $this->getLogger(self::PLUGIN)->error('S39Staffel::log.mp', [
                'where' => 'run', 'message' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }

        $state['letzterLauf'] = time();
        $this->saveState($state);
        $this->getLogger(self::PLUGIN)->info('S39Staffel::log.mp', [
            'modus' => $this->mode(), 'stand' => $state, 'zahlen' => $this->stats,
        ]);
    }

    private function step(array &$state)
    {
        if (!isset($state['phase'])) {
            $state = ['phase' => 'quelle', 'page' => 1, 'startedAt' => date('c'), 'durchgang' => (int)($state['durchgang'] ?? 0) + 1];
        }
        $page = (int)($state['page'] ?? 1);
        $phase = (string)$state['phase'];
        $priceId = $phase === 'quelle' ? $this->sourceId() : $this->targetId();

        for ($i = 0; $i < $this->maxPages(); $i++) {
            $this->prices->clearFilters();
            $this->prices->setFilters(['salesPriceId' => $priceId]);
            $res = $this->prices->findAll(self::PER_PAGE, $page);
            $this->stats['seiten']++;

            $rows = $this->rows($res->getResult());
            foreach ($rows as $row) {
                if ((int)$row['salesPriceId'] !== $priceId) {
                    // Filter greift nicht: lieber abbrechen als alle Preise durchgehen
                    $this->stats['fehler']++;
                    $this->getLogger(self::PLUGIN)->error('S39Staffel::log.mp', [
                        'where' => 'filter', 'message' => 'Filter salesPriceId wirkt nicht, Lauf abgebrochen',
                        'erwartet' => $priceId, 'bekommen' => (int)$row['salesPriceId'],
                    ]);
                    return;
                }
                try {
                    if ($phase === 'quelle') {
                        $this->checkVariation((int)$row['variationId'], (float)$row['price']);
                    } else {
                        $this->cleanupVariation((int)$row['variationId']);
                    }
                } catch (\Throwable $e) {
                    $this->stats['fehler']++;
                    $this->getLogger(self::PLUGIN)->error('S39Staffel::log.mp', [
                        'where' => $phase, 'variationId' => (int)$row['variationId'], 'message' => $e->getMessage(),
                    ]);
                }
            }

            if ($res->isLastPage() || !count($rows)) {
                if ($phase === 'quelle') {
                    $state['phase'] = 'aufraeumen';
                    $state['page'] = 1;
                    $phase = 'aufraeumen';
                    $priceId = $this->targetId();
                    $page = 1;
                    continue;
                }
                // Durchgang fertig, naechster Lauf beginnt von vorn
                $state = ['durchgang' => (int)($state['durchgang'] ?? 0), 'fertig' => date('c')];
                return;
            }
            $page++;
            $state['page'] = $page;
        }
    }

    /* ---------------- Pruefung je Variante ---------------- */

    /**
     * @return array Entscheidung (auch fuer die Diagnose-Route)
     */
    public function decide(int $vid, float $member): array
    {
        $normal = $this->normalPrice($vid);
        $current = $this->targetPrice($vid);
        $want = null;
        if ($normal !== null && $member > 0 && $member < $normal - 0.005) {
            $want = round($member, 2);
        }
        $action = 'ok';
        if ($normal === null) {
            $action = 'ohneVergleich';
        } elseif ($want === null && $current !== null) {
            $action = 'loeschen';
        } elseif ($want !== null && $current === null) {
            $action = 'anlegen';
        } elseif ($want !== null && abs($current - $want) > 0.005) {
            $action = 'aendern';
        }
        return [
            'variationId' => $vid, 'mitgliederpreis' => $member, 'normalerPreis' => $normal,
            'shopPreisAktuell' => $current, 'shopPreisSoll' => $want, 'aktion' => $action,
        ];
    }

    private function checkVariation(int $vid, float $member)
    {
        $this->stats['geprueft']++;
        $d = $this->decide($vid, $member);
        $this->stats[$d['aktion']]++;
        if ($d['aktion'] === 'ok' || $d['aktion'] === 'ohneVergleich') {
            return;
        }
        $this->apply($d);
    }

    /** Mitgliederpreis Shop ohne VK 19 (z. B. Kalkulation entfernt) loeschen */
    private function cleanupVariation(int $vid)
    {
        $this->stats['geprueft']++;
        $member = $this->priceOf($this->sourceId(), $vid);
        if ($member === null) {
            $this->stats['loeschen']++;
            $this->apply([
                'variationId' => $vid, 'mitgliederpreis' => null, 'normalerPreis' => null,
                'shopPreisAktuell' => $this->targetPrice($vid), 'shopPreisSoll' => null, 'aktion' => 'loeschen',
            ]);
            return;
        }
        $this->stats['ok']++;
    }

    private function apply(array $d)
    {
        $vid = (int)$d['variationId'];
        if ($this->mode() !== 'umstellen') {
            $this->getLogger(self::PLUGIN)->info('S39Staffel::log.mpCheck', $d);
            return;
        }
        $tid = $this->targetId();
        if ($d['aktion'] === 'loeschen') {
            $this->prices->delete($tid, $vid);
        } elseif ($d['aktion'] === 'anlegen') {
            $this->prices->create(['variationId' => $vid, 'salesPriceId' => $tid, 'price' => $d['shopPreisSoll']]);
        } elseif ($d['aktion'] === 'aendern') {
            $this->prices->update(['price' => $d['shopPreisSoll']], $tid, $vid);
        }
        $this->getLogger(self::PLUGIN)->info('S39Staffel::log.mpSet', $d);
    }

    /* ---------------- Preise lesen ---------------- */

    private function targetPrice(int $vid)
    {
        return $this->priceOf($this->targetId(), $vid);
    }

    /** Preis einer Variante fuer einen Verkaufspreis, null = nicht vorhanden */
    private function priceOf(int $salesPriceId, int $vid)
    {
        try {
            $p = $this->prices->show($salesPriceId, $vid);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$p) {
            return null;
        }
        $price = is_array($p) ? ($p['price'] ?? null) : ($p->price ?? null);
        return $price === null ? null : (float)$price;
    }

    /** Normaler Shop-Preis (wie ein Gast ihn sieht), Menge 1 */
    private function normalPrice(int $vid)
    {
        $c = $this->context();
        $res = $this->searchPrice($vid, $c['classId'], $c['referrerId'], $c['plentyId'], $c['countryId'], $c['currency']);
        if (!$res || !isset($res->price) || (float)$res->price <= 0) {
            return null;
        }
        // Sicherheit: falls die Suche doch einen der beiden Mitgliederpreise liefert, nicht vergleichen
        $sid = (int)($res->salesPriceId ?? 0);
        if ($sid === $this->sourceId() || $sid === $this->targetId()) {
            return null;
        }
        return (float)$res->price;
    }

    private function searchPrice(int $vid, int $classId, int $referrerId, int $plentyId, int $countryId, string $currency)
    {
        /** @var SalesPriceSearchRequest $req */
        $req = pluginApp(SalesPriceSearchRequest::class);
        $req->variationId = $vid;
        $req->accountId = 0;
        $req->accountType = 0;
        $req->customerClassId = $classId;
        $req->countryId = $countryId;
        $req->currency = $currency;
        $req->plentyId = $plentyId;
        $req->quantity = 1;
        $req->referrerId = $referrerId;
        $req->type = 'default';
        return $this->search->search($req);
    }

    /** Diagnose: verschiedene Suchparameter ausprobieren */
    private function probe(int $vid): array
    {
        $c = $this->context();
        $out = [];
        foreach ([[$c['classId'], $c['plentyId']], [1, $c['plentyId']], [0, 0], [1, 0]] as $p) {
            $key = 'klasse' . $p[0] . '_mandant' . $p[1];
            try {
                $r = $this->searchPrice($vid, (int)$p[0], $c['referrerId'], (int)$p[1], $c['countryId'], $c['currency']);
                $out[$key] = $r ? json_decode(json_encode($r), true) : null;
            } catch (\Throwable $e) {
                $out[$key] = 'Fehler: ' . $e->getMessage();
            }
        }
        return $out;
    }

    private function context(): array
    {
        if ($this->ctx !== null) {
            return $this->ctx;
        }
        $plentyId = (int)$this->cfg('mpPlentyId', 0);
        if ($plentyId <= 0) {
            /** @var Application $app */
            $app = pluginApp(Application::class);
            $plentyId = (int)$app->getPlentyId();
        }
        $this->ctx = [
            'classId' => (int)$this->cfg('mpCompareClassId', 0),
            'referrerId' => (int)$this->cfg('mpReferrerId', 1),
            'countryId' => (int)$this->cfg('mpCountryId', 1),
            'currency' => (string)$this->cfg('mpCurrency', 'EUR'),
            'plentyId' => $plentyId,
        ];
        return $this->ctx;
    }

    /** Diagnose fuer /rest/s39staffel/mitgliederpreis?variationId=... (nur lesen) */
    public function diagnose(int $vid): array
    {
        $out = [];
        // Lesen der Verkaufspreise braucht Backend-Rechte (wie im Cron)
        $this->auth->processUnguarded(function () use ($vid, &$out) {
            $out = $this->diagnoseInner($vid);
        });
        return $out;
    }

    private function diagnoseInner(int $vid): array
    {
        $out = ['modus' => $this->mode(), 'quelle' => $this->sourceId(), 'ziel' => $this->targetId(), 'kontext' => $this->context()];
        $member = $this->priceOf($this->sourceId(), $vid);
        if ($member === null) {
            $out['entscheidung'] = ['variationId' => $vid, 'aktion' => 'kein Mitgliederpreis (VK ' . $this->sourceId() . ')',
                'shopPreisAktuell' => $this->targetId() > 0 ? $this->targetPrice($vid) : null];
            return $out;
        }
        $out['entscheidung'] = $this->decide($vid, $member);
        $out['suche'] = $this->probe($vid);
        $out['stand'] = $this->loadState();
        return $out;
    }

    /* ---------------- Helfer ---------------- */

    /** @return array[] Zeilen mit variationId, salesPriceId, price */
    private function rows($result): array
    {
        $out = [];
        foreach ($result as $r) {
            $out[] = [
                'variationId' => (int)(is_array($r) ? ($r['variationId'] ?? 0) : ($r->variationId ?? 0)),
                'salesPriceId' => (int)(is_array($r) ? ($r['salesPriceId'] ?? 0) : ($r->salesPriceId ?? 0)),
                'price' => (float)(is_array($r) ? ($r['price'] ?? 0) : ($r->price ?? 0)),
            ];
        }
        return $out;
    }

    private function loadState(): array
    {
        try {
            if (!$this->storage->doesObjectExist(self::PLUGIN, self::STATE_KEY)) {
                return [];
            }
            $obj = $this->storage->getObject(self::PLUGIN, self::STATE_KEY);
            $data = json_decode((string)$obj->body, true);
            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function saveState(array $state)
    {
        $this->storage->uploadObject(self::PLUGIN, self::STATE_KEY, json_encode($state), false, ['content-type' => 'application/json']);
    }
}
