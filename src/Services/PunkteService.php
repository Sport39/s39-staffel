<?php

namespace S39Staffel\Services;

use Plenty\Modules\Account\Newsletter\Contracts\NewsletterRepositoryContract;
use Plenty\Modules\Authorization\Services\AuthHelper;
use Plenty\Modules\Order\Shipping\Contracts\ParcelServicePresetRepositoryContract;
use Plenty\Modules\Basket\Contracts\BasketRepositoryContract;
use Plenty\Modules\Order\Coupon\Campaign\Code\Contracts\CouponCampaignCodeRepositoryContract;
use Plenty\Modules\Order\Coupon\Campaign\Contracts\CouponCampaignRepositoryContract;
use Plenty\Modules\Order\Coupon\Campaign\Reference\Contracts\CouponCampaignReferenceRepositoryContract;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;
use Plenty\Modules\Order\StatusHistory\Contracts\StatusHistoryRepositoryContract;
use Plenty\Modules\Plugin\DataBase\Contracts\DataBase;
use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;
use Plenty\Plugin\ConfigRepository;
use Plenty\Plugin\Log\Loggable;
use S39Staffel\Models\PunkteBuchung;

/**
 * Punktspiel: Punktekonto.
 *
 * Sammeln:   Neuer Auftrag (Shop/Kasse) eines angemeldeten Teilnehmers -> Buchung "kauf", Status vorgemerkt.
 *            Punkte = volle Euro Warenwert (ohne Versand, ohne Gutscheinkaeufe, nach Rabatten) x Rate.
 * Freischalten: ohne Zeitplan. Faellige Buchungen werden geprueft, wenn das Konto aufgerufen wird
 *            oder der Lauf (/rest/s39staffel/punktspiel/lauf) angestossen wird:
 *            storniert -> keine Punkte; noch nicht versendet -> spaeter erneut; sonst frei + 2 % an den Verein.
 * Erstattung: Gutschrift (Auftragstyp 4) zu einem Auftrag -> Punkte anteilig abziehen.
 * Willkommen: einmalig bei der Anmeldung.
 * Verfall:   24 Monate nach dem letzten Einkauf (beim Aufruf des Kontos geprueft).
 * Einloesen: ab 500 Punkten in 5-EUR-Schritten. Je Einloesung ein Einmal-Code in der Kampagne der Stufe
 *            (Vorlage pkEinloesenVorlage = 5 EUR; weitere Stufen als Kopie mit Mindestbestellwert = 2 x Wert).
 *            Die Punkte sind sofort abgezogen (Buchung "einloesen"); nicht genutzte Codes werden nach
 *            pkEinloesenMinuten gesperrt und die Punkte gehen zurueck.
 */
class PunkteService
{
    use Loggable;

    const PLUGIN = 'S39Staffel';

    private $config;
    private $auth;
    private $orders;
    private $storage;
    private $punktspiel;
    /** @var DataBase */
    private $db;

    public function __construct(
        ConfigRepository $config,
        AuthHelper $auth,
        OrderRepositoryContract $orders,
        StorageRepositoryContract $storage,
        PunktspielService $punktspiel
    ) {
        $this->config = $config;
        $this->auth = $auth;
        $this->orders = $orders;
        $this->storage = $storage;
        $this->punktspiel = $punktspiel;
        $this->db = pluginApp(DataBase::class);
    }

    /* ---------------- Einstellungen ---------------- */

    private function cfg(string $key, $default = null)
    {
        $v = $this->config->get('S39Staffel.settings.' . $key);
        if ($v === null || $v === '') {
            $v = $this->config->get('S39Staffel.' . $key);
        }
        return ($v === null || $v === '') ? $default : $v;
    }

    private function rate(): int { return max(0, (int)$this->cfg('pkProEuro', 2)); }
    /** Deckel: Aktions- und Coupon-Punkte einer Bestellung hoechstens so viel Prozent des Warenwerts (100 Punkte = 1 Euro; 0 = kein Deckel). */
    public function zusatzMaxProzent(): int { return max(0, min(100, (int)$this->cfg('pkZusatzMaxProzent', 30))); }
    /** Punkte je Euro Warenwert (fuer die Anzeige im Shop). */
    public function proEuro(): int { return $this->rate(); }
    private function welcome(): int { return max(0, (int)$this->cfg('pkWillkommen', 200)); }
    private function newsletterPunkte(): int { return max(0, (int)$this->cfg('pkNewsletter', 200)); }
    private function abholPunkte(): int { return max(0, (int)$this->cfg('pkAbholPunkte', 50)); }
    private function geburtstagPunkte(): int { return max(0, (int)$this->cfg('pkGeburtstag', 250)); }
    private function stempelMin(): float { return max(0.0, (float)str_replace(',', '.', (string)$this->cfg('pkStempelMin', 50))); }
    private function stempelAnzahl(): int { return max(1, (int)$this->cfg('pkStempelAnzahl', 5)); }
    private function stempelPunkte(): int { return max(0, (int)$this->cfg('pkStempelPunkte', 250)); }
    private function profilPunkte(): int { return max(0, (int)$this->cfg('pkProfil', 100)); }
    private function werbenPunkte(): int { return max(0, (int)$this->cfg('pkWerben', 100)); }
    private function werbenNeuTage(): int { return max(0, (int)$this->cfg('pkWerbenNeuTage', 30)); }
    /** Freunde werben: Mindest-Warenwert (nach Retouren) des ersten Einkaufs des Geworbenen. */
    private function werbenMin(): float { return max(0.0, (float)str_replace(',', '.', (string)$this->cfg('pkWerbenMin', 20))); }
    /** Freunde werben: hoechstens so viele Werbe-Gutschriften je Werber und Kalenderjahr (0 = unbegrenzt). */
    private function werbenMax(): int { return max(0, (int)$this->cfg('pkWerbenMax', 20)); }
    private $abholCache = [];
    private function releaseDays(): int { return max(0, (int)$this->cfg('pkFreiTage', 30)); }
    private function vereinPct(): float { return max(0.0, (float)str_replace(',', '.', (string)$this->cfg('pkVereinProzent', 2))); }
    private function verfallMonate(): int { return max(0, (int)$this->cfg('pkVerfallMonate', 24)); }
    private function vorlage(): int { return max(0, (int)$this->cfg('pkEinloesenVorlage', 29)); }
    private function codeMinuten(): int { return max(5, (int)$this->cfg('pkEinloesenMinuten', 120)); }

    const SCHRITT = 5;      // Euro je Stufe
    const AB_PUNKTE = 500;  // einloesbar ab
    const STUFEN = '10:30,15:31,20:32,25:33,30:34,35:35,40:36,45:37,50:38'; // Kampagnen je Stufe (angelegt 30.11.2026)

    /** Erlaubte Herkunft (referrerId), kommagetrennt; Vergleich ueber den ganzzahligen Teil und exakt. */
    private function referrerOk($referrerId): bool
    {
        $list = trim((string)$this->cfg('pkHerkunft', '1,103'));
        if ($list === '*') {
            return true;
        }
        $r = (string)(float)$referrerId;
        foreach (explode(',', $list) as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            if ((string)(float)$p === $r || (strpos($p, '.') === false && (int)$p === (int)$referrerId)) {
                return true;
            }
        }
        return false;
    }

    private function arr($x): array
    {
        if (is_array($x)) {
            return $x;
        }
        $a = json_decode(json_encode($x), true);
        return is_array($a) ? $a : [];
    }

    private function now(): string
    {
        return date('c');
    }

    /* ---------------- Datenbank ---------------- */

    /** Buchungen je Kontakt/Konto innerhalb einer Anfrage zwischengespeichert (wird bei jedem Schreiben geleert). */
    private $bCache = [];

    /** @return PunkteBuchung[] */
    private function buchungen(int $contactId, string $konto = 'kunde'): array
    {
        $ck = $contactId . '|' . $konto;
        if (isset($this->bCache[$ck])) {
            return $this->bCache[$ck];
        }
        try {
            $r = $this->db->query(PunkteBuchung::class)->where('contactId', '=', $contactId)->get();
        } catch (\Throwable $e) {
            $this->err('db.query', $e);
            return [];
        }
        $out = [];
        $refs = [];
        $liste = [];
        foreach ((array)$r as $b) {
            if ($b instanceof PunkteBuchung && $b->konto === $konto) {
                $liste[] = $b;
            }
        }
        usort($liste, function ($a, $b) {
            return (int)$a->id <=> (int)$b->id;
        });
        foreach ($liste as $b) {
            // Schutz gegen Doppelbuchungen bei gleichzeitigen Anfragen (z. B. Ereignis + Nachholen):
            // dieselbe ref zaehlt nur einmal, die spaetere Buchung wird storniert.
            $k = $b->art . '|' . $b->ref;
            $einmalig = $b->ref !== '' && !preg_match('/^(manuell|korrektur|ueb):/', (string)$b->ref);
            if ($einmalig && $b->status !== 'storniert' && isset($refs[$k])) {
                try {
                    $b->status = 'storniert';
                    $b->text = trim($b->text . ' – doppelt, storniert');
                    $this->update($b);
                } catch (\Throwable $e) {
                    $this->err('doppelt', $e);
                }
                continue;
            }
            if ($einmalig && $b->status !== 'storniert') {
                $refs[$k] = true;
            }
            $out[] = $b;
        }
        $this->bCache[$ck] = $out;
        return $out;
    }

    private function findRef(int $contactId, string $ref, string $konto = 'kunde')
    {
        foreach ($this->buchungen($contactId, $konto) as $b) {
            if ($b->ref === $ref) {
                return $b;
            }
        }
        return null;
    }

    private function book(array $data): PunkteBuchung
    {
        /** @var PunkteBuchung $b */
        $b = pluginApp(PunkteBuchung::class);
        $b->konto = (string)($data['konto'] ?? 'kunde');
        $b->contactId = (int)($data['contactId'] ?? 0);
        $b->vereinId = (int)($data['vereinId'] ?? 0);
        $b->art = (string)($data['art'] ?? '');
        $b->punkte = (int)($data['punkte'] ?? 0);
        $b->status = (string)($data['status'] ?? 'frei');
        $b->orderId = (int)($data['orderId'] ?? 0);
        $b->ref = (string)($data['ref'] ?? '');
        $b->betrag = (float)($data['betrag'] ?? 0);
        $b->text = (string)($data['text'] ?? '');
        $b->freiAb = (string)($data['freiAb'] ?? '');
        $b->createdAt = (string)($data['createdAt'] ?? '');
        $b->createdAt = $b->createdAt ?: $this->now();
        $b->updatedAt = $this->now();
        $this->bCache = [];
        return $this->db->save($b);
    }

    private function update(PunkteBuchung $b): PunkteBuchung
    {
        $b->updatedAt = $this->now();
        $this->bCache = [];
        return $this->db->save($b);
    }

    private function err(string $where, \Throwable $e)
    {
        try {
            $this->getLogger('S39Staffel')->error('S39Staffel::log.error', ['where' => 'punkte.' . $where, 'msg' => $e->getMessage()]);
        } catch (\Throwable $x) {
        }
    }

    /* ---------------- Teilnahme ---------------- */

    /** Nimmt der Kontakt teil (angemeldet und im aktuellen Modus erlaubt)? */
    public function teilnehmer(int $contactId): array
    {
        if ($contactId <= 0 || !$this->punktspiel->allowed($contactId)) {
            return [];
        }
        // nur Privatpersonen: Vereins-, Firmen- und Verbandskonten sammeln keine Punkte
        if (!$this->punktspiel->privatKontakt($contactId)) {
            return [];
        }
        return $this->punktspiel->anmeldung($contactId);
    }

    /** Willkommenspunkte (einmal je Kontakt). */
    public function willkommen(int $contactId): void
    {
        if (!$this->teilnehmer($contactId) || $this->welcome() <= 0) {
            return;
        }
        if ($this->findRef($contactId, 'willkommen') !== null) {
            return;
        }
        $this->book(['contactId' => $contactId, 'art' => 'willkommen', 'punkte' => $this->welcome(), 'status' => 'frei',
            'ref' => 'willkommen', 'text' => 'Willkommen beim Punktspiel']);
    }

    /**
     * Newsletter-Punkte (einmal je Kontakt, auch nach Ab- und Wiederanmeldung):
     * sobald ein Newsletter-Empfaenger mit der E-Mail des Kontakts per Double-Opt-in bestaetigt ist.
     * Rueckgabe: true, wenn die Punkte gebucht sind (jetzt oder frueher).
     */
    public function newsletter(int $contactId, string $email): bool
    {
        if ($this->findRef($contactId, 'newsletter') !== null) {
            return true;
        }
        $email = trim($email);
        if ($email === '' || $this->newsletterPunkte() <= 0 || !$this->teilnehmer($contactId)) {
            return false;
        }
        $ok = false;
        $this->auth->processUnguarded(function () use ($email, &$ok) {
            try {
                $repo = pluginApp(NewsletterRepositoryContract::class);
                // Plenty liefert hier eine Collection, kein Array: erst in eine Liste umwandeln
                foreach ($this->arr($repo->getRecipientsByEMail($email)) as $r) {
                    $a = $this->arr($r);
                    // confirmedTimestamp kommt als Unix-Zeit (Zahl), in alten Daten auch als Datumstext
                    $t = trim((string)($a['confirmedTimestamp'] ?? ''));
                    $zahl = (int)$t;
                    if ($t !== '' && (((string)$zahl === $t && $zahl > 0) || (strpos($t, '0000') !== 0 && strtotime($t) > 0))) {
                        $ok = true;
                    }
                }
            } catch (\Throwable $e) {
                $this->err('newsletter', $e);
            }
        });
        if (!$ok) {
            return false;
        }
        $this->book(['contactId' => $contactId, 'art' => 'newsletter', 'punkte' => $this->newsletterPunkte(), 'status' => 'frei',
            'ref' => 'newsletter', 'text' => 'Newsletter-Anmeldung bestätigt']);
        return true;
    }

    /* ---------------- Auftraege ---------------- */

    private function loadOrder(int $orderId): array
    {
        $o = null;
        $this->auth->processUnguarded(function () use ($orderId, &$o) {
            try {
                $o = $this->orders->findOrderById($orderId, ['orderItems', 'amounts', 'relation', 'reference']);
            } catch (\Throwable $e) {
                try {
                    $o = $this->orders->findOrderById($orderId);
                } catch (\Throwable $e2) {
                    $this->err('order.' . $orderId, $e2);
                }
            }
        });
        return $o ? $this->arr($o) : [];
    }

    private function contactOf(array $o): int
    {
        foreach (($o['relations'] ?? []) as $r) {
            if (($r['referenceType'] ?? '') === 'contact' && in_array(($r['relation'] ?? ''), ['receiver', ''], true)) {
                return (int)($r['referenceId'] ?? 0);
            }
        }
        foreach (($o['relations'] ?? []) as $r) {
            if (($r['referenceType'] ?? '') === 'contact') {
                return (int)($r['referenceId'] ?? 0);
            }
        }
        return (int)($o['contactReceiver']['id'] ?? 0);
    }

    private function parentOf(array $o): int
    {
        foreach (($o['orderReferences'] ?? []) as $r) {
            if (($r['referenceType'] ?? '') === 'parent') {
                $id = (int)($r['referenceOrderId'] ?? 0);
                if ($id <= 0 || $id === (int)$o['id']) {
                    $id = (int)($r['originOrderId'] ?? 0);
                }
                if ($id > 0 && $id !== (int)$o['id']) {
                    return $id;
                }
            }
        }
        return (int)($o['parentOrder']['id'] ?? 0);
    }

    /** Versandprofil des Auftrags (Eigenschaft Typ 2). */
    private function versandprofil(array $o): int
    {
        if (!empty($o['shippingProfileId'])) {
            return (int)$o['shippingProfileId'];
        }
        foreach (($o['properties'] ?? []) as $p) {
            if ((int)($p['typeId'] ?? 0) === 2) {
                return (int)($p['value'] ?? 0);
            }
        }
        return 0;
    }

    /** Abholung im Laden: Versandprofil-ID laut pkAbholProfile, sonst Profilname mit "abhol". */
    public function istAbholung(array $o): bool
    {
        $id = $this->versandprofil($o);
        if ($id <= 0) {
            return false;
        }
        $liste = trim((string)$this->cfg('pkAbholProfile', ''));
        if ($liste !== '') {
            foreach (explode(',', $liste) as $x) {
                if ((int)trim($x) === $id) {
                    return true;
                }
            }
            return false;
        }
        if (!isset($this->abholCache[$id])) {
            $name = '';
            $this->auth->processUnguarded(function () use ($id, &$name) {
                try {
                    $pr = $this->arr(pluginApp(ParcelServicePresetRepositoryContract::class)->getPresetById($id));
                    $name = (string)($pr['backendName'] ?? '');
                    foreach (($pr['parcelServicePresetNames'] ?? []) as $n) {
                        $name .= ' ' . (string)($n['name'] ?? '');
                    }
                } catch (\Throwable $e) {
                }
            });
            $this->abholCache[$id] = (bool)preg_match('/abhol/i', $name);
        }
        return $this->abholCache[$id];
    }

