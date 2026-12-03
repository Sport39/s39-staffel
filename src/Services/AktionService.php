<?php

namespace S39Staffel\Services;

use Plenty\Modules\Authorization\Services\AuthHelper;
use Plenty\Modules\Category\Contracts\CategoryRepositoryContract;
use Plenty\Modules\Item\Item\Contracts\ItemRepositoryContract;
use Plenty\Modules\Item\Manufacturer\Contracts\ManufacturerRepositoryContract;
use Plenty\Modules\Item\Variation\Contracts\VariationRepositoryContract;
use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;
use Plenty\Plugin\ConfigRepository;

/**
 * Punktspiel-Aktionen (Mehrfachpunkte und Extrapunkte).
 *
 * Einstellungen pkAktion1 ... pkAktion10, je eine Aktion:
 *   von;bis;Faktor;gilt fuer;Titel
 *   - von/bis: JJJJ-MM-TT (beide Tage einschliesslich, bis leer = offen)
 *   - Faktor:  x2 / x3 (Mehrfachpunkte) oder +300 (Extrapunkte je Stueck)
 *   - gilt fuer: alle | kat:12,34 (mit Unterkategorien) | marke:Asics,Kempa | art:22072 | var:356408 | verein:476
 *   - Titel:   Anzeige im Shop und im Punkteverlauf
 * Mehrere passende Aktionen: hoechster Faktor zaehlt, Extrapunkte werden zusammengezaehlt.
 */
class AktionService
{
    const SLOTS = 10;

    private $config;
    private $auth;
    private $liste = null;
    private $info = [];
    private $eltern = [];
    private $marken = [];

    private $storage;

    public function __construct(ConfigRepository $config, AuthHelper $auth, StorageRepositoryContract $storage)
    {
        $this->config = $config;
        $this->auth = $auth;
        $this->storage = $storage;
    }

