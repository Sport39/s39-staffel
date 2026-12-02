<?php

namespace S39Staffel\Services;

use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;

/**
 * Ersatz fuer die Plugin-Crons (starten in Set 37 nicht).
 * Route GET /rest/s39staffel/takt – jeder Aufruf erledigt hoechstens EINEN faelligen Job:
 *   punkte        alle 15 Min.  PunkteService::lauf('takt')
 *   verfuegbarkeit alle 15 Min. AvailabilityService::run()   (Modus aus -> tut nichts)
 *   verfuegbarkeitVoll taeglich ab 3 Uhr  AvailabilityService::startFull()
 *   mitgliederpreis alle 15 Min. MemberPriceService::run()   (Modus aus -> tut nichts)
 *                 danach PunkteService::auffaelligSenden() (Liste auffaelliger Konten, Takt laut pkAuffaelligTakt)
 *   auswertung    alle 6 Std.   PunkteService::auswertungSenden() (Mail an die Buchhaltung, je Monat einmal ab Tag 5)
 * Sperre: laeuft ein Job (juenger als 3 Min.), wird nichts gestartet.
 */
class TaktService
{
    const PLUGIN = 'S39Staffel';
    const KEY = 'takt/stand.json';

    private $storage;

    public function __construct(StorageRepositoryContract $storage)
    {
        $this->storage = $storage;
    }

    private function load(): array
    {
        try {
            if ($this->storage->doesObjectExist(self::PLUGIN, self::KEY)) {
                $a = json_decode((string)$this->storage->getObject(self::PLUGIN, self::KEY)->body, true);
                return is_array($a) ? $a : [];
            }
        } catch (\Throwable $e) {
        }
        return [];
    }

    private function save(array $s)
    {
        try {
            $this->storage->uploadObject(self::PLUGIN, self::KEY, json_encode($s), false);
        } catch (\Throwable $e) {
        }
    }

    public function stand(): array
    {
        $s = $this->load();
        $out = [];
        foreach ($s as $k => $v) {
            $zeit = in_array($k, ['punkte', 'verfuegbarkeit', 'verfuegbarkeitVoll', 'mitgliederpreis', 'auswertung', 'laeuft', 'letzterTakt'], true);
            $out[$k] = ($zeit && (int)$v > 0) ? date('c', (int)$v) : $v;
        }
        return $out;
    }

    public function takt(): array
    {
        $s = $this->load();
        $jetzt = time();
        if (!empty($s['laeuft']) && $jetzt - (int)$s['laeuft'] < 180) {
            return ['skip' => 'laeuft gerade', 'stand' => $this->stand()];
        }
        $faellig = [];
        $intervall = 900;
        foreach (['punkte', 'verfuegbarkeit', 'mitgliederpreis'] as $job) {
            $last = (int)($s[$job] ?? 0);
            if ($jetzt - $last >= $intervall) {
                $faellig[$job] = $last;
            }
        }
        if ($jetzt - (int)($s['auswertung'] ?? 0) >= 21600) {
            $faellig['auswertung'] = (int)($s['auswertung'] ?? 0);
        }
        $heute3 = strtotime(date('Y-m-d') . ' 03:00:00');
        if ($jetzt >= $heute3 && (int)($s['verfuegbarkeitVoll'] ?? 0) < $heute3) {
            $faellig = ['verfuegbarkeitVoll' => 0] + $faellig;
        }
        if (!$faellig) {
            return ['skip' => 'nichts faellig', 'stand' => $this->stand()];
        }
        // am laengsten nicht gelaufener Job zuerst (Volllauf hat Vorrang)
        $job = '';
        $min = 99999999999;
        foreach ($faellig as $k => $last) {
            if ($k === 'verfuegbarkeitVoll') {
                $job = $k;
                break;
            }
            if ($last < $min) {
                $min = $last;
                $job = $k;
            }
        }
        $s['laeuft'] = $jetzt;
        $s['laeuftJob'] = $job;
        $this->save($s);

        $start = time();
        $fehler = '';
        try {
            if ($job === 'punkte') {
                $ps = pluginApp(PunkteService::class);
                $ps->lauf('takt');
                try {
                    $ps->auffaelligSenden();
                } catch (\Throwable $e) {
                }
            } elseif ($job === 'verfuegbarkeit') {
                pluginApp(AvailabilityService::class)->run();
            } elseif ($job === 'verfuegbarkeitVoll') {
                pluginApp(AvailabilityService::class)->startFull();
            } elseif ($job === 'mitgliederpreis') {
                pluginApp(MemberPriceService::class)->run();
            } elseif ($job === 'auswertung') {
                pluginApp(PunkteService::class)->auswertungSenden();
            }
        } catch (\Throwable $e) {
            $fehler = $e->getMessage();
        }

        $s = $this->load();
        $s[$job] = $jetzt;
        $s['laeuft'] = 0;
        $s['letzterJob'] = $job;
        $s['letzterTakt'] = $jetzt;
        $s['sekunden'] = time() - $start;
        $s['fehler'] = $fehler;
        $this->save($s);
        return ['job' => $job, 'sekunden' => time() - $start, 'fehler' => $fehler, 'stand' => $this->stand()];
    }
}
