<?php

namespace S39Staffel\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use Plenty\Modules\Webshop\Contracts\ContactRepositoryContract;
use Plenty\Modules\Account\Contact\Models\Contact;
use S39Staffel\Services\PunktspielService;
use S39Staffel\Services\AktionService;
use S39Staffel\Services\PunkteService;

/**
 * Punktspiel-Anmeldung mit Vereinswahl.
 * GET  /rest/s39staffel/punktspiel/vereine   Liste der Partnervereine [{id,name,img}] (oeffentlich)
 * GET  /rest/s39staffel/punktspiel           Status des angemeldeten Kunden
 * POST /rest/s39staffel/punktspiel           {verein: <Kategorie-ID>|"nicht", freitext, agb: 1}
 */
class PunktspielController extends Controller
{
    public function vereine(Request $request, Response $response, PunktspielService $service, ContactRepositoryContract $contacts)
    {
        try {
            // Neuaufbau und Diagnose nur fuer Verwalter (sonst von aussen beliebig oft ausloesbar)
            $c = $contacts->getContact();
            $darf = ($c instanceof Contact) && $service->verwalter((int)$c->id);
            if ($darf && (string)$request->get('roh', '') === '1') {
                $list = $service->vereineRoh();
                return $response->json(['count' => count($list), 'vereine' => $list]);
            }
            $list = $service->vereine($darf && (string)$request->get('neu', '') === '1');
            return $response->json(['count' => count($list), 'vereine' => $list]);
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    public function show(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['angemeldetImShop' => false, 'modus' => $service->mode()]);
            }
            if ((string)$request->get('diag', '') === '1') {
                $d = $service->diag((int)$c->id);
                if (empty($d['error'])) {
                    $d['auftraege'] = pluginApp(PunkteService::class)->auftraege((int)$c->id);
                }
                return $response->json($d);
            }
            return $response->json(array_merge(['angemeldetImShop' => true], $service->status((int)$c->id, (int)$c->classId)));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    public function store(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['ok' => false, 'error' => 'Bitte zuerst anmelden.'], 401);
            }
            if ((string)$request->get('agb', '') !== '1') {
                return $response->json(['ok' => false, 'error' => 'Bitte die Teilnahmebedingungen bestätigen.'], 400);
            }
            $verein = (string)$request->get('verein', '');
            if ($verein === '') {
                return $response->json(['ok' => false, 'error' => 'Bitte einen Verein wählen.'], 400);
            }
            $out = $service->anmelden((int)$c->id, (int)$c->classId, $verein, (string)$request->get('freitext', ''), (string)$request->get('werber', ''), (string)$request->get('vereinLink', ''));
            if (!empty($out['ok'])) {
                try {
                    pluginApp(PunkteService::class)->willkommen((int)$c->id);
                } catch (\Throwable $e) {
                }
            }
            return $response->json($out, $out['ok'] ? 200 : 403);
        } catch (\Throwable $e) {
            return $response->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /** GET /rest/s39staffel/punktspiel/konto[?frisch=1]  Punktestand und Verlauf des angemeldeten Kunden */
    public function konto(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['angemeldetImShop' => false]);
            }
            if ((string)$request->get('kurz', '') === '1') {
                // Nur Teilnahme und Punkte je Euro (Artikelseite, Teamshop): ohne Pruefungen, schnell
                return $response->json(['angemeldetImShop' => true, 'teilnehmer' => !empty($punkte->teilnehmer((int)$c->id)),
                    'proEuro' => $punkte->proEuro(), 'privat' => pluginApp(PunktspielService::class)->privatKlasse((int)$c->classId)]);
            }
            $name = trim((string)$c->firstName . ' ' . (string)$c->lastName);
            return $response->json(array_merge(['angemeldetImShop' => true, 'kontaktId' => (int)$c->id, 'name' => $name,
                'privat' => pluginApp(PunktspielService::class)->privatKlasse((int)$c->classId)],
                $punkte->konto((int)$c->id, (string)$c->email, (string)$c->birthdayAt, (string)$request->get('frisch', '') === '1', (string)$request->get('rb', '') === '1')));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    /** GET /rest/s39staffel/punktspiel/start  Status und Konto in einer Abfrage (schneller Seitenaufbau) */
    public function start(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['status' => ['angemeldetImShop' => false, 'modus' => $service->mode()], 'konto' => null]);
            }
            $st = array_merge(['angemeldetImShop' => true], $service->status((int)$c->id, (int)$c->classId));
            $kt = null;
            if (empty($st['angemeldet']) || empty($st['privat'])) {
                // Vereinskonto (Ansprechpartner): Vereinskasse auch ohne Teilnahme
                $kasse = $punkte->kasse((int)$c->id);
                if ($kasse) {
                    $kt = ['angemeldetImShop' => true, 'teilnehmer' => false, 'kasse' => $kasse];
                }
            } elseif (!empty($st['angemeldet'])) {
                $name = trim((string)$c->firstName . ' ' . (string)$c->lastName);
                $kt = array_merge(['angemeldetImShop' => true, 'kontaktId' => (int)$c->id, 'name' => $name],
                    $punkte->konto((int)$c->id, (string)$c->email, (string)$c->birthdayAt, (string)$request->get('frisch', '') === '1'));
            }
            return $response->json(['status' => $st, 'konto' => $kt, 'kontaktId' => (int)$c->id]);
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    /** GET /rest/s39staffel/punktspiel/aktion?v=1,2,3  aktive Punktspiel-Aktionen und je Variante Faktor/Extrapunkte (auch fuer Gaeste) */
    public function aktion(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte, AktionService $aktionen)
    {
        try {
            $aktiv = $aktionen->aktiv();
            $liste = [];
            foreach ($aktiv as $a) {
                if ($a['typ'] !== 'verein') {
                    $liste[] = ['titel' => $a['titel'], 'faktor' => $a['faktor'], 'plus' => $a['plus'], 'bis' => $a['bis'], 'typ' => $a['typ']];
                }
            }
            $je = [];
            if ($aktiv) {
                $verein = 0;
                $c = $contacts->getContact();
                if ($c instanceof Contact) {
                    $tn = $punkte->teilnehmer((int)$c->id);
                    $verein = (int)($tn['vereinId'] ?? 0);
                }
                $n = 0;
                foreach (explode(',', (string)$request->get('v', '')) as $v) {
                    $vid = (int)$v;
                    if ($vid <= 0 || isset($je[$vid]) || $n++ >= 50) {
                        continue;
                    }
                    $f = $aktionen->fuer($vid, $verein, 0, $aktiv);
                    if ($f['faktor'] > 1 || $f['plus'] > 0) {
                        $je[$vid] = $f;
                    }
                }
            }
            // keine: gerade gar keine Aktion aktiv -> der Shop fragt dann eine Weile nicht mehr je Artikel nach
            return $response->json(['aktionen' => $liste, 'je' => (object)$je, 'keine' => !$aktiv, 'maxProzent' => $punkte->zusatzMaxProzent()]);
        } catch (\Throwable $e) {
            return $response->json(['aktionen' => [], 'je' => (object)[], 'error' => $e->getMessage()]);
        }
    }

    /** GET /rest/s39staffel/punktspiel/lauf  faellige Punkte freischalten (hoechstens alle 5 Minuten) */
    public function lauf(Response $response, PunkteService $punkte)
    {
        try {
            return $response->json($punkte->lauf());
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/testbuchung {orderId}  nur Testkontakte im Testmodus */
    public function testbuchung(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact) || $service->mode() !== 'test' || !$service->allowed((int)$c->id)) {
                return $response->json(['error' => 'nur Testkontakt im Testmodus'], 403);
            }
            return $response->json($punkte->nachbuchen((int)$c->id, (int)$request->get('orderId', 0)));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/einloesen {euro, warenkorb: 1|0}  Punkte einloesen (Code erzeugen) */
    public function einloesen(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $r = $punkte->einloesen((int)$c->id, (int)$request->get('euro', 0), (string)$request->get('warenkorb', '1') !== '0');
            return $response->json($r, empty($r['fehler']) ? 200 : 422);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das Einlösen hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/einloesen/zurueck {code}  nicht genutzten Code zuruecknehmen */
    public function zurueck(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $r = $punkte->zuruecknehmen((int)$c->id, trim((string)$request->get('code', '')), true);
            return $response->json($r, empty($r['fehler']) ? 200 : 422);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    /** GET /rest/s39staffel/punktspiel/kampagne  Diagnose Einloesen, nur Testkontakte im Testmodus */
    public function kampagne(Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact) || $service->mode() !== 'test' || !$service->allowed((int)$c->id)) {
                return $response->json(['error' => 'nur Testkontakt im Testmodus'], 403);
            }
            return $response->json($punkte->kampagnenInfo());
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/testkorrektur {punkte, text}  nur Testkontakte im Testmodus */
    public function testkorrektur(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact) || $service->mode() !== 'test' || !$service->allowed((int)$c->id)) {
                return $response->json(['error' => 'nur Testkontakt im Testmodus'], 403);
            }
            return $response->json($punkte->korrektur((int)$c->id, (int)$request->get('punkte', 0), (string)$request->get('text', '')));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/testaufraeumen {seit, alles}  nur Testkontakte im Testmodus; alles=1 loescht alle Buchungen des Testkontakts seit dem Datum (Kunde und Vereinsanteil) */
    public function testaufraeumen(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact) || $service->mode() !== 'test' || !$service->allowed((int)$c->id)) {
                return $response->json(['error' => 'nur Testkontakt im Testmodus'], 403);
            }
            return $response->json($punkte->testAufraeumen((int)$c->id, (string)$request->get('seit', ''), (string)$request->get('alles', '') === '1'));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    private function auswertungErlaubt(ContactRepositoryContract $contacts, PunktspielService $service): bool
    {
        $c = $contacts->getContact();
        return ($c instanceof Contact) && $service->mode() === 'test' && $service->allowed((int)$c->id);
    }

    /**
     * GET /rest/s39staffel/punktspiel/auswertung?monat=JJJJ-MM[&format=csv]  Monatsauswertung ansehen
     * Nur Testkontakte im Testmodus (die Mail an die Buchhaltung geht automatisch ueber den Takt).
     */
    public function auswertung(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            if (!$this->auswertungErlaubt($contacts, $service)) {
                return $response->json(['error' => 'nur Testkontakt im Testmodus'], 403);
            }
            $a = $punkte->auswertung((string)$request->get('monat', ''));
            if ((string)$request->get('format', '') === 'csv') {
                return $response->make($punkte->auswertungCsv($a), 200, [
                    'Content-Type' => 'text/csv; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="Punktspiel_Auswertung_' . $a['monat'] . '.csv"',
                ]);
            }
            return $response->json($a);
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage(), 'line' => $e->getLine()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/auswertung/senden {monat, an}  Testmail (nur Testkontakte im Testmodus) */
    public function auswertungSenden(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            if (!$this->auswertungErlaubt($contacts, $service)) {
                return $response->json(['error' => 'nur Testkontakt im Testmodus'], 403);
            }
            $monat = (string)$request->get('monat', '');
            if (!preg_match('/^\d{4}-\d{2}$/', $monat)) {
                return $response->json(['error' => 'monat JJJJ-MM fehlt'], 400);
            }
            return $response->json($punkte->auswertungSenden($monat, trim((string)$request->get('an', ''))));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage(), 'line' => $e->getLine()], 500);
        }
    }

    /** GET /rest/s39staffel/punktspiel/verein?id=VereinsID  Vereinsdaten fuer die Teamshop-Seite (oeffentlich, nur Summen) */
    public function verein(Request $request, Response $response, PunkteService $punkte)
    {
        try {
            return $response->json($punkte->vereinOeffentlich((int)$request->get('id', 0)));
        } catch (\Throwable $e) {
            return $response->json(['aktiv' => false, 'error' => $e->getMessage()]);
        }
    }

    /** GET /rest/s39staffel/punktspiel/rangliste  Vereins-Rangliste der Saison (oeffentlich) */
    public function rangliste(Response $response, PunkteService $punkte)
    {
        try {
            $r = $punkte->ranglisten();
            return $response->json(array_merge($r, ['liste' => $r['saison'], 'anzahl' => count($r['saison'])]));
        } catch (\Throwable $e) {
            return $response->json(['liste' => [], 'error' => $e->getMessage()]);
        }
    }

    /** POST /rest/s39staffel/punktspiel/ueberlassen {punkte}  Punkte an die Vereinskasse (0 = alle) */
    /** POST /rest/s39staffel/punktspiel/profil {sport: "Handball,Laufen", schuh, oben, hose} */
    public function profil(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            if ((string)$request->get('loeschen', '') === '1') {
                $r = $service->profilLoeschen((int)$c->id);
                return $response->json($r, empty($r['fehler']) ? 200 : 422);
            }
            $r = $service->profilSpeichern((int)$c->id, (string)$request->get('sport', ''), (string)$request->get('schuh', ''),
                (string)$request->get('oben', ''), (string)$request->get('hose', ''), (string)$request->get('geb', ''));
            return $response->json($r, empty($r['fehler']) ? 200 : 422);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    /** POST punktspiel/coupon {id}  Kunde aktiviert einen Coupon */
    public function coupon(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $r = $punkte->couponAktivieren((int)$c->id, substr((string)$request->get('id', ''), 0, 40));
            return $response->json($r, empty($r['fehler']) ? 200 : 422);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    public function ueberlassen(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $r = $punkte->ueberlassen((int)$c->id, (int)$request->get('punkte', 0));
            return $response->json($r, empty($r['fehler']) ? 200 : 422);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/auto {an: 1|0}  alle Punkte automatisch an den Verein */
    public function auto(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $an = (string)$request->get('an', '0') === '1';
            if (!$service->setzeAuto((int)$c->id, $an)) {
                return $response->json(['fehler' => 'Du bist noch nicht beim Punktspiel angemeldet.'], 422);
            }
            $n = $an ? $punkte->autoUeberlassen((int)$c->id) : 0;
            return $response->json(['ok' => true, 'an' => $an, 'uebertragen' => $n]);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/tipp {spiel, heim, gast}  Tipp abgeben oder aendern (bis zum Anpfiff) */
    public function tipp(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $h = (string)$request->get('heim', '');
            $g = (string)$request->get('gast', '');
            if (!preg_match('/^\d{1,2}$/', $h) || !preg_match('/^\d{1,2}$/', $g)) {
                return $response->json(['fehler' => 'Bitte ein Ergebnis zwischen 0 und 99 eingeben.'], 422);
            }
            $r = $punkte->tippAbgeben((int)$c->id, substr((string)$request->get('spiel', ''), 0, 40), (int)$h, (int)$g);
            return $response->json($r, empty($r['ok']) ? 422 : 200);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    /** GET /rest/s39staffel/punktspiel/verein/karte?id=  Live-Stand der Vereinskasse als kleine Seite zum Einbinden (iframe) */
    public function vereinKarte(Request $request, Response $response, PunkteService $punkte)
    {
        $kopf = ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'public, max-age=600', 'X-Content-Type-Options' => 'nosniff'];
        try {
            $id = (int)$request->get('id', 0);
            $d = $id > 0 ? $punkte->vereinOeffentlich($id) : [];
            if (empty($d['aktiv'])) {
                return $response->make('<!doctype html><meta charset="utf-8"><title>Sport39 Punktspiel</title>', 404, $kopf);
            }
            $ziele = [];
            if (!empty($d['ziele'])) {
                foreach ((array)$d['ziele'] as $z) {
                    $ziele[] = ['titel' => (string)$z['titel'], 'stand' => (int)$z['stand'], 'punkte' => (int)$z['punkte'], 'prozent' => (int)$z['prozent']];
                }
            } elseif (!empty($d['ziel']) && !empty($d['ziel']['punkte'])) {
                $ziele[] = ['titel' => (string)$d['ziel']['titel'], 'stand' => max(0, (int)$d['punkte']), 'punkte' => (int)$d['ziel']['punkte'], 'prozent' => (int)($d['ziel']['prozent'] ?? 0)];
            }
            $zh = '';
            foreach (array_slice($ziele, 0, 3) as $z) {
                $zh .= '<div class="z"><div class="zt"><b>' . $this->h($z['titel']) . '</b><span>' . ($z['prozent'] >= 100 ? 'Geschafft' : $z['prozent'] . ' %') . '</span></div>'
                    . '<div class="bar"><i style="width:' . max(2, min(100, $z['prozent'])) . '%"></i></div>'
                    . '<div class="s">' . $this->zahl($z['stand']) . ' von ' . $this->zahl($z['punkte']) . ' Punkten</div></div>';
            }
            $punkteJetzt = max(0, (int)$d['punkte']);
            $html = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<meta name="robots" content="noindex"><title>Sport39 Punktspiel – ' . $this->h($d['name']) . '</title><style>'
                . 'html,body{margin:0}body{font-family:Arial,Helvetica,sans-serif;background:#151515;color:#fff;padding:16px;box-sizing:border-box}'
                . '.k{font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:#c7cbd1}.n{font-size:17px;font-weight:700;margin:2px 0 10px}'
                . '.p{font-size:34px;font-weight:800;line-height:1}.p small{font-size:14px;font-weight:700}.s{font-size:12px;color:#c7cbd1;margin-top:3px}'
                . '.z{margin-top:12px}.zt{display:flex;justify-content:space-between;gap:10px;font-size:13px}.zt span{color:#52C55A;font-weight:700;white-space:nowrap}'
                . '.bar{height:8px;border-radius:4px;background:#333;overflow:hidden;margin:5px 0 0}.bar i{display:block;height:100%;background:#52C55A}'
                . 'a.b{display:block;margin-top:16px;background:#E2001A;color:#fff;text-decoration:none;font-weight:700;text-align:center;border-radius:6px;padding:11px 12px;font-size:15px}'
                . '</style></head><body><div class="k">Sport39 Punktspiel · Vereinskasse</div><div class="n">' . $this->h($d['name']) . '</div>'
                . '<div class="p">' . $this->zahl($punkteJetzt) . ' <small>Punkte</small></div><div class="s">' . number_format($punkteJetzt / 100, 2, ',', '.') . ' € · '
                . (int)$d['sammler'] . ((int)$d['sammler'] === 1 ? ' Mitglied sammelt' : ' Mitglieder sammeln') . '</div>' . $zh
                . '<a class="b" href="https://www.sport39.de/punktspiel/?v=' . $id . '" target="_blank" rel="noopener">Jetzt mitsammeln</a></body></html>';
            return $response->make($html, 200, $kopf);
        } catch (\Throwable $e) {
            return $response->make('<!doctype html><meta charset="utf-8"><title>Sport39 Punktspiel</title>', 500, $kopf);
        }
    }

    private function h($t): string
    {
        return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
    }

    private function zahl($n): string
    {
        return number_format((int)$n, 0, ',', '.');
    }

    /** POST /rest/s39staffel/punktspiel/wahl {zielId?, bestenliste?}  Sammelziel waehlen / Zustimmung zur Bestenliste im Verein */
    public function wahl(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $tn = $punkte->teilnehmer((int)$c->id);
            $vid = (int)($tn['vereinId'] ?? 0);
            if (!$tn) {
                return $response->json(['fehler' => 'Du bist noch nicht beim Punktspiel angemeldet.'], 422);
            }
            $w = [];
            $zielId = $request->get('zielId', null);
            if ($zielId !== null) {
                $zielId = (string)$zielId;
                $ok = $zielId === '';
                foreach ($punkte->ziele($vid) as $z) {
                    if ($z['id'] === $zielId) {
                        $ok = true;
                    }
                }
                if (!$ok) {
                    return $response->json(['fehler' => 'Dieses Sammelziel gibt es nicht mehr. Bitte lade die Seite neu.'], 422);
                }
                $w['zielId'] = $zielId;
            }
            $bl = $request->get('bestenliste', null);
            if ($bl !== null) {
                $w['bestenliste'] = (string)$bl === '1' || $bl === true;
            }
            if (!$w || !$service->setzeWahl((int)$c->id, $w)) {
                return $response->json(['fehler' => 'Das hat nicht geklappt.'], 422);
            }
            if (isset($w['bestenliste'])) {
                $punkte->vereinCacheLeeren($vid);
            }
            return $response->json(array_merge(['ok' => true], $w));
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/verein/einloesen {verein, euro}  Vereinskasse einloesen (nur Ansprechpartner) */
    public function vereinEinloesen(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $r = $punkte->vereinEinloesen((int)$c->id, (int)$request->get('verein', 0), (int)$request->get('euro', 0));
            return $response->json($r, empty($r['fehler']) ? 200 : 422);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/verein/zurueck {code}  Vereins-Code zuruecknehmen */
    public function vereinZurueck(Request $request, Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte melde dich an.'], 401);
            }
            $r = $punkte->vereinZurueck((int)$c->id, trim((string)$request->get('code', '')));
            return $response->json($r, empty($r['fehler']) ? 200 : 422);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => 'Das hat nicht geklappt.', 'error' => $e->getMessage()], 500);
        }
    }
}