    /** Aktionen aus dem Controllcenter (punktspiel/verwaltung.json) im Format der Einstellungen. */
    private function vwAktionen(): array
    {
        $out = [];
        try {
            if ($this->storage->doesObjectExist('S39Staffel', 'punktspiel/verwaltung.json')) {
                $d = json_decode((string)$this->storage->getObject('S39Staffel', 'punktspiel/verwaltung.json')->body, true);
                foreach ((array)($d['aktionen'] ?? []) as $a) {
                    if (empty($a['aktiv'])) {
                        continue;
                    }
                    $out[] = implode(';', [(string)($a['von'] ?? ''), (string)($a['bis'] ?? ''), (string)($a['faktor'] ?? ''),
                        (string)($a['gilt'] ?? 'alle'), str_replace(';', ',', (string)($a['titel'] ?? ''))]);
                }
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    private function cfg(string $key)
    {
        $v = $this->config->get('S39Staffel.settings.' . $key);
        if ($v === null || $v === '') {
            $v = $this->config->get('S39Staffel.' . $key);
        }
        return $v;
    }

    private function arr($x): array
    {
        if (is_array($x)) {
            return $x;
        }
        $a = json_decode(json_encode($x), true);
        return is_array($a) ? $a : [];
    }

    /** Alle eingetragenen Aktionen (gueltig geparst). */
    public function alle(): array
    {
        if ($this->liste !== null) {
            return $this->liste;
        }
        $this->liste = [];
        $roh = [];
        for ($i = 1; $i <= self::SLOTS; $i++) {
            $roh[] = trim((string)$this->cfg('pkAktion' . $i));
        }
        foreach ($this->vwAktionen() as $r) {
            $roh[] = $r;
        }
        foreach ($roh as $ri => $raw) {
            $i = $ri + 1;
            if ($raw === '') {
                continue;
            }
            $t = [];
            foreach (explode(';', $raw) as $teil) {
                $t[] = trim($teil);
            }
            if (count($t) < 4) {
                continue;
            }
            $faktor = 1.0;
            $plus = 0;
            $f = str_replace(',', '.', $t[2]);
            if (preg_match('/^x\s*([0-9.]+)$/i', $f, $m)) {
                $faktor = max(1.0, (float)$m[1]);
            } elseif (preg_match('/^\+\s*([0-9]+)$/', $f, $m)) {
                $plus = (int)$m[1];
            } else {
                continue;
            }
            $typ = 'alle';
            $werte = [];
            $g = $t[3];
            if (preg_match('/^(kat|marke|art|var|verein)\s*:\s*(.+)$/i', $g, $m)) {
                $typ = $this->typ($m[1]);
                foreach (explode(',', $m[2]) as $w) {
                    $w = $typ === 'marke' ? $this->norm($w) : trim($w);
                    if ($w !== '') {
                        $werte[] = $typ === 'marke' ? $w : (int)$w;
                    }
                }
                if (!$werte) {
                    continue;
                }
            } elseif (!preg_match('/^alle$/i', $g)) {
                continue;
            }
            $this->liste[] = [
                'nr' => $i,
                'von' => $t[0],
                'bis' => $t[1],
                'faktor' => $faktor,
                'plus' => $plus,
                'typ' => $typ,
                'werte' => $werte,
                'titel' => isset($t[4]) && $t[4] !== '' ? $t[4] : ($plus > 0 ? '+' . $plus . ' Extrapunkte' : 'x' . $faktor . ' Punkte'),
            ];
        }
        return $this->liste;
    }

    private function typ(string $t): string
    {
        foreach (['kat', 'marke', 'art', 'var', 'verein'] as $k) {
            if (preg_match('/^' . $k . '$/i', $t)) {
                return $k;
            }
        }
        return 'alle';
    }

    /** Markenname nur aus Buchstaben/Ziffern (Vergleich ohne Gross/klein ueber preg_match /i). */
    private function norm(string $s): string
    {
        return (string)preg_replace('/[^A-Za-z0-9]/', '', $s);
    }

    /** Aktionen, die zum Zeitpunkt aktiv sind. */
    public function aktiv(int $zeit = 0): array
    {
        $zeit = $zeit > 0 ? $zeit : time();
        $tag = date('Y-m-d', $zeit);
        $out = [];
        foreach ($this->alle() as $a) {
            if ($a['von'] !== '' && $tag < $a['von']) {
                continue;
            }
            if ($a['bis'] !== '' && $tag > $a['bis']) {
                continue;
            }
            $out[] = $a;
        }
        return $out;
    }

    /** Kategorie-IDs, Artikel-ID und Marke (klein) einer Variante. */
    private function info(int $vid): array
    {
        if (isset($this->info[$vid])) {
            return $this->info[$vid];
        }
        $info = ['item' => 0, 'kat' => [], 'marke' => ''];
        $this->auth->processUnguarded(function () use ($vid, &$info) {
            try {
                $repo = pluginApp(VariationRepositoryContract::class);
                $v = $this->arr($repo->show($vid, ['variationCategories'], 'de'));
                $info['item'] = (int)($v['itemId'] ?? 0);
                $cats = $v['variationCategories'] ?? [];
                $main = (int)($v['mainVariationId'] ?? 0);
                if (!$cats && $main > 0 && $main !== $vid) {
                    $m = $this->arr($repo->show($main, ['variationCategories'], 'de'));
                    $cats = $m['variationCategories'] ?? [];
                }
                foreach ((array)$cats as $vc) {
                    $cid = (int)($vc['categoryId'] ?? 0);
                    if ($cid > 0) {
                        foreach ($this->mitEltern($cid) as $k) {
                            $info['kat'][$k] = true;
                        }
                    }
                }
                if ($info['item'] > 0) {
                    $it = $this->arr(pluginApp(ItemRepositoryContract::class)->show($info['item'], ['id', 'manufacturerId']));
                    $info['marke'] = $this->marke((int)($it['manufacturerId'] ?? 0));
                }
            } catch (\Throwable $e) {
            }
        });
        $this->info[$vid] = $info;
        return $info;
    }

    private function mitEltern(int $cid): array
    {
        if (isset($this->eltern[$cid])) {
            return $this->eltern[$cid];
        }
        $out = [$cid];
        $id = $cid;
        $repo = pluginApp(CategoryRepositoryContract::class);
        for ($i = 0; $i < 8; $i++) {
            try {
                $c = $this->arr($repo->get($id, 'de'));
            } catch (\Throwable $e) {
                break;
            }
            $p = (int)($c['parentCategoryId'] ?? 0);
            if ($p <= 0 || in_array($p, $out, true)) {
                break;
            }
            $out[] = $p;
            $id = $p;
        }
        $this->eltern[$cid] = $out;
        return $out;
    }

    private function marke(int $mid): string
    {
        if ($mid <= 0) {
            return '';
        }
        if (isset($this->marken[$mid])) {
            return $this->marken[$mid];
        }
        $name = '';
        try {
            $m = $this->arr(pluginApp(ManufacturerRepositoryContract::class)->findById($mid));
            $name = $this->norm((string)(($m['externalName'] ?? '') !== '' ? $m['externalName'] : ($m['name'] ?? '')));
            $intern = $this->norm((string)($m['name'] ?? ''));
            if ($intern !== '' && $intern !== $name) {
                $name .= '|' . $intern;
            }
        } catch (\Throwable $e) {
        }
        $this->marken[$mid] = $name;
        return $name;
    }

    private function passt(array $a, int $vid, int $vereinId): bool
    {
        if ($a['typ'] === 'alle') {
            return true;
        }
        if ($a['typ'] === 'verein') {
            return $vereinId > 0 && in_array($vereinId, $a['werte'], true);
        }
        if ($a['typ'] === 'var') {
            return in_array($vid, $a['werte'], true);
        }
        $info = $this->info($vid);
        if ($a['typ'] === 'art') {
            return in_array($info['item'], $a['werte'], true);
        }
        if ($a['typ'] === 'kat') {
            foreach ($a['werte'] as $k) {
                if (isset($info['kat'][$k])) {
                    return true;
                }
            }
            return false;
        }
        if ($a['typ'] === 'marke') {
            $namen = $info['marke'] === '' ? [] : explode('|', $info['marke']);
            foreach ($a['werte'] as $w) {
                foreach ($namen as $n) {
                    if ($n !== '' && preg_match('/^' . $w . '$/i', $n)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Aktion fuer eine Variante: ['faktor' => hoechster Faktor, 'plus' => Extrapunkte je Stueck, 'titel' => [...]]
     */
    public function fuer(int $vid, int $vereinId = 0, int $zeit = 0, ?array $aktiv = null): array
    {
        $aktiv = $aktiv ?? $this->aktiv($zeit);
        // plus: Extrapunkte gelten je Bestellung einmal (nicht je Stueck); pl = [Schluessel der Aktion, Punkte]
        $out = ['faktor' => 1.0, 'plus' => 0, 'titel' => [], 'pl' => []];
        foreach ($aktiv as $i => $a) {
            if (!$this->passt($a, $vid, $vereinId)) {
                continue;
            }
            if ($a['faktor'] > $out['faktor']) {
                $out['faktor'] = $a['faktor'];
            }
            $out['plus'] += $a['plus'];
            if ($a['plus'] > 0) {
                $out['pl'][] = [$i . '|' . (string)$a['titel'], (int)$a['plus']];
            }
            $out['titel'][] = $a['titel'];
        }
        return $out;
    }

    /**
     * Zusatzpunkte fuer einen Auftrag.
     * $posten: Liste ['vid' => int, 'menge' => float, 'wert' => float (anteilig nach Rabatt)]
     * Rueckgabe: ['punkte' => int, 'titel' => [..]]
     */
    public function zusatz(array $posten, int $rate, int $vereinId, int $zeit): array
    {
        $aktiv = $this->aktiv($zeit);
        if (!$aktiv) {
            return ['punkte' => 0, 'titel' => []];
        }
        $p = 0;
        $titel = [];
        $einmal = [];
        foreach ($posten as $po) {
            $vid = (int)($po['vid'] ?? 0);
            if ($vid <= 0) {
                continue;
            }
            $f = $this->fuer($vid, $vereinId, $zeit, $aktiv);
            if ($f['faktor'] <= 1 && $f['plus'] <= 0) {
                continue;
            }
            $basis = (int)floor(max(0.0, (float)$po['wert'])) * $rate;
            $p += (int)floor($basis * ($f['faktor'] - 1));
            foreach ($f['pl'] as $x) {
                $einmal[(string)$x[0]] = (int)$x[1]; // je Aktion und Bestellung einmal
            }
            foreach ($f['titel'] as $t) {
                $titel[$t] = true;
            }
        }
        $p += array_sum($einmal);
        return ['punkte' => max(0, $p), 'titel' => array_keys($titel)];
    }
    /**
     * Eine einzelne Regel (z. B. ein Coupon) wie eine Aktion lesen.
     * Rueckgabe wie alle()[i] oder [] bei ungueltiger Angabe.
     */
    public function regel(string $von, string $bis, string $faktor, string $gilt, string $titel): array
    {
        $teile = [trim($von), trim($bis), trim($faktor), trim($gilt) === '' ? 'alle' : trim($gilt), trim($titel)];
        $f = str_replace(',', '.', $teile[2]);
        $fa = 1.0;
        $plus = 0;
        if (preg_match('/^x\s*([0-9.]+)$/i', $f, $m)) {
            $fa = max(1.0, (float)$m[1]);
        } elseif (preg_match('/^\+\s*([0-9]+)$/', $f, $m)) {
            $plus = (int)$m[1];
        }
        $typ = 'alle';
        $werte = [];
        if (preg_match('/^(kat|marke|art|var|verein)\s*:\s*(.+)$/i', $teile[3], $m)) {
            $typ = $this->typ($m[1]);
            foreach (explode(',', $m[2]) as $w) {
                $w = $typ === 'marke' ? $this->norm($w) : trim($w);
                if ($w !== '') {
                    $werte[] = $typ === 'marke' ? $w : (int)$w;
                }
            }
        }
        return ['von' => $teile[0], 'bis' => $teile[1], 'faktor' => $fa, 'plus' => $plus, 'typ' => $typ, 'werte' => $werte, 'titel' => $teile[4]];
    }

    /** Warenwert der Posten, fuer die eine Regel gilt. */
    public function wertFuer(array $regel, array $posten, int $vereinId): float
    {
        $w = 0.0;
        foreach ($posten as $po) {
            $vid = (int)($po['vid'] ?? 0);
            if ($vid > 0 && $this->passt($regel, $vid, $vereinId)) {
                $w += max(0.0, (float)($po['wert'] ?? 0));
            }
        }
        return $w;
    }
}