    /**
     * Geburtstagspunkte: einmal je Kalenderjahr, gutgeschrieben beim Kontoaufruf
     * am Geburtstag oder bis 30 Tage danach. $geburtstag z. B. "1990-05-17..." aus dem Kontakt.
     */
    public function geburtstag(int $contactId, string $geburtstag): array
    {
        $fest = $this->punktspiel->geburtstagFest($contactId, $geburtstag);
        $geburtstag = (string)$fest['datum'];
        $out = ['bekannt' => false, 'gebucht' => false, 'punkte' => $this->geburtstagPunkte(),
            'aenderungFrei' => (int)$fest['aenderungen'] < 1, 'gesperrt' => (bool)$fest['gesperrt'],
            'tag' => $geburtstag !== '' ? substr($geburtstag, 8, 2) . '.' . substr($geburtstag, 5, 2) . '.' : '',
            'datum' => substr($geburtstag, 0, 10)];
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $geburtstag, $m) || (int)$m[1] < 1900 || (int)$m[2] < 1 || (int)$m[3] < 1) {
            return $out;
        }
        $out['bekannt'] = true;
        $heute = strtotime(date('Y-m-d'));
        // Schutz: Geburtstagspunkte nur, wenn der Geburtstag mindestens 30 Tage nach der Punktspiel-Anmeldung liegt
        $tn = $this->teilnehmer($contactId);
        $seit = strtotime(substr((string)($tn['seit'] ?? ''), 0, 10));
        $frueh = $seit ? $seit + 30 * 86400 : 0;
        foreach ([(int)date('Y'), (int)date('Y') - 1] as $jahr) {
            $tag = strtotime($jahr . '-' . $m[2] . '-' . $m[3]);
            if ($tag === false) {
                continue;
            }
            $ref = 'geburtstag:' . $jahr;
            if ($this->findRef($contactId, $ref) !== null) {
                if ($jahr === (int)date('Y')) {
                    $out['gebucht'] = true;
                }
                continue;
            }
            if ($heute >= $tag && $heute - $tag <= 30 * 86400 && $this->geburtstagPunkte() > 0 && $frueh > 0 && $tag >= $frueh) {
                $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => $this->geburtstagPunkte(), 'status' => 'frei',
                    'ref' => $ref, 'text' => 'Alles Gute zum Geburtstag!']);
                if ($jahr === (int)date('Y')) {
                    $out['gebucht'] = true;
                }
            }
        }
        return $out;
    }

    /**
     * Profil-Stand: 6 Angaben (Verein, Geburtsdatum, Sportart, Schuh, Oberteil, Hose).
     * Sind alle da, gibt es einmalig pkProfil Punkte (Ref "profil").
     */
    public function profil(int $contactId, array $tn, array $gb): array
    {
        $p = $this->punktspiel->profil($contactId);
        $verein = (int)($tn['vereinId'] ?? 0) > 0 || !empty($tn['seit']);
        $n = ($verein ? 1 : 0) + (!empty($gb['bekannt']) ? 1 : 0) + (count($p['sport']) > 0 ? 1 : 0)
            + ($p['schuh'] !== '' ? 1 : 0) + ($p['oben'] !== '' ? 1 : 0) + ($p['hose'] !== '' ? 1 : 0);
        $gebucht = $this->findRef($contactId, 'profil') !== null;
        if ($gebucht) {
            $this->profilAuffaellig($contactId, $n);
        }
        if (!$gebucht && $n >= 6 && $this->profilPunkte() > 0) {
            $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => $this->profilPunkte(), 'status' => 'frei',
                'ref' => 'profil', 'text' => 'Profil vervollständigt']);
            $gebucht = true;
        }
        return array_merge($p, ['ausgefuellt' => $n, 'von' => 6, 'verein' => $verein, 'geburtstag' => !empty($gb['bekannt']),
            'punkte' => $this->profilPunkte(), 'gebucht' => $gebucht, 'werte' => $this->punktspiel->profilWerte()]);
    }

    /* ---------------- Auffaellige Konten ---------------- */

    const AUFF = 'punktspiel/auffaellig.json';

    /**
     * Profil-Punkte erhalten, Profil danach nicht mehr vollstaendig -> auf die Liste (einmal je Fall).
     * Wird das Profil wieder vollstaendig, bevor gemeldet wurde, faellt der Eintrag weg.
     */
    private function profilAuffaellig(int $contactId, int $n): void
    {
        $k = 'profil-' . $contactId;
        $a = $this->lesen(self::AUFF);
        $f = is_array($a['faelle'] ?? null) ? $a['faelle'] : [];
        if ($n < 6 && !isset($f[$k])) {
            $f[$k] = ['contactId' => $contactId, 'art' => 'profil', 'am' => $this->now(), 'gemeldet' => '',
                'text' => 'Profil-Punkte (' . $this->profilPunkte() . ') erhalten, Profil danach nicht mehr vollständig (' . $n . ' von 6).'];
        } elseif ($n >= 6 && isset($f[$k]) && (string)($f[$k]['gemeldet'] ?? '') === '') {
            unset($f[$k]);
        } else {
            return;
        }
        $a['faelle'] = $f;
        $this->schreiben(self::AUFF, $a);
    }

    /**
     * Liste auffaelliger Konten per Mail an pkAuffaelligMail.
     * pkAuffaelligTakt: monat (Vormonat, ab Tag pkAuswertungTag), woche (montags), tag (taeglich), sofort (bei jedem Lauf).
     */
    public function auffaelligSenden(bool $erzwingen = false): array
    {
        $an = trim((string)$this->cfg('pkAuffaelligMail', 'kontakt@sport39.de'));
        if ($an === '') {
            return ['skip' => 'keine Empfaenger-Adresse'];
        }
        $tw = trim((string)($this->vw()['auffaelligTakt'] ?? '')) ?: trim((string)$this->cfg('pkAuffaelligTakt', 'monat'));
        $takt = preg_match('/^sofort$/i', $tw) ? 'sofort' : (preg_match('/^tag/i', $tw) ? 'tag' : (preg_match('/^woche/i', $tw) ? 'woche' : 'monat'));
        $a = $this->lesen(self::AUFF);
        $f = is_array($a['faelle'] ?? null) ? $a['faelle'] : [];
        $letzt = (string)($a['letzterVersand'] ?? '');
        $heute = date('Y-m-d');
        $bis = '';
        if (!$erzwingen) {
            if ($takt === 'sofort') {
                $bis = '9999';
            } elseif ($takt === 'tag') {
                if (substr($letzt, 0, 10) === $heute) {
                    return ['skip' => 'heute schon gesendet'];
                }
                $bis = $heute;
            } elseif ($takt === 'woche') {
                if ((int)date('N') !== 1 || substr($letzt, 0, 10) === $heute) {
                    return ['skip' => 'nur montags, einmal'];
                }
                $bis = $heute;
            } else {
                $tag = max(1, min(28, (int)$this->cfg('pkAuswertungTag', 5)));
                if ((int)date('j') < $tag || substr($letzt, 0, 7) === date('Y-m')) {
                    return ['skip' => 'monatlich ab Tag ' . $tag];
                }
                $bis = date('Y-m-01');
            }
        } else {
            $bis = '9999';
        }
        $neu = [];
        foreach ($f as $k => $x) {
            if ((string)($x['gemeldet'] ?? '') === '' && (string)($x['am'] ?? '') < $bis) {
                $neu[$k] = $x;
            }
        }
        if (!$erzwingen && $takt !== 'sofort') {
            $a['letzterVersand'] = $this->now();
        }
        if (count($neu) === 0) {
            if (!$erzwingen && $takt !== 'sofort') {
                $this->schreiben(self::AUFF, $a);
            }
            return ['ok' => true, 'faelle' => 0];
        }
        $zeilen = '';
        foreach ($neu as $x) {
            $cid = (int)$x['contactId'];
            $zeilen .= '<tr><td style="padding:6px 10px;border-top:1px solid #ddd">' . date('d.m.Y H:i', strtotime((string)$x['am'])) . '</td>'
                . '<td style="padding:6px 10px;border-top:1px solid #ddd">Kontakt-ID ' . $cid . '</td>'
                . '<td style="padding:6px 10px;border-top:1px solid #ddd">' . htmlspecialchars((string)$x['text'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }
        $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#151515">'
            . '<p>Hallo,</p><p>diese Punktspiel-Konten sind aufgefallen. Bitte im Einzelfall prüfen, ob Punkte zurückgebucht werden sollen (Teilnahmebedingungen § 3b, § 8).</p>'
            . '<table style="border-collapse:collapse;font-size:14px"><tr><th style="text-align:left;padding:6px 10px">Wann</th><th style="text-align:left;padding:6px 10px">Kunde</th><th style="text-align:left;padding:6px 10px">Was</th></tr>'
            . $zeilen . '</table><p style="color:#5b5f66;font-size:12px">Automatische Meldung aus dem Plugin S39Staffel (Takt: ' . htmlspecialchars($takt, ENT_QUOTES, 'UTF-8') . ').</p></div>';
        $betreff = 'Punktspiel: ' . count($neu) . (count($neu) === 1 ? ' auffälliges Konto' : ' auffällige Konten');
        try {
            /** @var \Plenty\Plugin\Mail\Contracts\MailerContract $mailer */
            $mailer = pluginApp(\Plenty\Plugin\Mail\Contracts\MailerContract::class);
            $mailer->sendHtml($html, $an, $betreff);
        } catch (\Throwable $e) {
            $this->err('auffaellig.mail', $e);
            return ['fehler' => 'Mail nicht gesendet'];
        }
        foreach (array_keys($neu) as $k) {
            $f[$k]['gemeldet'] = $this->now();
        }
        $a['faelle'] = $f;
        $this->schreiben(self::AUFF, $a);
        return ['ok' => true, 'faelle' => count($neu), 'an' => $an];
    }

    /** Saison 1.7.–30.6.: Startjahr der Saison zu einem Zeitpunkt (z. B. 2026 fuer 2026/27). */
    private function saison(int $zeit): int
    {
        return (int)date('n', $zeit) >= 7 ? (int)date('Y', $zeit) : (int)date('Y', $zeit) - 1;
    }

    /**
     * Stempelkarte je Saison (1.7.–30.6.): je freigeschaltetem Einkauf ab pkStempelMin Euro
     * ein Stempel (Datum = Bestelldatum), je pkStempelAnzahl Stempel einmal pkStempelPunkte.
     * Volle Karten der Vorsaison werden noch nachgebucht.
     */
    public function stempel(int $contactId): array
    {
        $jetzt = $this->saison(time());
        $voll = [$jetzt => 0, $jetzt - 1 => 0];
        $belohnt = [$jetzt => 0, $jetzt - 1 => 0];
        $offen = 0;
        $list = $this->buchungen($contactId);
        foreach ($list as $b) {
            $t = strtotime((string)$b->createdAt);
            $sa = $t ? $this->saison($t) : $jetzt;
            if ($b->art === 'kauf' && $b->punkte > 0 && isset($voll[$sa]) && (float)$b->betrag >= $this->stempelMin()
                && $this->netto($b, $list) >= $this->stempelMin()) {
                if ($b->status === 'frei') {
                    $voll[$sa]++;
                } elseif ($b->status === 'vorgemerkt' && $sa === $jetzt) {
                    $offen++;
                }
            }
            if ($b->art === 'aktion' && preg_match('/^stempel:(\d{4}):/', $b->ref, $m) && isset($belohnt[(int)$m[1]])) {
                $belohnt[(int)$m[1]]++;
            }
        }
        $n = $this->stempelAnzahl();
        foreach ($voll as $sa => $anz) {
            $karten = (int)floor($anz / $n);
            for ($k = $belohnt[$sa] + 1; $k <= $karten && $this->stempelPunkte() > 0; $k++) {
                $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => $this->stempelPunkte(), 'status' => 'frei',
                    'ref' => 'stempel:' . $sa . ':' . $k,
                    'text' => 'Stempelkarte Saison ' . $sa . '/' . substr((string)($sa + 1), 2) . ' voll (' . $n . ' Einkäufe ab ' . (int)$this->stempelMin() . ' €)']);
            }
        }
        $karten = (int)floor($voll[$jetzt] / $n);
        return ['stempel' => $voll[$jetzt] - $karten * $n, 'offen' => $offen, 'ziel' => $n, 'punkte' => $this->stempelPunkte(),
            'ab' => $this->stempelMin(), 'karten' => $karten,
            'saison' => $jetzt . '/' . substr((string)($jetzt + 1), 2), 'bis' => '30.06.' . ($jetzt + 1)];
    }

    /** Artikelposten mit anteiligem Wert nach Rabatt (fuer Aktionen). */
    public function posten(array $o, float $wert): array
    {
        $roh = [];
        $summe = 0.0;
        foreach (($o['orderItems'] ?? []) as $it) {
            $type = (int)($it['typeId'] ?? 0);
            if (!in_array($type, [1, 2, 9, 13], true) || preg_match('/gutschein|geschenkkarte|gift ?card/i', (string)($it['orderItemName'] ?? ''))) {
                continue;
            }
            $am = $it['amounts'][0] ?? [];
            foreach (($it['amounts'] ?? []) as $a) {
                if (!empty($a['isSystemCurrency'])) {
                    $am = $a;
                }
            }
            $qty = (float)($it['quantity'] ?? 0);
            $w = (float)($am['priceGross'] ?? 0) * $qty;
            if ($w <= 0) {
                continue;
            }
            $roh[] = ['vid' => (int)($it['itemVariationId'] ?? 0), 'menge' => $qty, 'wert' => $w];
            $summe += $w;
        }
        $anteil = $summe > 0 ? min(1.0, $wert / $summe) : 0.0;
        foreach ($roh as $i => $r) {
            $roh[$i]['wert'] = round($r['wert'] * $anteil, 2);
        }
        return $roh;
    }

    /** Warenwert brutto in Euro: Artikel + Rabatt-Gutscheine, ohne Versand, ohne Gutscheinkaeufe. */
    public function warenwert(array $o): float
    {
        $sum = 0.0;
        foreach (($o['orderItems'] ?? []) as $it) {
            $type = (int)($it['typeId'] ?? 0);
            $name = (string)($it['orderItemName'] ?? '');
            $qty = (float)($it['quantity'] ?? 0);
            $am = $it['amounts'][0] ?? [];
            foreach (($it['amounts'] ?? []) as $a) {
                if (!empty($a['isSystemCurrency'])) {
                    $am = $a;
                }
            }
            $gross = (float)($am['priceGross'] ?? 0);
            if (in_array($type, [1, 2, 9, 13], true)) {
                if (preg_match('/gutschein|geschenkkarte|gift ?card/i', $name)) {
                    continue;
                }
                $sum += $gross * $qty;
            } elseif ($type === 4) {
                $sum += $gross * $qty; // Rabatt-Gutschein (negativ)
            }
        }
        return max(0.0, round($sum, 2));
    }

    /** Ereignis "Auftrag angelegt" (Listener). */
    public function onOrderCreated(int $orderId, bool $test = false): array
    {
        $o = $this->loadOrder($orderId);
        if (!$o) {
            return ['skip' => 'order'];
        }
        $type = (int)($o['typeId'] ?? 0);
        if ($type === 4) {
            return $this->onCreditNote($o);
        }
        if (!in_array($type, [1], true)) {
            return ['skip' => 'typ ' . $type];
        }
        $cid = $this->contactOf($o);
        $tn = $this->teilnehmer($cid);
        if (!$tn) {
            return ['skip' => 'kein Teilnehmer', 'contact' => $cid];
        }
        if (!$test && !$this->referrerOk($o['referrerId'] ?? 0)) {
            return ['skip' => 'Herkunft ' . ($o['referrerId'] ?? '')];
        }
        $created = (string)($o['createdAt'] ?? $this->now());
        if (!$test && !empty($tn['seit']) && strtotime($created) < strtotime((string)$tn['seit'])) {
            return ['skip' => 'vor Anmeldung'];
        }
        $this->codesPruefen($cid, $orderId);
        $ref = 'kauf:' . $orderId;
        if ($this->findRef($cid, $ref) !== null) {
            return ['skip' => 'schon gebucht'];
        }
        $wert = $this->warenwert($o);
        $p = (int)floor($wert) * $this->rate();
        if ($p <= 0) {
            return ['skip' => 'kein Warenwert'];
        }
        // Aktionen (Mehrfach-/Extrapunkte) zum Bestellzeitpunkt
        $zusatz = ['punkte' => 0, 'titel' => []];
        try {
            $zusatz = pluginApp(AktionService::class)->zusatz($this->posten($o, $wert), $this->rate(), (int)($tn['vereinId'] ?? 0), strtotime($created));
        } catch (\Throwable $e) {
            $this->err('aktion', $e);
        }
        try {
            $cp = $this->couponPunkte($cid, $orderId, $this->posten($o, $wert), (int)($tn['vereinId'] ?? 0), strtotime($created));
            if ($cp['punkte'] > 0) {
                $zusatz['punkte'] += $cp['punkte'];
                $zusatz['titel'] = array_merge($zusatz['titel'], $cp['titel']);
            }
        } catch (\Throwable $e) {
            $this->err('coupon', $e);
        }
        $deckel = (int)floor($wert * $this->zusatzMaxProzent());
        if ($this->zusatzMaxProzent() > 0 && $zusatz['punkte'] > $deckel) {
            $zusatz['punkte'] = $deckel;
            $zusatz['titel'][] = 'begrenzt auf ' . $this->zusatzMaxProzent() . ' % des Warenwerts';
        }
        if ($this->abholPunkte() > 0 && (int)floor((float)($o['referrerId'] ?? 0)) === 1 && $this->istAbholung($o)) {
            $zusatz['punkte'] += $this->abholPunkte();
            $zusatz['titel'][] = 'Abholung im Laden';
        }
        $stufeName = [];
        $stufePlus = $this->stufePunkte($cid, $wert, $stufeName, (int)strtotime($created));
        if ($stufePlus > 0) {
            $zusatz['punkte'] += $stufePlus;
            $zusatz['titel'] = array_merge($zusatz['titel'], $stufeName);
        }
        $text = 'Einkauf ' . $orderId;
        if ($zusatz['punkte'] > 0) {
            $p += $zusatz['punkte'];
            $text .= ' (inkl. +' . $zusatz['punkte'] . ' Aktionspunkte: ' . implode(', ', $zusatz['titel']) . ')';
        }
        $frei = date('c', strtotime($created) + $this->releaseDays() * 86400);
        $this->book(['contactId' => $cid, 'vereinId' => (int)($tn['vereinId'] ?? 0), 'art' => 'kauf', 'punkte' => $p,
            'status' => 'vorgemerkt', 'orderId' => $orderId, 'ref' => $ref, 'betrag' => $wert, 'freiAb' => $frei,
            'createdAt' => date('c', strtotime($created)), 'text' => $text]);
        try {
            $this->stufeStand($cid); // Aufstieg durch diesen Einkauf festhalten
        } catch (\Throwable $e) {
            $this->err('stufeStand', $e);
        }
        $mail = $this->mailinfo($cid, $orderId, $p);
        return ['ok' => true, 'contact' => $cid, 'punkte' => $p, 'wert' => $wert, 'aktion' => $zusatz, 'mailinfo' => $mail];
    }

    /**
     * Punkte der Bestellung fuer die Bestellmail in die Kontakt-Eigenschaft psPropMailinfo schreiben.
     * Format: v1|Auftrag|Punkte|Stand|Stempel|StempelVorgemerkt|StempelZiel|StempelPunkte|Eingeloest
     */
    public function mailinfo(int $cid, int $orderId, int $punkte): string
    {
        $pid = (int)$this->cfg('psPropMailinfo', 146);
        if ($pid <= 0) {
            return '';
        }
        $st = ['stempel' => 0, 'offen' => 0, 'ziel' => $this->stempelAnzahl(), 'punkte' => $this->stempelPunkte()];
        try {
            $st = $this->stempel($cid);
        } catch (\Throwable $e) {
            $this->err('mailinfo.stempel', $e);
        }
        $eing = 0;
        foreach ($this->buchungen($cid) as $b) {
            if ($b->art === 'einloesen' && (int)$b->orderId === $orderId && $b->status === 'frei' && $b->punkte < 0) {
                $eing -= $b->punkte;
            }
        }
        $val = implode('|', ['v1', $orderId, $punkte, $this->freieSumme($cid), (int)$st['stempel'], (int)$st['offen'],
            (int)$st['ziel'], (int)$st['punkte'], $eing]);
        try {
            $this->punktspiel->eigenschaftSetzen($cid, $pid, $val);
        } catch (\Throwable $e) {
            $this->err('mailinfo', $e);
            return '';
        }
        return $val;
    }

    /**
     * Warenwert eines Kaufs nach Retouren: urspruenglicher Warenwert minus erstattete Warenwerte
     * (Gutschriften mit ref "erstattung:<id>").
     * @param PunkteBuchung[]|null $list
     */
    /** Zaehlt der Kauf fuer die Verfallsfrist? Nicht storniert und nicht vollstaendig zurueckgegeben. */
    private function kaufZaehlt(PunkteBuchung $b, array $list): bool
    {
        if ($b->art !== 'kauf' || $b->status === 'storniert') {
            return false;
        }
        return (float)$b->betrag <= 0 || $this->netto($b, $list) > 0;
    }

    private function netto(PunkteBuchung $kauf, array $list = null): float
    {
        $list = $list ?? $this->buchungen((int)$kauf->contactId);
        $w = (float)$kauf->betrag;
        foreach ($list as $b) {
            if ($b->art === 'erstattung' && (int)$b->orderId === (int)$kauf->orderId && strpos((string)$b->ref, 'erstattung:') === 0) {
                $w -= (float)$b->betrag;
            }
        }
        return max(0.0, round($w, 2));
    }

    /**
     * Gutschrift zu einem Auftrag: Punkte anteilig abziehen, inklusive Aktions-, Coupon- und Abholpunkten
     * (Anteil = erstatteter Warenwert / Warenwert des Auftrags, hoechstens die Punkte des Auftrags).
     * Ist der Kauf schon freigeschaltet, wird auch der Anteil der Vereinskasse anteilig zurueckgebucht.
     */
    private function onCreditNote(array $o): array
    {
        // Gutschrift -> (Retoure ->) Auftrag: bis zum Auftrag (Typ 1) hochgehen
        $parent = $this->parentOf($o);
        $po = [];
        for ($i = 0; $i < 4 && $parent > 0; $i++) {
            $po = $this->loadOrder($parent);
            if (!$po || (int)($po['typeId'] ?? 0) === 1) {
                break;
            }
            $parent = $this->parentOf($po);
        }
        if ($parent <= 0 || !$po || (int)($po['typeId'] ?? 0) !== 1) {
            return ['skip' => 'Gutschrift ohne Auftrag'];
        }
        $cid = $po ? $this->contactOf($po) : $this->contactOf($o);
        $zurueck = $this->einloesenErstatten($cid, $parent, $po, $o);
        $kauf = $this->findRef($cid, 'kauf:' . $parent);
        if ($kauf === null || $kauf->status === 'storniert') {
            return ['skip' => 'kein Kauf gebucht', 'einloesenZurueck' => $zurueck];
        }
        $ref = 'erstattung:' . (int)$o['id'];
        if ($this->findRef($cid, $ref) !== null) {
            return ['skip' => 'schon gebucht'];
        }
        $wert = $this->warenwert($o);
        $gesamt = $this->warenwert($po);
        $anteil = $gesamt > 0 ? min(1.0, $wert / $gesamt) : 1.0;
        // bereits abgezogen: Abzuege von vorgemerkten Punkten (Merker, Status storniert) + Abzuege von freien Punkten
        $vorher = 0;
        $bisher = 0;
        foreach ($this->buchungen($cid) as $b) {
            if ($b->art !== 'erstattung' || $b->orderId !== $parent || $b->punkte >= 0 || strpos((string)$b->ref, 'erstattung:') !== 0) {
                continue;
            }
            $bisher += -$b->punkte;
            if ($b->status === 'storniert') {
                $vorher += -$b->punkte;
            }
        }
        $orig = (int)$kauf->punkte + $vorher; // Punkte des Kaufs vor allen Abzuegen
        $abzug = max(0, min((int)round($orig * $anteil), $orig - $bisher));
        if ($abzug <= 0) {
            $this->book(['contactId' => $cid, 'art' => 'erstattung', 'punkte' => 0, 'status' => 'storniert', 'orderId' => $parent,
                'ref' => $ref, 'betrag' => $wert, 'text' => 'Erstattung ' . (int)$o['id'] . ' (keine Punkte mehr abzuziehen)']);
            return ['skip' => 'nichts abzuziehen', 'einloesenZurueck' => $zurueck];
        }
        if ($kauf->status === 'vorgemerkt') {
            $kauf->punkte = max(0, $kauf->punkte - $abzug);
            $kauf->text = trim($kauf->text . ' – Erstattung ' . (int)$o['id'] . ': -' . $abzug);
            $this->update($kauf);
            // Merker mit dem Abzug (Status storniert: zaehlt in keinem Punktestand)
            $this->book(['contactId' => $cid, 'art' => 'erstattung', 'punkte' => -$abzug, 'status' => 'storniert', 'orderId' => $parent,
                'ref' => $ref, 'betrag' => $wert, 'text' => 'Erstattung ' . (int)$o['id'] . ' (von vorgemerkten Punkten abgezogen: ' . $abzug . ')']);
        } else {
            $this->book(['contactId' => $cid, 'art' => 'erstattung', 'punkte' => -$abzug, 'status' => 'frei', 'orderId' => $parent,
                'ref' => $ref, 'betrag' => $wert, 'text' => 'Erstattung zu Einkauf ' . $parent]);
            try {
                $this->belohnungAuffaellig($cid, $kauf, (int)$o['id']);
            } catch (\Throwable $e) {
                $this->err('belohnung.auffaellig', $e);
            }
            $va = $this->findRef($cid, 'verein:' . $parent, 'verein');
            if ($va !== null && $va->status === 'frei' && $va->punkte > 0) {
                $vref = 'verein-erstattung:' . (int)$o['id'];
                $vp = (int)round($va->punkte * $anteil);
                if ($vp > 0 && $this->findRef($cid, $vref, 'verein') === null) {
                    $this->book(['konto' => 'verein', 'contactId' => $cid, 'vereinId' => (int)$va->vereinId, 'art' => 'verein', 'punkte' => -$vp,
                        'status' => 'frei', 'orderId' => $parent, 'ref' => $vref, 'text' => 'Vereinskasse: Rückgabe zu Einkauf ' . $parent]);
                }
            }
        }
        return ['ok' => true, 'contact' => $cid, 'abzug' => $abzug, 'einloesenZurueck' => $zurueck];
    }

    /**
     * Rueckgabe zu einem schon freigeschalteten Einkauf, der fuer eine gebuchte Dauerkarte (Stempelkarte) oder ein
     * Abzeichen gezaehlt hat: nicht automatisch zurueckbuchen, sondern unter "Auffaellig" melden (Entscheidung im Einzelfall).
     */
    private function belohnungAuffaellig(int $cid, PunkteBuchung $kauf, int $gutschriftId): void
    {
        $list = $this->buchungen($cid);
        $netto = $this->netto($kauf, $list);
        $sa = $this->saison((int)strtotime((string)$kauf->createdAt) ?: time());
        $was = [];
        foreach ($list as $b) {
            $r = (string)$b->ref;
            if ($b->status === 'storniert' || $b->punkte <= 0) {
                continue;
            }
            if (strpos($r, 'stempel:' . $sa . ':') === 0 && (float)$kauf->betrag >= $this->stempelMin() && $netto < $this->stempelMin()) {
                $was['Dauerkarte ' . $sa . '/' . substr((string)($sa + 1), 2) . ' (' . $b->punkte . ' Punkte)'] = true;
            } elseif (strpos($r, 'abzeichen:') === 0 && $netto <= 0 && strtotime((string)$b->createdAt) >= strtotime((string)$kauf->createdAt)) {
                $was['Abzeichen (' . $b->punkte . ' Punkte)'] = true;
            }
        }
        if (!$was) {
            return;
        }
        $a = $this->lesen(self::AUFF);
        $f = is_array($a['faelle'] ?? null) ? $a['faelle'] : [];
        $k = 'rueckgabe-' . $gutschriftId;
        if (isset($f[$k])) {
            return;
        }
        $f[$k] = ['contactId' => $cid, 'art' => 'rueckgabe', 'am' => $this->now(), 'gemeldet' => '',
            'text' => 'Rückgabe (Gutschrift ' . $gutschriftId . ') zu Einkauf ' . (int)$kauf->orderId . ', der schon für eine Belohnung gezählt hat: '
                . implode(', ', array_keys($was)) . '. Bitte prüfen, ob die Punkte abgezogen werden sollen.'];
        $a['faelle'] = $f;
        $this->schreiben(self::AUFF, $a);
    }

    /**
     * Rueckgabe einer Bestellung, in der Punkte eingeloest wurden: eingeloeste Punkte anteilig zurueck
     * (Anteil = erstatteter Warenwert / Warenwert des Auftrags, hoechstens die eingeloesten Punkte).
     */
    private function einloesenErstatten(int $cid, int $parent, array $po, array $gutschrift): int
    {
        $eingeloest = 0;
        foreach ($this->buchungen($cid) as $b) {
            if ($b->art === 'einloesen' && $b->status === 'frei' && $b->orderId === $parent) {
                $eingeloest += -$b->punkte;
            }
        }
        if ($eingeloest <= 0) {
            return 0;
        }
        $ref = 'einloesen-zurueck:' . (int)$gutschrift['id'];
        if ($this->findRef($cid, $ref) !== null) {
            return 0;
        }
        $bisher = 0;
        foreach ($this->buchungen($cid) as $b) {
            if ($b->art === 'erstattung' && $b->orderId === $parent && $b->punkte > 0 && $b->status === 'frei') {
                $bisher += $b->punkte;
            }
        }
        $gesamt = $this->warenwert($po);
        $erstattet = $this->warenwert($gutschrift);
        $anteil = $gesamt > 0 ? min(1.0, $erstattet / $gesamt) : 1.0;
        $p = min($eingeloest - $bisher, (int)round($eingeloest * $anteil));
        if ($p <= 0) {
            return 0;
        }
        $this->book(['contactId' => $cid, 'art' => 'erstattung', 'punkte' => $p, 'status' => 'frei', 'orderId' => $parent,
            'ref' => $ref, 'betrag' => $erstattet, 'text' => 'Eingelöste Punkte zurück (Rückgabe zu Bestellung ' . $parent . ')']);
        return $p;
    }

    /**
     * Stornierte Bestellung (Status 8.x), in der Punkte eingeloest wurden: eingeloeste Punkte zurueck.
     * Geprueft werden Einloesungen der letzten 60 Tage, je Auftrag einmal.
     */
    public function stornoPruefen(int $contactId): int
    {
        $n = 0;
        $grenze = time() - 60 * 86400;
        // Vorgemerkte Kaufpunkte einer stornierten Bestellung sofort ausbuchen
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->art !== 'kauf' || $b->status !== 'vorgemerkt' || $b->orderId <= 0) {
                continue;
            }
            $o = $this->loadOrder((int)$b->orderId);
            $status = (float)($o['statusId'] ?? 0);
            if ($o && $status >= 8 && $status < 9) {
                $b->status = 'storniert';
                $b->text = trim($b->text . ' – storniert');
                $this->update($b);
                $n++;
            }
        }
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->art !== 'einloesen' || $b->status !== 'frei' || $b->orderId <= 0 || strtotime($b->createdAt) < $grenze) {
                continue;
            }
            $ref = 'einloesen-storno:' . $b->orderId;
            if ($this->findRef($contactId, $ref) !== null) {
                continue;
            }
            $zurueck = 0;
            foreach ($this->buchungen($contactId) as $e) {
                if ($e->art === 'erstattung' && $e->orderId === $b->orderId && $e->punkte > 0 && $e->status === 'frei') {
                    $zurueck += $e->punkte;
                }
            }
            $offen = -$b->punkte - $zurueck;
            if ($offen <= 0) {
                continue;
            }
            $o = $this->loadOrder((int)$b->orderId);
            $status = (float)($o['statusId'] ?? 0);
            if (!$o || $status < 8 || $status >= 9) {
                continue;
            }
            $this->book(['contactId' => $contactId, 'art' => 'erstattung', 'punkte' => $offen, 'status' => 'frei', 'orderId' => (int)$b->orderId,
                'ref' => $ref, 'text' => 'Eingelöste Punkte zurück (Bestellung ' . $b->orderId . ' storniert)']);
            $n++;
        }
        return $n;
    }

    /* ---------------- Freischalten / Verfall ---------------- */

    /** Zeitpunkt, zu dem der Auftrag zuerst Status 7 (Warenausgang) erreicht hat; 0 = unbekannt. */
    private function versandZeit(int $orderId): int
    {
        $t = 0;
        $this->auth->processUnguarded(function () use ($orderId, &$t) {
            try {
                /** @var StatusHistoryRepositoryContract $repo */
                $repo = pluginApp(StatusHistoryRepositoryContract::class);
                // Rueckgabe kann Array, Collection oder Seite mit "entries" sein
                $liste = $this->arr($repo->getStatusHistoryByOrderId($orderId));
                if (isset($liste['entries']) && is_array($liste['entries'])) {
                    $liste = $liste['entries'];
                }
                foreach ($liste as $e) {
                    $a = $this->arr($e);
                    if (!isset($a['statusId'])) {
                        continue;
                    }
                    $st = (float)($a['statusId'] ?? 0);
                    $z = strtotime((string)($a['createdAt'] ?? ''));
                    if ($st >= 7 && $st < 8 && $z && ($t === 0 || $z < $t)) {
                        $t = $z;
                    }
                }
            } catch (\Throwable $e) {
                $this->err('statushistorie.' . $orderId, $e);
            }
        });
        return $t;
    }

    /**
     * Anzeige "frei ab": sobald ein vorgemerkter Einkauf versendet ist, das Datum auf Versand + Frist stellen
     * (gebucht wird zunaechst Bestelldatum + Frist, weil der Versand noch nicht feststeht).
     */
    public function freiAbAktualisieren(int $contactId): int
    {
        $n = 0;
        $now = time();
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->art !== 'kauf' || $b->status !== 'vorgemerkt' || $b->orderId <= 0 || $b->freiAb === '' || strtotime($b->freiAb) <= $now) {
                continue;
            }
            $versand = $this->versandZeit((int)$b->orderId);
            if ($versand <= 0) {
                continue;
            }
            $soll = $versand + $this->releaseDays() * 86400;
            if (abs($soll - strtotime($b->freiAb)) > 43200) {
                $b->freiAb = date('c', $soll);
                $this->update($b);
                $n++;
            }
        }
        return $n;
    }

    /** Faellige vorgemerkte Buchungen eines Kontakts pruefen. */
    public function freischalten(int $contactId): int
    {
        $n = 0;
        $now = time();
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->art !== 'kauf' || $b->status !== 'vorgemerkt' || $b->freiAb === '' || strtotime($b->freiAb) > $now) {
                continue;
            }
            $o = $this->loadOrder((int)$b->orderId);
            $status = (float)($o['statusId'] ?? 0);
            if ($o && $status >= 8 && $status < 9) {
                $b->status = 'storniert';
                $b->text = trim($b->text . ' – storniert');
                $this->update($b);
                $n++;
                continue;
            }
            if ($o && $status > 0 && $status < 7) {
                $b->freiAb = date('c', $now + 7 * 86400); // noch nicht versendet
                $this->update($b);
                continue;
            }
            // Auftrag nach der Bestellung geaendert (z. B. Artikel ausverkauft und entfernt): Punkte an den aktuellen Warenwert anpassen
            if ($o && !empty($o['orderItems']) && (float)$b->betrag > 0 && $b->punkte > 0) {
                $wertNeu = $this->warenwert($o);
                $alt = (float)$b->betrag;
                if ($wertNeu < $alt - 0.99) {
                    $b->punkte = (int)round($b->punkte * ($wertNeu / $alt));
                    $b->betrag = $wertNeu;
                    $b->text = trim($b->text . ' – Auftrag geändert, Warenwert jetzt ' . number_format($wertNeu, 2, ',', '.') . ' €');
                    $this->update($b);
                } elseif ($wertNeu > $alt + 0.99) {
                    $b->punkte += ((int)floor($wertNeu) - (int)floor($alt)) * $this->rate();
                    $b->betrag = $wertNeu;
                    $b->text = trim($b->text . ' – Auftrag geändert, Warenwert jetzt ' . number_format($wertNeu, 2, ',', '.') . ' €');
                    $this->update($b);
                }
                if ($b->punkte <= 0) {
                    $b->status = 'storniert';
                    $this->update($b);
                    $n++;
                    continue;
                }
            }
            // Teilnahmebedingungen: 30 Tage nach Versand bzw. Ladenkauf (nicht nach Bestelldatum)
            $versand = $o ? $this->versandZeit((int)$b->orderId) : 0;
            if ($versand > 0 && $versand + $this->releaseDays() * 86400 > $now) {
                $b->freiAb = date('c', $versand + $this->releaseDays() * 86400);
                $this->update($b);
                continue;
            }
            $b->status = 'frei';
            $this->update($b);
            $n++;
            $this->vereinsanteil($b);
            $netto = $this->netto($b);
            if ($b->punkte > 0 && $netto > 0) {
                $this->vereinLinkPruefen($contactId);
                if ($netto >= $this->werbenMin()) {
                    $this->werbenPruefen($contactId);
                }
                $this->aktivMerken($contactId, (int)$b->vereinId);
            }
        }
        if ($n > 0) {
            $this->autoUeberlassen($contactId);
        }
        return $n;
    }

    /**
     * Freunde werben: beim ersten freigeschalteten Einkauf des Geworbenen bekommen
     * Geworbener und Werber je pkWerben Punkte. Nur Neukunden: Kundenkonto hoechstens
     * pkWerbenNeuTage vor der Punktspiel-Anmeldung angelegt. Werber muss Teilnehmer sein.
     */
    public function werbenPruefen(int $contactId): void
    {
        if ($this->werbenPunkte() <= 0 || $this->findRef($contactId, 'geworben') !== null) {
            return;
        }
        $tn = $this->teilnehmer($contactId);
        $werber = (int)($tn['werber'] ?? 0);
        if ($werber <= 0 || $werber === $contactId || !$this->teilnehmer($werber)) {
            return;
        }
        $angelegt = strtotime($this->punktspiel->kontaktAngelegt($contactId));
        $seit = strtotime((string)($tn['seit'] ?? ''));
        if (!$angelegt || !$seit || $seit - $angelegt > $this->werbenNeuTage() * 86400) {
            $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => 0, 'status' => 'frei',
                'ref' => 'geworben', 'text' => 'Freunde werben: kein Neukunde, keine Punkte']);
            return;
        }
        if ($this->punktspiel->gleicheAnschrift($contactId, $werber)) {
            $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => 0, 'status' => 'frei',
                'ref' => 'geworben', 'text' => 'Freunde werben: gleiche Anschrift wie der Werber, keine Punkte']);
            $this->getLogger('S39Staffel')->info('S39Staffel: Freunde werben abgelehnt (gleiche Anschrift)', ['kontakt' => $contactId, 'werber' => $werber]);
            return;
        }
        $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => $this->werbenPunkte(), 'status' => 'frei',
            'ref' => 'geworben', 'text' => 'Willkommensbonus: von einem Freund geworben']);
        $jahr = 0;
        foreach ($this->buchungen($werber) as $x) {
            if (strpos((string)$x->ref, 'werben:') === 0 && $x->punkte > 0 && substr((string)$x->createdAt, 0, 4) === date('Y')) {
                $jahr++;
            }
        }
        if ($this->werbenMax() > 0 && $jahr >= $this->werbenMax()) {
            $this->getLogger('S39Staffel')->info('S39Staffel: Freunde werben, Jahresgrenze des Werbers erreicht', ['kontakt' => $contactId, 'werber' => $werber]);
            $a = $this->lesen(self::AUFF);
            $f = is_array($a['faelle'] ?? null) ? $a['faelle'] : [];
            $k = 'werben-' . $werber . '-' . date('Y');
            if (!isset($f[$k])) {
                $f[$k] = ['contactId' => $werber, 'art' => 'werben', 'am' => $this->now(), 'gemeldet' => '',
                    'text' => 'Freunde werben: Jahresgrenze von ' . $this->werbenMax() . ' Werbungen erreicht, weitere Geworbene ohne Werber-Punkte (zuletzt Kontakt ' . $contactId . ').'];
                $a['faelle'] = $f;
                $this->schreiben(self::AUFF, $a);
            }
            return;
        }
        if ($this->findRef($werber, 'werben:' . $contactId) === null) {
            $this->book(['contactId' => $werber, 'art' => 'aktion', 'punkte' => $this->werbenPunkte(), 'status' => 'frei',
                'ref' => 'werben:' . $contactId, 'text' => 'Freund geworben: erster Einkauf freigeschaltet']);
            // gleicher Partnerverein: kleiner Bonus fuer die Vereinskasse
            $vid = (int)($tn['vereinId'] ?? 0);
            $wt = $this->teilnehmer($werber);
            if ($vid > 0 && $this->werbenVerein() > 0 && (int)($wt['vereinId'] ?? 0) === $vid
                && $this->findRef($werber, 'werbenverein:' . $contactId, 'verein') === null) {
                $this->book(['konto' => 'verein', 'contactId' => $werber, 'vereinId' => $vid, 'art' => 'bonus', 'punkte' => $this->werbenVerein(),
                    'status' => 'frei', 'ref' => 'werbenverein:' . $contactId, 'text' => 'Bonus: Mitglied hat ein neues Mitglied geworben']);
                $this->vereinCacheLeeren($vid);
            }
        }
    }

    private function vereinsanteil(PunkteBuchung $kauf): void
    {
        $vid = (int)$kauf->vereinId;
        if ($vid <= 0 || $kauf->punkte <= 0 || $this->vereinPct() <= 0) {
            return;
        }
        $basis = (int)$kauf->punkte;
        if ((float)$kauf->betrag > 0) {
            $basis = min($basis, (int)floor($this->netto($kauf)) * $this->rate()); // ohne Aktions-/Abholpunkte, nach Retouren
        }
        $p = (int)round($basis * $this->vereinPct() / 100);
        if ($p <= 0) {
            return;
        }
        $ref = 'verein:' . $kauf->orderId;
        if ($this->findRef((int)$kauf->contactId, $ref, 'verein') !== null) {
            return;
        }
        $this->book(['konto' => 'verein', 'contactId' => (int)$kauf->contactId, 'vereinId' => $vid, 'art' => 'verein', 'punkte' => $p,
            'status' => 'frei', 'orderId' => (int)$kauf->orderId, 'ref' => $ref, 'text' => 'Vereinskasse aus Einkauf ' . $kauf->orderId . $this->zielVermerk((int)$kauf->contactId, $vid)]);
    }

    /** Verfall: keine Einkaeufe seit X Monaten -> freie Punkte verfallen. */
    private function verfall(int $contactId, array $list): void
    {
        $m = $this->verfallMonate();
        if ($m <= 0) {
            return;
        }
        $last = 0;
        $stand = 0;
        $lastVerfall = 0;
        foreach ($list as $b) {
            if ($this->kaufZaehlt($b, $list)) {
                $last = max($last, strtotime($b->createdAt));
            }
            if ($b->art === 'verfall') {
                $lastVerfall = max($lastVerfall, strtotime($b->createdAt));
            }
            if ($b->status === 'frei') {
                $stand += $b->punkte;
            }
        }
        if ($last === 0) {
            $tn = $this->punktspiel->anmeldung($contactId);
            $last = !empty($tn['seit']) ? strtotime((string)$tn['seit']) : 0;
        }
        if ($last <= 0 || $stand <= 0) {
            return;
        }
        $grenze = strtotime('+' . $m . ' months', $last);
        if (time() < $grenze || $lastVerfall >= $grenze) {
            return;
        }
        $this->book(['contactId' => $contactId, 'art' => 'verfall', 'punkte' => -$stand, 'status' => 'frei',
            'ref' => 'verfall:' . date('Y-m-d', $grenze), 'text' => 'Verfall nach ' . $m . ' Monaten ohne Einkauf']);
    }

    /* ---------------- Konto ---------------- */

    public function konto(int $contactId, string $email = '', string $geburtstag = '', bool $frisch = false, bool $rueckblick = false): array
    {
        $tn = $this->teilnehmer($contactId);
        if (!$tn) {
            // Vereinskonto (Ansprechpartner): Vereinskasse auch ohne Teilnahme
            return ['teilnehmer' => false, 'kasse' => $this->kasse($contactId)];
        }
        // Pruefungen (Auftraege nachholen, Storno, Freischalten, Verfall, Codes, Lauf) hoechstens alle 10 Minuten je Kunde
        $wk = 'punktspiel/wartung/' . $contactId . '.json';
        $w = $this->lesen($wk);
        $faellig = $frisch || time() - (int)($w['t'] ?? 0) >= 600;
        $nl = (bool)($w['nl'] ?? false);
        if ($faellig) {
            $this->willkommen($contactId);
            $nl = $this->newsletter($contactId, $email);
            $this->nachholen($contactId);
            $this->stornoPruefen($contactId);
            $this->freischalten($contactId);
            try {
                $this->freiAbAktualisieren($contactId);
            } catch (\Throwable $e) {
                $this->err('freiAb', $e);
            }
            $this->verfall($contactId, $this->buchungen($contactId));
            $this->codesPruefen($contactId, 0);
            $this->schreiben($wk, ['t' => time(), 'nl' => $nl]);
        }
        $gb = $this->geburtstag($contactId, $geburtstag);
        $geworben = 0;
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->art === 'aktion' && strpos($b->ref, 'werben:') === 0) {
                $geworben++;
            }
        }
        $st = $this->stempel($contactId);
        $pr = $this->profil($contactId, $tn, $gb);
        $abz = $this->abzeichen($contactId);
        if ($faellig) {
            try {
                $this->lauf('konto'); // Ersatz fuer den Cron, hoechstens alle 5 Minuten
            } catch (\Throwable $e) {
            }
        }
        $list = $this->buchungen($contactId);
        $frei = 0;
        $vor = 0;
        $naechste = '';
        $last = 0;
        $verlauf = [];
        $codes = [];
        usort($list, function ($a, $b) {
            return $b->createdAt <=> $a->createdAt;
        });
        foreach ($list as $b) {
            if ($b->status === 'frei') {
                $frei += $b->punkte;
            } elseif ($b->status === 'vorgemerkt') {
                $vor += $b->punkte;
                // nur Buchungen mit Punkten (z. B. nicht ein durch Retoure auf 0 gesetzter Kauf)
                if ($b->punkte > 0 && $b->freiAb !== '' && ($naechste === '' || $b->freiAb < $naechste)) {
                    $naechste = $b->freiAb;
                }
            }
            if ($this->kaufZaehlt($b, $list)) {
                $last = max($last, strtotime($b->createdAt));
            }
            if ($b->art === 'einloesen' && $b->status === 'frei' && $b->freiAb !== '' && $b->orderId === 0) {
                $codes[] = ['code' => substr($b->ref, 5), 'euro' => (int)$b->betrag, 'bis' => $b->freiAb];
            }
            if (count($verlauf) < 50 && !($b->art === 'erstattung' && ($b->punkte === 0 || $b->status === 'storniert')) && !($b->art === 'einloesen' && $b->status === 'storniert')) {
                $verlauf[] = ['datum' => $b->createdAt, 'art' => $b->art, 'punkte' => $b->punkte, 'status' => $b->status,
                    'text' => str_replace('Mannschafts' . 'kasse', 'Vereinskasse', (string)$b->text), 'orderId' => $b->orderId, 'freiAb' => $b->freiAb];
            }
        }
        if ($last === 0 && !empty($tn['seit'])) {
            $last = strtotime((string)$tn['seit']);
        }
        $verein = 0;
        $vid = (int)($tn['vereinId'] ?? 0);
        foreach ($this->buchungen($contactId, 'verein') as $b) {
            if ($b->status === 'frei') {
                $verein += $b->punkte;
            }
        }
        return [
            'teilnehmer' => true,
            'punkte' => $frei,
            'euro' => round(max(0, $frei) / 100, 2),
            'vorgemerkt' => $vor,
            'naechsteFreischaltung' => $naechste,
            'verfallAm' => $last > 0 && $this->verfallMonate() > 0 ? date('c', strtotime('+' . $this->verfallMonate() . ' months', $last)) : '',
            'proEuro' => $this->rate(),
            'vereinId' => $vid,
            'vereinPunkteVonDir' => $verein,
            'verlauf' => $verlauf,
            'codes' => $codes,
            'einloesenAktiv' => $this->vorlage() > 0,
            'newsletterPunkte' => $nl,
            'newsletterWert' => $this->newsletterPunkte(),
            'geburtstag' => $gb,
            'profil' => $pr,
            'stempelkarte' => $st,
            'abholPunkte' => $this->abholPunkte(),
            'werben' => ['code' => $this->punktspiel->werbeCode($contactId), 'punkte' => $this->werbenPunkte(), 'geworben' => $geworben],
            'verein' => $this->vereinInfo($contactId, $tn, $verein),
            'kasse' => $this->kasse($contactId),
            'abzeichen' => $abz,
            'coupons' => $this->couponsFuer($contactId),
            'ersterKauf' => $this->ersterKauf($contactId),
            'stufe' => $this->stufeKonto($contactId, $list),
            'tippspiel' => $this->tippKonto($contactId),
            'rueckblick' => $this->rueckblick($contactId, $list, $tn, $rueckblick),
            'einloesbarEuro' => $frei >= self::AB_PUNKTE && $this->ersterKauf($contactId) ? min($this->hoechsteStufe(), (int)(floor($frei / 100 / self::SCHRITT) * self::SCHRITT)) : 0,
        ];
    }

    /* ---------------- Stufen ---------------- */

    /**
     * Stufen aus pkStufen: "abPunkte:Name[:PunkteJeEuro],..." (leer = aus). Ohne dritten Wert gilt der normale Satz;
     * ein hoeherer Satz je Stufe ist zurueckgestellt (Tobias 05.12.2026) und nur ueber die Einstellung moeglich.
     * Massgeblich sind die in den letzten 12 Monaten gesammelten Punkte.
     */
    public function stufenListe(): array
    {
        $roh = trim((string)$this->cfg('pkStufen', '0:Kreisliga,500:Landesliga,1000:Verbandsliga,1500:Oberliga,2000:Regionalliga,2500:Bundesliga,3500:Europapokal,4000:Königsklasse'));
        $out = [];
        if ($roh === '' || $roh === 'aus') {
            return $out;
        }
        foreach (explode(',', $roh) as $teil) {
            $t = explode(':', trim($teil));
            if (count($t) < 2 || trim((string)$t[1]) === '') {
                continue;
            }
            $satz = isset($t[2]) ? (float)str_replace(',', '.', (string)$t[2]) : (float)$this->rate();
            $out[] = ['ab' => max(0, (int)$t[0]), 'name' => trim((string)$t[1]), 'proEuro' => max((float)$this->rate(), $satz)];
        }
        usort($out, function ($a, $b) {
            return $a['ab'] <=> $b['ab'];
        });
        return $out;
    }

    /** In den letzten 12 Monaten gesammelte Punkte (ohne Einloesen, Uebertragen, Verfall, Korrekturen, Stornos). */
    public function gesammelt(int $contactId, array $list = null): int
    {
        if ($list === null) {
            $list = $this->buchungen($contactId);
        }
        $ab = strtotime('-12 months');
        $summe = 0;
        foreach ($list as $b) {
            if ($b->status === 'storniert' || (int)$b->punkte <= 0) {
                continue;
            }
            if (in_array($b->art, ['einloesen', 'erstattung', 'ueberlassen', 'verfall', 'rueckgabe', 'korrektur'], true)) {
                continue;
            }
            if (strtotime((string)$b->createdAt) < $ab) {
                continue;
            }
            $summe += (int)$b->punkte;
        }
        return $summe;
    }

    /** Aktuelle Stufe eines Teilnehmers samt naechster Stufe. 'aktiv' = false, wenn Stufen ausgeschaltet sind. */
    public function stufe(int $contactId, array $list = null): array
    {
        $stufen = $this->stufenListe();
        if (!$stufen) {
            return ['aktiv' => false];
        }
        $gesamt = $this->gesammelt($contactId, $list);
        $i = 0;
        foreach ($stufen as $k => $st) {
            if ($gesamt >= $st['ab']) {
                $i = $k;
            }
        }
        $naechste = null;
        if (isset($stufen[$i + 1])) {
            $naechste = ['name' => $stufen[$i + 1]['name'], 'ab' => $stufen[$i + 1]['ab'], 'proEuro' => $stufen[$i + 1]['proEuro'],
                'fehlen' => max(0, $stufen[$i + 1]['ab'] - $gesamt)];
        }
        return ['aktiv' => true, 'index' => $i, 'name' => $stufen[$i]['name'], 'ab' => $stufen[$i]['ab'], 'proEuro' => $stufen[$i]['proEuro'],
            'gesammelt' => $gesamt, 'naechste' => $naechste, 'stufen' => $stufen];
    }

    const STUFE_STAND = 'punktspiel/stufe/';

    private function aufstiegTage(): int { return max(0, (int)$this->cfg('pkStufeAufstiegTage', 0)); }

    /**
     * Hoechste bisher erreichte Stufe je Teilnehmer merken. Bei einem Aufstieg beginnt die Zeit der doppelten Punkte
     * (pkStufeAufstiegTage). Es zaehlt nur ein Aufstieg ueber die bisher hoechste Stufe hinaus, damit Absteigen und
     * erneutes Aufsteigen keine weitere Aktionszeit ausloest.
     */
    public function stufeStand(int $contactId, array $list = null): array
    {
        $st = $this->stufe($contactId, $list);
        if (empty($st['aktiv'])) {
            return ['max' => 0, 'aufstieg' => '', 'name' => '', 'bis' => '', 'laeuft' => false];
        }
        $key = self::STUFE_STAND . $contactId . '.json';
        $s = $this->lesen($key);
        $max = isset($s['max']) ? (int)$s['max'] : -1;
        $index = (int)$st['index'];
        if ($index > $max) {
            $s = ['max' => $index, 'aufstieg' => $index > 0 ? $this->now() : '', 'name' => $index > 0 ? (string)$st['name'] : ''];
            $this->schreiben($key, $s);
        }
        $auf = (string)($s['aufstieg'] ?? '');
        $bis = '';
        $laeuft = false;
        if ($auf !== '' && $this->aufstiegTage() > 0) {
            $ende = strtotime($auf) + $this->aufstiegTage() * 86400;
            $bis = date('c', $ende);
            $laeuft = time() <= $ende;
        }
        return ['max' => (int)($s['max'] ?? 0), 'aufstieg' => $auf, 'name' => (string)($s['name'] ?? ''), 'bis' => $bis, 'laeuft' => $laeuft];
    }

    /** Stufe fuer die Kontoanzeige, ergaenzt um den Aufstieg (doppelte Punkte bis ...). */
    public function stufeKonto(int $contactId, array $list = null): array
    {
        $st = $this->stufe($contactId, $list);
        if (empty($st['aktiv'])) {
            return $st;
        }
        try {
            $stand = $this->stufeStand($contactId, $list);
            $st['aufstieg'] = ['seit' => $stand['aufstieg'], 'bis' => $stand['bis'], 'laeuft' => $stand['laeuft'], 'name' => $stand['name'],
                'tage' => $this->aufstiegTage(), 'faktor' => 2];
        } catch (\Throwable $e) {
            $this->err('stufeKonto', $e);
        }
        return $st;
    }

    /**
     * Zusatzpunkte aus den Stufen fuer einen Einkauf: doppelte Punkte in der Woche nach einem Aufstieg,
     * dazu ein hoeherer Satz der Stufe, falls in pkStufen hinterlegt (derzeit nicht genutzt).
     */
    private function stufePunkte(int $contactId, float $wert, array &$name, int $zeit = 0): int
    {
        $name = [];
        $plus = 0;
        try {
            $st = $this->stufe($contactId);
            if (empty($st['aktiv'])) {
                return 0;
            }
            if ((float)$st['proEuro'] > (float)$this->rate()) {
                $plus += max(0, (int)floor(floor($wert) * ((float)$st['proEuro'] - (float)$this->rate())));
                $name[] = 'Stufe ' . $st['name'];
            }
            $stand = $this->stufeStand($contactId);
            if ($stand['aufstieg'] !== '' && $this->aufstiegTage() > 0) {
                $t = $zeit > 0 ? $zeit : time();
                $von = strtotime((string)$stand['aufstieg']);
                if ($t >= $von && $t <= $von + $this->aufstiegTage() * 86400) {
                    $plus += (int)floor($wert) * $this->rate();
                    $name[] = 'doppelte Punkte nach dem Aufstieg (' . $stand['name'] . ')';
                }
            }
        } catch (\Throwable $e) {
            $this->err('stufe', $e);
        }
        return $plus;
    }

    /* ---------------- Vereinsbausteine ---------------- */

    private function vereinLinkPunkte(): int { return max(0, (int)$this->cfg('pkVereinLink', 100)); }
    private function vereinMin(): int { return max(500, (int)$this->cfg('pkVereinMin', 2500)); }
    private function vereinVorlage(): int { return max(0, (int)$this->cfg('pkVereinVorlage', 0)); }
    private function vereinCodeTage(): int { return max(7, (int)$this->cfg('pkVereinCodeTage', 180)); }

    /** Komma-Liste aus der Konfiguration als Zahlen. */
    private function zahlen(string $key): array
    {
        $out = [];
        foreach (explode(',', (string)$this->cfg($key, '')) as $p) {
            $p = (int)trim($p);
            if ($p > 0) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** Alle Buchungen der Vereinskassen (optional eines Vereins). @return PunkteBuchung[] */
    private function vereinsbuchungen(int $vereinId = 0): array
    {
        try {
            $q = $this->db->query(PunkteBuchung::class)->where('konto', '=', 'verein');
            if ($vereinId > 0) {
                $q = $q->where('vereinId', '=', $vereinId);
            }
            $r = $q->get();
        } catch (\Throwable $e) {
            $this->err('db.verein', $e);
            return [];
        }
        $out = [];
        foreach ((array)$r as $b) {
            if ($b instanceof PunkteBuchung && $b->konto === 'verein' && ($vereinId <= 0 || (int)$b->vereinId === $vereinId)) {
                $out[] = $b;
            }
        }
        return $out;
    }

    /** Sammelziel aus pkVereinZiele: "VereinsID;Titel;Punkte|VereinsID;Titel;Punkte". */
    public function ziel(int $vereinId): array
    {
        $heute = date('Y-m-d');
        $treffer = [];
        foreach ((array)($this->vw()['ziele'] ?? []) as $z) {
            if ((int)($z['vereinId'] ?? 0) !== $vereinId || empty($z['aktiv']) || (int)($z['punkte'] ?? 0) <= 0) {
                continue;
            }
            if ((string)($z['bis'] ?? '') !== '' && (string)$z['bis'] < $heute) {
                continue;
            }
            if (!$treffer || (string)($z['angelegt'] ?? '') > (string)($treffer['angelegt'] ?? '')) {
                $treffer = $z;
            }
        }
        if ($treffer) {
            return ['id' => (string)($treffer['id'] ?? ''), 'titel' => (string)$treffer['titel'], 'punkte' => (int)$treffer['punkte'],
                'euro' => (float)($treffer['euro'] ?? 0), 'bis' => (string)($treffer['bis'] ?? '')];
        }
        foreach (explode('|', (string)$this->cfg('pkVereinZiele', '')) as $z) {
            $t = explode(';', $z);
            if (count($t) >= 3 && (int)trim($t[0]) === $vereinId && (int)trim($t[2]) > 0) {
                return ['id' => 'cfg' . $vereinId . '-' . (int)trim($t[2]), 'titel' => trim($t[1]), 'punkte' => (int)trim($t[2])];
            }
        }
        return [];
    }

    /** Alle laufenden Sammelziele eines Vereins aus dem Controllcenter, das aelteste zuerst. */
    public function ziele(int $vereinId): array
    {
        $heute = date('Y-m-d');
        $out = [];
        foreach ((array)($this->vw()['ziele'] ?? []) as $z) {
            if ((int)($z['vereinId'] ?? 0) !== $vereinId || empty($z['aktiv']) || (int)($z['punkte'] ?? 0) <= 0 || (string)($z['id'] ?? '') === '') {
                continue;
            }
            if ((string)($z['bis'] ?? '') !== '' && (string)$z['bis'] < $heute) {
                continue;
            }
            $out[] = ['id' => (string)$z['id'], 'titel' => (string)($z['titel'] ?? ''), 'punkte' => (int)$z['punkte'],
                'euro' => (float)($z['euro'] ?? 0), 'bis' => (string)($z['bis'] ?? ''), 'angelegt' => (string)($z['angelegt'] ?? '')];
        }
        usort($out, function ($a, $b) {
            return strcmp((string)$a['angelegt'], (string)$b['angelegt']);
        });
        return $out;
    }

    /** Vermerk am Buchungstext, fuer welches Sammelziel ein Mitglied sammelt (nur bei gueltiger Wahl). */
    private function zielVermerk(int $contactId, int $vereinId): string
    {
        $ziele = $this->ziele($vereinId);
        if (count($ziele) === 1) {
            return ' [ziel:' . $ziele[0]['id'] . ']'; // nur ein Ziel: dafuer wird gesammelt
        }
        $wahl = (string)($this->punktspiel->anmeldung($contactId)['zielId'] ?? '');
        if ($wahl === '') {
            return '';
        }
        foreach ($ziele as $z) {
            if ($z['id'] === $wahl) {
                return ' [ziel:' . $wahl . ']';
            }
        }
        return '';
    }

    /**
     * Mehrere Sammelziele: Stand je Ziel aus den Buchungen mit Ziel-Vermerk. Erst ab zwei laufenden Zielen;
     * bei einem Ziel zaehlt wie bisher die ganze Kasse. Jede Buchung zaehlt genau fuer das Ziel, fuer das gesammelt wurde:
     * mit Vermerk fuer dieses Ziel; ohne Vermerk aus der Zeit, als es nur das aelteste Ziel gab, fuer das aelteste Ziel
     * (dessen Balken faellt beim Anlegen eines zweiten Ziels also nicht auf null). Ohne Vermerk danach = 'allgemein'.
     */
    public function zieleStand(int $vereinId, array $list = null): array
    {
        $ziele = $this->ziele($vereinId);
        if (count($ziele) < 2) {
            return [];
        }
        $list = $list === null ? $this->vereinsbuchungen($vereinId) : $list;
        $je = [];
        $allgemein = 0;
        $alt = 0;
        $grenze = (int)strtotime((string)$ziele[1]['angelegt']); // seit dem zweiten Ziel gibt es eine Wahl
        foreach ($list as $b) {
            if ((int)$b->vereinId !== $vereinId || $b->status !== 'frei' || $b->punkte <= 0) {
                continue;
            }
            $m = [];
            if (preg_match('/\[ziel:([A-Za-z0-9_\-]+)\]/', (string)$b->text, $m)) {
                $je[$m[1]] = (int)($je[$m[1]] ?? 0) + (int)$b->punkte;
            } elseif ($grenze > 0 && (int)strtotime((string)$b->createdAt) < $grenze) {
                $alt += (int)$b->punkte;
            } else {
                $allgemein += (int)$b->punkte;
            }
        }
        $mail = (array)($this->lesen(self::MAIL_STAND)['ziel'] ?? []);
        $out = [];
        foreach ($ziele as $i => $z) {
            $stand = (int)($je[$z['id']] ?? 0) + ($i === 0 ? $alt : 0);
            $proz = (int)min(100, floor($stand * 100 / max(1, (int)$z['punkte'])));
            $am = (string)($mail[$z['id']]['am'] ?? '');
            $out[] = ['id' => $z['id'], 'titel' => $z['titel'], 'punkte' => (int)$z['punkte'], 'euro' => $z['euro'], 'bis' => $z['bis'],
                'stand' => $stand, 'prozent' => $proz, 'erreicht' => $am !== '' ? substr($am, 0, 10) : ($proz >= 100 ? date('Y-m-d') : '')];
        }
        return ['ziele' => $out, 'allgemein' => $allgemein, 'grenze' => $grenze];
    }

    /**
     * Bestenliste im Verein: wer in der laufenden Saison am meisten in die Vereinskasse gesammelt hat.
     * Nur Mitglieder mit Zustimmung im Konto, die noch im Verein sind; nur Vorname + erster Buchstabe des Nachnamens.
     */
    public function bestenliste(int $vereinId, array $list = null, int $max = 5): array
    {
        $list = $list === null ? $this->vereinsbuchungen($vereinId) : $list;
        $jetzt = $this->saison(time());
        $je = [];
        foreach ($list as $b) {
            $cid = (int)$b->contactId;
            if ((int)$b->vereinId !== $vereinId || $b->status !== 'frei' || $b->punkte <= 0 || $cid <= 0) {
                continue;
            }
            if (!in_array((string)$b->art, ['verein', 'ueberlassen'], true)) {
                continue;
            }
            $t = strtotime((string)$b->createdAt);
            if ($t && $this->saison($t) === $jetzt) {
                $je[$cid] = (int)($je[$cid] ?? 0) + (int)$b->punkte;
            }
        }
        $reihe = [];
        foreach ($je as $cid => $p) {
            $reihe[] = ['cid' => (int)$cid, 'punkte' => (int)$p];
        }
        usort($reihe, function ($a, $b) {
            return $b['punkte'] <=> $a['punkte'];
        });
        $out = [];
        $geprueft = 0;
        foreach ($reihe as $e) {
            if (count($out) >= $max || $geprueft >= 60) {
                break;
            }
            $geprueft++;
            $tn = $this->punktspiel->anmeldung($e['cid']);
            if (empty($tn['bestenliste']) || (int)($tn['vereinId'] ?? 0) !== $vereinId) {
                continue;
            }
            $name = $this->punktspiel->kontaktKurz($e['cid']);
            if ($name === '') {
                continue;
            }
            $out[] = ['platz' => count($out) + 1, 'name' => $name, 'punkte' => $e['punkte']];
        }
        return $out;
    }

    // ---------------------------------------------------------------- Tippspiel
    const TIPPS = 'punktspiel/tipps/';

    private function tippSieger(): int { return max(0, (int)$this->cfg('pkTippSieger', 20)); }
    private function tippGenau(): int { return max(0, (int)$this->cfg('pkTippGenau', 200)); }

    /** Ein Spiel aus dem Controllcenter (Bereich tipps) oder leer. */
    private function tippSpiel(string $id): array
    {
        foreach ((array)($this->vw()['tipps'] ?? []) as $t) {
            if ((string)($t['id'] ?? '') === $id) {
                return (array)$t;
            }
        }
        return [];
    }

    /** Tipp abgeben oder aendern: kostenlos, je Spiel ein Tipp, bis zum Anpfiff. */
    public function tippAbgeben(int $contactId, string $spielId, int $heim, int $gast): array
    {
        if (!$this->teilnehmer($contactId)) {
            return ['fehler' => 'Tippen können nur Teilnehmer am Punktspiel.'];
        }
        $t = $this->tippSpiel($spielId);
        $an = (int)strtotime((string)($t['anpfiff'] ?? ''));
        if (!$t || empty($t['aktiv']) || $an <= 0) {
            return ['fehler' => 'Dieses Spiel gibt es nicht mehr.'];
        }
        if (time() >= $an) {
            return ['fehler' => 'Das Spiel hat schon begonnen. Tippen geht nur bis zum Anpfiff.'];
        }
        if ($heim < 0 || $gast < 0 || $heim > 99 || $gast > 99) {
            return ['fehler' => 'Bitte ein Ergebnis zwischen 0 und 99 eingeben.'];
        }
        $key = self::TIPPS . $spielId . '.json';
        $d = $this->lesen($key);
        $d['tipps'] = (array)($d['tipps'] ?? []);
        $d['tipps'][(string)$contactId] = ['h' => $heim, 'g' => $gast, 'am' => $this->now()];
        $this->schreiben($key, $d);
        return ['ok' => true, 'heim' => $heim, 'gast' => $gast];
    }

    private function tippTendenz(int $h, int $g): int
    {
        return $h > $g ? 1 : ($h < $g ? -1 : 0);
    }

    /** Punkte fuer einen Tipp: genaues Ergebnis oder richtiger Sieger (bzw. Unentschieden). */
    private function tippPunkte(array $tipp, int $eh, int $eg): int
    {
        $h = (int)($tipp['h'] ?? -1);
        $g = (int)($tipp['g'] ?? -1);
        if ($h < 0 || $g < 0) {
            return 0;
        }
        if ($h === $eh && $g === $eg) {
            return $this->tippGenau();
        }
        return $this->tippTendenz($h, $g) === $this->tippTendenz($eh, $eg) ? $this->tippSieger() : 0;
    }

    /** Tippspiel im Konto: offene Spiele mit eigenem Tipp, dazu die Spiele der letzten 14 Tage mit Ergebnis. */
    public function tippKonto(int $contactId): array
    {
        $out = [];
        $jetzt = time();
        foreach ((array)($this->vw()['tipps'] ?? []) as $t) {
            $an = (int)strtotime((string)($t['anpfiff'] ?? ''));
            if (empty($t['aktiv']) || $an <= 0 || $an < $jetzt - 14 * 86400) {
                continue;
            }
            $id = (string)($t['id'] ?? '');
            $meiner = (array)($this->lesen(self::TIPPS . $id . '.json')['tipps'][(string)$contactId] ?? []);
            $fertig = (string)($t['ergH'] ?? '') !== '' && (string)($t['ergG'] ?? '') !== '';
            $e = ['id' => $id, 'heim' => (string)($t['heim'] ?? ''), 'gast' => (string)($t['gast'] ?? ''), 'anpfiff' => date('c', $an),
                'wertung' => (string)($t['wertung'] ?? 'regulaer') === 'ende' ? 'ende' : 'regulaer', 'offen' => $jetzt < $an, 'tipp' => $meiner ? ['heim' => (int)$meiner['h'], 'gast' => (int)$meiner['g']] : null,
                'ergebnis' => $fertig ? ['heim' => (int)$t['ergH'], 'gast' => (int)$t['ergG']] : null, 'punkte' => 0];
            if ($fertig && $meiner) {
                $e['punkte'] = $this->tippPunkte($meiner, (int)$t['ergH'], (int)$t['ergG']);
            }
            $out[] = $e;
        }
        usort($out, function ($a, $b) {
            return strcmp((string)$a['anpfiff'], (string)$b['anpfiff']);
        });
        return ['spiele' => $out, 'sieger' => $this->tippSieger(), 'genau' => $this->tippGenau()];
    }

    /** Stand je Spiel fuers Controllcenter: Zahl der Tipps, ausgewertet, vergebene Punkte. */
    public function tippUebersicht(): array
    {
        $st = (array)($this->lesen(self::TIPPS . 'stand.json')['spiele'] ?? []);
        $out = [];
        foreach ((array)($this->vw()['tipps'] ?? []) as $t) {
            $id = (string)($t['id'] ?? '');
            $out[$id] = ['tipps' => count((array)($this->lesen(self::TIPPS . $id . '.json')['tipps'] ?? [])), 'fertig' => isset($st[$id]),
                'punkte' => (int)($st[$id]['punkte'] ?? 0), 'genau' => (int)($st[$id]['genau'] ?? 0), 'richtig' => (int)($st[$id]['richtig'] ?? 0)];
        }
        return $out;
    }

    /** Laeuft im Lauf: Spiele mit eingetragenem Ergebnis einmal auswerten und Punkte gutschreiben. */
    public function tippAuswerten(): int
    {
        $n = 0;
        try {
            $stand = $this->lesen(self::TIPPS . 'stand.json');
            $stand['spiele'] = (array)($stand['spiele'] ?? []);
            $neu = false;
            foreach ((array)($this->vw()['tipps'] ?? []) as $t) {
                $id = (string)($t['id'] ?? '');
                if ($id === '' || empty($t['aktiv']) || isset($stand['spiele'][$id])) {
                    continue;
                }
                if ((string)($t['ergH'] ?? '') === '' || (string)($t['ergG'] ?? '') === '' || time() < (int)strtotime((string)($t['anpfiff'] ?? ''))) {
                    continue;
                }
                $info = ['am' => $this->now(), 'tipps' => 0, 'richtig' => 0, 'genau' => 0, 'punkte' => 0];
                $name = (string)($t['heim'] ?? '') . ' – ' . (string)($t['gast'] ?? '');
                foreach ((array)($this->lesen(self::TIPPS . $id . '.json')['tipps'] ?? []) as $cid => $tipp) {
                    $cid = (int)$cid;
                    $info['tipps']++;
                    $p = $this->tippPunkte((array)$tipp, (int)$t['ergH'], (int)$t['ergG']);
                    if ($p <= 0 || $cid <= 0 || !$this->teilnehmer($cid)) {
                        continue;
                    }
                    $genau = $p === $this->tippGenau() && (int)$tipp['h'] === (int)$t['ergH'] && (int)$tipp['g'] === (int)$t['ergG'];
                    $info[$genau ? 'genau' : 'richtig']++;
                    $ref = 'tipp:' . $id;
                    if ($this->findRef($cid, $ref) === null) {
                        $this->book(['contactId' => $cid, 'art' => 'aktion', 'punkte' => $p, 'status' => 'frei', 'ref' => $ref,
                            'text' => 'Tippspiel ' . $name . ($genau ? ': genaues Ergebnis' : ': richtig getippt')]);
                        $info['punkte'] += $p;
                        $n++;
                    }
                }
                $stand['spiele'][$id] = $info;
                $neu = true;
            }
            if ($neu) {
                $this->schreiben(self::TIPPS . 'stand.json', $stand);
            }
        } catch (\Throwable $e) {
            $this->err('tippAuswerten', $e);
        }
        return $n;
    }

    // ---------------------------------------------------------------- Saisonrueckblick
    /**
     * Persoenlicher Rueckblick auf eine Saison (1.7.–30.6.). Gezeigt vom 15.6. bis 31.7.: bis zum 30.6. die laufende,
     * im Juli die abgelaufene Saison. $immer = Vorschau ausserhalb dieses Zeitraums (laufende Saison).
     */
    public function rueckblick(int $contactId, array $list, array $tn, bool $immer = false): array
    {
        $m = (int)date('n');
        $t = (int)date('j');
        $zeigen = ($m === 6 && $t >= 15) || $m === 7;
        if (!$zeigen && !$immer) {
            return ['zeigen' => false];
        }
        $saison = $m === 7 ? $this->saison(time()) - 1 : $this->saison(time());
        $gesammelt = 0;
        $einkaeufe = 0;
        $verein = 0;
        $eingeloest = 0;
        $abzeichen = 0;
        foreach ($list as $b) {
            $z = strtotime((string)$b->createdAt);
            if (!$z || $this->saison($z) !== $saison || $b->status === 'storniert') {
                continue;
            }
            if ($b->art === 'einloesen' && (int)$b->punkte < 0) {
                $eingeloest += -(int)$b->punkte;
            }
            if ($b->art === 'ueberlassen' && (int)$b->punkte < 0) {
                $verein += -(int)$b->punkte;
            }
            if ((int)$b->punkte <= 0 || in_array($b->art, ['einloesen', 'erstattung', 'ueberlassen', 'verfall', 'rueckgabe', 'korrektur'], true)) {
                continue;
            }
            $gesammelt += (int)$b->punkte;
            if ($b->art === 'kauf') {
                $einkaeufe++;
            }
            if (strpos((string)$b->ref, 'abzeichen:') === 0) {
                $abzeichen++;
            }
        }
        $vid = (int)($tn['vereinId'] ?? 0);
        if ($vid > 0) {
            foreach ($this->vereinsbuchungen($vid) as $b) {
                $z = strtotime((string)$b->createdAt);
                if ((int)$b->contactId === $contactId && $b->art === 'verein' && $b->status === 'frei' && (int)$b->punkte > 0 && $z && $this->saison($z) === $saison) {
                    $verein += (int)$b->punkte;
                }
            }
        }
        $stufe = $this->stufe($contactId, $list);
        return ['zeigen' => true, 'saison' => $saison . '/' . substr((string)($saison + 1), 2), 'gesammelt' => $gesammelt, 'einkaeufe' => $einkaeufe,
            'verein' => $verein, 'vereinName' => (string)($tn['vereinName'] ?? ''), 'eingeloest' => $eingeloest, 'abzeichen' => $abzeichen,
            'stufe' => (string)($stufe['name'] ?? '')];
    }

    // ---------------------------------------------------------------- Bewertungspunkte
    private function bewertungPunkte(): int { return max(0, (int)$this->cfg('pkBewertung', 25)); }

    /**
     * Einmal am Tag: freigegebene Artikelbewertungen der letzten Tage durchgehen und je Teilnehmer und Artikel
     * einmal pkBewertung Punkte gutschreiben (hoechstens 10 Bewertungen je Teilnehmer und Jahr).
     * Liefert auch eine Diagnose, weil der Aufbau der Bewertungsdaten nicht dokumentiert ist.
     */
    public function bewertungLauf(bool $nurDiagnose = false): array
    {
        $info = ['gelesen' => 0, 'gebucht' => 0, 'ohneKontakt' => 0, 'ohneArtikel' => 0, 'fehler' => '', 'muster' => null];
        if ($this->bewertungPunkte() <= 0 && !$nurDiagnose) {
            return $info;
        }
        try {
            $repo = pluginApp(\Plenty\Modules\Feedback\Contracts\FeedbackRepositoryContract::class);
            $seiten = [];
            $this->auth->processUnguarded(function () use ($repo, &$seiten) {
                $alle = [];
                for ($seite = 1; $seite <= 4; $seite++) {
                    $r = $repo->listFeedbacks($seite, 50, [], ['isVisible' => 1]);
                    $a = json_decode(json_encode($r), true);
                    $eintraege = (array)($a['entries'] ?? ($a['feedbacks'] ?? []));
                    foreach ($eintraege as $e) {
                        $alle[] = $e;
                    }
                    if (count($eintraege) < 50) {
                        break;
                    }
                }
                $seiten = $alle;
            });
            $jahr = date('Y');
            foreach ((array)$seiten as $f) {
                $f = (array)$f;
                $info['gelesen']++;
                if ($info['muster'] === null) {
                    $info['muster'] = array_keys($f);
                }
                if ($nurDiagnose) {
                    continue;
                }
                $cid = 0;
                $src = (array)($f['sourceRelation'] ?? []);
                foreach ($src as $q) {
                    if ((string)($q['feedbackRelationType'] ?? ($q['sourceRelationType'] ?? '')) === 'contact') {
                        $cid = (int)($q['feedbackRelationSourceId'] ?? ($q['sourceRelationValue'] ?? 0));
                    }
                }
                $cid = $cid ?: (int)($f['sourceRelationValue'] ?? 0);
                $ziel = '';
                foreach ((array)($f['targetRelation'] ?? []) as $q) {
                    $ziel = (string)($q['feedbackRelationTargetId'] ?? ($q['targetRelationValue'] ?? ''));
                }
                $ziel = $ziel !== '' ? $ziel : (string)($f['targetRelationValue'] ?? '');
                if ($cid <= 0) {
                    $info['ohneKontakt']++;
                    continue;
                }
                if ($ziel === '') {
                    $info['ohneArtikel']++;
                    continue;
                }
                if (isset($f['isVisible']) && empty($f['isVisible'])) {
                    continue;
                }
                if (!$this->teilnehmer($cid)) {
                    continue;
                }
                $ref = 'bewertung:' . $ziel;
                if ($this->findRef($cid, $ref) !== null) {
                    continue;
                }
                $imJahr = 0;
                foreach ($this->buchungen($cid) as $b) {
                    if (strpos((string)$b->ref, 'bewertung:') === 0 && substr((string)$b->createdAt, 0, 4) === $jahr) {
                        $imJahr++;
                    }
                }
                if ($imJahr >= 10) {
                    continue;
                }
                $this->book(['contactId' => $cid, 'art' => 'aktion', 'punkte' => $this->bewertungPunkte(), 'status' => 'frei', 'ref' => $ref,
                    'text' => 'Danke für deine Artikelbewertung']);
                $info['gebucht']++;
            }
        } catch (\Throwable $e) {
            $info['fehler'] = substr($e->getMessage(), 0, 200);
            $this->err('bewertungLauf', $e);
        }
        return $info;
    }

    /** Stand einer Vereinskasse: frei verfuegbar, in dieser Saison gesammelt, Sammler. */
    public function vereinStand(int $vereinId, array $list = null): array
    {
        $list = $list === null ? $this->vereinsbuchungen($vereinId) : $list;
        $jetzt = $this->saison(time());
        $saldo = 0;
        $saisonP = 0;
        $sammler = [];
        foreach ($list as $b) {
            if ((int)$b->vereinId !== $vereinId || $b->status !== 'frei') {
                continue;
            }
            $saldo += $b->punkte;
            $t = strtotime((string)$b->createdAt);
            if ($b->punkte > 0 && $t && $this->saison($t) === $jetzt) {
                $saisonP += $b->punkte;
                if ((int)$b->contactId > 0) {
                    $sammler[(int)$b->contactId] = true;
                }
            }
        }
        return ['punkte' => $saldo, 'saison' => $saisonP, 'sammler' => count($sammler),
            'saisonName' => $jetzt . '/' . substr((string)($jetzt + 1), 2)];
    }

    /**
     * Oeffentliche Vereinsdaten fuer die Teamshop-Seite (nur Summen): Kasse, Mitglieder, Plaetze, Sammelziel.
     * 10 Minuten zwischengespeichert. Unbekannte Vereine: ['aktiv' => false].
     */
    public function vereinOeffentlich(int $vereinId): array
    {
        if ($vereinId <= 0) {
            return ['aktiv' => false];
        }
        $key = 'punktspiel/verein/' . $vereinId . '.json';
        $c = $this->lesen($key);
        if (!empty($c['zeit']) && time() - (int)$c['zeit'] < 600 && isset($c['r'])) {
            return $c['r'];
        }
        $name = '';
        foreach ($this->punktspiel->vereine() as $v) {
            if ((int)$v['id'] === $vereinId) {
                $name = (string)$v['name'];
                break;
            }
        }
        if ($name === '') {
            $r = ['aktiv' => false];
            $this->schreiben($key, ['zeit' => time(), 'r' => $r]);
            return $r;
        }
        $buchungen = $this->vereinsbuchungen($vereinId);
        $st = $this->vereinStand($vereinId, $buchungen);
        $rl = $this->ranglisten();
        $pm = 0;
        $ps = 0;
        foreach ((array)$rl['monat'] as $e) {
            if ((int)$e['id'] === $vereinId) {
                $pm = (int)$e['platz'];
            }
        }
        foreach ((array)$rl['saison'] as $e) {
            if ((int)$e['id'] === $vereinId) {
                $ps = (int)$e['platz'];
            }
        }
        $aus = in_array($vereinId, $this->zahlen('pkVereinAus'), true);
        $ziel = $this->ziel($vereinId);
        if ($ziel) {
            $ziel['prozent'] = (int)min(100, floor(max(0, $st['punkte']) * 100 / max(1, (int)$ziel['punkte'])));
            // einmal erreicht bleibt erreicht (auch wenn der Verein die Punkte danach einloest)
            $erreicht = (string)(((array)($this->lesen(self::MAIL_STAND)['ziel'] ?? []))[(string)$ziel['id']]['am'] ?? '');
            $ziel['erreicht'] = $erreicht !== '' ? substr($erreicht, 0, 10) : ($ziel['prozent'] >= 100 ? date('Y-m-d') : '');
            unset($ziel['id']);
        }
        $r = ['aktiv' => true, 'id' => $vereinId, 'name' => $name, 'punkte' => (int)$st['punkte'],
            'sammler' => (int)$st['sammler'], 'platzMonat' => $aus ? 0 : $pm, 'platzSaison' => $aus ? 0 : $ps,
            'monatName' => (string)$rl['monatName'], 'saisonName' => (string)$rl['saisonName'],
            'ziel' => $ziel ?: null, 'rangliste' => !$aus, 'gestartet' => (bool)$rl['gestartet'],
            'aktive' => $this->aktive($vereinId), 'meilenstein' => $this->meilensteinNaechster($vereinId), 'duell' => $this->duellFuer($vereinId)];
        $zs = $this->zieleStand($vereinId, $buchungen);
        $r['ziele'] = $zs ? $zs['ziele'] : null;
        $r['zieleAllgemein'] = $zs ? (int)$zs['allgemein'] : 0;
        $r['bestenliste'] = $this->bestenliste($vereinId, $buchungen);
        $this->schreiben($key, ['zeit' => time(), 'r' => $r]);
        return $r;
    }

    /** Vereins-Rangliste der Saison (alle Partnervereine mit Punkten, ohne pkVereinAus), 10 Minuten zwischengespeichert. */
    public function rangliste(bool $frisch = false): array
    {
        $r = $this->ranglisten($frisch);
        return $r['saison'];
    }

    /**
     * Saison- und Monatsrangliste samt Preisen und Vormonatssieger.
     * Gezaehlt werden positive, freigeschaltete Vereinsbuchungen ab pkRanglisteAb (Start des Punktspiels).
     */
    public function ranglisten(bool $frisch = false): array
    {
        $key = 'punktspiel/rangliste.json';
        $c = $this->lesen($key);
        if (!$frisch && !empty($c['zeit']) && time() - (int)$c['zeit'] < 600 && isset($c['r']['saison'])) {
            return $c['r'];
        }
        $jetzt = time();
        $sa = $this->saison($jetzt);
        $ab = strtotime((string)$this->cfg('pkRanglisteAb', '2027-01-01'));
        $saisonVon = mktime(0, 0, 0, 7, 1, $sa);
        if ($ab && $ab > $saisonVon) {
            $saisonVon = $ab;
        }
        $monatVon = mktime(0, 0, 0, (int)date('n', $jetzt), 1, (int)date('Y', $jetzt));
        $vorVon = mktime(0, 0, 0, (int)date('n', $jetzt) - 1, 1, (int)date('Y', $jetzt));
        $alle = $this->vereinsbuchungen(0);
        $namen = [];
        foreach ($this->punktspiel->vereine() as $v) {
            $namen[(int)$v['id']] = $v;
        }
        $aus = $this->zahlen('pkVereinAus');
        $saison = $this->liste($alle, $namen, $aus, $saisonVon, mktime(0, 0, 0, 7, 1, $sa + 1), true);
        $monat = $this->liste($alle, $namen, $aus, max($monatVon, $ab ?: 0), mktime(0, 0, 0, (int)date('n', $jetzt) + 1, 1, (int)date('Y', $jetzt)), false);
        $vor = [];
        if (!$ab || $vorVon >= mktime(0, 0, 0, (int)date('n', $ab), 1, (int)date('Y', $ab))) {
            $vl = $this->liste($alle, $namen, $aus, max($vorVon, $ab ?: 0), $monatVon, false);
            if (!empty($vl)) {
                $vor = ['monat' => $this->monatName($vorVon), 'sieger' => $vl[0], 'preis' => $this->monatsPreis($vorVon)];
            }
        }
        $r = [
            'saison' => $saison,
            'monat' => $monat,
            'saisonName' => $sa . '/' . substr((string)($sa + 1), 2),
            'saisonVon' => date('d.m.Y', $saisonVon),
            'saisonBis' => '30.06.' . ($sa + 1),
            'monatName' => $this->monatName($jetzt),
            'preisSaison' => $this->saisonPreis($jetzt),
            'preisMonat' => $this->monatsPreis($jetzt),
            'preise' => $this->preise($jetzt),
            'vormonat' => $vor,
            'aufsteiger' => $this->aufsteiger(date('Y-m', $jetzt), $namen, $aus),
            'aufsteigerVormonat' => array_slice($this->aufsteiger(date('Y-m', $vorVon), $namen, $aus), 0, 1),
            'gestartet' => !$ab || $jetzt >= $ab,
            'start' => $ab ? date('d.m.Y', $ab) : '',
        ];
        $this->schreiben($key, ['zeit' => time(), 'r' => $r]);
        return $r;
    }

    /** Rangliste fuer einen Zeitraum [von, bis). */
    private function liste(array $alle, array $namen, array $aus, int $von, int $bis, bool $mitZiel): array
    {
        $summe = [];
        $sammler = [];
        foreach ($alle as $b) {
            $vid = (int)$b->vereinId;
            // gezaehlt: Gutschriften; abgezogen: Rueckgaben (negativer Vereinsanteil), nicht aber Einloesungen
            if ($b->status !== 'frei' || $vid <= 0 || ($b->punkte <= 0 && !($b->punkte < 0 && $b->art === 'verein'))) {
                continue;
            }
            $t = strtotime((string)$b->createdAt);
            if (!$t || $t < $von || $t >= $bis) {
                continue;
            }
            $summe[$vid] = ($summe[$vid] ?? 0) + (int)$b->punkte;
            if ($b->punkte > 0 && (int)$b->contactId > 0) {
                $sammler[$vid][(int)$b->contactId] = true;
            }
        }
        $liste = [];
        foreach ($summe as $vid => $p) {
            if (in_array($vid, $aus, true) || !isset($namen[$vid])) {
                continue;
            }
            $e = ['id' => $vid, 'name' => (string)$namen[$vid]['name'], 'img' => (string)($namen[$vid]['img'] ?? ''),
                'punkte' => $p, 'sammler' => count($sammler[$vid] ?? [])];
            if ($mitZiel) {
                $e['ziel'] = $this->ziel($vid);
            }
            $liste[] = $e;
        }
        usort($liste, function ($a, $b) {
            return $b['punkte'] <=> $a['punkte'];
        });
        foreach ($liste as $i => $e) {
            $liste[$i]['platz'] = $i + 1;
        }
        return $liste;
    }

    private function monatName(int $t): string
    {
        $m = ['', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
        return $m[(int)date('n', $t)] . ' ' . date('Y', $t);
    }

    /** Monatspreis: pkPreiseMonate "JJJJ-MM;Preis|…", sonst pkPreisMonat. */
    /**
     * Alle Preise mit Beschreibung und Bild fuer Rangliste und Konto.
     * Monat: Platz 1 (pkPreisMonat bzw. pkPreiseMonate), optional Platz 2/3; Saison: Platz 1-3. Leere Titel fallen weg.
     */
    public function preise(int $t): array
    {
        $out = [];
        $felder = [['monat', 1, 'pkPreisMonat'], ['monat', 2, 'pkPreisMonat2'], ['monat', 3, 'pkPreisMonat3'],
            ['saison', 1, 'pkPreisSaison'], ['saison', 2, 'pkPreisSaison2'], ['saison', 3, 'pkPreisSaison3']];
        foreach ($felder as $f) {
            $titel = $f[2] === 'pkPreisMonat' ? $this->monatsPreis($t) : trim((string)$this->cfg($f[2], ''));
            if ($titel === '') {
                continue;
            }
            $out[$f[0] . $f[1]] = ['typ' => $f[0], 'platz' => $f[1], 'titel' => $titel, 'text' => trim((string)$this->cfg($f[2] . 'Text', '')),
                'bild' => trim((string)$this->cfg($f[2] . 'Bild', ''))];
        }
        $ym = date('Y-m', $t);
        $sa = $this->saison($t);
        $saName = $sa . '/' . substr((string)($sa + 1), 2);
        foreach ((array)($this->vw()['preise'] ?? []) as $p) {
            $typ = (string)($p['typ'] ?? '');
            $zr = (string)($p['zeitraum'] ?? '');
            if (!(($typ === 'monat' && $zr === $ym) || ($typ === 'saison' && $zr === $saName))) {
                continue;
            }
            $pl = max(1, min(3, (int)($p['platz'] ?? 1)));
            $out[$typ . $pl] = ['typ' => $typ, 'platz' => $pl, 'titel' => trim((string)($p['titel'] ?? '')), 'text' => trim((string)($p['text'] ?? '')),
                'bild' => trim((string)($p['bild'] ?? ''))];
        }
        $liste = [];
        foreach (['monat1', 'monat2', 'monat3', 'saison1', 'saison2', 'saison3'] as $k) {
            if (isset($out[$k]) && $out[$k]['titel'] !== '') {
                $liste[] = $out[$k];
            }
        }
        return $liste;
    }

    private function monatsPreis(int $t): string
    {
        $ym = date('Y-m', $t);
        foreach ((array)($this->vw()['preise'] ?? []) as $p) {
            if ((string)($p['typ'] ?? '') === 'monat' && (string)($p['zeitraum'] ?? '') === $ym && (int)($p['platz'] ?? 1) === 1 && trim((string)($p['titel'] ?? '')) !== '') {
                return trim((string)$p['titel']);
            }
        }
        foreach (explode('|', (string)$this->cfg('pkPreiseMonate', '')) as $z) {
            $p = explode(';', $z, 2);
            if (count($p) === 2 && trim($p[0]) === $ym && trim($p[1]) !== '') {
                return trim($p[1]);
            }
        }
        return (string)$this->cfg('pkPreisMonat', 'Ballpaket');
    }

    private function saisonPreis(int $t): string
    {
        foreach ($this->preise($t) as $p) {
            if ($p['typ'] === 'saison' && (int)$p['platz'] === 1) {
                return (string)$p['titel'];
            }
        }
        return (string)$this->cfg('pkPreisSaison', 'Trikotsatz');
    }

    /** Punkte an die Vereinskasse uebertragen. $menge <= 0: alle freien Punkte. */
    /** Kleinste Menge, die an die Vereinskasse uebertragen werden kann. */
    const UEBERTRAG_MIN = 250;

    public function ueberlassen(int $contactId, int $menge, bool $auto = false): array
    {
        $tn = $this->teilnehmer($contactId);
        $vid = (int)($tn['vereinId'] ?? 0);
        if (!$tn || $vid <= 0) {
            return ['fehler' => 'Punkte kannst du nur an einen Partnerverein übertragen.'];
        }
        if (!$this->ersterKauf($contactId)) {
            return ['fehler' => 'Punkte übertragen kannst du nach deinem ersten freigeschalteten Einkauf.'];
        }
        $stand = $this->freieSumme($contactId);
        if ($menge <= 0) {
            $menge = $stand;
        }
        if ($menge <= 0) {
            return ['fehler' => 'Du hast gerade keine Punkte zum Übertragen.'];
        }
        // die Mindestmenge gilt nur fuers Uebertragen von Hand, nicht fuer "alle Punkte automatisch an den Verein"
        if (!$auto && $menge < self::UEBERTRAG_MIN) {
            return ['fehler' => 'Übertragen kannst du ab ' . self::UEBERTRAG_MIN . ' Punkten.'];
        }
        if ($menge > $stand) {
            return ['fehler' => 'So viele Punkte hast du nicht (' . $stand . ' Punkte).'];
        }
        $ref = 'ueb:' . time() . ':' . $menge;
        $name = (string)($tn['vereinName'] ?? 'deinen Verein');
        $this->book(['contactId' => $contactId, 'art' => 'ueberlassen', 'punkte' => -$menge, 'status' => 'frei', 'ref' => $ref,
            'text' => 'An die Vereinskasse von ' . $name]);
        if ($this->freieSumme($contactId) < 0) {
            // gleichzeitige Anfrage: eigene Abbuchung zuruecknehmen
            $x = $this->findRef($contactId, $ref);
            if ($x !== null) {
                $x->status = 'storniert';
                $x->text = trim($x->text . ' – nicht genug Punkte, storniert');
                $this->update($x);
            }
            return ['fehler' => 'So viele Punkte hast du nicht. Bitte lade die Seite neu.'];
        }
        $this->book(['konto' => 'verein', 'contactId' => $contactId, 'vereinId' => $vid, 'art' => 'ueberlassen', 'punkte' => $menge,
            'status' => 'frei', 'ref' => $ref, 'text' => 'Von einem Mitglied übertragen' . $this->zielVermerk($contactId, $vid)]);
        $this->schreiben('punktspiel/rangliste.json', []);
        return ['ok' => true, 'punkte' => $menge, 'verein' => $name];
    }

    /** Automatisch alle Punkte an den Verein: nach jeder Freischaltung bzw. beim Einschalten. */
    public function autoUeberlassen(int $contactId): int
    {
        $tn = $this->teilnehmer($contactId);
        if (empty($tn['auto']) || (int)($tn['vereinId'] ?? 0) <= 0) {
            return 0;
        }
        $stand = $this->freieSumme($contactId);
        if ($stand <= 0) {
            return 0;
        }
        $r = $this->ueberlassen($contactId, $stand, true);
        return empty($r['ok']) ? 0 : $stand;
    }

    /** Vereins-Einladungslink: beim ersten freigeschalteten Einkauf einmal pkVereinLink Punkte. */
    public function vereinLinkPruefen(int $contactId): void
    {
        $tn = $this->teilnehmer($contactId);
        if ($this->vereinLinkPunkte() <= 0 || (int)($tn['vereinLink'] ?? 0) <= 0 || !empty($tn['werber'])
            || $this->findRef($contactId, 'vereinlink') !== null) {
            return;
        }
        $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => $this->vereinLinkPunkte(), 'status' => 'frei',
            'ref' => 'vereinlink', 'text' => 'Willkommensbonus: über den Einladungslink deines Vereins']);
    }

    /** Vereine, fuer die der Kontakt Ansprechpartner ist (pkVereinKontakte "VereinsID:KontaktID,..."). @return int[] */
    private function vertritt(int $contactId): array
    {
        $out = [];
        foreach ($this->vereinKontakte() as $vk) {
            if ($vk[1] === $contactId && !in_array($vk[0], $out, true)) {
                $out[] = $vk[0];
            }
        }
        return $out;
    }

    /** Vereinskasse fuer den Vereins-Ansprechpartner: Stand, offene Codes. */
    public function kasse(int $contactId): array
    {
        $out = [];
        $namen = [];
        if (!$this->vertritt($contactId)) {
            return $out;
        }
        foreach ($this->punktspiel->vereine() as $v) {
            $namen[(int)$v['id']] = (string)$v['name'];
        }
        foreach ($this->vertritt($contactId) as $vid) {
            $list = $this->vereinsbuchungen($vid);
            $codes = [];
            foreach ($list as $b) {
                if ($b->art !== 'einloesen' || $b->status !== 'frei' || $b->freiAb === '' || strpos($b->ref, 'vcode:') !== 0) {
                    continue;
                }
                $code = substr($b->ref, 6);
                if ($this->codeBenutzt($code)) {
                    $b->freiAb = '';
                    $b->text = trim($b->text . ' – eingelöst');
                    $this->update($b);
                    continue;
                }
                if (strtotime($b->freiAb) < time()) {
                    $this->sperren($code);
                    $b->status = 'storniert';
                    $b->text = trim($b->text . ' – abgelaufen, Punkte zurück');
                    $this->update($b);
                    continue;
                }
                $codes[] = ['code' => $code, 'euro' => (int)$b->betrag, 'bis' => $b->freiAb];
            }
            $st = $this->vereinStand($vid, $this->vereinsbuchungen($vid));
            $out[] = ['vereinId' => $vid, 'name' => $namen[$vid] ?? ('Verein ' . $vid), 'punkte' => $st['punkte'], 'saison' => $st['saison'],
                'sammler' => $st['sammler'], 'ab' => $this->vereinMin(), 'codes' => $codes, 'aktiv' => $this->vereinVorlage() > 0,
                'einloesbarEuro' => $st['punkte'] >= $this->vereinMin() ? (int)(floor($st['punkte'] / 100 / self::SCHRITT) * self::SCHRITT) : 0];
        }
        return $out;
    }

    /** Vereinskasse einloesen (nur Ansprechpartner): Code fuer die naechste Vereinsbestellung. */
    public function vereinEinloesen(int $contactId, int $vereinId, int $euro): array
    {
        if (!in_array($vereinId, $this->vertritt($contactId), true)) {
            return ['fehler' => 'Das darf nur der Ansprechpartner des Vereins.'];
        }
        if ($this->vereinVorlage() <= 0) {
            return ['fehler' => 'Das Einlösen der Vereinskasse ist noch nicht eingerichtet.'];
        }
        if ($euro < self::SCHRITT || $euro % self::SCHRITT !== 0) {
            return ['fehler' => 'Eingelöst wird in Schritten von 5 €.'];
        }
        $st = $this->vereinStand($vereinId);
        if ($euro * 100 < $this->vereinMin() || $euro * 100 > $st['punkte']) {
            return ['fehler' => 'Eingelöst werden kann ab ' . $this->vereinMin() . ' Punkten, höchstens der Stand der Kasse (' . $st['punkte'] . ' Punkte).'];
        }
        $info = [];
        $kid = $this->vereinKampagne($euro, $info);
        if ($kid <= 0) {
            return ['fehler' => 'Das Einlösen ist gerade nicht möglich.', 'info' => $info];
        }
        $bis = date('c', time() + $this->vereinCodeTage() * 86400);
        $code = '';
        $fehler = '';
        $this->auth->processUnguarded(function () use ($kid, $bis, $contactId, &$code, &$fehler) {
            /** @var CouponCampaignCodeRepositoryContract $codes */
            $codes = pluginApp(CouponCampaignCodeRepositoryContract::class);
            for ($i = 0; $i < 3 && $code === ''; $i++) {
                $c = $this->neuerCode($contactId + 7000000, $i);
                try {
                    $codes->create(['code' => $c, 'campaignId' => $kid, 'expiresAt' => $bis]);
                    $code = $c;
                } catch (\Throwable $e) {
                    $fehler = $e->getMessage();
                }
            }
        });
        if ($code === '') {
            return ['fehler' => 'Das Einlösen hat nicht geklappt. Bitte versuch es noch einmal.', 'info' => $fehler];
        }
        $this->book(['konto' => 'verein', 'contactId' => $contactId, 'vereinId' => $vereinId, 'art' => 'einloesen', 'punkte' => -$euro * 100,
            'status' => 'frei', 'ref' => 'vcode:' . $code, 'betrag' => $euro, 'freiAb' => $bis, 'text' => 'Vereinskasse eingelöst: ' . $euro . ' € (Code ' . $code . ')']);
        $this->schreiben('punktspiel/rangliste.json', []);
        return ['ok' => true, 'code' => $code, 'euro' => $euro, 'bis' => $bis];
    }

    /** Nicht genutzten Vereins-Code zuruecknehmen. */
    public function vereinZurueck(int $contactId, string $code): array
    {
        foreach ($this->vertritt($contactId) as $vid) {
            foreach ($this->vereinsbuchungen($vid) as $b) {
                if ($b->ref !== 'vcode:' . $code || $b->art !== 'einloesen' || $b->status !== 'frei' || $b->freiAb === '') {
                    continue;
                }
                if ($this->codeBenutzt($code)) {
                    $b->freiAb = '';
                    $b->text = trim($b->text . ' – eingelöst');
                    $this->update($b);
                    return ['fehler' => 'Der Code wurde schon eingelöst.'];
                }
                $this->sperren($code);
                $b->status = 'storniert';
                $b->text = trim($b->text . ' – zurückgenommen');
                $this->update($b);
                return ['ok' => true];
            }
        }
        return ['fehler' => 'Diesen Code gibt es nicht (mehr).'];
    }

    /** Kampagne fuer Vereins-Codes: Kopie der Vorlage pkVereinVorlage je Betrag (Filter werden mitkopiert). */
    private function vereinKampagne(int $euro, array &$info = []): int
    {
        $tpl = $this->vereinVorlage();
        $key = 'punktspiel/vereinkampagnen.json';
        $map = $this->lesen($key);
        if ((int)($map['vorlage'] ?? 0) !== $tpl) {
            $map = ['vorlage' => $tpl];
        }
        if (!empty($map[(string)$euro])) {
            return (int)$map[(string)$euro];
        }
        $vorlageRefs = $this->referenzen($tpl);
        $neu = 0;
        $this->auth->processUnguarded(function () use ($tpl, $euro, $vorlageRefs, &$neu, &$info) {
            try {
                /** @var CouponCampaignRepositoryContract $repo */
                $repo = pluginApp(CouponCampaignRepositoryContract::class);
                $t = $this->arr($repo->findById($tpl));
                $data = [];
                foreach (['description', 'concept', 'redeemType', 'usage', 'startsAt', 'endsAt', 'codeDurationWeeks', 'codeAssignment',
                    'codeLength', 'campaignType', 'couponType', 'discountType', 'includeShipping', 'isPermittedForExternalReferrers',
                    'variable', 'itemDiscountToPay', 'itemDiscountToBuy'] as $k) {
                    if (array_key_exists($k, $t) && $t[$k] !== null && $t[$k] !== '') {
                        $data[$k] = $t[$k];
                    }
                }
                $data['name'] = 'Punktspiel Vereinskasse ' . $euro . ' €';
                $data['value'] = $euro;
                $data['minOrderValue'] = $euro;
                $c = $this->arr($repo->create($data));
                $neu = (int)($c['id'] ?? 0);
                if ($neu <= 0) {
                    $info['fehler'] = 'Kampagne nicht angelegt';
                    return;
                }
                /** @var CouponCampaignReferenceRepositoryContract $refs */
                $refs = pluginApp(CouponCampaignReferenceRepositoryContract::class);
                $n = 0;
                foreach ($vorlageRefs as $r) {
                    try {
                        $refs->create(['campaignId' => $neu, 'referenceType' => $r['referenceType'], 'value' => $r['value']]);
                        $n++;
                    } catch (\Throwable $e) {
                        $info['refFehler'] = $e->getMessage();
                    }
                }
                if ($n < count($vorlageRefs)) {
                    try {
                        $repo->delete($neu);
                    } catch (\Throwable $e) {
                    }
                    $info['fehler'] = 'Filter nicht vollstaendig kopiert';
                    $neu = 0;
                }
            } catch (\Throwable $e) {
                $info['fehler'] = $e->getMessage();
                $this->err('vereinkampagne.' . $euro, $e);
            }
        });
        if ($neu > 0) {
            $map[(string)$euro] = $neu;
            $this->schreiben($key, $map);
        }
        return $neu;
    }

    /** Vereinsteil fuers Kundenkonto. */
    private function vereinInfo(int $contactId, array $tn, int $vonDir): array
    {
        $vid = (int)($tn['vereinId'] ?? 0);
        if ($vid <= 0) {
            return [];
        }
        $st = $this->vereinStand($vid);
        $platz = 0;
        $anzahl = 0;
        try {
            $rl = $this->rangliste();
            $anzahl = count($rl);
            foreach ($rl as $r) {
                if ((int)$r['id'] === $vid) {
                    $platz = (int)$r['platz'];
                }
            }
        } catch (\Throwable $e) {
            $this->err('rangliste', $e);
        }
        $zs = $this->zieleStand($vid);
        $wahl = '';
        foreach ((array)($zs['ziele'] ?? []) as $z) {
            if ($z['id'] === (string)($tn['zielId'] ?? '')) {
                $wahl = $z['id'];
            }
        }
        return ['id' => $vid, 'name' => (string)($tn['vereinName'] ?? ''), 'punkte' => $st['punkte'], 'saison' => $st['saison'],
            'saisonName' => $st['saisonName'], 'sammler' => $st['sammler'], 'deinBeitrag' => $vonDir, 'ziel' => $this->ziel($vid),
            'platz' => $platz, 'vereine' => $anzahl, 'auto' => !empty($tn['auto']), 'linkPunkte' => $this->vereinLinkPunkte(),
            'link' => 'https://www.sport39.de/punktspiel/?v=' . $vid, 'prozent' => $this->vereinPct(),
            'ziele' => $zs ? $zs['ziele'] : null, 'zielId' => $wahl, 'bestenliste' => !empty($tn['bestenliste'])];
    }

    /* ---------------- Einloesen ---------------- */

    private function lesen(string $key): array
    {
        try {
            if ($this->storage->doesObjectExist(self::PLUGIN, $key)) {
                $a = json_decode((string)$this->storage->getObject(self::PLUGIN, $key)->body, true);
                return is_array($a) ? $a : [];
            }
        } catch (\Throwable $e) {
            $this->err('lesen.' . $key, $e);
        }
        return [];
    }

    private function schreiben(string $key, array $data): void
    {
        try {
            $this->storage->uploadObject(self::PLUGIN, $key, json_encode($data), false);
        } catch (\Throwable $e) {
            $this->err('schreiben.' . $key, $e);
        }
    }

    /** Referenzen (Filter) einer Kampagne als Liste [{referenceType, value}]. */
    private function referenzen(int $campaignId): array
    {
        $out = [];
        $this->auth->processUnguarded(function () use ($campaignId, &$out) {
            try {
                /** @var CouponCampaignReferenceRepositoryContract $refs */
                $refs = pluginApp(CouponCampaignReferenceRepositoryContract::class);
                foreach ($refs->findByCouponCampaignId($campaignId) as $r) {
                    $a = $this->arr($r);
                    if (!empty($a['referenceType'])) {
                        $out[] = ['referenceType' => (string)$a['referenceType'], 'value' => $a['value'] ?? null];
                    }
                }
            } catch (\Throwable $e) {
                $this->err('referenzen.' . $campaignId, $e);
            }
        });
        return $out;
    }

    /** Feste Zuordnung Stufe -> Kampagne aus der Einstellung pkEinloesenStufen ("10:31,15:32"). */
    private function stufenEinstellung(): array
    {
        $map = [];
        foreach (explode(',', (string)$this->cfg('pkEinloesenStufen', self::STUFEN)) as $p) {
            $p = explode(':', trim($p));
            if (count($p) === 2 && (int)$p[0] > 0 && (int)$p[1] > 0) {
                $map[(int)$p[0]] = (int)$p[1];
            }
        }
        return $map;
    }

    /** Hoechste eingerichtete Stufe (Euro). */
    private function hoechsteStufe(): int
    {
        $max = self::SCHRITT;
        foreach (array_keys($this->stufenEinstellung()) as $e) {
            $max = max($max, (int)$e);
        }
        return $max;
    }

    /** Kampagne fuer eine Stufe (Euro). Die 5-EUR-Vorlage ist fest, andere Stufen werden einmalig als Kopie angelegt. */
    public function kampagne(int $euro, array &$info = []): int
    {
        $tpl = $this->vorlage();
        if ($tpl <= 0) {
            $info['fehler'] = 'Einloesen ist aus (keine Vorlage)';
            return 0;
        }
        if ($euro === self::SCHRITT) {
            return $tpl;
        }
        $fest = $this->stufenEinstellung();
        if (!empty($fest[$euro])) {
            return $fest[$euro];
        }
        $vorlageRefs = $this->referenzen($tpl);
        $typen = [];
        foreach ($vorlageRefs as $r) {
            $typen[$r['referenceType']] = true;
        }
        if (count($vorlageRefs) < 3 || count($typen) < 2) {
            $info['fehler'] = 'Filter der Vorlage nicht lesbar (' . count($vorlageRefs) . ' Referenzen), keine Kopie angelegt';
            return 0;
        }
        $key = 'punktspiel/kampagnen.json';
        $map = $this->lesen($key);
        if (!empty($map[(string)$euro]) && (int)($map['vorlage'] ?? 0) === $tpl) {
            return (int)$map[(string)$euro];
        }
        if ((int)($map['vorlage'] ?? 0) !== $tpl) {
            $map = ['vorlage' => $tpl];
        }
        $neu = 0;
        $this->auth->processUnguarded(function () use ($tpl, $euro, $vorlageRefs, &$neu, &$info) {
            try {
                /** @var CouponCampaignRepositoryContract $repo */
                $repo = pluginApp(CouponCampaignRepositoryContract::class);
                $t = $this->arr($repo->findById($tpl));
                $data = [];
                foreach (['description', 'concept', 'redeemType', 'usage', 'startsAt', 'endsAt', 'codeDurationWeeks', 'codeAssignment',
                    'codeLength', 'campaignType', 'couponType', 'discountType', 'includeShipping', 'isPermittedForExternalReferrers',
                    'variable', 'itemDiscountToPay', 'itemDiscountToBuy'] as $k) {
                    if (array_key_exists($k, $t) && $t[$k] !== null && $t[$k] !== '') {
                        $data[$k] = $t[$k];
                    }
                }
                $data['name'] = 'Punktspiel ' . $euro . ' €';
                $data['value'] = $euro;
                $data['minOrderValue'] = 2 * $euro;
                $c = $this->arr($repo->create($data));
                $neu = (int)($c['id'] ?? 0);
                if ($neu <= 0) {
                    $info['fehler'] = 'Kampagne nicht angelegt';
                    return;
                }
                /** @var CouponCampaignReferenceRepositoryContract $refs */
                $refs = pluginApp(CouponCampaignReferenceRepositoryContract::class);
                $n = 0;
                foreach ($vorlageRefs as $r) {
                    try {
                        $refs->create(['campaignId' => $neu, 'referenceType' => $r['referenceType'], 'value' => $r['value']]);
                        $n++;
                    } catch (\Throwable $e) {
                        $info['refFehler'] = $e->getMessage();
                    }
                }
                $info['referenzen'] = $n;
                if ($n < count($vorlageRefs)) {
                    // unvollstaendige Filter: Kopie wieder entfernen, sonst gaelte der Code fuer alles
                    try {
                        $repo->delete($neu);
                    } catch (\Throwable $e) {
                        $info['loeschFehler'] = $e->getMessage();
                    }
                    $info['fehler'] = 'Filter nicht vollstaendig kopiert';
                    $neu = 0;
                }
            } catch (\Throwable $e) {
                $info['fehler'] = $e->getMessage();
                $this->err('kampagne.' . $euro, $e);
            }
        });
        if ($neu > 0) {
            $map[(string)$euro] = $neu;
            $this->schreiben($key, $map);
        }
        return $neu;
    }

    /** Einmal-Code ohne Zufallsfunktionen (Build 2): Mischung aus Zeit, Kontakt, Zaehler und Geheimzahl. */
    private function neuerCode(int $contactId, int $versuch): string
    {
        $z = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $geheim = (int)$this->cfg('pkCodeGeheimnis', 739214857);
        $x = (time() * 1103515245 + $contactId * 2654435761 + $versuch * 40503 + $geheim) % 2147483647;
        $c = 'PS';
        for ($i = 0; $i < 12; $i++) {
            $x = ($x * 48271 + $geheim + $i * 7919) % 2147483647;
            if ($x < 0) {
                $x = -$x;
            }
            $c .= substr($z, $x % 32, 1);
        }
        return $c;
    }

    /** Hat der Kontakt mindestens einen freigeschalteten Einkauf (mit Punkten)? Voraussetzung fuers Einloesen und Uebertragen. */
    public function ersterKauf(int $contactId): bool
    {
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->art === 'kauf' && $b->status === 'frei' && $b->punkte > 0) {
                return true;
            }
        }
        return false;
    }

    private function freieSumme(int $contactId): int
    {
        $sum = 0;
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->status === 'frei') {
                $sum += $b->punkte;
            }
        }
        return $sum;
    }

    /** Warenwert im Warenkorb (brutto, ohne Versand) und aktueller Gutschein-Code. */
    private function warenkorb(): array
    {
        try {
            /** @var BasketRepositoryContract $repo */
            $repo = pluginApp(BasketRepositoryContract::class);
            $b = $this->arr($repo->load());
            return ['wert' => (float)($b['itemSum'] ?? 0), 'code' => (string)($b['couponCode'] ?? '')];
        } catch (\Throwable $e) {
            $this->err('warenkorb', $e);
            return ['wert' => 0.0, 'code' => '', 'fehler' => $e->getMessage()];
        }
    }

    /**
     * Punkte einloesen: Code anlegen, Punkte abziehen, optional in den Warenkorb legen.
     * $warenkorb = true: Shop (Pruefung Haelfte des Warenwerts, Code wird gesetzt). false: Code fuer die Kasse.
     */
    public function einloesen(int $contactId, int $euro, bool $warenkorb): array
    {
        if (!$this->teilnehmer($contactId)) {
            return ['fehler' => 'Du bist noch nicht beim Punktspiel angemeldet.'];
        }
        if ($this->vorlage() <= 0) {
            return ['fehler' => 'Das Einlösen ist gerade nicht möglich.'];
        }
        if ($euro < self::SCHRITT || $euro % self::SCHRITT !== 0) {
            return ['fehler' => 'Eingelöst wird in Schritten von 5 €.'];
        }
        if (!$this->ersterKauf($contactId)) {
            return ['fehler' => 'Einlösen kannst du nach deinem ersten freigeschalteten Einkauf.'];
        }
        $this->codesPruefen($contactId, 0);
        $alt = '';
        if ($warenkorb) {
            $wk = $this->warenkorb();
            if ($wk['code'] !== '') {
                $eigen = $this->findRef($contactId, 'code:' . $wk['code']);
                if ($eigen === null) {
                    return ['fehler' => 'Im Warenkorb steckt schon ein Gutschein. Punkte und andere Gutscheine lassen sich nicht kombinieren.'];
                }
                $alt = $wk['code'];
            }
            if ($wk['wert'] < 2 * $euro) {
                return ['fehler' => 'Du kannst höchstens die Hälfte des Warenwerts mit Punkten bezahlen. Für ' . $euro . ' € brauchst du mindestens ' . (2 * $euro) . ' € im Warenkorb.'];
            }
        }
        if ($alt !== '') {
            $this->zuruecknehmen($contactId, $alt, true);
        }
        $stand = $this->freieSumme($contactId);
        if ($stand < self::AB_PUNKTE || $stand < $euro * 100) {
            return ['fehler' => 'Dafür reichen deine Punkte nicht (' . $stand . ' Punkte).'];
        }
        $info = [];
        $kid = $this->kampagne($euro, $info);
        if ($kid <= 0) {
            return ['fehler' => 'Das Einlösen ist gerade nicht möglich.', 'info' => $info];
        }
        $code = '';
        $bis = date('c', time() + $this->codeMinuten() * 60);
        $fehler = '';
        $this->auth->processUnguarded(function () use ($kid, $bis, $contactId, &$code, &$fehler) {
            /** @var CouponCampaignCodeRepositoryContract $codes */
            $codes = pluginApp(CouponCampaignCodeRepositoryContract::class);
            for ($i = 0; $i < 3 && $code === ''; $i++) {
                $c = $this->neuerCode($contactId, $i);
                try {
                    $codes->create(['code' => $c, 'campaignId' => $kid, 'expiresAt' => $bis]);
                    $code = $c;
                } catch (\Throwable $e) {
                    $fehler = $e->getMessage();
                }
            }
        });
        if ($code === '') {
            try {
                $this->getLogger('S39Staffel')->error('S39Staffel::log.error', ['where' => 'punkte.code', 'msg' => $fehler]);
            } catch (\Throwable $x) {
            }
            return ['fehler' => 'Das Einlösen hat nicht geklappt. Bitte versuch es noch einmal.', 'info' => $fehler];
        }
        $this->book(['contactId' => $contactId, 'art' => 'einloesen', 'punkte' => -$euro * 100, 'status' => 'frei',
            'ref' => 'code:' . $code, 'betrag' => $euro, 'freiAb' => $bis, 'text' => 'Eingelöst: ' . $euro . ' € (Code ' . $code . ')']);
        // Gleichzeitige Anfragen (Doppelklick, zwei Geraete): Stand darf nicht unter 0 fallen
        if ($this->freieSumme($contactId) < 0) {
            $this->zuruecknehmen($contactId, $code, false);
            return ['fehler' => 'Dafür reichen deine Punkte nicht. Bitte lade die Seite neu.'];
        }
        $out = ['ok' => true, 'code' => $code, 'euro' => $euro, 'bis' => $bis, 'kampagne' => $kid];
        if ($warenkorb) {
            try {
                /** @var BasketRepositoryContract $repo */
                $repo = pluginApp(BasketRepositoryContract::class);
                $b = $this->arr($repo->setCouponCode($code));
                $out['imWarenkorb'] = (string)($b['couponCode'] ?? '') === $code;
            } catch (\Throwable $e) {
                $this->zuruecknehmen($contactId, $code, false);
                return ['fehler' => 'Der Code passt nicht zu deinem Warenkorb: ' . $e->getMessage()];
            }
        }
        return $out;
    }

    /** Nicht genutzten Code zuruecknehmen: Code sperren, Punkte zurueck. */
    public function zuruecknehmen(int $contactId, string $code, bool $ausWarenkorb): array
    {
        $b = $this->findRef($contactId, 'code:' . $code);
        if ($b === null || $b->art !== 'einloesen' || $b->status !== 'frei' || $b->orderId !== 0 || $b->freiAb === '') {
            return ['fehler' => 'Diesen Code gibt es nicht (mehr).'];
        }
        if ($this->codeBenutzt($code)) {
            $b->freiAb = '';
            $b->text = trim($b->text . ' – eingelöst');
            $this->update($b);
            return ['fehler' => 'Der Code wurde schon eingelöst.'];
        }
        $this->sperren($code);
        if ($ausWarenkorb) {
            try {
                /** @var BasketRepositoryContract $repo */
                $repo = pluginApp(BasketRepositoryContract::class);
                $wk = $this->arr($repo->load());
                if ((string)($wk['couponCode'] ?? '') === $code) {
                    $repo->removeCouponCode();
                }
            } catch (\Throwable $e) {
                $this->err('warenkorb.entfernen', $e);
            }
        }
        $b->status = 'storniert';
        $b->text = trim($b->text . ' – zurückgenommen');
        $this->update($b);
        return ['ok' => true];
    }

    private function codeBenutzt(string $code): bool
    {
        $used = false;
        $this->auth->processUnguarded(function () use ($code, &$used) {
            try {
                /** @var CouponCampaignCodeRepositoryContract $codes */
                $codes = pluginApp(CouponCampaignCodeRepositoryContract::class);
                $c = $this->arr($codes->getByCode($code));
                $used = (int)($c['usedCount'] ?? 0) > 0 || !empty($c['consumed']) || (float)($c['usedAmount'] ?? 0) > 0;
            } catch (\Throwable $e) {
                $this->err('code.lesen', $e);
            }
        });
        return $used;
    }

    private function sperren(string $code): void
    {
        $this->auth->processUnguarded(function () use ($code) {
            try {
                /** @var CouponCampaignCodeRepositoryContract $codes */
                $codes = pluginApp(CouponCampaignCodeRepositoryContract::class);
                $codes->setDisabledByCode($code, 1);
            } catch (\Throwable $e) {
                $this->err('code.sperren', $e);
            }
        });
    }

    /**
     * Offene Codes eines Kontakts pruefen: benutzt -> erledigt (mit Auftrag, falls bekannt);
     * abgelaufen und unbenutzt -> sperren, Punkte zurueck. Rueckgabe: Anzahl geaenderter Buchungen.
     */
    public function codesPruefen(int $contactId, int $orderId): int
    {
        $n = 0;
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->art !== 'einloesen' || $b->status !== 'frei' || $b->orderId !== 0 || $b->freiAb === '') {
                continue;
            }
            $code = substr($b->ref, 5);
            $abgelaufen = strtotime($b->freiAb) <= time();
            if ($orderId <= 0 && !$abgelaufen) {
                continue;
            }
            if ($this->codeBenutzt($code)) {
                $b->freiAb = '';
                $b->orderId = $orderId;
                $b->text = trim($b->text . ($orderId > 0 ? ' – Bestellung ' . $orderId : ' – eingelöst'));
                $this->update($b);
                $n++;
            } elseif ($abgelaufen) {
                $this->sperren($code);
                $b->status = 'storniert';
                $b->text = trim($b->text . ' – nicht eingelöst, Punkte zurück');
                $this->update($b);
                $n++;
            }
        }
        return $n;
    }

    /** Nur Testkontakte: Vorlage, Referenzen und angelegte Stufen ansehen. */
    public function kampagnenInfo(): array
    {
        $out = ['vorlage' => $this->vorlage(), 'stufen' => $this->lesen('punktspiel/kampagnen.json')];
        $this->auth->processUnguarded(function () use (&$out) {
            try {
                $out['kampagne'] = $this->arr(pluginApp(CouponCampaignRepositoryContract::class)->findById($this->vorlage()));
                unset($out['kampagne']['codes']);
            } catch (\Throwable $e) {
                $out['fehler'] = $e->getMessage();
            }
        });
        $out['referenzen'] = $this->referenzen($this->vorlage());
        $out['festeStufen'] = $this->stufenEinstellung();
        $out['warenkorb'] = $this->warenkorb();
        return $out;
    }

    /* ---------------- Lauf ---------------- */

    /** Alle faelligen Buchungen pruefen (hoechstens alle 5 Minuten). */
    public function lauf(string $quelle = 'rest'): array
    {
        $key = 'punktspiel/lauf.json';
        $last = [];
        try {
            if ($this->storage->doesObjectExist(self::PLUGIN, $key)) {
                $last = json_decode((string)$this->storage->getObject(self::PLUGIN, $key)->body, true) ?: [];
            }
        } catch (\Throwable $e) {
        }
        if ($quelle !== 'cron' && !empty($last['am']) && time() - strtotime((string)$last['am']) < 300) {
            return ['skip' => 'zu frueh', 'letzter' => $last];
        }
        $contacts = [];
        $codesFaellig = [];
        try {
            $r = $this->db->query(PunkteBuchung::class)->where('status', '=', 'vorgemerkt')->get();
            foreach ((array)$r as $b) {
                if ($b instanceof PunkteBuchung && $b->freiAb !== '' && strtotime($b->freiAb) <= time()) {
                    $contacts[(int)$b->contactId] = true;
                }
            }
            $r = $this->db->query(PunkteBuchung::class)->where('art', '=', 'einloesen')->get();
            foreach ((array)$r as $b) {
                if ($b instanceof PunkteBuchung && $b->status === 'frei' && $b->freiAb !== '' && $b->orderId === 0 && strtotime($b->freiAb) <= time()) {
                    $codesFaellig[(int)$b->contactId] = true;
                }
            }
        } catch (\Throwable $e) {
            $this->err('lauf', $e);
        }
        $n = 0;
        foreach (array_keys($contacts) as $cid) {
            $n += $this->freischalten((int)$cid);
        }
        $zurueck = 0;
        foreach (array_keys($codesFaellig) as $cid) {
            $zurueck += $this->codesPruefen((int)$cid, 0);
        }
        // Sicherheitsnetz: neue Auftraege seit dem letzten Lauf nachbuchen (z. B. Kassenauftraege, die beim Ereignis
        // "Auftrag angelegt" noch keine Positionen hatten). Doppelbuchungen verhindert die Referenz kauf:/erstattung:.
        $sweepVon = (string)($last['sweepBis'] ?? '');
        $sweepBis = $this->now();
        $nachgebucht = $this->neueAuftraegeNachbuchen($sweepVon);
        $this->tippAuswerten();
        // einmal am Tag: Geburtstagspunkte, Verfall und Verfall-Erinnerung (auch fuer Kunden, die ihr Konto nicht oeffnen)
        $tagesInfo = (array)($last['tag'] ?? []);
        if ((string)($tagesInfo['datum'] ?? '') !== date('Y-m-d')) {
            $tagesInfo = ['datum' => date('Y-m-d')];
            $tagesInfo['bewertung'] = $this->bewertungLauf();
            try {
                $tagesInfo['geburtstage'] = $this->geburtstagLauf();
            } catch (\Throwable $e) {
                $this->err('lauf.geburtstag', $e);
            }
            try {
                $tagesInfo = array_merge($tagesInfo, $this->verfallLauf());
            } catch (\Throwable $e) {
                $this->err('lauf.verfall', $e);
            }
            try {
                $tagesInfo['ersterKauf'] = $this->ersterKaufLauf();
                $tagesInfo['berichte'] = $this->berichtLauf();
                $tagesInfo['duelle'] = $this->duellAbschluss();
            } catch (\Throwable $e) {
                $this->err('lauf.verein', $e);
            }
        }
        $erinnertJetzt = 0;
        try {
            $erinnertJetzt = $this->verfallMails();
        } catch (\Throwable $e) {
            $this->err('lauf.verfallmail', $e);
        }
        $mailInfo = [];
        try {
            $mailInfo = $this->mailsPlanen();
            $mailInfo['gesendet'] = $this->mailSchlange();
            $mailInfo['diag'] = $this->mailDiag;
        } catch (\Throwable $e) {
            $this->err('lauf.mails', $e);
        }
        $out = ['mails' => $mailInfo, 'verfallMails' => $erinnertJetzt, 'tag' => $tagesInfo, 'am' => $this->now(), 'quelle' => $quelle, 'letzterCron' => $quelle === 'cron' ? $this->now() : (string)($last['letzterCron'] ?? ''),
            'kontakte' => count($contacts), 'freigeschaltet' => $n, 'codesGeprueft' => $zurueck,
            'sweepBis' => $sweepBis, 'nachgebucht' => $nachgebucht];
        try {
            $this->storage->uploadObject(self::PLUGIN, $key, json_encode($out), false);
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** Geburtstagsmail: aus | newsletter (nur mit bestaetigtem Newsletter) | alle */
    private function geburtstagMail(): string
    {
        $m = (string)$this->cfg('pkGeburtstagMail', 'newsletter');
        return in_array($m, ['newsletter', 'alle'], true) ? $m : 'aus';
    }

    private function mailRahmen(string $vorname, string $inhalt): string
    {
        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#151515;max-width:560px">'
            . '<p>Hallo' . ($vorname !== '' ? ' ' . htmlspecialchars($vorname, ENT_QUOTES, 'UTF-8') : '') . ',</p>' . $inhalt
            . '<p>Sportliche Grüße<br>dein Sport39-Team</p>'
            . '<p style="color:#5b5f66;font-size:12px">Sport39 · Halberstädter Straße 21 · 39112 Magdeburg · Diese Mail gehört zu deinem Punktspiel-Konto auf sport39.de.</p></div>';
    }

    private function mailSenden(string $an, string $betreff, string $html): bool
    {
        if ($an === '' || strpos($an, '@') === false) {
            return false;
        }
        try {
            /** @var \Plenty\Plugin\Mail\Contracts\MailerContract $mailer */
            $mailer = pluginApp(\Plenty\Plugin\Mail\Contracts\MailerContract::class);
            $mailer->sendHtml($html, $an, $betreff);
            return true;
        } catch (\Throwable $e) {
            $this->err('mail', $e);
            return false;
        }
    }

    /**
     * Taeglich: Geburtstagspunkte fuer die Geburtstagskinder von heute und den letzten 2 Tagen buchen
     * (Kunde muss dafuer sein Konto nicht oeffnen). Optional eine Mail (pkGeburtstagMail).
     */
    public function geburtstagLauf(): int
    {
        if ($this->geburtstagPunkte() <= 0) {
            return 0;
        }
        $n = 0;
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $t = strtotime('-' . $i . ' days');
            $tage = [date('m-d', $t)];
            if (date('m-d', $t) === '03-01' && date('L', $t) !== '1') {
                $tage[] = '02-29';
            }
            foreach ($tage as $mt) {
                foreach ($this->punktspiel->geburtstagsKontakte($mt) as $cid) {
                    $ids[$cid] = true;
                }
            }
        }
        foreach (array_keys($ids) as $cid) {
            $cid = (int)$cid;
            $ref = 'geburtstag:' . date('Y');
            if (!$this->teilnehmer($cid) || $this->findRef($cid, $ref) !== null) {
                continue;
            }
            $r = $this->geburtstag($cid, '');
            if (empty($r['gebucht'])) {
                continue;
            }
            $n++;
            $modus = $this->geburtstagMail();
            if ($modus === 'aus') {
                continue;
            }
            $k = $this->punktspiel->kontaktMail($cid);
            if ($modus === 'newsletter' && !$this->newsletterBestaetigt($k['email'])) {
                continue;
            }
            $this->mailSenden($k['email'], 'Alles Gute zum Geburtstag! ' . $this->geburtstagPunkte() . ' Punkte für dich',
                $this->mailRahmen($k['vorname'], '<p>alles Gute zum Geburtstag! Wir haben dir <b>' . $this->geburtstagPunkte()
                    . ' Punkte</b> auf dein Punktspiel-Konto gebucht.</p><p>Dein Punktestand: <b>' . $this->freieSumme($cid)
                    . ' Punkte</b>. <a href="https://www.sport39.de/my-account/#punktspiel">Zum Punktspiel-Konto</a></p>'));
        }
        return $n;
    }

    /** Hat die E-Mail-Adresse einen per Double-Opt-in bestaetigten Newsletter-Empfaenger? */
    private function newsletterBestaetigt(string $email): bool
    {
        $email = trim($email);
        if ($email === '') {
            return false;
        }
        $ok = false;
        $this->auth->processUnguarded(function () use ($email, &$ok) {
            try {
                $repo = pluginApp(NewsletterRepositoryContract::class);
                // Plenty liefert hier eine Collection, kein Array: erst in eine Liste umwandeln
                foreach ($this->arr($repo->getRecipientsByEMail($email)) as $r) {
                    $a = $this->arr($r);
                    // confirmedTimestamp kommt als Unix-Zeit (Zahl), in alten Daten auch als Datumstext
                    $t = trim((string)($a['confirmedTimestamp'] ?? ''));
                    $zahl = (int)$t;
                    if ($t !== '' && (((string)$zahl === $t && $zahl > 0) || (strpos($t, '0000') !== 0 && strtotime($t) > 0))) {
                        $ok = true;
                    }
                }
            } catch (\Throwable $e) {
                $this->err('newsletter.pruefen', $e);
            }
        });
        return $ok;
    }

    private $mailDiag = [];

    /* ---------------- Vereine: aktive Mitglieder, Meilensteine, Aufsteiger, Duell, Monatsbericht ---------------- */

    const AKTIV = 'punktspiel/aktiv.json';
    const KAUF_ERINNERT = 'punktspiel/erster-kauf-erinnert.json';
    const BERICHT = 'punktspiel/vereinsbericht.json';
    const DUELL_STAND = 'punktspiel/duell-stand.json';

    private $listeCache = [];

    private function werbenVerein(): int { return max(0, (int)$this->cfg('pkWerbenVerein', 100)); }
    private function ersterKaufTage(): int { return max(7, (int)$this->cfg('pkErsterKaufTage', 30)); }

    /** Erinnerung "noch kein Einkauf": aus | newsletter (Werbung, deshalb kein "alle"). */
    private function ersterKaufMail(): string
    {
        return (string)$this->cfg('pkErsterKaufMail', 'newsletter') === 'newsletter' ? 'newsletter' : 'aus';
    }

    /** Meilensteine aus pkMeilensteine "25:2500,50:5000": aktive Mitglieder => Bonuspunkte fuer die Vereinskasse. */
    public function meilensteine(): array
    {
        $paare = [];
        foreach (explode(',', (string)$this->cfg('pkMeilensteine', '25:2500,50:5000,100:10000')) as $p) {
            $t = explode(':', trim($p));
            if (count($t) === 2 && (int)$t[0] > 0 && (int)$t[1] > 0) {
                $paare[] = [(int)$t[0], min(100000, (int)$t[1])];
            }
        }
        usort($paare, function ($x, $y) {
            return $x[0] <=> $y[0];
        });
        $out = [];
        foreach ($paare as $x) {
            $out[$x[0]] = $x[1];
        }
        return $out;
    }

    /** Aktive Mitglieder eines Vereins: Teilnehmer mit mindestens einem freigeschalteten Einkauf fuer diesen Verein. */
    public function aktive(int $vereinId): int
    {
        return count((array)($this->lesen(self::AKTIV)[(string)$vereinId] ?? []));
    }

    /** Beim ersten freigeschalteten Einkauf: Mitglied als aktiv merken und Meilensteine des Vereins pruefen. */
    private function aktivMerken(int $contactId, int $vereinId): void
    {
        if ($contactId <= 0 || $vereinId <= 0) {
            return;
        }
        $a = $this->lesen(self::AKTIV);
        $k = (string)$vereinId;
        $a[$k] = (array)($a[$k] ?? []);
        if (isset($a[$k][(string)$contactId])) {
            return;
        }
        $a[$k][(string)$contactId] = date('Y-m-d');
        $this->schreiben(self::AKTIV, $a);
        $anzahl = count($a[$k]);
        $ms = $this->meilensteine();
        if ($ms) {
            $da = [];
            foreach ($this->vereinsbuchungen($vereinId) as $b) {
                if ($b->status === 'frei' && strpos((string)$b->ref, 'meilenstein:') === 0) {
                    $da[(string)$b->ref] = true;
                }
            }
            foreach ($ms as $m => $p) {
                if ($anzahl >= $m && !isset($da['meilenstein:' . $m])) {
                    $this->book(['konto' => 'verein', 'contactId' => 0, 'vereinId' => $vereinId, 'art' => 'bonus', 'punkte' => $p,
                        'status' => 'frei', 'ref' => 'meilenstein:' . $m, 'text' => 'Meilenstein: ' . $m . ' aktive Mitglieder']);
                }
            }
        }
        $this->vereinCacheLeeren($vereinId);
        $this->schreiben('punktspiel/rangliste.json', []);
    }

    /** Naechster Meilenstein eines Vereins fuer die Teamshop-Seite, [] wenn alle erreicht oder keine eingestellt. */
    public function meilensteinNaechster(int $vereinId): array
    {
        $n = $this->aktive($vereinId);
        foreach ($this->meilensteine() as $m => $p) {
            if ($n < $m) {
                return ['bei' => $m, 'fehlen' => $m - $n, 'bonus' => $p];
            }
        }
        return [];
    }

    /** Aufsteiger: Vereine mit den meisten neuen aktiven Mitgliedern im Monat (Y-m), hoechstens 10. */
    private function aufsteiger(string $monat, array $namen, array $aus): array
    {
        $liste = [];
        foreach ($this->lesen(self::AKTIV) as $vid => $leute) {
            $vid = (int)$vid;
            if (in_array($vid, $aus, true) || !isset($namen[$vid])) {
                continue;
            }
            $neu = 0;
            foreach ((array)$leute as $tag) {
                if (substr((string)$tag, 0, 7) === $monat) {
                    $neu++;
                }
            }
            if ($neu > 0) {
                $liste[] = ['id' => $vid, 'name' => (string)$namen[$vid]['name'], 'img' => (string)($namen[$vid]['img'] ?? ''), 'neu' => $neu,
                    'aktive' => count((array)$leute)];
            }
        }
        usort($liste, function ($a, $b) {
            return $b['neu'] <=> $a['neu'] ?: $b['aktive'] <=> $a['aktive'];
        });
        foreach ($liste as $i => $e) {
            $liste[$i]['platz'] = $i + 1;
        }
        return array_slice($liste, 0, 10);
    }

    private function hatKauf(int $contactId): bool
    {
        foreach ($this->buchungen($contactId) as $b) {
            if ($b->art === 'kauf' && $b->status !== 'storniert') {
                return true;
            }
        }
        return false;
    }

    /** Taeglich: wer sich vor pkErsterKaufTage Tagen angemeldet und noch nichts gekauft hat, bekommt einmalig eine Erinnerung. */
    public function ersterKaufLauf(): int
    {
        if ($this->ersterKaufMail() === 'aus') {
            return 0;
        }
        $bis = time() - $this->ersterKaufTage() * 86400;
        $von = $bis - 14 * 86400;
        $erinnert = $this->lesen(self::KAUF_ERINNERT);
        $neu = [];
        try {
            $r = (array)$this->db->query(PunkteBuchung::class)->where('art', '=', 'willkommen')->get();
        } catch (\Throwable $e) {
            $this->err('ersterkauf.lauf', $e);
            return 0;
        }
        foreach ($r as $b) {
            if (!($b instanceof PunkteBuchung) || $b->konto !== 'kunde') {
                continue;
            }
            $t = (int)strtotime((string)$b->createdAt);
            $cid = (int)$b->contactId;
            if ($t < $von || $t > $bis || $cid <= 0 || isset($erinnert[(string)$cid])) {
                continue;
            }
            $erinnert[(string)$cid] = date('Y-m-d');
            if (!$this->hatKauf($cid)) {
                $neu[] = ['t' => 'e', 'id' => 'e', 'cid' => $cid];
            }
        }
        if ($neu) {
            $this->schreiben(self::MAIL_SCHLANGE, array_merge(array_values($this->lesen(self::MAIL_SCHLANGE)), $neu));
        }
        $this->schreiben(self::KAUF_ERINNERT, $erinnert);
        return count($neu);
    }

    /**
     * Ansprechpartner je Verein: aus dem Controllcenter (Reiter Vereinskonten) und aus pkVereinKontakte
     * "VereinsID:KontaktID,...". @return array [[vereinId, kontaktId], ...] ohne Doppelte
     */
    private function vereinKontakte(): array
    {
        $out = [];
        $da = [];
        foreach ((array)($this->vw()['kontakte'] ?? []) as $vid => $cid) {
            if ((int)$vid > 0 && (int)$cid > 0 && !isset($da[(int)$vid . ':' . (int)$cid])) {
                $out[] = [(int)$vid, (int)$cid];
                $da[(int)$vid . ':' . (int)$cid] = true;
            }
        }
        foreach (explode(',', (string)$this->cfg('pkVereinKontakte', '')) as $p) {
            $t = explode(':', trim($p));
            if (count($t) === 2 && (int)$t[0] > 0 && (int)$t[1] > 0 && !isset($da[(int)$t[0] . ':' . (int)$t[1]])) {
                $out[] = [(int)$t[0], (int)$t[1]];
                $da[(int)$t[0] . ':' . (int)$t[1]] = true;
            }
        }
        return $out;
    }

    /** Fuers Controllcenter: Ansprechpartner je Verein mit Name und Herkunft (controllcenter | plugin). */
    public function vereinskonten(): array
    {
        $cc = (array)($this->vw()['kontakte'] ?? []);
        $out = [];
        foreach ($this->vereinKontakte() as $vk) {
            $ausCc = (int)($cc[(string)$vk[0]] ?? ($cc[$vk[0]] ?? 0)) === $vk[1];
            $out[] = ['vereinId' => $vk[0], 'kontaktId' => $vk[1], 'name' => $this->punktspiel->kontaktName($vk[1]), 'quelle' => $ausCc ? 'controllcenter' : 'plugin'];
        }
        return $out;
    }

    /** Am Monatsanfang: Monatsbericht fuer jeden Verein mit Ansprechpartner in die Mail-Warteschlange legen (pkVereinBericht an|aus). */
    public function berichtLauf(): int
    {
        if ((string)$this->cfg('pkVereinBericht', 'an') !== 'an' || (int)date('j') > 5) {
            return 0;
        }
        $vorVon = mktime(0, 0, 0, (int)date('n') - 1, 1, (int)date('Y'));
        $monat = date('Y-m', $vorVon);
        $ab = strtotime((string)$this->cfg('pkRanglisteAb', '2027-01-01'));
        if ($ab && $monat < date('Y-m', $ab)) {
            return 0;
        }
        $st = $this->lesen(self::BERICHT);
        if ((string)($st['monat'] ?? '') === $monat) {
            return 0;
        }
        $neu = [];
        foreach ($this->vereinKontakte() as $vk) {
            $neu[] = ['t' => 'b', 'id' => 'b', 'vid' => $vk[0], 'cid' => $vk[1], 'monat' => $monat];
        }
        if ($neu) {
            $this->schreiben(self::MAIL_SCHLANGE, array_merge(array_values($this->lesen(self::MAIL_SCHLANGE)), $neu));
        }
        $this->schreiben(self::BERICHT, ['monat' => $monat, 'am' => $this->now(), 'geplant' => count($neu)]);
        return count($neu);
    }

    /** Daten des Monatsberichts eines Vereins fuer den Monat Y-m. */
    public function berichtDaten(int $vereinId, string $monat): array
    {
        $von = strtotime($monat . '-01 00:00:00');
        $bis = mktime(0, 0, 0, (int)date('n', $von) + 1, 1, (int)date('Y', $von));
        $namen = [];
        foreach ($this->punktspiel->vereine() as $v) {
            $namen[(int)$v['id']] = $v;
        }
        $aus = $this->zahlen('pkVereinAus');
        if (!isset($this->listeCache[$monat])) {
            $this->listeCache[$monat] = $this->liste($this->vereinsbuchungen(0), $namen, $aus, $von, $bis, false);
        }
        $platz = 0;
        $punkte = 0;
        $sammler = 0;
        foreach ($this->listeCache[$monat] as $e) {
            if ((int)$e['id'] === $vereinId) {
                $platz = (int)$e['platz'];
                $punkte = (int)$e['punkte'];
                $sammler = (int)$e['sammler'];
            }
        }
        $neu = 0;
        foreach ((array)($this->lesen(self::AKTIV)[(string)$vereinId] ?? []) as $tag) {
            if (substr((string)$tag, 0, 7) === $monat) {
                $neu++;
            }
        }
        $st = $this->vereinStand($vereinId);
        $ziel = $this->ziel($vereinId);
        return ['name' => (string)($namen[$vereinId]['name'] ?? ('Verein ' . $vereinId)), 'monat' => $this->monatName($von), 'platz' => $platz,
            'vereine' => count($this->listeCache[$monat]), 'punkteMonat' => $punkte, 'sammlerMonat' => $sammler, 'neu' => $neu,
            'aktive' => $this->aktive($vereinId), 'kasse' => (int)$st['punkte'], 'ziel' => $ziel,
            'fehlt' => $ziel ? max(0, (int)$ziel['punkte'] - (int)$st['punkte']) : 0, 'meilenstein' => $this->meilensteinNaechster($vereinId),
            'rangliste' => !in_array($vereinId, $aus, true)];
    }

    private function zahlText(int $p): string
    {
        return number_format($p, 0, ',', '.');
    }

    private function euroText(int $p): string
    {
        return number_format($p / 100, 2, ',', '.') . ' €';
    }

    /** Monatsbericht an den Ansprechpartner eines Vereins schicken. */
    private function berichtSenden(int $vereinId, int $contactId, string $monat): bool
    {
        if ($vereinId <= 0 || $contactId <= 0 || !preg_match('/^\d{4}-\d{2}$/', $monat)) {
            return false;
        }
        $k = $this->punktspiel->kontaktMail($contactId);
        if ($k['email'] === '') {
            return false;
        }
        $d = $this->berichtDaten($vereinId, $monat);
        $name = htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8');
        $zeilen = '<li>In die Vereinskasse gesammelt im ' . $d['monat'] . ': <b>' . $this->zahlText($d['punkteMonat']) . ' Punkte</b> von ' . $d['sammlerMonat'] . ' Mitgliedern</li>'
            . ($d['rangliste'] && $d['platz'] > 0 ? '<li>Platz in der Monatswertung: <b>' . $d['platz'] . '</b> von ' . $d['vereine'] . ' Vereinen</li>' : '')
            . '<li>Aktive Mitglieder: <b>' . $d['aktive'] . '</b>' . ($d['neu'] > 0 ? ' (' . $d['neu'] . ' neu im ' . $d['monat'] . ')' : '') . '</li>'
            . '<li>Stand der Vereinskasse: <b>' . $this->zahlText($d['kasse']) . ' Punkte</b> (= ' . $this->euroText($d['kasse']) . ')</li>';
        if ($d['ziel']) {
            $zeilen .= '<li>Sammelziel „' . htmlspecialchars((string)$d['ziel']['titel'], ENT_QUOTES, 'UTF-8') . '“: '
                . ($d['fehlt'] > 0 ? 'es fehlen noch <b>' . $this->zahlText($d['fehlt']) . ' Punkte</b>' : '<b>erreicht</b>') . '</li>';
        }
        if ($d['meilenstein']) {
            $zeilen .= '<li>Nächster Meilenstein: noch <b>' . $d['meilenstein']['fehlen'] . ' aktive Mitglieder</b> bis zu ' . $this->zahlText((int)$d['meilenstein']['bonus'])
                . ' Bonuspunkten für die Vereinskasse</li>';
        }
        $wa = 'Unser Stand beim Sport39 Punktspiel im ' . $d['monat'] . ': ' . $this->zahlText($d['kasse']) . ' Punkte in der Vereinskasse'
            . ($d['rangliste'] && $d['platz'] > 0 ? ', Platz ' . $d['platz'] . ' in der Monatswertung' : '') . '. '
            . ($d['ziel'] && $d['fehlt'] > 0 ? 'Bis zu unserem Ziel „' . (string)$d['ziel']['titel'] . '“ fehlen noch ' . $this->zahlText($d['fehlt']) . ' Punkte. ' : '')
            . 'Wer noch nicht dabei ist: kostenlos anmelden auf sport39.de/punktspiel, ' . $d['name'] . ' auswählen, und bei jedem Einkauf sammelt ihr für uns mit.';
        return $this->mailSenden($k['email'], 'Punktspiel-Monatsbericht ' . $d['monat'] . ': ' . $d['name'],
            $this->mailRahmen($k['vorname'], '<p>hier ist der Punktspiel-Bericht für <b>' . $name . '</b> für den ' . $d['monat'] . ':</p><ul>' . $zeilen . '</ul>'
                . '<p><b>Text für eure Vereinsgruppe (einfach kopieren):</b></p><p style="background:#f3f4f6;padding:12px;border-radius:6px">'
                . htmlspecialchars($wa, ENT_QUOTES, 'UTF-8') . '</p>'
                . '<p>Die Vereinskasse siehst du jederzeit in deinem Kundenkonto auf sport39.de. Du bekommst diesen Bericht als Ansprechpartner deines Vereins; wenn du ihn nicht mehr möchtest, antworte kurz auf diese Mail.</p>'));
    }

    /** Alle Duelle aus dem Controllcenter. */
    public function duellListe(): array
    {
        return (array)($this->vw()['duelle'] ?? []);
    }

    /** Stand eines Duells: Punkte beider Vereine im Zeitraum (Vereinsanteil und uebertragene Punkte, ohne Boni). */
    public function duellStand(array $d): array
    {
        $von = strtotime((string)($d['von'] ?? '') . ' 00:00:00');
        $bis = strtotime((string)($d['bis'] ?? '') . ' 23:59:59');
        $out = [];
        foreach (['a', 'b'] as $seite) {
            $vid = (int)($d[$seite] ?? 0);
            $sum = 0;
            $sammler = [];
            foreach ($this->vereinsbuchungen($vid) as $b) {
                $t = strtotime((string)$b->createdAt);
                if ($b->status !== 'frei' || !$t || $t < $von || $t > $bis || !in_array($b->art, ['verein', 'ueberlassen'], true)) {
                    continue;
                }
                $sum += (int)$b->punkte;
                if ($b->punkte > 0 && (int)$b->contactId > 0) {
                    $sammler[(int)$b->contactId] = true;
                }
            }
            $mitglieder = max(1, $this->aktive($vid), count($sammler));
            $out[$seite] = ['id' => $vid, 'name' => (string)($d[$seite . 'Name'] ?? ''), 'punkte' => $sum, 'sammler' => count($sammler), 'mitglieder' => $mitglieder,
                'wert' => (string)($d['wertung'] ?? 'gesamt') === 'mitglied' ? round($sum / $mitglieder, 1) : $sum];
        }
        return $out;
    }

    /** Duell eines Vereins fuer die Teamshop-Seite: laufend, in den naechsten 7 Tagen oder bis 14 Tage nach dem Ende. */
    public function duellFuer(int $vereinId): array
    {
        $heute = date('Y-m-d');
        $fertig = $this->lesen(self::DUELL_STAND);
        foreach ($this->duellListe() as $d) {
            if (empty($d['aktiv']) || ((int)($d['a'] ?? 0) !== $vereinId && (int)($d['b'] ?? 0) !== $vereinId)) {
                continue;
            }
            if ($heute < date('Y-m-d', strtotime((string)$d['von'] . ' -7 days')) || $heute > date('Y-m-d', strtotime((string)$d['bis'] . ' +14 days'))) {
                continue;
            }
            $f = (array)($fertig[(string)$d['id']] ?? []);
            $st = $f ? ['a' => (array)$f['a'], 'b' => (array)$f['b']] : $this->duellStand($d);
            $ich = (int)$d['a'] === $vereinId ? 'a' : 'b';
            $er = $ich === 'a' ? 'b' : 'a';
            return ['titel' => (string)($d['titel'] ?? ''), 'von' => (string)$d['von'], 'bis' => (string)$d['bis'], 'wertung' => (string)($d['wertung'] ?? 'gesamt'),
                'bonus' => (int)($d['bonus'] ?? 0), 'laeuft' => $heute >= (string)$d['von'] && $heute <= (string)$d['bis'], 'vorbei' => $heute > (string)$d['bis'],
                'ich' => $st[$ich], 'gegner' => $st[$er], 'sieger' => $f ? (int)($f['sieger'] ?? 0) : -1];
        }
        return [];
    }

    /** Taeglich: beendete Duelle (3 Tage Nachlauf fuer Rueckgaben) auswerten und den Bonus in die Vereinskasse des Siegers buchen. */
    public function duellAbschluss(): int
    {
        $fertig = $this->lesen(self::DUELL_STAND);
        $grenze = date('Y-m-d', strtotime('-3 days'));
        $n = 0;
        foreach ($this->duellListe() as $d) {
            $id = (string)($d['id'] ?? '');
            if ($id === '' || empty($d['aktiv']) || isset($fertig[$id]) || (string)($d['bis'] ?? '') === '' || (string)$d['bis'] >= $grenze) {
                continue;
            }
            $st = $this->duellStand($d);
            $bonus = max(0, (int)($d['bonus'] ?? 0));
            $sieger = $st['a']['wert'] > $st['b']['wert'] ? [(int)$d['a']] : ($st['b']['wert'] > $st['a']['wert'] ? [(int)$d['b']] : [(int)$d['a'], (int)$d['b']]);
            if ($st['a']['punkte'] <= 0 && $st['b']['punkte'] <= 0) {
                $sieger = [];
            }
            $teil = $sieger ? (int)floor($bonus / count($sieger)) : 0;
            foreach ($sieger as $vid) {
                if ($teil > 0) {
                    $this->book(['konto' => 'verein', 'contactId' => 0, 'vereinId' => $vid, 'art' => 'bonus', 'punkte' => $teil, 'status' => 'frei',
                        'ref' => 'duell:' . $id, 'text' => 'Vereins-Duell gewonnen: ' . (string)($d['titel'] ?? '')]);
                }
                $this->vereinCacheLeeren($vid);
            }
            $fertig[$id] = ['am' => $this->now(), 'a' => $st['a'], 'b' => $st['b'], 'sieger' => count($sieger) === 1 ? $sieger[0] : 0, 'bonus' => $teil];
            $this->vereinCacheLeeren((int)$d['a']);
            $this->vereinCacheLeeren((int)$d['b']);
            $n++;
        }
        if ($n > 0) {
            $this->schreiben(self::DUELL_STAND, $fertig);
            $this->schreiben('punktspiel/rangliste.json', []);
        }
        return $n;
    }

    /** Duelle mit aktuellem Stand fuers Controllcenter. */
    public function duellUebersicht(): array
    {
        $fertig = $this->lesen(self::DUELL_STAND);
        $out = [];
        foreach ($this->duellListe() as $d) {
            $f = (array)($fertig[(string)($d['id'] ?? '')] ?? []);
            $d['stand'] = $f ? ['a' => $f['a'], 'b' => $f['b']] : $this->duellStand($d);
            $d['fertig'] = $f ? ['am' => (string)$f['am'], 'sieger' => (int)$f['sieger'], 'bonus' => (int)$f['bonus']] : null;
            $out[] = $d;
        }
        return $out;
    }

    const MAIL_SCHLANGE = 'punktspiel/mail-warteschlange.json';
    const MAIL_STAND = 'punktspiel/mail-stand.json';

    /** Coupon-Mail: aus | newsletter (nur mit bestaetigtem Newsletter). Werbung, deshalb gibt es hier kein "alle". */
    private function couponMail(): string
    {
        return (string)$this->cfg('pkCouponMail', 'newsletter') === 'newsletter' ? 'newsletter' : 'aus';
    }

    /** Mail "Sammelziel erreicht": aus | newsletter | alle (alle = jeder, der mitgesammelt hat). */
    private function zielMail(): string
    {
        $m = (string)$this->cfg('pkZielMail', 'newsletter');
        return in_array($m, ['newsletter', 'alle'], true) ? $m : 'aus';
    }

    /** Stand der Coupon- und Sammelziel-Mails fuers Controllcenter. */
    public function mailStand(): array
    {
        return $this->lesen(self::MAIL_STAND);
    }

    /** Kontakt-IDs aller Kunden mit Punktekonto. */
    private function alleKonten(): array
    {
        $ids = [];
        try {
            foreach ((array)$this->db->query(PunkteBuchung::class)->where('konto', '=', 'kunde')->get() as $b) {
                if ($b instanceof PunkteBuchung && (int)$b->contactId > 0) {
                    $ids[(int)$b->contactId] = true;
                }
            }
        } catch (\Throwable $e) {
            $this->err('mail.konten', $e);
        }
        return array_keys($ids);
    }

    /** Vereins-IDs, auf die ein Coupon begrenzt ist ("verein:476,512"), sonst []. */
    private function couponVereine(array $c): array
    {
        $out = [];
        if (preg_match('/^verein\s*:\s*(.+)$/i', trim((string)($c['gilt'] ?? '')), $m)) {
            foreach (explode(',', $m[1]) as $v) {
                if ((int)trim($v) > 0) {
                    $out[] = (int)trim($v);
                }
            }
        }
        return $out;
    }

    /**
     * In jedem Lauf: neue Mails in die Warteschlange legen.
     * - Coupon mit Haken "Mail dazu senden", sobald er laeuft (einmal je Coupon)
     * - Sammelziel eines Vereins erreicht (einmal je Ziel) an alle, die in die Vereinskasse gesammelt haben
     */
    public function mailsPlanen(): array
    {
        $stand = $this->lesen(self::MAIL_STAND);
        $stand['coupon'] = (array)($stand['coupon'] ?? []);
        $stand['ziel'] = (array)($stand['ziel'] ?? []);
        $neu = [];
        $info = ['coupons' => 0, 'ziele' => 0];
        $tag = date('Y-m-d');
        $konten = null;
        foreach ($this->couponListe() as $c) {
            $id = (string)($c['id'] ?? '');
            if ($id === '' || empty($c['mail']) || isset($stand['coupon'][$id]) || !$this->couponLaeuft($c, $tag)) {
                continue;
            }
            $n = 0;
            if ($this->couponMail() !== 'aus') {
                $konten = $konten === null ? $this->alleKonten() : $konten;
                foreach ($konten as $cid) {
                    $neu[] = ['t' => 'c', 'id' => $id, 'cid' => (int)$cid];
                    $n++;
                }
            }
            $stand['coupon'][$id] = ['am' => $this->now(), 'geplant' => $n, 'gesendet' => 0, 'modus' => $this->couponMail()];
            $info['coupons']++;
        }
        $vereine = [];
        foreach ((array)($this->vw()['ziele'] ?? []) as $z) {
            $vereine[(int)($z['vereinId'] ?? 0)] = true;
        }
        foreach (explode('|', (string)$this->cfg('pkVereinZiele', '')) as $z) {
            $vereine[(int)trim(explode(';', $z)[0])] = true;
        }
        foreach (array_keys($vereine) as $vid) {
            $vid = (int)$vid;
            if ($vid <= 0) {
                continue;
            }
            $list = $this->vereinsbuchungen($vid);
            $zs = $this->zieleStand($vid, $list);
            $kand = [];
            if ($zs) {
                foreach ($zs['ziele'] as $i => $z) {
                    $kand[] = ['z' => $z, 'stand' => (int)$z['stand'], 'marke' => '[ziel:' . $z['id'] . ']', 'haupt' => $i === 0, 'grenze' => (int)$zs['grenze']];
                }
            } else {
                $z = $this->ziel($vid);
                if ($z) {
                    $kand[] = ['z' => $z, 'stand' => (int)$this->vereinStand($vid, $list)['punkte'], 'marke' => '', 'haupt' => false, 'grenze' => 0];
                }
            }
            foreach ($kand as $k) {
                $z = $k['z'];
                $zid = (string)($z['id'] ?? '');
                if ($zid === '' || isset($stand['ziel'][$zid]) || $k['stand'] < (int)$z['punkte']) {
                    continue;
                }
                $n = 0;
                if ($this->zielMail() !== 'aus') {
                    $sammler = [];
                    foreach ($list as $b) {
                        if ($b->status === 'frei' && $b->punkte > 0 && (int)$b->contactId > 0
                            && ($k['marke'] === '' || strpos((string)$b->text, $k['marke']) !== false
                                || ($k['haupt'] && strpos((string)$b->text, '[ziel:') === false && (int)strtotime((string)$b->createdAt) < $k['grenze']))) {
                            $sammler[(int)$b->contactId] = true;
                        }
                    }
                    foreach (array_keys($sammler) as $cid) {
                        $neu[] = ['t' => 'z', 'id' => $zid, 'cid' => (int)$cid, 'vid' => $vid, 'titel' => (string)$z['titel'], 'punkte' => (int)$z['punkte']];
                        $n++;
                    }
                }
                $stand['ziel'][$zid] = ['am' => $this->now(), 'vereinId' => $vid, 'titel' => (string)$z['titel'], 'geplant' => $n, 'gesendet' => 0,
                    'modus' => $this->zielMail()];
                $this->vereinCacheLeeren($vid);
                $info['ziele']++;
            }
        }
        if ($info['coupons'] || $info['ziele']) {
            $this->schreiben(self::MAIL_STAND, $stand);
            if ($neu) {
                $this->schreiben(self::MAIL_SCHLANGE, array_merge(array_values($this->lesen(self::MAIL_SCHLANGE)), $neu));
            }
        }
        return $info;
    }

    /**
     * Coupon- und Sammelziel-Mails aus der Warteschlange verschicken: je Lauf hoechstens $max Mails
     * und hoechstens 80 gepruefte Eintraege (ein Aufruf darf nicht zu lange dauern).
     */
    public function mailSchlange(int $max = 20): int
    {
        $schlange = array_values($this->lesen(self::MAIL_SCHLANGE));
        // Zaehler fuer die Fehlersuche (ohne Personendaten), erscheinen im Ergebnis des Laufs
        $this->mailDiag = ['schlange' => count($schlange), 'keinTeilnehmer' => 0, 'aus' => 0, 'couponWeg' => 0, 'verein' => 0,
            'keineAdresse' => 0, 'keinNewsletter' => 0, 'sendefehler' => 0];
        if (!$schlange) {
            return 0;
        }
        $stand = $this->lesen(self::MAIL_STAND);
        $coupons = [];
        foreach ($this->couponListe() as $c) {
            $coupons[(string)($c['id'] ?? '')] = $c;
        }
        $tag = date('Y-m-d');
        $n = 0;
        $geprueft = 0;
        while ($schlange && $n < $max && $geprueft < 80) {
            $x = (array)array_shift($schlange);
            $geprueft++;
            $cid = (int)($x['cid'] ?? 0);
            $id = (string)($x['id'] ?? '');
            $typ = (string)($x['t'] ?? '');
            if ($typ === 'b') {
                // Monatsbericht an den Ansprechpartner (kein Teilnehmerkonto noetig)
                if ($this->berichtSenden((int)($x['vid'] ?? 0), $cid, (string)($x['monat'] ?? ''))) {
                    $n++;
                }
                continue;
            }
            $tn = $this->teilnehmer($cid);
            if (!$tn) {
                $this->mailDiag['keinTeilnehmer']++;
                continue;
            }
            $modus = $typ === 'c' ? $this->couponMail() : ($typ === 'e' ? $this->ersterKaufMail() : $this->zielMail());
            if ($modus === 'aus') {
                $this->mailDiag['aus']++;
                continue;
            }
            if ($typ === 'c') {
                $c = $coupons[$id] ?? null;
                if (!$c || !$this->couponLaeuft($c, $tag)) {
                    $this->mailDiag['couponWeg']++;
                    continue;
                }
                $nur = $this->couponVereine($c);
                if ($nur && !in_array((int)($tn['vereinId'] ?? 0), $nur, true)) {
                    $this->mailDiag['verein']++;
                    continue;
                }
            } elseif ($typ === 'e') {
                if ($this->hatKauf($cid)) {
                    continue;
                }
            } elseif ($typ !== 'z' || (int)($tn['vereinId'] ?? 0) !== (int)($x['vid'] ?? 0)) {
                $this->mailDiag['verein']++;
                continue;
            }
            $k = $this->punktspiel->kontaktMail($cid);
            if ($k['email'] === '') {
                $this->mailDiag['keineAdresse']++;
                continue;
            }
            if ($modus === 'newsletter' && !$this->newsletterBestaetigt($k['email'])) {
                $this->mailDiag['keinNewsletter']++;
                continue;
            }
            $konto = '<p><a href="https://www.sport39.de/my-account/#punktspiel">Zum Punktspiel-Konto</a></p>';
            if ($typ === 'c') {
                $titel = (string)($c['titel'] ?? '');
                $text = trim((string)($c['text'] ?? ''));
                $bis = (string)($c['bis'] ?? '');
                $ok = $this->mailSenden($k['email'], 'Neuer Coupon für dich: ' . $titel,
                    $this->mailRahmen($k['vorname'], '<p>in deinem Punktspiel-Konto liegt ein neuer Coupon für dich:</p><p><b>'
                        . htmlspecialchars($titel, ENT_QUOTES, 'UTF-8') . '</b>' . ($text !== '' ? '<br>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') : '')
                        . '</p><p>Aktiviere ihn vor deinem Einkauf in deinem Konto' . ($bis !== '' ? ' – er gilt bis zum <b>' . date('d.m.Y', strtotime($bis)) . '</b>' : '')
                        . '.</p>' . $konto . '<p style="color:#5b5f66;font-size:12px">Du bekommst diese Mail, weil du den Sport39-Newsletter abonniert hast. '
                        . 'Mit der Abmeldung vom Newsletter endet auch diese Benachrichtigung.</p>'));
                $bereich = 'coupon';
            } elseif ($typ === 'e') {
                $p = $this->freieSumme($cid);
                $verein = (int)($tn['vereinId'] ?? 0) > 0 ? (string)($tn['vereinName'] ?? '') : '';
                $ok = $this->mailSenden($k['email'], $p > 0 ? 'Deine ' . $p . ' Punkte warten auf dich' : 'Dein Punktspiel-Konto wartet auf dich',
                    $this->mailRahmen($k['vorname'], '<p>du bist seit ein paar Wochen beim Punktspiel dabei, hast aber noch nichts eingekauft.'
                        . ($p > 0 ? ' Auf deinem Konto liegen schon <b>' . $p . ' Punkte</b>.' : '') . '</p><p>Mit jedem Einkauf – online oder im Laden mit deiner Punktspiel-Karte – sammelst du <b>'
                        . $this->rate() . ' Punkte je Euro</b>' . ($verein !== '' && $this->vereinPct() > 0 ? ', und die Vereinskasse von <b>'
                        . htmlspecialchars($verein, ENT_QUOTES, 'UTF-8') . '</b> bekommt bei jedem deiner Einkäufe einen Anteil dazu' : '') . '.</p>' . $konto
                        . '<p style="color:#5b5f66;font-size:12px">Du bekommst diese Mail, weil du den Sport39-Newsletter abonniert hast. '
                        . 'Mit der Abmeldung vom Newsletter endet auch diese Benachrichtigung.</p>'));
                $bereich = 'erinnerung';
            } else {
                $name = (string)($tn['vereinName'] ?? 'dein Verein');
                $p = (int)($x['punkte'] ?? 0);
                $ok = $this->mailSenden($k['email'], 'Geschafft: ' . $name . ' hat das Sammelziel erreicht',
                    $this->mailRahmen($k['vorname'], '<p>ihr habt es geschafft: Die Vereinskasse von <b>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
                        . '</b> hat das Sammelziel <b>„' . htmlspecialchars((string)($x['titel'] ?? ''), ENT_QUOTES, 'UTF-8') . '“</b> erreicht'
                        . ($p > 0 ? ' – ' . number_format($p, 0, ',', '.') . ' Punkte (= ' . number_format($p / 100, 2, ',', '.') . ' €)' : '')
                        . '.</p><p>Danke, dass du mitgesammelt hast! Dein Verein kann die Punkte jetzt bei Sport39 einlösen.</p>' . $konto));
                $bereich = 'ziel';
            }
            if (!$ok) {
                $this->mailDiag['sendefehler']++;
            }
            if ($ok) {
                $n++;
                if (isset($stand[$bereich][$id])) {
                    $stand[$bereich][$id]['gesendet'] = (int)($stand[$bereich][$id]['gesendet'] ?? 0) + 1;
                }
            }
        }
        foreach (['coupon', 'ziel'] as $bereich) {
            foreach ((array)($stand[$bereich] ?? []) as $id => $e) {
                $stand[$bereich][$id]['offen'] = 0;
            }
        }
        foreach ($schlange as $x) {
            $bereich = (string)($x['t'] ?? '') === 'c' ? 'coupon' : 'ziel';
            $id = (string)($x['id'] ?? '');
            if (isset($stand[$bereich][$id])) {
                $stand[$bereich][$id]['offen']++;
            }
        }
        $this->schreiben(self::MAIL_SCHLANGE, $schlange);
        $this->schreiben(self::MAIL_STAND, $stand);
        return $n;
    }

    const VERFALL_KEY = 'punktspiel/verfall-erinnert.json';
    const VERFALL_SCHLANGE = 'punktspiel/verfall-warteschlange.json';

    /**
     * Verfall-Erinnerungen aus der Warteschlange verschicken: je Lauf hoechstens $max Mails
     * (ein Aufruf darf nicht zu lange dauern). Bei einem Lauf alle 15 Minuten sind das rund 1.900 am Tag.
     */
    public function verfallMails(int $max = 20): int
    {
        $schlange = $this->lesen(self::VERFALL_SCHLANGE);
        if (!$schlange) {
            return 0;
        }
        $erinnert = $this->lesen(self::VERFALL_KEY);
        $m = $this->verfallMonate();
        $n = 0;
        foreach ($schlange as $cid => $x) {
            if ($n >= $max) {
                break;
            }
            unset($schlange[$cid]);
            $tag = (string)($x['tag'] ?? '');
            if ($tag === '' || (string)($erinnert[(string)$cid] ?? '') === $tag || !$this->teilnehmer((int)$cid)) {
                continue;
            }
            $p = $this->freieSumme((int)$cid);
            if ($p <= 0) {
                continue;
            }
            $grenze = strtotime($tag);
            $k = $this->punktspiel->kontaktMail((int)$cid);
            $ok = $this->mailSenden($k['email'], 'Deine ' . $p . ' Punkte verfallen am ' . date('d.m.Y', $grenze),
                $this->mailRahmen($k['vorname'], '<p>auf deinem Punktspiel-Konto liegen <b>' . $p . ' Punkte</b> (= '
                    . number_format($p / 100, 2, ',', '.') . ' €).</p><p>Ohne neuen Einkauf verfallen die Punkte am <b>' . date('d.m.Y', $grenze)
                    . '</b>. Jeder Einkauf mit deinem Punktspiel-Konto, online oder im Laden, verlängert die Frist für alle Punkte um weitere '
                    . $m . ' Monate.</p><p><a href="https://www.sport39.de/my-account/#punktspiel">Zum Punktspiel-Konto</a></p>'));
            // ohne Mailadresse als erledigt merken; schlaegt der Versand fehl, kommt der Eintrag am naechsten Tag wieder in die Schlange
            if ($ok || $k['email'] === '') {
                $erinnert[(string)$cid] = $tag;
            }
            if ($ok) {
                $n++;
            }
        }
        $this->schreiben(self::VERFALL_KEY, $erinnert);
        $this->schreiben(self::VERFALL_SCHLANGE, $schlange);
        return $n;
    }

    /**
     * Taeglich: Punkte verfallen lassen, deren Frist (pkVerfallMonate nach dem letzten Einkauf) abgelaufen ist,
     * und 3 Monate vorher einmal per E-Mail erinnern (Teilnahmebedingungen § 6). Die Mails gehen ueber die Warteschlange raus (verfallMails).
     */
    public function verfallLauf(): array
    {
        $m = $this->verfallMonate();
        $out = ['verfallen' => 0, 'erinnert' => 0];
        if ($m <= 0) {
            return $out;
        }
        try {
            $alle = (array)$this->db->query(PunkteBuchung::class)->where('konto', '=', 'kunde')->get();
        } catch (\Throwable $e) {
            $this->err('verfall.lauf', $e);
            return $out;
        }
        $letzter = [];
        $start = [];
        $stand = [];
        $erstattet = [];
        foreach ($alle as $b) {
            if ($b instanceof PunkteBuchung && $b->art === 'erstattung' && strpos((string)$b->ref, 'erstattung:') === 0) {
                $k = (int)$b->contactId . ':' . (int)$b->orderId;
                $erstattet[$k] = ($erstattet[$k] ?? 0.0) + (float)$b->betrag;
            }
        }
        foreach ($alle as $b) {
            if (!($b instanceof PunkteBuchung)) {
                continue;
            }
            $cid = (int)$b->contactId;
            $t = (int)strtotime((string)$b->createdAt);
            // ein vollstaendig zurueckgegebener Kauf verlaengert die Verfallsfrist nicht
            if ($b->art === 'kauf' && $b->status !== 'storniert'
                && ((float)$b->betrag <= 0 || round((float)$b->betrag - ($erstattet[$cid . ':' . (int)$b->orderId] ?? 0.0), 2) > 0)) {
                $letzter[$cid] = max($letzter[$cid] ?? 0, $t);
            }
            if ($t > 0 && (!isset($start[$cid]) || $t < $start[$cid])) {
                $start[$cid] = $t;
            }
            if ($b->status === 'frei') {
                $stand[$cid] = ($stand[$cid] ?? 0) + (int)$b->punkte;
            }
        }
        $erinnert = $this->lesen(self::VERFALL_KEY);
        $schlange = [];
        $jetzt = time();
        foreach ($stand as $cid => $p) {
            if ($p <= 0) {
                continue;
            }
            $last = $letzter[$cid] ?? ($start[$cid] ?? 0);
            if ($last <= 0) {
                continue;
            }
            $grenze = strtotime('+' . $m . ' months', $last);
            if ($jetzt >= $grenze) {
                if (!$this->teilnehmer((int)$cid)) {
                    continue;
                }
                $vorher = $this->freieSumme((int)$cid);
                $this->verfall((int)$cid, $this->buchungen((int)$cid));
                if ($this->freieSumme((int)$cid) < $vorher) {
                    $out['verfallen']++;
                }
                continue;
            }
            $tag = date('Y-m-d', $grenze);
            if ($jetzt < strtotime('-3 months', $grenze) || (string)($erinnert[(string)$cid] ?? '') === $tag) {
                continue;
            }
            // in die Warteschlange; verschickt wird in jedem Lauf (alle 15 Minuten) ein Schwung
            $schlange[(string)$cid] = ['tag' => $tag, 'punkte' => (int)$p];
        }
        $this->schreiben(self::VERFALL_SCHLANGE, $schlange);
        $out['erinnerungOffen'] = count($schlange);
        return $out;
    }

    /**
     * Auftraege und Gutschriften, die seit $von angelegt wurden, nachbuchen (mit 15 Minuten Ueberlappung,
     * hoechstens 2 Tage zurueck). Gebucht wird nur, was onOrderCreated ohnehin buchen wuerde.
     */
    private function neueAuftraegeNachbuchen(string $von): int
    {
        $start = $von !== '' ? strtotime($von) - 900 : time() - 7200;
        if ($start < time() - 2 * 86400) {
            $start = time() - 2 * 86400;
        }
        $ids = [];
        $this->auth->processUnguarded(function () use ($start, &$ids) {
            try {
                $this->orders->setFilters(['createdAtFrom' => date('c', $start)]);
                $seite = 1;
                while ($seite <= 5) {
                    $res = $this->orders->searchOrders($seite, 100, []);
                    $data = $this->arr($res->getResult());
                    $liste = $data['entries'] ?? $data;
                    foreach ($liste as $o) {
                        $o = $this->arr($o);
                        $typ = (int)($o['typeId'] ?? 0);
                        if (isset($o['id']) && in_array($typ, [1, 4], true)) {
                            $ids[(int)$o['id']] = $typ;
                        }
                    }
                    if (count($liste) < 100) {
                        break;
                    }
                    $seite++;
                }
            } catch (\Throwable $e) {
                $this->err('nachbuchen.suche', $e);
            }
        });
        $n = 0;
        foreach (array_keys($ids) as $id) {
            try {
                $r = $this->onOrderCreated((int)$id);
                if (!empty($r['ok'])) {
                    $n++;
                }
            } catch (\Throwable $e) {
                $this->err('nachbuchen.' . $id, $e);
            }
        }
        return $n;
    }

    /**
     * Sicherheitsnetz: Auftraege/Gutschriften der letzten 14 Tage, die das Ereignis verpasst hat
     * (z. B. waehrend einer Bereitstellung), nachtraeglich buchen. Doppelbuchungen verhindert die Referenz.
     */
    public function nachholen(int $contactId): int
    {
        $ids = [];
        $grenze = time() - 14 * 86400;
        $this->auth->processUnguarded(function () use ($contactId, $grenze, &$ids) {
            try {
                $this->orders->setFilters(['contactId' => $contactId]);
                $res = $this->orders->searchOrders(1, 30, []);
                $data = $this->arr($res->getResult());
                foreach (($data['entries'] ?? $data) as $o) {
                    $o = $this->arr($o);
                    $typ = (int)($o['typeId'] ?? 0);
                    if (!isset($o['id']) || !in_array($typ, [1, 4], true) || strtotime((string)($o['createdAt'] ?? '')) < $grenze) {
                        continue;
                    }
                    $ids[(int)$o['id']] = $typ;
                }
            } catch (\Throwable $e) {
                $this->err('nachholen', $e);
            }
        });
        $n = 0;
        $tn = $this->punktspiel->anmeldung($contactId);
        foreach ($ids as $id => $typ) {
            if ($this->findRef($contactId, ($typ === 4 ? 'erstattung:' : 'kauf:') . $id) !== null) {
                continue;
            }
            $r = $this->onOrderCreated($id);
            if (!empty($r['ok'])) {
                $n++;
            }
        }
        return $n;
    }

    /* ---------------- Diagnose ---------------- */

    /** Nur Testkontakte: Auftraege des Kontakts mit Herkunft/Typ/Status, damit die Einstellungen stimmen. */
    public function auftraege(int $contactId): array
    {
        $out = [];
        $this->auth->processUnguarded(function () use ($contactId, &$out) {
            try {
                $this->orders->setFilters(['contactId' => $contactId]);
                $res = $this->orders->searchOrders(1, 30, ['amounts']);
                $data = $this->arr($res->getResult());
                foreach (($data['entries'] ?? $data) as $o) {
                    $o = $this->arr($o);
                    if (!isset($o['id'])) {
                        continue;
                    }
                    $out[] = ['id' => $o['id'], 'typ' => $o['typeId'] ?? null, 'herkunft' => $o['referrerId'] ?? null,
                        'mandant' => $o['plentyId'] ?? null, 'status' => $o['statusId'] ?? null, 'am' => $o['createdAt'] ?? null,
                        'summe' => $o['amounts'][0]['invoiceTotal'] ?? null];
                }
            } catch (\Throwable $e) {
                $out = ['fehler' => $e->getMessage()];
            }
        });
        return $out;
    }

    /** Nur Testkontakte im Testmodus: Korrekturbuchung (z. B. Punkte zum Testen des Einloesens). */
    public function korrektur(int $contactId, int $punkte, string $text): array
    {
        if ($punkte === 0 || $punkte > 5000 || $punkte < -5000) {
            return ['fehler' => 'Punkte 1 bis 5000'];
        }
        $this->book(['contactId' => $contactId, 'art' => 'korrektur', 'punkte' => $punkte, 'status' => 'frei',
            'ref' => 'korrektur:' . date('YmdHis'), 'text' => $text !== '' ? $text : 'Testkorrektur']);
        return ['ok' => true, 'stand' => $this->freieSumme($contactId)];
    }

    /** Nur Testkontakte: eigene Testbuchungen seit einem Datum entfernen (Korrektur, Uebertragen, Einloesen der Vereinskasse). */
    public function testAufraeumen(int $contactId, string $seit): array
    {
        if (strlen($seit) < 10) {
            return ['fehler' => 'seit fehlt (JJJJ-MM-TT)'];
        }
        $arten = ['korrektur', 'ueberlassen'];
        $weg = [];
        $liste = array_merge($this->buchungen($contactId, 'kunde'), $this->buchungen($contactId, 'verein'));
        foreach ($liste as $b) {
            $treffer = in_array($b->art, $arten, true) || ($b->konto === 'verein' && $b->art === 'einloesen');
            if (!$treffer || substr((string)$b->createdAt, 0, 10) < substr($seit, 0, 10)) {
                continue;
            }
            try {
                $this->db->delete($b);
                $this->bCache = [];
                $weg[] = $b->konto . ':' . $b->art . ':' . $b->punkte;
            } catch (\Throwable $e) {
                $this->err('db.testAufraeumen', $e);
            }
        }
        $this->schreiben('punktspiel/rangliste.json', []);
        return ['ok' => true, 'entfernt' => $weg, 'stand' => $this->freieSumme($contactId)];
    }

    /** Nur Testkontakte: Auftrag nachtraeglich buchen (z. B. zum Testen). */
    public function nachbuchen(int $contactId, int $orderId): array
    {
        $o = $this->loadOrder($orderId);
        if (!$o || $this->contactOf($o) !== $contactId) {
            return ['fehler' => 'Auftrag gehoert nicht zum Kontakt'];
        }
        return $this->onOrderCreated($orderId, true);
    }

    /* ---------------- Monatsauswertung fuer die Buchhaltung ---------------- */

    /** Euro-Betrag fuer Punkte (100 Punkte = 1 EUR), deutsch formatiert. */
    private function eur(int $punkte): string
    {
        return $this->zahl($punkte / 100, 2);
    }

    /** Zahl deutsch formatiert (Tausenderpunkt, Komma); eigene Funktion, da die PHP-Formatfunktion im Plugin-Build nicht erlaubt ist. */
    private function zahl(float $v, int $dez): string
    {
        $neg = $v < 0;
        $s = sprintf('%.' . $dez . 'f', abs($v));
        $teile = explode('.', $s);
        $ganz = $teile[0];
        $out = '';
        while (strlen($ganz) > 3) {
            $out = '.' . substr($ganz, -3) . $out;
            $ganz = substr($ganz, 0, -3);
        }
        $out = $ganz . $out;
        if ($dez > 0) {
            $out .= ',' . ($teile[1] ?? '');
        }
        return ($neg ? '-' : '') . $out;
    }

    /** Herkunft eines Auftrags: online (Shop, referrerId 1) oder laden (Kasse); zwischengespeichert. */
    private function kanal(int $orderId, array &$cache): string
    {
        $k = (string)$orderId;
        if (isset($cache[$k])) {
            return (string)$cache[$k];
        }
        $o = $orderId > 0 ? $this->loadOrder($orderId) : [];
        $r = (int)floor((float)($o['referrerId'] ?? 0));
        $v = !$o ? 'unbekannt' : ($r === 1 ? 'online' : 'laden');
        if ($o) {
            $cache[$k] = $v;
        }
        return $v;
    }

    /**
     * Monatsauswertung (keine personenbezogenen Daten, nur Summen).
     * $monat = "JJJJ-MM". Bewegungen = Buchungen mit Datum im Monat; Bestand = alle Buchungen bis Monatsende.
     * Massgeblich ist der heutige Status der Buchungen (spaetere Stornos sind schon beruecksichtigt).
     */
    public function auswertung(string $monat, array $vorgeladen = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $monat)) {
            $monat = date('Y-m', strtotime('first day of last month'));
        }
        $von = strtotime($monat . '-01 00:00:00');
        $bis = strtotime('+1 month', $von) - 1;
        $alle = [];
        if ($vorgeladen !== null) {
            $alle = $vorgeladen;
        } else {
            try {
                $alle = (array)$this->db->query(PunkteBuchung::class)->get();
            } catch (\Throwable $e) {
                $this->err('auswertung', $e);
            }
        }
        $cacheKey = 'punktspiel/herkunft.json';
        $cache = $this->lesen($cacheKey);
        $vorher = count($cache);
        $b = [
            'kaufOnline' => 0, 'kaufLaden' => 0, 'kaufUnbekannt' => 0, 'aktionImKauf' => 0, 'umsatzOnline' => 0.0, 'umsatzLaden' => 0.0,
            'willkommen' => 0, 'newsletter' => 0, 'stempel' => 0, 'werben' => 0, 'geburtstag' => 0, 'vereinlink' => 0, 'aktionSonst' => 0,
            'profil' => 0, 'abzeichen' => 0, 'veranstaltung' => 0,
            'korrektur' => 0, 'erstattung' => 0, 'verfall' => 0, 'eingeloestKunde' => 0, 'eingeloestKundeEuro' => 0,
            'vereinAnteil' => 0, 'vereinUeberlassen' => 0, 'eingeloestVerein' => 0, 'vereinBonus' => 0,
        ];
        $s = ['kundeFrei' => 0, 'kundeVorgemerkt' => 0, 'kundeCodesOffen' => 0, 'vereinAnteil' => 0, 'vereinUeberlassen' => 0, 'vereinEingeloest' => 0,
            'vereinBonus' => 0, 'teilnehmer' => 0, 'vereine' => 0];
        $kontakte = [];
        $vereine = [];
        foreach ($alle as $x) {
            if (!($x instanceof PunkteBuchung) || $x->status === 'storniert') {
                continue;
            }
            $t = strtotime((string)$x->createdAt);
            if (!$t || $t > $bis) {
                continue;
            }
            $im = $t >= $von;
            $p = (int)$x->punkte;
            $ref = (string)$x->ref;
            if ($x->konto === 'verein') {
                $vereine[(int)$x->vereinId] = true;
                if ($x->art === 'verein') {
                    $s['vereinAnteil'] += $p;
                    if ($im) { $b['vereinAnteil'] += $p; }
                } elseif ($x->art === 'ueberlassen') {
                    $s['vereinUeberlassen'] += $p;
                    if ($im) { $b['vereinUeberlassen'] += $p; }
                } elseif ($x->art === 'einloesen') {
                    $s['vereinEingeloest'] += $p;
                    if ($im) { $b['eingeloestVerein'] += $p; }
                } elseif ($x->art === 'bonus') {
                    // Meilenstein, Duell, Vereinsbonus beim Werben
                    $s['vereinBonus'] += $p;
                    if ($im) { $b['vereinBonus'] += $p; }
                }
                continue;
            }
            $kontakte[(int)$x->contactId] = true;
            // Bestand Kunde am Monatsende
            if ($x->art === 'kauf') {
                $frei = $x->status === 'frei' && ($x->freiAb === '' || strtotime((string)$x->freiAb) <= $bis);
                if ($frei) {
                    $s['kundeFrei'] += $p;
                } else {
                    $s['kundeVorgemerkt'] += $p;
                }
            } elseif ($x->art === 'einloesen' && $x->freiAb !== '' && (int)$x->orderId === 0) {
                $s['kundeCodesOffen'] += -$p;
                $s['kundeFrei'] += $p;
            } elseif ($x->status === 'frei') {
                $s['kundeFrei'] += $p;
            } else {
                $s['kundeVorgemerkt'] += $p;
            }
            if (!$im) {
                continue;
            }
            // Bewegungen im Monat
            if ($x->art === 'kauf') {
                $k = $this->kanal((int)$x->orderId, $cache);
                if ($k === 'online') {
                    $b['kaufOnline'] += $p;
                    $b['umsatzOnline'] += (float)$x->betrag;
                } elseif ($k === 'laden') {
                    $b['kaufLaden'] += $p;
                    $b['umsatzLaden'] += (float)$x->betrag;
                } else {
                    $b['kaufUnbekannt'] += $p;
                }
                if (preg_match('/\+(\d+) Aktionspunkte/', (string)$x->text, $m)) {
                    $b['aktionImKauf'] += (int)$m[1];
                }
            } elseif ($x->art === 'willkommen') {
                $b['willkommen'] += $p;
            } elseif ($x->art === 'newsletter') {
                $b['newsletter'] += $p;
            } elseif ($x->art === 'aktion') {
                if (strpos($ref, 'stempel') === 0) {
                    $b['stempel'] += $p;
                } elseif (strpos($ref, 'werben') === 0 || strpos($ref, 'geworben') === 0) {
                    $b['werben'] += $p;
                } elseif (strpos($ref, 'geburtstag') === 0) {
                    $b['geburtstag'] += $p;
                } elseif (strpos($ref, 'vereinlink') === 0) {
                    $b['vereinlink'] += $p;
                } elseif ($ref === 'profil') {
                    $b['profil'] += $p;
                } elseif (strpos($ref, 'abzeichen:') === 0) {
                    $b['abzeichen'] += $p;
                } elseif (strpos($ref, 'veranstaltung:') === 0) {
                    $b['veranstaltung'] += $p;
                } else {
                    $b['aktionSonst'] += $p;
                }
            } elseif ($x->art === 'korrektur') {
                $b['korrektur'] += $p;
            } elseif ($x->art === 'erstattung') {
                $b['erstattung'] += $p;
            } elseif ($x->art === 'verfall') {
                $b['verfall'] += $p;
            } elseif ($x->art === 'einloesen' && $x->freiAb === '') {
                $b['eingeloestKunde'] += $p;
                $b['eingeloestKundeEuro'] += (int)$x->betrag;
            } elseif ($x->art === 'ueberlassen') {
                // Kunde -> Verein: beim Verein gezaehlt
            }
        }
        if (count($cache) !== $vorher) {
            $this->schreiben($cacheKey, $cache);
        }
        $s['teilnehmer'] = count($kontakte);
        $s['vereine'] = count(array_filter(array_keys($vereine)));
        $ausgegeben = $b['kaufOnline'] + $b['kaufLaden'] + $b['kaufUnbekannt'] + $b['willkommen'] + $b['newsletter'] + $b['stempel']
            + $b['werben'] + $b['geburtstag'] + $b['vereinlink'] + $b['aktionSonst'] + $b['vereinAnteil'] + $b['vereinBonus']
            + $b['profil'] + $b['abzeichen'] + $b['veranstaltung'];
        $kasse = $s['vereinAnteil'] + $s['vereinUeberlassen'] + $s['vereinEingeloest'] + $s['vereinBonus'];
        $verpflichtung = max(0, $s['kundeFrei']) + max(0, $s['kundeCodesOffen']) + max(0, $kasse);
        return ['monat' => $monat, 'erstellt' => date('d.m.Y H:i'), 'bewegung' => $b, 'bestand' => $s, 'ausgegeben' => $ausgegeben,
            'kasse' => $kasse, 'verpflichtung' => $verpflichtung, 'moeglich' => max(0, $s['kundeVorgemerkt'])];
    }

    private function zeile(array &$z, string $bereich, string $posten, $punkte, string $hinweis = ''): void
    {
        $z[] = [$bereich, $posten, (int)$punkte, $hinweis];
    }

    private function csvFeld($v): string
    {
        return '"' . str_replace('"', '""', (string)$v) . '"';
    }

    /** Zeilen der Auswertung: [Bereich, Posten, Punkte, Euro, Hinweis] */
    private function auswertungZeilen(array $a): array
    {
        $b = $a['bewegung'];
        $s = $a['bestand'];
        $z = [];
        $this->zeile($z, 'Vergeben im Monat', 'Einkäufe online (sport39.de)', $b['kaufOnline'], 'Warenwert ' . $this->zahl((float)$b['umsatzOnline'], 2) . ' EUR');
        $this->zeile($z, 'Vergeben im Monat', 'Einkäufe im Laden (Kasse)', $b['kaufLaden'], 'Warenwert ' . $this->zahl((float)$b['umsatzLaden'], 2) . ' EUR');
        if ($b['kaufUnbekannt'] !== 0) {
            $this->zeile($z, 'Vergeben im Monat', 'Einkäufe, Herkunft unbekannt', $b['kaufUnbekannt']);
        }
        $this->zeile($z, 'Vergeben im Monat', 'davon Aktionspunkte in Einkäufen', $b['aktionImKauf'], 'in den Einkaufszeilen enthalten');
        $this->zeile($z, 'Vergeben im Monat', 'Willkommenspunkte (Anmeldung)', $b['willkommen']);
        $this->zeile($z, 'Vergeben im Monat', 'Newsletter-Anmeldung', $b['newsletter']);
        $this->zeile($z, 'Vergeben im Monat', 'Stempelkarte voll', $b['stempel']);
        $this->zeile($z, 'Vergeben im Monat', 'Freunde werben', $b['werben']);
        $this->zeile($z, 'Vergeben im Monat', 'Geburtstag', $b['geburtstag']);
        $this->zeile($z, 'Vergeben im Monat', 'Vereins-Einladungslink', $b['vereinlink']);
        $this->zeile($z, 'Vergeben im Monat', 'Profil vollständig', $b['profil'] ?? 0);
        $this->zeile($z, 'Vergeben im Monat', 'Abzeichen', $b['abzeichen'] ?? 0);
        $this->zeile($z, 'Vergeben im Monat', 'Veranstaltungen', $b['veranstaltung'] ?? 0);
        if ($b['aktionSonst'] !== 0) {
            $this->zeile($z, 'Vergeben im Monat', 'Sonstige Aktionen', $b['aktionSonst']);
        }
        $this->zeile($z, 'Vergeben im Monat', 'Vereinsanteil (Vereinskassen)', $b['vereinAnteil'], 'Anteil auf freigeschaltete Einkäufe');
        $this->zeile($z, 'Vergeben im Monat', 'Vereinsbonus (Meilensteine, Duell, Werben)', $b['vereinBonus']);
        $this->zeile($z, 'Vergeben im Monat', 'SUMME vergeben', $a['ausgegeben']);
        $this->zeile($z, 'Abzüge im Monat', 'Retouren / Gutschriften', $b['erstattung']);
        $this->zeile($z, 'Abzüge im Monat', 'Verfall', $b['verfall']);
        $this->zeile($z, 'Abzüge im Monat', 'Korrekturen', $b['korrektur']);
        $this->zeile($z, 'Eingelöst im Monat', 'Gutscheincodes Kunden (genutzt)', $b['eingeloestKunde'], 'Nennwert ' . $b['eingeloestKundeEuro'] . ' EUR');
        $this->zeile($z, 'Eingelöst im Monat', 'Vereinskassen (Vereinscodes)', $b['eingeloestVerein']);
        $this->zeile($z, 'Umbuchung im Monat', 'Von Mitgliedern an Vereine übertragen', $b['vereinUeberlassen'], 'Kunde minus, Verein plus');
        $this->zeile($z, 'Bestand am Monatsende', 'Kundenpunkte freigeschaltet (einlösbar)', $s['kundeFrei']);
        $this->zeile($z, 'Bestand am Monatsende', 'Kundenpunkte vorgemerkt (noch nicht frei, Rückgaberecht)', $s['kundeVorgemerkt'], 'werden nach 30 Tagen frei, wenn nichts zurückkommt');
        $this->zeile($z, 'Bestand am Monatsende', 'Offene Einlöse-Codes (erzeugt, noch nicht genutzt)', $s['kundeCodesOffen'], 'schon vom Punktestand abgezogen');
        $this->zeile($z, 'Bestand am Monatsende', 'Vereinskassen gesamt', $a['kasse'], 'Anteil ' . $s['vereinAnteil'] . ' + übertragen ' . $s['vereinUeberlassen'] . ' + eingelöst ' . $s['vereinEingeloest'] . ' + Bonus ' . $s['vereinBonus']);
        $this->zeile($z, 'Bestand am Monatsende', 'OFFENE VERPFLICHTUNG (freigeschaltet + offene Codes + Kassen)', $a['verpflichtung'], 'Grundlage Rückstellung');
        $this->zeile($z, 'Bestand am Monatsende', 'zusätzlich möglich (vorgemerkt)', $a['moeglich'], '');
        $this->zeile($z, 'Info', 'Teilnehmende mit Buchungen', $s['teilnehmer'], 'Anzahl, keine Punkte');
        $this->zeile($z, 'Info', 'Vereine mit Kasse', $s['vereine'], 'Anzahl, keine Punkte');
        return $z;
    }

    /** CSV (Semikolon, UTF-8 mit BOM) fuer Excel. */
    public function auswertungCsv(array $a): string
    {
        $out = "\xEF\xBB\xBF" . implode(';', [$this->csvFeld('Punktspiel Sport39 – Monatsauswertung ' . $a['monat']), $this->csvFeld('erstellt ' . $a['erstellt'] . ', 100 Punkte = 1 EUR')]) . "\r\n";
        $out .= '"Bereich";"Posten";"Punkte";"EUR";"Hinweis"' . "\r\n";
        foreach ($this->auswertungZeilen($a) as $r) {
            $info = $r[0] === 'Info';
            $out .= implode(';', [$this->csvFeld($r[0]), $this->csvFeld($r[1]), $r[2], $info ? '' : $this->eur($r[2]), $this->csvFeld($r[3])]) . "\r\n";
        }
        return $out;
    }

    /** HTML-Tabelle fuer die Mail. */
    private function auswertungHtml(array $a): string
    {
        $h = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#151515">'
            . '<p><b>Punktspiel – Monatsauswertung ' . date('m/Y', strtotime($a['monat'] . '-01')) . '</b><br>'
            . 'Erstellt am ' . $a['erstellt'] . '. 100 Punkte = 1 EUR. Nur Summen, keine Kundendaten. Die Tabelle liegt auch als CSV (Excel) im Anhang.</p>'
            . '<p style="font-size:16px">Offene Verpflichtung am Monatsende: <b>' . $this->eur($a['verpflichtung']) . ' EUR</b> '
            . '<span style="color:#555">(freigeschaltete Kundenpunkte, offene Einlöse-Codes und Vereinskassen; zusätzlich vorgemerkt: ' . $this->eur($a['moeglich']) . ' EUR)</span></p>'
            . '<table cellpadding="5" border="1" style="border-collapse:collapse;font-size:13px">'
            . '<tr style="background:#151515;color:#fff"><th align="left">Bereich</th><th align="left">Posten</th><th align="right">Punkte</th><th align="right">EUR</th><th align="left">Hinweis</th></tr>';
        $last = '';
        foreach ($this->auswertungZeilen($a) as $r) {
            $fett = strpos($r[1], 'SUMME') === 0 || strpos($r[1], 'OFFENE') === 0;
            $h .= '<tr' . ($fett ? ' style="font-weight:bold;background:#f4f4f4"' : '') . '><td>' . ($r[0] !== $last ? htmlspecialchars($r[0]) : '') . '</td><td>' . htmlspecialchars($r[1])
                . '</td><td align="right">' . $this->zahl((float)$r[2], 0) . '</td><td align="right">' . ($r[0] === 'Info' ? '' : $this->eur($r[2]))
                . '</td><td style="color:#555">' . htmlspecialchars($r[3]) . '</td></tr>';
            $last = $r[0];
        }
        return $h . '</table><p style="color:#555;font-size:12px">Hinweis: Grundlage ist der Status der Buchungen bei Erstellung (spätere Rückgaben sind dann schon abgezogen). '
            . 'Vereinskassen sind keine Spenden und werden nur als Gutschrift auf Vereinsbestellungen eingelöst.</p></div>';
    }

    /**
     * Monatsauswertung per Mail an pkAuswertungMail (Vormonat), ab Tag pkAuswertungTag, je Monat einmal,
     * erster Monat pkAuswertungAb. $monat/$an nur fuer Tests.
     */
    public function auswertungSenden(string $monat = '', string $an = '', bool $erzwingen = false): array
    {
        $an = $an !== '' ? $an : trim((string)$this->cfg('pkAuswertungMail', 'buchhaltung@sport39.de'));
        if ($an === '') {
            return ['skip' => 'keine Empfaenger-Adresse'];
        }
        $key = 'punktspiel/auswertung.json';
        $st = $this->lesen($key);
        $auto = $monat === '';
        if ($auto && empty($this->vw()['monatsmail'])) {
            return ['skip' => 'Monatsmail aus (Download im Controllcenter)'];
        }
        if ($auto) {
            $tag = max(1, min(28, (int)$this->cfg('pkAuswertungTag', 5)));
            if ((int)date('j') < $tag) {
                return ['skip' => 'vor Tag ' . $tag];
            }
            $monat = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
            $ab = trim((string)$this->cfg('pkAuswertungAb', '2027-01'));
            if ($ab !== '' && $monat < $ab) {
                return ['skip' => 'vor ' . $ab];
            }
            if (!$erzwingen && (string)($st['letzter'] ?? '') >= $monat) {
                return ['skip' => 'schon gesendet', 'monat' => $monat];
            }
        }
        $a = $this->auswertung($monat);
        $csv = $this->auswertungCsv($a);
        $datei = 'Punktspiel_Auswertung_' . $monat . '.csv';
        $att = [];
        try {
            $this->storage->uploadObject(self::PLUGIN, 'punktspiel/auswertung/' . $datei, $csv, false, ['content-type' => 'text/csv']);
            $obj = $this->storage->getObject(self::PLUGIN, 'punktspiel/auswertung/' . $datei, false);
            if ($obj) {
                if (!isset($obj->body) || (string)$obj->body === '') {
                    $obj->body = $csv;
                }
                $att[] = $obj;
            }
        } catch (\Throwable $e) {
            $this->err('auswertung.datei', $e);
        }
        $betreff = 'Punktspiel Monatsauswertung ' . date('m/Y', strtotime($monat . '-01')) . ': offene Verpflichtung ' . $this->eur($a['verpflichtung']) . ' EUR';
        /** @var \Plenty\Plugin\Mail\Contracts\MailerContract $mailer */
        $mailer = pluginApp(\Plenty\Plugin\Mail\Contracts\MailerContract::class);
        $html = $this->auswertungHtml($a);
        $mitAnhang = count($att) > 0;
        try {
            $mailer->sendHtml($html, $an, $betreff, [], [], null, $att);
        } catch (\Throwable $e) {
            $mitAnhang = false;
            $mailer->sendHtml($html . '<p style="color:#b00020">Die CSV-Datei konnte nicht angehängt werden.</p>', $an, $betreff);
        }
        if ($auto) {
            $st['letzter'] = $monat;
        }
        $st['gesendet'] = isset($st['gesendet']) && is_array($st['gesendet']) ? $st['gesendet'] : [];
        $st['gesendet'][] = ['monat' => $monat, 'an' => $an, 'am' => $this->now(), 'anhang' => $mitAnhang];
        $st['gesendet'] = array_slice($st['gesendet'], -24);
        $this->schreiben($key, $st);
        return ['ok' => true, 'monat' => $monat, 'an' => $an, 'anhang' => $mitAnhang, 'verpflichtung' => $a['verpflichtung']];
    }

    /* ---------------- Coupons ---------------- */

    const COUPON_ZAEHLER = 'punktspiel/coupon-zaehler.json';

    private function couponKey(int $contactId): string
    {
        return 'punktspiel/coupons/' . $contactId . '.json';
    }

    /** Alle angelegten Coupons aus dem Controllcenter. */
    public function couponListe(): array
    {
        return (array)($this->vw()['coupons'] ?? []);
    }

    /** Coupon laeuft am Tag (Y-m-d) und ist aktiv geschaltet. */
    private function couponLaeuft(array $c, string $tag): bool
    {
        if (empty($c['aktiv'])) {
            return false;
        }
        if ((string)($c['von'] ?? '') !== '' && $tag < (string)$c['von']) {
            return false;
        }
        if ((string)($c['bis'] ?? '') !== '' && $tag > (string)$c['bis']) {
            return false;
        }
        return true;
    }

    /** Zaehler je Coupon (aktiviert/eingeloest) fuer das Controllcenter. */
    public function couponZaehler(): array
    {
        return $this->lesen(self::COUPON_ZAEHLER);
    }

    private function couponZaehlen(string $id, string $feld, int $plus): void
    {
        $z = $this->lesen(self::COUPON_ZAEHLER);
        $z[$id] = (array)($z[$id] ?? []);
        $z[$id][$feld] = max(0, (int)($z[$id][$feld] ?? 0) + $plus);
        $this->schreiben(self::COUPON_ZAEHLER, $z);
    }

    /** Coupons fuers Kundenkonto: laufende Coupons mit Status aktiviert/eingeloest. */
    public function couponsFuer(int $contactId): array
    {
        $meine = $this->lesen($this->couponKey($contactId));
        $tag = date('Y-m-d');
        $out = [];
        foreach ($this->couponListe() as $c) {
            $id = (string)($c['id'] ?? '');
            $m = (array)($meine[$id] ?? []);
            if (!$this->couponLaeuft($c, $tag) && empty($m)) {
                continue;
            }
            if (!$this->couponLaeuft($c, $tag) && empty($m['eingeloest'])) {
                continue;
            }
            $out[] = ['id' => $id, 'art' => (string)($c['art'] ?? 'punkte'), 'wert' => (string)($c['wert'] ?? ''), 'titel' => (string)($c['titel'] ?? ''),
                'text' => (string)($c['text'] ?? ''), 'bild' => (string)($c['bild'] ?? ''), 'ab' => (float)($c['ab'] ?? 0), 'bis' => (string)($c['bis'] ?? ''),
                'code' => !empty($m['aktiviert']) ? (string)($c['code'] ?? '') : '',
                'aktiviert' => !empty($m['aktiviert']), 'eingeloest' => (string)($m['eingeloest'] ?? '')];
        }
        return $out;
    }

    /** Kunde aktiviert einen Coupon. */
    public function couponAktivieren(int $contactId, string $id): array
    {
        if (!$this->teilnehmer($contactId)) {
            return ['fehler' => 'Bitte melde dich zuerst beim Punktspiel an.'];
        }
        $c = null;
        foreach ($this->couponListe() as $x) {
            if ((string)($x['id'] ?? '') === $id) {
                $c = $x;
            }
        }
        if (!$c || !$this->couponLaeuft($c, date('Y-m-d'))) {
            return ['fehler' => 'Diesen Coupon gibt es nicht mehr.'];
        }
        $meine = $this->lesen($this->couponKey($contactId));
        if (empty($meine[$id]['aktiviert'])) {
            $meine[$id] = ['aktiviert' => $this->now(), 'eingeloest' => ''];
            $this->schreiben($this->couponKey($contactId), $meine);
            $this->couponZaehlen($id, 'aktiviert', 1);
        }
        return ['ok' => true, 'coupons' => $this->couponsFuer($contactId)];
    }

    /**
     * Mitarbeiter: Rabatt-Coupon im Laden als eingeloest markieren (oder zuruecksetzen).
     */
    public function couponLaden(int $contactId, string $id, bool $zurueck, string $mitarbeiter): array
    {
        $meine = $this->lesen($this->couponKey($contactId));
        if (empty($meine[$id]['aktiviert'])) {
            return ['fehler' => 'Der Kunde hat diesen Coupon nicht aktiviert.'];
        }
        $war = (string)($meine[$id]['eingeloest'] ?? '');
        if ($zurueck) {
            $meine[$id]['eingeloest'] = '';
            if ($war !== '') {
                $this->couponZaehlen($id, 'eingeloest', -1);
            }
        } else {
            if ($war !== '') {
                return ['fehler' => 'Der Coupon wurde schon eingelöst (' . $war . ').'];
            }
            $meine[$id]['eingeloest'] = 'Laden ' . date('d.m.Y') . ' (' . $mitarbeiter . ')';
            $this->couponZaehlen($id, 'eingeloest', 1);
        }
        $this->schreiben($this->couponKey($contactId), $meine);
        return ['ok' => true, 'coupons' => $this->couponsFuer($contactId)];
    }

    /**
     * Punkte-Coupons fuer einen Auftrag: aktivierte, noch nicht eingeloeste Punkte-Coupons,
     * die zum Bestellzeitpunkt laufen und deren Mindestwert die passenden Posten erreichen.
     * Markiert sie als eingeloest. Rueckgabe ['punkte' => int, 'titel' => [..]]
     */
    private function couponPunkte(int $contactId, int $orderId, array $posten, int $vereinId, int $zeit): array
    {
        $out = ['punkte' => 0, 'titel' => []];
        $meine = $this->lesen($this->couponKey($contactId));
        if (!$meine) {
            return $out;
        }
        $tag = date('Y-m-d', $zeit);
        $as = pluginApp(AktionService::class);
        $geaendert = false;
        foreach ($this->couponListe() as $c) {
            $id = (string)($c['id'] ?? '');
            if ((string)($c['art'] ?? '') !== 'punkte' || empty($meine[$id]['aktiviert']) || (string)($meine[$id]['eingeloest'] ?? '') !== '') {
                continue;
            }
            if (!$this->couponLaeuft($c, $tag) || strtotime((string)$meine[$id]['aktiviert']) > $zeit + 60) {
                continue;
            }
            $r = $as->regel((string)($c['von'] ?? ''), (string)($c['bis'] ?? ''), (string)($c['wert'] ?? ''), (string)($c['gilt'] ?? 'alle'), (string)($c['titel'] ?? ''));
            $wert = $as->wertFuer($r, $posten, $vereinId);
            if ($wert <= 0 || $wert < (float)($c['ab'] ?? 0)) {
                continue;
            }
            $p = (int)floor((int)floor($wert) * $this->rate() * max(0.0, $r['faktor'] - 1)) + (int)$r['plus'];
            if ($p <= 0) {
                continue;
            }
            $out['punkte'] += $p;
            $out['titel'][] = 'Coupon ' . (string)($c['titel'] ?? '');
            $meine[$id]['eingeloest'] = 'Auftrag ' . $orderId;
            $this->couponZaehlen($id, 'eingeloest', 1);
            $geaendert = true;
        }
        if ($geaendert) {
            $this->schreiben($this->couponKey($contactId), $meine);
        }
        return $out;
    }

    /** Coupons eines Kunden fuer den Reiter Kunden im Controllcenter. */
    public function couponsKunde(int $contactId): array
    {
        $meine = $this->lesen($this->couponKey($contactId));
        $out = [];
        foreach ($this->couponListe() as $c) {
            $id = (string)($c['id'] ?? '');
            if (empty($meine[$id]['aktiviert'])) {
                continue;
            }
            $out[] = ['id' => $id, 'art' => (string)($c['art'] ?? ''), 'wert' => (string)($c['wert'] ?? ''), 'titel' => (string)($c['titel'] ?? ''),
                'gilt' => (string)($c['gilt'] ?? ''), 'ab' => (float)($c['ab'] ?? 0), 'bis' => (string)($c['bis'] ?? ''),
                'laeuft' => $this->couponLaeuft($c, date('Y-m-d')), 'eingeloest' => (string)($meine[$id]['eingeloest'] ?? '')];
        }
        return $out;
    }

    /* ---------------- Verwaltung (Controllcenter) ---------------- */

    const VW = 'punktspiel/verwaltung.json';
    private $vwCache = null;

    /** Daten aus dem Controllcenter: ziele, preise, abzeichen, veranstaltungen, aktionen, auffaelligTakt, monatsmail. */
    public function vw(): array
    {
        if ($this->vwCache === null) {
            $this->vwCache = $this->lesen(self::VW);
        }
        return $this->vwCache;
    }

    public function vwSpeichern(array $d): void
    {
        $d['geaendert'] = $this->now();
        $this->schreiben(self::VW, $d);
        $this->vwCache = $d;
        $this->schreiben('punktspiel/rangliste.json', []);
    }

    /** Vereins-Cache leeren (z. B. nach neuem Sammelziel). */
    public function vereinCacheLeeren(int $vereinId): void
    {
        if ($vereinId > 0) {
            $this->schreiben('punktspiel/verein/' . $vereinId . '.json', []);
        }
    }

    /**
     * Abzeichen pruefen und neu erreichte buchen (art aktion, ref abzeichen:<id>, einmalig).
     * Regeln: kaeufe:N (freigeschaltete Einkaeufe), veranstaltung:N, werben:N, profil, verein (Punkte uebertragen), stempel (volle Karte).
     */
    public function abzeichen(int $contactId): array
    {
        $def = (array)($this->vw()['abzeichen'] ?? []);
        if (!$def) {
            return [];
        }
        $list = $this->buchungen($contactId);
        $n = ['kaeufe' => 0, 'veranstaltung' => 0, 'werben' => 0, 'profil' => 0, 'verein' => 0, 'stempel' => 0];
        $hat = [];
        foreach ($list as $b) {
            $r = (string)$b->ref;
            if ($b->art === 'kauf' && $b->status === 'frei' && $b->punkte > 0 && $this->netto($b, $list) > 0) {
                $n['kaeufe']++;
            } elseif ($b->status !== 'storniert' && strpos($r, 'veranstaltung:') === 0) {
                $n['veranstaltung']++;
            } elseif ($b->status !== 'storniert' && strpos($r, 'werben:') === 0) {
                $n['werben']++;
            } elseif ($r === 'profil') {
                $n['profil']++;
            } elseif ($b->art === 'ueberlassen') {
                $n['verein']++;
            } elseif (strpos($r, 'stempel') === 0) {
                $n['stempel']++;
            }
            if (strpos($r, 'abzeichen:') === 0) {
                $hat[substr($r, 10)] = (string)$b->createdAt;
            }
        }
        // Regel 'stufe:N': hoechste erreichte Stufe (1 = zweite Stufe usw.)
        $n['stufe'] = (int)($this->lesen(self::STUFE_STAND . $contactId . '.json')['max'] ?? 0);
        $out = [];
        foreach ($def as $a) {
            $id = (string)($a['id'] ?? '');
            if ($id === '' || empty($a['aktiv'])) {
                continue;
            }
            $teile = explode(':', (string)($a['regel'] ?? ''));
            $art = (string)$teile[0];
            $ziel = max(1, (int)($teile[1] ?? 1));
            $ist = (int)($n[$art] ?? 0);
            $erreicht = isset($hat[$id]);
            if (!$erreicht && isset($n[$art]) && $ist >= $ziel) {
                $pkt = max(0, (int)($a['punkte'] ?? 50));
                $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => $pkt, 'status' => 'frei',
                    'ref' => 'abzeichen:' . $id, 'text' => 'Abzeichen „' . (string)($a['titel'] ?? '') . '“']);
                $hat[$id] = $this->now();
                $erreicht = true;
            }
            $out[] = ['id' => $id, 'titel' => (string)($a['titel'] ?? ''), 'text' => (string)($a['text'] ?? ''), 'kuerzel' => (string)($a['kuerzel'] ?? ''),
                'punkte' => (int)($a['punkte'] ?? 50), 'erreicht' => $erreicht, 'am' => (string)($hat[$id] ?? ''), 'stand' => min($ist, $ziel), 'ziel' => $ziel];
        }
        return $out;
    }

    /** Veranstaltung zu Code oder ID. */
    public function veranstaltung(string $codeOderId): array
    {
        foreach ((array)($this->vw()['veranstaltungen'] ?? []) as $v) {
            if ((string)($v['code'] ?? '') === $codeOderId || (string)($v['id'] ?? '') === $codeOderId) {
                return $v;
            }
        }
        return [];
    }

    /**
     * Einchecken bei einer Veranstaltung (Gast per QR-Code oder Mitarbeiter per Clubkarte).
     * Nur am Veranstaltungstag, nur Teilnehmende, je Person und Veranstaltung einmal.
     */
    public function einchecken(int $contactId, string $codeOderId, string $wie): array
    {
        $v = $this->veranstaltung($codeOderId);
        if (!$v || empty($v['aktiv'])) {
            return ['fehler' => 'Veranstaltung nicht gefunden.'];
        }
        $name = (string)($v['name'] ?? 'Veranstaltung');
        if ((string)($v['datum'] ?? '') !== date('Y-m-d')) {
            return ['fehler' => 'Einchecken geht nur am Tag der Veranstaltung (' . date('d.m.Y', strtotime((string)$v['datum'])) . ').', 'name' => $name];
        }
        // Gaeste (QR-Code) nur im Zeitfenster der Veranstaltung, falls eines eingetragen ist
        $von = (string)($v['von'] ?? '');
        $bis = (string)($v['bis'] ?? '');
        $uhr = date('H:i');
        if ($wie !== 'scan' && (($von !== '' && $uhr < $von) || ($bis !== '' && $uhr > $bis))) {
            return ['fehler' => 'Einchecken geht nur während der Veranstaltung (' . ($von !== '' ? $von : '00:00') . '–' . ($bis !== '' ? $bis : '24:00') . ' Uhr).', 'name' => $name];
        }
        if (!$this->teilnehmer($contactId)) {
            return ['fehler' => 'Kein Punktspiel-Konto.', 'keinKonto' => true, 'name' => $name];
        }
        $ref = 'veranstaltung:' . (string)$v['id'];
        if ($this->findRef($contactId, $ref) !== null) {
            return ['fehler' => 'Schon eingecheckt.', 'schon' => true, 'name' => $name, 'punkte' => 0];
        }
        $pkt = max(0, (int)($v['punkte'] ?? 0));
        $this->book(['contactId' => $contactId, 'art' => 'aktion', 'punkte' => $pkt, 'status' => 'frei', 'ref' => $ref,
            'text' => 'Veranstaltung: ' . $name . ($wie === 'scan' ? ' (eingecheckt im Laden)' : '')]);
        $this->abzeichen($contactId);
        return ['ok' => true, 'name' => $name, 'punkte' => $pkt];
    }

    /** Anzahl Eingecheckte je Veranstaltung. */
    public function eingecheckt(string $id): int
    {
        try {
            $r = $this->db->query(PunkteBuchung::class)->where('ref', '=', 'veranstaltung:' . $id)->get();
            $n = 0;
            foreach ((array)$r as $b) {
                if ($b instanceof PunkteBuchung && $b->status !== 'storniert') {
                    $n++;
                }
            }
            return $n;
        } catch (\Throwable $e) {
            $this->err('db.eingecheckt', $e);
        }
        return 0;
    }

    /** Punkte von Hand buchen (Controllcenter). */
    public function verwaltungBuchen(int $contactId, int $punkte, string $grund, int $von): array
    {
        if ($punkte === 0 || $punkte > 100000 || $punkte < -100000) {
            return ['fehler' => 'Punkte zwischen -100.000 und 100.000 (nicht 0).'];
        }
        if (!$this->teilnehmer($contactId)) {
            return ['fehler' => 'Dieses Konto nimmt nicht am Punktspiel teil.'];
        }
        $grund = trim($grund);
        if ($grund === '') {
            return ['fehler' => 'Bitte einen Grund angeben.'];
        }
        $this->book(['contactId' => $contactId, 'art' => 'korrektur', 'punkte' => $punkte, 'status' => 'frei',
            'ref' => 'manuell:' . $von . ':' . date('YmdHis'), 'text' => $grund]);
        return ['ok' => true, 'stand' => $this->freieSumme($contactId)];
    }

    /** Kundenansicht im Controllcenter. */
    public function kundeInfo(int $contactId): array
    {
        $tn = $this->teilnehmer($contactId);
        $list = $this->buchungen($contactId);
        usort($list, function ($a, $b) {
            return $b->createdAt <=> $a->createdAt;
        });
        $frei = 0;
        $vor = 0;
        $verlauf = [];
        foreach ($list as $b) {
            if ($b->status === 'frei') {
                $frei += $b->punkte;
            } elseif ($b->status === 'vorgemerkt') {
                $vor += $b->punkte;
            }
            if (count($verlauf) < 20 && $b->status !== 'storniert' && !($b->art === 'erstattung' && $b->punkte === 0)) {
                $verlauf[] = ['datum' => $b->createdAt, 'art' => $b->art, 'punkte' => $b->punkte, 'status' => $b->status, 'text' => str_replace('Mannschafts' . 'kasse', 'Vereinskasse', (string)$b->text), 'orderId' => $b->orderId];
            }
        }
        $vname = '';
        $vid = (int)($tn['vereinId'] ?? 0);
        if ($vid > 0) {
            foreach ($this->punktspiel->vereine() as $v) {
                if ((int)$v['id'] === $vid) {
                    $vname = (string)$v['name'];
                }
            }
        }
        $auff = [];
        foreach ((array)($this->lesen(self::AUFF)['faelle'] ?? []) as $k => $x) {
            if ((int)($x['contactId'] ?? 0) === $contactId && empty($x['erledigt'])) {
                $auff[] = (string)$x['text'];
            }
        }
        $klasse = $this->punktspiel->kontaktKlasse($contactId);
        return ['id' => $contactId, 'name' => $this->punktspiel->kontaktName($contactId), 'teilnehmer' => (bool)$tn, 'verein' => $vname,
            'klasse' => $klasse, 'privat' => $this->punktspiel->privatKontakt($contactId), 'angemeldet' => !empty($this->punktspiel->anmeldung($contactId)),
            'seit' => (string)($tn['seit'] ?? ''), 'punkte' => $frei, 'vorgemerkt' => $vor, 'verlauf' => $verlauf, 'auffaellig' => $auff, 'coupons' => $this->couponsKunde($contactId)];
    }

    /** Liste auffaelliger Konten fuer das Controllcenter. */
    public function auffaelligListe(): array
    {
        $out = [];
        foreach ((array)($this->lesen(self::AUFF)['faelle'] ?? []) as $k => $x) {
            $out[] = ['key' => (string)$k, 'contactId' => (int)($x['contactId'] ?? 0), 'am' => (string)($x['am'] ?? ''), 'text' => (string)($x['text'] ?? ''),
                'gemeldet' => (string)($x['gemeldet'] ?? ''), 'erledigt' => (string)($x['erledigt'] ?? '')];
        }
        usort($out, function ($a, $b) {
            return $b['am'] <=> $a['am'];
        });
        return $out;
    }

    public function auffaelligErledigt(string $key, bool $erledigt): array
    {
        $a = $this->lesen(self::AUFF);
        if (!isset($a['faelle'][$key])) {
            return ['fehler' => 'Eintrag nicht gefunden.'];
        }
        $a['faelle'][$key]['erledigt'] = $erledigt ? $this->now() : '';
        $this->schreiben(self::AUFF, $a);
        return ['ok' => true];
    }

    /** Kennzahlen fuer die Uebersicht. */
    public function uebersicht(): array
    {
        $alle = [];
        try {
            $alle = (array)$this->db->query(PunkteBuchung::class)->get();
        } catch (\Throwable $e) {
            $this->err('uebersicht', $e);
        }
        $kontakte = [];
        $frei = 0;
        $vor = 0;
        $kasse = 0;
        $monat = 0;
        $ym = date('Y-m');
        foreach ($alle as $b) {
            if (!($b instanceof PunkteBuchung) || $b->status === 'storniert') {
                continue;
            }
            if ($b->konto === 'verein') {
                if ($b->status === 'frei') {
                    $kasse += $b->punkte;
                }
                continue;
            }
            $kontakte[(int)$b->contactId] = true;
            if ($b->status === 'frei') {
                $frei += $b->punkte;
            } else {
                $vor += $b->punkte;
            }
            if ($b->punkte > 0 && substr((string)$b->createdAt, 0, 7) === $ym && $b->art !== 'einloesen') {
                $monat += $b->punkte;
            }
        }
        $offen = 0;
        foreach ($this->auffaelligListe() as $x) {
            if ($x['erledigt'] === '') {
                $offen++;
            }
        }
        $ziele = 0;
        $heute = date('Y-m-d');
        foreach ((array)($this->vw()['ziele'] ?? []) as $z) {
            if (!empty($z['aktiv']) && ((string)($z['bis'] ?? '') === '' || (string)$z['bis'] >= $heute)) {
                $ziele++;
            }
        }
        return ['teilnehmende' => count($kontakte), 'punkteFrei' => $frei, 'punkteVorgemerkt' => $vor, 'kassen' => $kasse,
            'vergebenMonat' => $monat, 'zieleAktiv' => $ziele, 'auffaellig' => $offen];
    }

    /** Stand einer Vereinskasse (fuer Sammelziele im Controllcenter). */
    public function kassenStand(int $vereinId): int
    {
        $st = $this->vereinStand($vereinId);
        return (int)$st['punkte'];
    }

    /**
     * Auswertung fuer einen Monat (JJJJ-MM) oder ein Jahr (JJJJ) als Tabelle:
     * spalten = Monate (+ Jahr), zeilen = [bereich, posten, werte[], hinweis]. Bewegungen summiert, Bestand = Stand am Ende.
     */
    public function auswertungTabelle(string $zeitraum): array
    {
        $alle = [];
        try {
            $alle = (array)$this->db->query(PunkteBuchung::class)->get();
        } catch (\Throwable $e) {
            $this->err('auswertungTabelle', $e);
        }
        $monate = [];
        if (preg_match('/^\d{4}$/', $zeitraum)) {
            $bisMonat = (int)$zeitraum === (int)date('Y') ? (int)date('n') : 12;
            for ($m = 1; $m <= $bisMonat; $m++) {
                $monate[] = $zeitraum . '-' . sprintf('%02d', $m);
            }
            $jahr = true;
        } else {
            if (!preg_match('/^\d{4}-\d{2}$/', $zeitraum)) {
                $zeitraum = date('Y-m');
            }
            $monate[] = $zeitraum;
            $jahr = false;
        }
        $namen = ['', 'Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
        $spalten = [];
        $zeilen = [];
        $reihe = [];
        $verpf = [];
        foreach ($monate as $i => $m) {
            $a = $this->auswertung($m, $alle);
            $spalten[] = $namen[(int)substr($m, 5, 2)] . ' ' . substr($m, 0, 4);
            $verpf[] = (int)$a['verpflichtung'];
            foreach ($this->auswertungZeilen($a) as $r) {
                $k = $r[0] . '|' . $r[1];
                if (!isset($zeilen[$k])) {
                    $zeilen[$k] = ['bereich' => $r[0], 'posten' => $r[1], 'werte' => [], 'hinweis' => $r[3]];
                    $reihe[] = $k;
                }
                $zeilen[$k]['werte'][$i] = (int)$r[2];
            }
        }
        $n = count($monate);
        $out = [];
        foreach ($reihe as $k) {
            $z = $zeilen[$k];
            $w = [];
            for ($i = 0; $i < $n; $i++) {
                $w[] = (int)($z['werte'][$i] ?? 0);
            }
            $stand = strpos($z['bereich'], 'Bestand') === 0 || $z['bereich'] === 'Info';
            if ($jahr) {
                $summe = 0;
                foreach ($w as $x) {
                    $summe += $x;
                }
                $w[] = $stand ? $w[$n - 1] : $summe;
            }
            $bereich = str_replace(' im Monat', $jahr ? ' im Zeitraum' : ' im Monat', $z['bereich']);
            $bereich = str_replace('Bestand am Monatsende', $jahr ? 'Bestand am Ende' : 'Bestand am Monatsende', $bereich);
            $out[] = ['bereich' => $bereich, 'posten' => $z['posten'], 'werte' => $w, 'hinweis' => $jahr ? '' : $z['hinweis'], 'info' => $z['bereich'] === 'Info'];
        }
        if ($jahr) {
            $spalten[] = 'Jahr ' . $zeitraum;
        }
        $ende = $jahr ? ((int)$zeitraum === (int)date('Y') ? date('d.m.Y') : '31.12.' . $zeitraum) : date('t.m.Y', strtotime($monate[0] . '-01'));
        return ['zeitraum' => $zeitraum, 'jahr' => $jahr, 'spalten' => $spalten, 'zeilen' => $out, 'erstellt' => date('d.m.Y H:i'),
            'verpflichtung' => $verpf[$n - 1] ?? 0, 'verpflichtungMonate' => $verpf, 'stichtag' => $ende];
    }

    /** Tabelle als CSV (Semikolon, UTF-8 mit BOM): Punkte und EUR je Spalte. */
    public function auswertungTabelleCsv(array $t): string
    {
        $titel = $t['jahr'] ? 'Jahresauswertung ' . $t['zeitraum'] : 'Monatsauswertung ' . $t['zeitraum'];
        $out = "\xEF\xBB\xBF" . $this->csvFeld('Punktspiel Sport39 – ' . $titel) . ';' . $this->csvFeld('erstellt ' . $t['erstellt'] . ', 100 Punkte = 1 EUR') . "\r\n";
        $kopf = ['"Bereich"', '"Posten"'];
        foreach ($t['spalten'] as $sp) {
            $kopf[] = $this->csvFeld($sp . ' Punkte');
            $kopf[] = $this->csvFeld($sp . ' EUR');
        }
        $kopf[] = '"Hinweis"';
        $out .= implode(';', $kopf) . "\r\n";
        foreach ($t['zeilen'] as $z) {
            $r = [$this->csvFeld($z['bereich']), $this->csvFeld($z['posten'])];
            foreach ($z['werte'] as $w) {
                $r[] = (string)$w;
                $r[] = $z['info'] ? '' : $this->eur((int)$w);
            }
            $r[] = $this->csvFeld($z['hinweis']);
            $out .= implode(';', $r) . "\r\n";
        }
        return $out;
    }
}
