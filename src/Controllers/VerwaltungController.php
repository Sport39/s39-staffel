<?php

namespace S39Staffel\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use Plenty\Modules\Webshop\Contracts\ContactRepositoryContract;
use Plenty\Modules\Account\Contact\Models\Contact;
use S39Staffel\Services\PunktspielService;
use S39Staffel\Services\PunkteService;

/**
 * Punktspiel-Controllcenter ("Punktspiel verwalten") fuer Sport39-Mitarbeiter.
 * Zugriff: Kontakt-IDs in pkVerwalter, im Testmodus auch die Testkontakte (psTestContacts).
 *
 * GET  /rest/s39staffel/punktspiel/verwaltung                      Daten + Uebersicht
 * POST /rest/s39staffel/punktspiel/verwaltung/speichern            {bereich, ...Felder}
 * POST /rest/s39staffel/punktspiel/verwaltung/loeschen             {bereich, id}
 * POST /rest/s39staffel/punktspiel/verwaltung/einstellung          {auffaelligTakt, monatsmail}
 * GET  /rest/s39staffel/punktspiel/verwaltung/kunde?id=            Kundenansicht
 * POST /rest/s39staffel/punktspiel/verwaltung/buchen               {id, punkte, grund}
 * POST /rest/s39staffel/punktspiel/verwaltung/einchecken           {veranstaltung, kunde}
 * GET  /rest/s39staffel/punktspiel/verwaltung/auffaellig
 * POST /rest/s39staffel/punktspiel/verwaltung/auffaellig           {key, erledigt}
 * GET  /rest/s39staffel/punktspiel/verwaltung/auswertung?zeitraum=JJJJ|JJJJ-MM[&format=csv]
 * POST /rest/s39staffel/punktspiel/einchecken                      {code}  Gast checkt selbst ein (QR-Code)
 */
class VerwaltungController extends Controller
{
    const BEREICHE = ['ziele', 'preise', 'abzeichen', 'veranstaltungen', 'aktionen', 'coupons', 'duelle', 'tipps'];

    private function ich(ContactRepositoryContract $contacts, PunktspielService $ps): int
    {
        $c = $contacts->getContact();
        if (!($c instanceof Contact)) {
            return 0;
        }
        return $ps->verwalter((int)$c->id) ? (int)$c->id : 0;
    }

    /** Schutz vor Tippfehlern: Faktor hoechstens x10, Extrapunkte hoechstens +5000. '' = in Ordnung. */
    private function zuHoch(string $f): string
    {
        $f = str_replace(',', '.', $f);
        if (preg_match('/^x([0-9.]+)$/i', $f, $m) && ((float)$m[1] > 10 || (float)$m[1] < 1)) {
            return 'Der Faktor muss zwischen x1 und x10 liegen.';
        }
        if (preg_match('/^\+([0-9]+)$/', $f, $m) && (int)$m[1] > 5000) {
            return 'Höchstens +5000 Extrapunkte.';
        }
        return '';
    }

    private function nein(Response $response)
    {
        return $response->json(['fehler' => 'Kein Zugriff. Bitte mit einem freigeschalteten Mitarbeiterkonto anmelden.'], 403);
    }

    private function txt(Request $request, string $k, int $max = 200): string
    {
        $v = trim((string)$request->get($k, ''));
        return mb_substr($v, 0, $max);
    }

