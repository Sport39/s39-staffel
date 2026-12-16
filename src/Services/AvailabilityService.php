<?php

namespace S39Staffel\Services;

use Plenty\Modules\Authorization\Services\AuthHelper;
use Plenty\Modules\Category\Contracts\CategoryRepositoryContract;
use Plenty\Modules\Item\Variation\Contracts\VariationRepositoryContract;
use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;
use Plenty\Modules\StockManagement\Stock\Contracts\StockRepositoryContract;
use Plenty\Plugin\ConfigRepository;
use Plenty\Plugin\Log\Loggable;

/**
 * Lieferzeit nach eigenem Lager.
 *
 * Regel (Vorgabe Tobias, 27./28.11.2026):
 *  - Netto-Bestand im eigenen Lager (Lager Sport39) > 0  -> Verfuegbarkeit 1 (Sofort, 1-5 Werktage)
 *  - sonst (nur Herstellerlager oder gar kein Bestand)  -> Verfuegbarkeit 2 (3-21 Werktage)
 *  - Bedruckte Artikel (Teamshop-Kategorien) immer      -> Verfuegbarkeit 2
 *  - Varianten mit einer anderen Verfuegbarkeit als 1 oder 2 werden nicht angefasst.
 *
 * Ablauf:
 *  - Taeglich ein Volllauf ueber alle Bestandszeilen (faengt auch Varianten,
 *    deren Verfuegbarkeit von Hand oder per Import umgestellt wurde).
 *  - Alle 15 Minuten ein Lauf ueber die Bestandszeilen, die sich seit dem
 *    letzten Lauf geaendert haben.
 *  - Jeder Lauf ist begrenzt (Seiten je Lauf); der Stand liegt im
 *    Plugin-Speicher, der naechste Lauf macht dort weiter.
 */
class AvailabilityService
{
    use Loggable;

    const PLUGIN = 'S39Staffel';
    const STATE_KEY = 'verfuegbarkeit/stand.json';
    const PER_PAGE = 500;

    /** @var array<int,bool>|null */
    private $teamshopCats = null;

    /** @var array<int,bool> Hauptvarianten-Cache: Hauptvariante -> Teamshop ja/nein */
    private $mainTeamshop = [];

    /** @var array Zaehler fuer das Protokoll */
    private $stats = [];

    /** @var array Beispiele fuer den Pruefbericht (je Lauf hoechstens 30) */
    private $beispiele = [];

    private $config;
    private $stock;
    private $variations;
    private $categories;
    private $storage;
    private $auth;

    public function __construct(
        ConfigRepository $config,
        StockRepositoryContract $stock,
        VariationRepositoryContract $variations,
        CategoryRepositoryContract $categories,
        StorageRepositoryContract $storage,
        AuthHelper $auth
    ) {
        $this->config = $config;
        $this->stock = $stock;
        $this->variations = $variations;
        $this->categories = $categories;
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
        $m = (string)$this->cfg('availMode', 'aus');
        return in_array($m, ['aus', 'pruefen', 'umstellen'], true) ? $m : 'aus';
    }

    private function ownWarehouse(): int
    {
        return (int)$this->cfg('availOwnWarehouseId', 0);
    }

    private function availOwn(): int
    {
        return (int)$this->cfg('availOwnId', 1);
    }

    private function availSupplier(): int
    {
        return (int)$this->cfg('availSupplierId', 2);
    }

    private function maxPages(): int
    {
        return max(1, (int)$this->cfg('availPagesPerRun', 20));
    }

    /** @return int[] */
    private function teamshopRoots(): array
    {
        $ids = [];
        foreach (explode(',', (string)$this->cfg('availTeamshopCategoryIds', '199')) as $p) {
            $p = (int)trim($p);
            if ($p > 0) {
                $ids[] = $p;
            }
        }
        return $ids;
    }

    /* ---------------- Einstiege (Cron) ---------------- */