    private function datum(string $v): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    }

    private function neueId(string $bereich, array $liste): string
    {
        $p = ['ziele' => 'z', 'preise' => 'p', 'abzeichen' => 'a', 'veranstaltungen' => 'v', 'aktionen' => 'k', 'coupons' => 'c', 'duelle' => 'd', 'tipps' => 't'];
        return ($p[$bereich] ?? 'x') . date('ymdHis') . count($liste);
    }

    private function code(string $id): string
    {
        $z = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $x = (time() * 1103515245 + strlen($id) * 2654435761 + 739214857) % 2147483647;
        for ($i = 0; $i < strlen($id); $i++) {
            $x = ($x * 31 + ord(substr($id, $i, 1))) % 2147483647;
        }
        $c = '';
        for ($i = 0; $i < 6; $i++) {
            $x = ($x * 48271 + 7919 * ($i + 1)) % 2147483647;
            if ($x < 0) {
                $x = -$x;
            }
            $c .= substr($z, $x % 32, 1);
        }
        return $c;
    }

    /** GET verwaltung/darf  leichter Test fuer den Menuepunkt */
    public function darf(Response $response, ContactRepositoryContract $contacts, PunktspielService $ps)
    {
        try {
            return $response->json(['ok' => $this->ich($contacts, $ps) > 0]);
        } catch (\Throwable $e) {
            return $response->json(['ok' => false]);
        }
    }

    /** GET verwaltung */
    public function index(Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            if (!$this->ich($contacts, $ps)) {
                return $this->nein($response);
            }
            $vw = $pk->vw();
            $vereine = [];
            foreach ($ps->vereine() as $v) {
                $vereine[] = ['id' => (int)$v['id'], 'name' => (string)$v['name'], 'img' => (string)($v['img'] ?? '')];
            }
            $ziele = [];
            foreach ((array)($vw['ziele'] ?? []) as $z) {
                $z['gesammelt'] = $pk->kassenStand((int)($z['vereinId'] ?? 0));
                // bei mehreren laufenden Zielen eines Vereins: Stand je Ziel statt Kassenstand
                foreach ((array)($pk->zieleStand((int)($z['vereinId'] ?? 0))['ziele'] ?? []) as $zs) {
                    if ((string)$zs['id'] === (string)($z['id'] ?? '')) {
                        $z['gesammelt'] = (int)$zs['stand'];
                        $z['jeZiel'] = true;
                    }
                }
                $ziele[] = $z;
            }
            $ver = [];
            foreach ((array)($vw['veranstaltungen'] ?? []) as $v) {
                $v['gaeste'] = $pk->eingecheckt((string)($v['id'] ?? ''));
                $ver[] = $v;
            }
            return $response->json(['ok' => true, 'modus' => $ps->mode(), 'heute' => date('Y-m-d'),
                'ziele' => $ziele, 'preise' => (array)($vw['preise'] ?? []), 'abzeichen' => (array)($vw['abzeichen'] ?? []),
                'veranstaltungen' => $ver, 'aktionen' => (array)($vw['aktionen'] ?? []),
                'coupons' => (array)($vw['coupons'] ?? []), 'couponZaehler' => $pk->couponZaehler(), 'mailStand' => $pk->mailStand(), 'duelle' => $pk->duellUebersicht(), 'meilensteine' => $pk->meilensteine(), 'tipps' => (array)($vw['tipps'] ?? []), 'tippStand' => $pk->tippUebersicht(), 'vereinskonten' => $pk->vereinskonten(),
                'auffaelligTakt' => (string)($vw['auffaelligTakt'] ?? ''), 'monatsmail' => !empty($vw['monatsmail']),
                'uebersicht' => $pk->uebersicht(), 'vereine' => $vereine]);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage(), 'line' => $e->getLine()], 500);
        }
    }

    /** POST verwaltung/speichern */
    public function speichern(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            $ich = $this->ich($contacts, $ps);
            if (!$ich) {
                return $this->nein($response);
            }
            $bereich = (string)$request->get('bereich', '');
            if (!in_array($bereich, self::BEREICHE, true)) {
                return $response->json(['fehler' => 'Unbekannter Bereich.'], 400);
            }
            $vw = $pk->vw();
            $liste = (array)($vw[$bereich] ?? []);
            $id = $this->txt($request, 'id', 40);
            $alt = [];
            $pos = -1;
            foreach ($liste as $i => $e) {
                if ($id !== '' && (string)($e['id'] ?? '') === $id) {
                    $alt = $e;
                    $pos = $i;
                }
            }
            if ($id === '') {
                $id = $this->neueId($bereich, $liste);
            }
            $aktiv = (string)$request->get('aktiv', '1') !== '0';
            $e = ['id' => $id, 'aktiv' => $aktiv, 'angelegt' => (string)($alt['angelegt'] ?? date('c')), 'geaendert' => date('c'), 'vonKontakt' => $ich];
            if ($bereich === 'ziele') {
                $vid = (int)$request->get('vereinId', 0);
                $euro = (float)str_replace(',', '.', (string)$request->get('euro', '0'));
                $titel = $this->txt($request, 'titel', 120);
                if ($vid <= 0 || $titel === '' || $euro <= 0 || $euro > 100000) {
                    return $response->json(['fehler' => 'Bitte Verein, Bezeichnung und Betrag (über 0 €) angeben.'], 400);
                }
                $name = '';
                foreach ($ps->vereine() as $v) {
                    if ((int)$v['id'] === $vid) {
                        $name = (string)$v['name'];
                    }
                }
                $e = array_merge($e, ['vereinId' => $vid, 'vereinName' => $name, 'titel' => $titel, 'euro' => round($euro, 2),
                    'punkte' => (int)round($euro * 100), 'bis' => $this->datum((string)$request->get('bis', ''))]);
                $pk->vereinCacheLeeren($vid);
                if (!empty($alt['vereinId']) && (int)$alt['vereinId'] !== $vid) {
                    $pk->vereinCacheLeeren((int)$alt['vereinId']);
                }
            } elseif ($bereich === 'preise') {
                $typ = (string)$request->get('typ', 'monat') === 'saison' ? 'saison' : 'monat';
                $zr = $this->txt($request, 'zeitraum', 10);
                $ok = $typ === 'monat' ? preg_match('/^\d{4}-\d{2}$/', $zr) : preg_match('/^\d{4}\/\d{2}$/', $zr);
                $titel = $this->txt($request, 'titel', 120);
                if (!$ok || $titel === '') {
                    return $response->json(['fehler' => 'Bitte Zeitraum und Preis angeben.'], 400);
                }
                $e = array_merge($e, ['typ' => $typ, 'zeitraum' => $zr, 'platz' => max(1, min(3, (int)$request->get('platz', 1))),
                    'titel' => $titel, 'text' => $this->txt($request, 'text', 400), 'bild' => $this->txt($request, 'bild', 400)]);
            } elseif ($bereich === 'abzeichen') {
                $regel = $this->txt($request, 'regel', 40);
                $titel = $this->txt($request, 'titel', 60);
                if ($titel === '' || !preg_match('/^(kaeufe|veranstaltung|werben|stufe)(:\d{1,3})?$|^(profil|verein|stempel)$/', $regel)) {
                    return $response->json(['fehler' => 'Bitte Name und Bedingung angeben.'], 400);
                }
                $e = array_merge($e, ['titel' => $titel, 'text' => $this->txt($request, 'text', 200), 'kuerzel' => mb_substr($this->txt($request, 'kuerzel', 3), 0, 3),
                    'regel' => $regel, 'punkte' => max(0, min(5000, (int)$request->get('punkte', 50)))]);
            } elseif ($bereich === 'tipps') {
                $heim = $this->txt($request, 'heim', 60);
                $gast = $this->txt($request, 'gast', 60);
                $an = (int)strtotime((string)$request->get('anpfiff', ''));
                if ($heim === '' || $gast === '' || $an <= 0) {
                    return $response->json(['fehler' => 'Bitte Heimmannschaft, Gast und Anpfiff (Datum und Uhrzeit) angeben.'], 400);
                }
                $st = $pk->tippUebersicht();
                if ($id !== '' && !empty($st[$id]['fertig'])) {
                    return $response->json(['fehler' => 'Dieses Spiel ist schon ausgewertet und kann nicht mehr geändert werden.'], 400);
                }
                $eh = trim((string)$request->get('ergH', ''));
                $eg = trim((string)$request->get('ergG', ''));
                if (($eh === '') !== ($eg === '') || ($eh !== '' && (!preg_match('/^\d{1,2}$/', $eh) || !preg_match('/^\d{1,2}$/', $eg)))) {
                    return $response->json(['fehler' => 'Bitte das Ergebnis vollständig eintragen (beide Zahlen) oder beide Felder leer lassen.'], 400);
                }
                if ($eh !== '' && time() < $an) {
                    return $response->json(['fehler' => 'Das Ergebnis kann erst nach dem Anpfiff eingetragen werden.'], 400);
                }
                if ($id !== '' && isset($alt['anpfiff']) && time() >= (int)strtotime((string)$alt['anpfiff']) && (int)strtotime((string)$alt['anpfiff']) !== $an) {
                    return $response->json(['fehler' => 'Der Anpfiff kann nach Spielbeginn nicht mehr geändert werden.'], 400);
                }
                $wertung = (string)$request->get('wertung', 'regulaer') === 'ende' ? 'ende' : 'regulaer';
                if ($id !== '' && isset($alt['anpfiff']) && time() >= (int)strtotime((string)$alt['anpfiff']) && (string)($alt['wertung'] ?? 'regulaer') !== $wertung) {
                    return $response->json(['fehler' => 'Die Wertung kann nach Spielbeginn nicht mehr geändert werden.'], 400);
                }
                $e = array_merge($e, ['heim' => $heim, 'gast' => $gast, 'titel' => $heim . ' – ' . $gast, 'anpfiff' => date('c', $an), 'ergH' => $eh, 'ergG' => $eg, 'wertung' => $wertung]);
            } elseif ($bereich === 'duelle') {
                $a = (int)$request->get('a', 0);
                $b = (int)$request->get('b', 0);
                $vonD = $this->datum((string)$request->get('vonDatum', ''));
                $bisD = $this->datum((string)$request->get('bisDatum', ''));
                $namen = [];
                foreach ($ps->vereine() as $v) {
                    $namen[(int)$v['id']] = (string)$v['name'];
                }
                if (!isset($namen[$a]) || !isset($namen[$b]) || $a === $b) {
                    return $response->json(['fehler' => 'Bitte zwei verschiedene Partnervereine wählen.'], 400);
                }
                if ($vonD === '' || $bisD === '' || $bisD < $vonD || strtotime($bisD) - strtotime($vonD) > 31 * 86400) {
                    return $response->json(['fehler' => 'Bitte Start und Ende angeben (höchstens 31 Tage).'], 400);
                }
                foreach ($pk->duellUebersicht() as $du) {
                    if ((string)($du['id'] ?? '') === $id && !empty($du['fertig'])) {
                        return $response->json(['fehler' => 'Dieses Duell ist schon ausgewertet und kann nicht mehr geändert werden.'], 400);
                    }
                }
                $bonus = max(0, min(50000, (int)$request->get('bonus', 2500)));
                $titel = $this->txt($request, 'titel', 80) ?: ($namen[$a] . ' gegen ' . $namen[$b]);
                $e = array_merge($e, ['titel' => $titel, 'a' => $a, 'b' => $b, 'aName' => $namen[$a], 'bName' => $namen[$b], 'von' => $vonD, 'bis' => $bisD,
                    'wertung' => (string)$request->get('wertung', 'gesamt') === 'mitglied' ? 'mitglied' : 'gesamt', 'bonus' => $bonus]);
                $pk->vereinCacheLeeren($a);
                $pk->vereinCacheLeeren($b);
            } elseif ($bereich === 'veranstaltungen') {
                $name = $this->txt($request, 'name', 80);
                $datum = $this->datum((string)$request->get('datum', ''));
                if ($name === '' || $datum === '') {
                    return $response->json(['fehler' => 'Bitte Name und Datum angeben.'], 400);
                }
                $von = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$request->get('von', '')) ? (string)$request->get('von') : '';
                $bis = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$request->get('bis', '')) ? (string)$request->get('bis') : '';
                if ($von !== '' && $bis !== '' && $bis <= $von) {
                    return $response->json(['fehler' => 'Das Ende des Eincheck-Zeitfensters muss nach dem Beginn liegen.'], 400);
                }
                $e = array_merge($e, ['name' => $name, 'datum' => $datum, 'zeit' => $this->txt($request, 'zeit', 30), 'ort' => $this->txt($request, 'ort', 120),
                    'von' => $von, 'bis' => $bis,
                    'punkte' => max(0, min(5000, (int)$request->get('punkte', 200))), 'code' => (string)($alt['code'] ?? $this->code($id))]);
            } elseif ($bereich === 'aktionen') {
                $vonD = $this->datum((string)$request->get('vonDatum', ''));
                $bisD = $this->datum((string)$request->get('bisDatum', ''));
                $f = str_replace(' ', '', $this->txt($request, 'faktor', 10));
                $gilt = $this->txt($request, 'gilt', 300) ?: 'alle';
                if ($vonD === '' || !preg_match('/^(x[0-9]+([.,][0-9]+)?|\+[0-9]{1,5})$/i', $f)) {
                    return $response->json(['fehler' => 'Bitte Startdatum und Faktor (z. B. x2 oder +300) angeben.'], 400);
                }
                if ($fehler = $this->zuHoch($f)) {
                    return $response->json(['fehler' => $fehler], 400);
                }
                if (!preg_match('/^(alle|(kat|marke|art|var|verein)\s*:\s*.+)$/i', $gilt)) {
                    return $response->json(['fehler' => '„Gilt für“: alle, kat:12,34, marke:Asics, art:123, var:456 oder verein:476.'], 400);
                }
                $e = array_merge($e, ['von' => $vonD, 'bis' => $bisD, 'faktor' => $f, 'gilt' => $gilt, 'titel' => $this->txt($request, 'titel', 80)]);
            } elseif ($bereich === 'coupons') {
                $art = (string)$request->get('art', 'punkte') === 'rabatt' ? 'rabatt' : 'punkte';
                $titel = $this->txt($request, 'titel', 80);
                $vonD = $this->datum((string)$request->get('vonDatum', ''));
                $bisD = $this->datum((string)$request->get('bisDatum', ''));
                $wert = str_replace(' ', '', $this->txt($request, 'wert', 12));
                $gilt = $this->txt($request, 'gilt', 300) ?: 'alle';
                if ($titel === '' || $vonD === '' || $bisD === '') {
                    return $response->json(['fehler' => 'Bitte Name, Start- und Enddatum angeben.'], 400);
                }
                if ($art === 'punkte' && !preg_match('/^(x[0-9]+([.,][0-9]+)?|\+[0-9]{1,5})$/i', $wert)) {
                    return $response->json(['fehler' => 'Punkte-Coupon: Wert z. B. x2 oder +500.'], 400);
                }
                if ($art === 'punkte' && ($fehler = $this->zuHoch($wert))) {
                    return $response->json(['fehler' => $fehler], 400);
                }
                if ($art === 'rabatt' && !preg_match('/^[0-9]{1,3}([.,][0-9]{1,2})?(%|€)$/u', $wert)) {
                    return $response->json(['fehler' => 'Rabatt-Coupon: Wert z. B. 10% oder 10€.'], 400);
                }
                if (!preg_match('/^(alle|(kat|marke|art|var|verein)\s*:\s*.+)$/i', $gilt)) {
                    return $response->json(['fehler' => '„Gilt für“: alle, kat:12,34, marke:Asics, art:123, var:456 oder verein:476.'], 400);
                }
                $e = array_merge($e, ['art' => $art, 'titel' => $titel, 'wert' => $wert, 'gilt' => $gilt, 'von' => $vonD, 'bis' => $bisD,
                    'ab' => max(0, round((float)str_replace(',', '.', (string)$request->get('ab', '0')), 2)),
                    'text' => $this->txt($request, 'text', 160), 'bild' => $this->txt($request, 'bild', 400),
                    'mail' => (string)$request->get('mail', '0') === '1',
                    'code' => $art === 'rabatt' ? strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $this->txt($request, 'code', 40))) : '']);
            }
            if ($pos >= 0) {
                $liste[$pos] = $e;
            } else {
                $liste[] = $e;
            }
            $vw[$bereich] = array_values($liste);
            $pk->vwSpeichern($vw);
            return $response->json(['ok' => true, 'eintrag' => $e]);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage(), 'line' => $e->getLine()], 500);
        }
    }

    /** POST verwaltung/loeschen {bereich, id} */
    public function loeschen(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            if (!$this->ich($contacts, $ps)) {
                return $this->nein($response);
            }
            $bereich = (string)$request->get('bereich', '');
            $id = (string)$request->get('id', '');
            if (!in_array($bereich, self::BEREICHE, true) || $id === '') {
                return $response->json(['fehler' => 'Eintrag fehlt.'], 400);
            }
            $vw = $pk->vw();
            $neu = [];
            $weg = false;
            foreach ((array)($vw[$bereich] ?? []) as $e) {
                if ((string)($e['id'] ?? '') === $id) {
                    $weg = true;
                    if ($bereich === 'ziele') {
                        $pk->vereinCacheLeeren((int)($e['vereinId'] ?? 0));
                    }
                    continue;
                }
                $neu[] = $e;
            }
            if (!$weg) {
                return $response->json(['fehler' => 'Eintrag nicht gefunden.'], 404);
            }
            $vw[$bereich] = $neu;
            $pk->vwSpeichern($vw);
            return $response->json(['ok' => true]);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** POST verwaltung/einstellung {auffaelligTakt, monatsmail} */
    public function einstellung(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            if (!$this->ich($contacts, $ps)) {
                return $this->nein($response);
            }
            $vw = $pk->vw();
            $t = (string)$request->get('auffaelligTakt', '');
            if (in_array($t, ['monat', 'woche', 'tag', 'sofort'], true)) {
                $vw['auffaelligTakt'] = $t;
            }
            $m = (string)$request->get('monatsmail', '');
            if ($m === '0' || $m === '1') {
                $vw['monatsmail'] = $m === '1';
            }
            $pk->vwSpeichern($vw);
            return $response->json(['ok' => true]);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** POST verwaltung/vereinskonto {vereinId, kontaktId}  Ansprechpartner (Hauptkonto) eines Vereins setzen; kontaktId 0 oder leer = entfernen */
    public function vereinskonto(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            if (!$this->ich($contacts, $ps)) {
                return $this->nein($response);
            }
            $vid = (int)$request->get('vereinId', 0);
            $roh = trim((string)$request->get('kontaktId', ''));
            $gibt = false;
            foreach ($ps->vereine() as $v) {
                if ((int)$v['id'] === $vid) {
                    $gibt = true;
                }
            }
            if (!$gibt) {
                return $response->json(['fehler' => 'Diesen Verein gibt es nicht.'], 400);
            }
            if ($roh !== '' && !preg_match('/^\d{1,9}$/', $roh)) {
                return $response->json(['fehler' => 'Bitte die Kundennummer (Plenty-ID) als Zahl eintragen.'], 400);
            }
            $cid = (int)$roh;
            $name = '';
            if ($cid > 0) {
                $name = $ps->kontaktName($cid);
                if ($name === '') {
                    return $response->json(['fehler' => 'Einen Kunden mit der Nummer ' . $cid . ' gibt es nicht.'], 400);
                }
            }
            $vw = $pk->vw();
            $k = (array)($vw['kontakte'] ?? []);
            if ($cid > 0) {
                $k[(string)$vid] = $cid;
            } else {
                unset($k[(string)$vid]);
            }
            $vw['kontakte'] = $k;
            $pk->vwSpeichern($vw);
            return $response->json(['ok' => true, 'vereinId' => $vid, 'kontaktId' => $cid, 'name' => $name]);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** Kontakt-ID aus Eingabe: "2450", "+2450", "Kundennummer 2450". */
    private function kid(string $v): int
    {
        return preg_match('/(\d{1,9})/', $v, $m) ? (int)$m[1] : 0;
    }

    /** GET verwaltung/kunde?id= */
    public function kunde(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            if (!$this->ich($contacts, $ps)) {
                return $this->nein($response);
            }
            $id = $this->kid((string)$request->get('id', ''));
            if ($id <= 0) {
                return $response->json(['fehler' => 'Bitte Kundennummer eingeben.'], 400);
            }
            return $response->json($pk->kundeInfo($id));
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** POST verwaltung/buchen {id, punkte, grund} */
    public function buchen(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            $ich = $this->ich($contacts, $ps);
            if (!$ich) {
                return $this->nein($response);
            }
            $id = $this->kid((string)$request->get('id', ''));
            $out = $pk->verwaltungBuchen($id, (int)$request->get('punkte', 0), $this->txt($request, 'grund', 160), $ich);
            return $response->json($out, empty($out['ok']) ? 400 : 200);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** POST verwaltung/coupon {kunde, id, zurueck}  Rabatt-Coupon im Laden eingeloest */
    public function coupon(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            $ich = $this->ich($contacts, $ps);
            if (!$ich) {
                return $this->nein($response);
            }
            $kid = $this->kid((string)$request->get('kunde', ''));
            if ($kid <= 0) {
                return $response->json(['fehler' => 'Bitte Kundennummer eingeben.'], 400);
            }
            $out = $pk->couponLaden($kid, $this->txt($request, 'id', 40), (string)$request->get('zurueck', '0') === '1', (string)$ich);
            return $response->json($out, empty($out['ok']) ? 400 : 200);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** POST verwaltung/einchecken {veranstaltung, kunde}  Mitarbeiter scannt die Clubkarte */
    public function einchecken(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            if (!$this->ich($contacts, $ps)) {
                return $this->nein($response);
            }
            $kid = $this->kid((string)$request->get('kunde', ''));
            if ($kid <= 0) {
                return $response->json(['fehler' => 'Clubkarte nicht erkannt.']);
            }
            $out = $pk->einchecken($kid, (string)$request->get('veranstaltung', ''), 'scan');
            $out['kunde'] = $kid;
            $out['kundeName'] = $ps->kontaktName($kid);
            return $response->json($out);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** POST einchecken {code}  Gast checkt selbst per QR-Code ein */
    public function selbst(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            $c = $contacts->getContact();
            $code = (string)$request->get('code', '');
            $v = $pk->veranstaltung($code);
            if (!($c instanceof Contact)) {
                return $response->json(['fehler' => 'Bitte anmelden.', 'login' => true, 'name' => (string)($v['name'] ?? '')], 401);
            }
            if ($ps->mode() === 'aus' || !$ps->allowed((int)$c->id)) {
                return $response->json(['fehler' => 'Das Punktspiel startet am 1. Januar 2027.']);
            }
            if ($code === '' || (string)($v['code'] ?? '') !== $code) {
                return $response->json(['fehler' => 'Veranstaltung nicht gefunden.']);
            }
            return $response->json($pk->einchecken((int)$c->id, $code, 'qr'));
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** GET/POST verwaltung/auffaellig */
    public function auffaellig(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            if (!$this->ich($contacts, $ps)) {
                return $this->nein($response);
            }
            $key = (string)$request->get('key', '');
            if ($key !== '') {
                return $response->json($pk->auffaelligErledigt($key, (string)$request->get('erledigt', '1') === '1'));
            }
            $liste = $pk->auffaelligListe();
            foreach ($liste as $i => $x) {
                $liste[$i]['name'] = $ps->kontaktName((int)$x['contactId']);
            }
            return $response->json(['liste' => $liste]);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage()], 500);
        }
    }

    /** GET verwaltung/auswertung?zeitraum=JJJJ|JJJJ-MM[&format=csv] */
    public function auswertung(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $ps, PunkteService $pk)
    {
        try {
            if (!$this->ich($contacts, $ps)) {
                return $this->nein($response);
            }
            $t = $pk->auswertungTabelle((string)$request->get('zeitraum', date('Y')));
            if ((string)$request->get('format', '') === 'csv') {
                return $response->make($pk->auswertungTabelleCsv($t), 200, [
                    'Content-Type' => 'text/csv; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="Punktspiel_Auswertung_' . $t['zeitraum'] . '.csv"',
                ]);
            }
            return $response->json($t);
        } catch (\Throwable $e) {
            return $response->json(['fehler' => $e->getMessage(), 'line' => $e->getLine()], 500);
        }
    }
}