    /** Taeglich: Volllauf anstossen. */
    public function startFull()
    {
        if ($this->mode() === 'aus' || $this->ownWarehouse() <= 0) {
            return;
        }
        $state = $this->loadState();
        $state['full'] = ['page' => 1, 'startedAt' => date('c')];
        $this->saveState($state);
        $this->run();
    }

    /** Alle 15 Minuten: Volllauf fortsetzen bzw. Aenderungen abarbeiten. */
    public function run()
    {
        if ($this->mode() === 'aus' || $this->ownWarehouse() <= 0) {
            return;
        }
        $this->stats = ['seiten' => 0, 'varianten' => 0, 'auf1' => 0, 'auf2' => 0, 'fehler' => 0];
        $state = $this->loadState();
        $warVoll = isset($state['full']);
        $this->beispiele = [];

        try {
            $this->auth->processUnguarded(function () use (&$state) {
                if (!isset($state['since']) && !isset($state['full'])) {
                    // allererster Lauf: Volllauf
                    $state['full'] = ['page' => 1, 'startedAt' => date('c')];
                }
                if (isset($state['full'])) {
                    $this->runFull($state);
                } else {
                    $this->runDelta($state);
                }
            });
        } catch (\Throwable $e) {
            $this->stats['fehler']++;
            $this->getLogger(self::PLUGIN)->error('S39Staffel::log.avail', [
                'where' => 'run', 'message' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }

        $this->bericht($state, $warVoll);
        $this->saveState($state);
        $this->getLogger(self::PLUGIN)->info('S39Staffel::log.avail', [
            'modus' => $this->mode(), 'stand' => $state, 'zahlen' => $this->stats,
        ]);
    }

    /**
     * Pruefbericht im Status mitschreiben: Zahlen je Volllauf (taeglich) und seit dem letzten Volllauf,
     * dazu die letzten Beispiele. Abrufbar ueber /rest/s39staffel/takt?nur=lieferzeit.
     */
    private function bericht(array &$state, bool $warVoll)
    {
        $b = isset($state['bericht']) && is_array($state['bericht']) ? $state['bericht'] : [];
        $leer = ['laeufe' => 0, 'seiten' => 0, 'varianten' => 0, 'auf1' => 0, 'auf2' => 0, 'fehler' => 0];
        $key = $warVoll ? 'volllaufAktuell' : 'seitVolllauf';
        $z = isset($b[$key]) && is_array($b[$key]) ? $b[$key] : $leer;
        $z['laeufe'] = (int)($z['laeufe'] ?? 0) + 1;
        foreach (['seiten', 'varianten', 'auf1', 'auf2', 'fehler'] as $k) {
            $z[$k] = (int)($z[$k] ?? 0) + (int)($this->stats[$k] ?? 0);
        }
        $b[$key] = $z;
        if ($warVoll && !isset($state['full'])) {
            // Volllauf in diesem Lauf fertig geworden
            $z['fertig'] = date('c');
            $b['letzterVolllauf'] = $z;
            unset($b['volllaufAktuell']);
            $b['seitVolllauf'] = $leer;
        }
        if ($this->beispiele) {
            $alt = isset($b['beispiele']) && is_array($b['beispiele']) ? $b['beispiele'] : [];
            $b['beispiele'] = array_slice(array_merge($this->beispiele, $alt), 0, 40);
        }
        $b['modus'] = $this->mode();
        $b['letzterLauf'] = date('c');
        if (empty($b['seit'])) {
            $b['seit'] = date('c');
        }
        $state['bericht'] = $b;
    }

    /** Pruefbericht fuer die Takt-Route. */
    public function pruefbericht(): array
    {
        $state = $this->loadState();
        $b = isset($state['bericht']) && is_array($state['bericht']) ? $state['bericht'] : [];
        $b['modus'] = $this->mode();
        $b['volllaufLaeuft'] = isset($state['full']) ? ('Seite ' . (int)($state['full']['page'] ?? 0)) : 'nein';
        $b['legende'] = ['auf1' => 'wuerde auf Lieferzeit ab Lager gestellt (' . $this->availOwn() . ')', 'auf2' => 'wuerde auf Lieferantenlieferzeit gestellt (' . $this->availSupplier() . ')'];
        return $b;
    }

    /* ---------------- Laeufe ---------------- */

    private function runFull(array &$state)
    {
        $page = (int)($state['full']['page'] ?? 1);
        for ($i = 0; $i < $this->maxPages(); $i++) {
            $this->stock->clearFilters();
            $res = $this->stock->listStock(['variationId'], $page, self::PER_PAGE);
            $this->stats['seiten']++;
            $this->checkVariations($this->variationIds($res->getResult()));
            if ($res->isLastPage()) {
                // Volllauf fertig: Aenderungen ab Start des Volllaufs nachziehen
                $state['since'] = $state['full']['startedAt'] ?? date('c');
                unset($state['full'], $state['delta']);
                return;
            }
            $page++;
            $state['full']['page'] = $page;
        }
    }

    private function runDelta(array &$state)
    {
        if (!isset($state['delta'])) {
            $state['delta'] = ['from' => $state['since'], 'page' => 1, 'startedAt' => date('c')];
        }
        $page = (int)$state['delta']['page'];
        for ($i = 0; $i < $this->maxPages(); $i++) {
            $this->stock->clearFilters();
            $this->stock->setFilters(['updatedAtFrom' => $state['delta']['from']]);
            $res = $this->stock->listStock(['variationId'], $page, self::PER_PAGE);
            $this->stats['seiten']++;
            $this->checkVariations($this->variationIds($res->getResult()));
            if ($res->isLastPage()) {
                $state['since'] = $state['delta']['startedAt'];
                unset($state['delta']);
                return;
            }
            $page++;
            $state['delta']['page'] = $page;
        }
    }

    /* ---------------- Pruefung je Variante ---------------- */

    /** @return int[] */
    private function variationIds($rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $vid = (int)(is_array($row) ? ($row['variationId'] ?? 0) : ($row->variationId ?? 0));
            if ($vid > 0) {
                $ids[$vid] = true;
            }
        }
        return array_keys($ids);
    }

    /** @param int[] $ids */
    private function checkVariations(array $ids)
    {
        foreach ($ids as $vid) {
            try {
                $this->checkVariation($vid);
            } catch (\Throwable $e) {
                $this->stats['fehler']++;
                $this->getLogger(self::PLUGIN)->error('S39Staffel::log.avail', [
                    'where' => 'variation', 'variationId' => $vid, 'message' => $e->getMessage(),
                ]);
            }
        }
    }

    private function checkVariation(int $vid)
    {
        $this->stats['varianten']++;
        $va = $this->loadVariation($vid);
        if (!$va) {
            throw new \Exception('Variante ' . $vid . ' nicht ladbar');
        }
        $current = (int)($va['availability'] ?? 0);
        $own = $this->availOwn();
        $supplier = $this->availSupplier();
        if ($current !== $own && $current !== $supplier) {
            return; // andere Verfuegbarkeit (Gutschein, Auslauf ...) nicht anfassen
        }

        $target = $this->ownNetStock($vid) > 0 ? $own : $supplier;
        if ($target === $own && $this->isTeamshop($va, $vid)) {
            $target = $supplier; // bedruckte Artikel immer 3-21 Werktage
        }
        if ($target === $current) {
            return;
        }

        $this->stats[$target === $own ? 'auf1' : 'auf2']++;
        $info = ['variationId' => $vid, 'itemId' => (int)($va['itemId'] ?? 0), 'von' => $current, 'auf' => $target];
        if (count($this->beispiele) < 30) {
            $this->beispiele[] = ['variante' => $vid, 'artikel' => (int)($va['itemId'] ?? 0), 'nummer' => (string)($va['number'] ?? ''), 'von' => $current, 'auf' => $target];
        }
        if ($this->mode() === 'umstellen') {
            $this->variations->update(['availability' => $target], $vid);
            $this->getLogger(self::PLUGIN)->info('S39Staffel::log.availSet', $info);
        } else {
            $this->getLogger(self::PLUGIN)->info('S39Staffel::log.availCheck', $info);
        }
    }

    /** @var string|null Welcher Ladeweg fuer Varianten funktioniert (findById, search, show) */
    private $ladeweg = null;

    /** Variante als Array laden; probiert findById, Varianten-Suche und show (Rueckgabe leer, wenn nichts klappt). */
    private function loadVariation(int $vid, bool $mitKategorien = false, array &$protokoll = null): array
    {
        $wege = $this->ladeweg ? [$this->ladeweg] : ['findById', 'search', 'show'];
        foreach ($wege as $weg) {
            try {
                $a = [];
                if ($weg === 'findById') {
                    $a = $this->asArray($this->variations->findById($vid));
                    if ($mitKategorien && !isset($a['variationCategories'])) {
                        $a['variationCategories'] = $this->kategorienPerSuche($vid);
                    }
                } elseif ($weg === 'search') {
                    $a = $this->sucheVariante($vid, $mitKategorien);
                } else {
                    $a = $this->asArray($this->variations->show($vid, $mitKategorien ? ['variationCategories'] : [], 'de'));
                }
                $ok = (int)($a['id'] ?? 0) === $vid;
                if ($protokoll !== null) {
                    $protokoll[$weg] = $ok ? ('ok, availability=' . ($a['availability'] ?? 'leer')) : ('leer, Felder: ' . implode(',', array_slice(array_keys($a), 0, 12)));
                }
                if ($ok) {
                    if ($protokoll === null) {
                        $this->ladeweg = $weg;
                    }
                    return $a;
                }
            } catch (\Throwable $e) {
                if ($protokoll !== null) {
                    $protokoll[$weg] = 'Fehler: ' . $e->getMessage();
                }
            }
        }
        return [];
    }

    private function sucheVariante(int $vid, bool $mitKategorien): array
    {
        $repo = pluginApp(\Plenty\Modules\Item\Variation\Contracts\VariationSearchRepositoryContract::class);
        $repo->setFilters(['id' => $vid]);
        if ($mitKategorien) {
            $repo->setSearchParams(['with' => ['variationCategories' => null]]);
        }
        $res = $repo->search();
        foreach ($res->getResult() as $row) {
            $a = is_array($row) ? $row : $this->asArray($row);
            if ((int)($a['id'] ?? 0) === $vid) {
                return $a;
            }
        }
        return [];
    }

    private function kategorienPerSuche(int $vid): array
    {
        $a = $this->sucheVariante($vid, true);
        return $a['variationCategories'] ?? [];
    }

    /** Varianten-Modell als Array (Eigenschaften des Modells sind im Plugin nicht direkt lesbar). */
    private function asArray($var): array
    {
        $a = json_decode(json_encode($var), true);
        return is_array($a) ? $a : [];
    }

    /** Verfuegbarkeit robust lesen (Modell-Eigenschaft oder Array-Feld). */
    private function availabilityOf($var): int
    {
        $v = $var->availability ?? null;
        if ($v === null || $v === '' || (int)$v === 0) {
            $arr = json_decode(json_encode($var), true);
            if (is_array($arr)) {
                $v = $arr['availability'] ?? ($arr['availabilityId'] ?? ($arr['availability_id'] ?? 0));
            }
        }
        return (int)$v;
    }

    /** Diagnose fuer eine Variante: /rest/s39staffel/takt?nur=lieferzeit&probe=<Varianten-ID> (aendert nichts). */
    public function probe(int $vid): array
    {
        $out = ['variante' => $vid, 'modus' => $this->mode(), 'eigenesLager' => $this->ownWarehouse()];
        $this->auth->processUnguarded(function () use ($vid, &$out) {
            $prot = [];
            $va = $this->loadVariation($vid, false, $prot);
            $out['ladewege'] = $prot;
            $out['verfuegbarkeitGelesen'] = (int)($va['availability'] ?? 0);
            try {
                $out['eigenerNettoBestand'] = $this->ownNetStock($vid);
            } catch (\Throwable $e) {
                $out['bestandFehler'] = $e->getMessage();
            }
            try {
                $this->stock->clearFilters();
                $this->stock->setFilters(['variationId' => $vid]);
                $rows = [];
                foreach ($this->stock->listStock(['warehouseId', 'stockNet', 'variationId'], 1, 20)->getResult() as $r) {
                    $r = is_array($r) ? $r : $this->asArray($r);
                    $rows[] = ['lager' => (int)($r['warehouseId'] ?? 0), 'netto' => (float)($r['stockNet'] ?? 0), 'variante' => (int)($r['variationId'] ?? 0)];
                }
                $out['bestandJeLager'] = $rows;
            } catch (\Throwable $e) {
                $out['listeFehler'] = $e->getMessage();
            }
            if ($va) {
                try {
                    $out['teamshop'] = $this->isTeamshop($va, $vid);
                } catch (\Throwable $e) {
                    $out['teamshopFehler'] = $e->getMessage();
                }
            }
        });
        return $out;
    }

    private function ownNetStock(int $vid): float
    {
        $this->stock->clearFilters();
        $this->stock->setFilters(['variationId' => $vid]);
        $res = $this->stock->listStockByWarehouseId($this->ownWarehouse(), ['stockNet'], 1, 5);
        $sum = 0.0;
        foreach ($res->getResult() as $row) {
            $sum += (float)(is_array($row) ? ($row['stockNet'] ?? 0) : ($row->stockNet ?? 0));
        }
        return $sum;
    }

    /* ---------------- Teamshop (bedruckt) ---------------- */

    private function isTeamshop(array $va, int $vid): bool
    {
        $cats = $this->teamshopCategories();
        if (empty($cats)) {
            return false;
        }
        $id = (int)($va['id'] ?? 0) ?: $vid;
        $mainId = (int)($va['mainVariationId'] ?? 0) ?: $id;
        if (isset($this->mainTeamshop[$mainId])) {
            return $this->mainTeamshop[$mainId];
        }
        $found = $this->hasTeamshopCategory($id, $cats);
        if (!$found && $mainId !== $id) {
            // Kategorien werden meist von der Hauptvariante geerbt
            $found = $this->hasTeamshopCategory($mainId, $cats);
        }
        $this->mainTeamshop[$mainId] = $found;
        return $found;
    }

    private function hasTeamshopCategory(int $vid, array $cats): bool
    {
        $v = $this->loadVariation($vid, true);
        $list = $v['variationCategories'] ?? ($v['variation_categories'] ?? []);
        if (!is_array($list)) {
            $list = [];
        }
        foreach ($list as $vc) {
            $cid = (int)(is_array($vc) ? ($vc['categoryId'] ?? 0) : ($vc->categoryId ?? 0));
            if (isset($cats[$cid])) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int,bool> */
    private function teamshopCategories(): array
    {
        if ($this->teamshopCats !== null) {
            return $this->teamshopCats;
        }
        $this->teamshopCats = [];
        $queue = $this->teamshopRoots();
        while (!empty($queue)) {
            $id = array_shift($queue);
            if (isset($this->teamshopCats[$id])) {
                continue;
            }
            $this->teamshopCats[$id] = true;
            try {
                foreach ($this->categories->getChildren($id, 'de') as $child) {
                    $cid = (int)(is_array($child) ? ($child['id'] ?? 0) : ($child->id ?? 0));
                    if ($cid > 0 && !isset($this->teamshopCats[$cid])) {
                        $queue[] = $cid;
                    }
                }
            } catch (\Throwable $e) {
                // Kategorie ohne Kinder oder nicht lesbar
            }
        }
        return $this->teamshopCats;
    }

    /* ---------------- Stand im Plugin-Speicher ---------------- */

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
