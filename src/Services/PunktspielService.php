<?php

namespace S39Staffel\Services;

use Plenty\Modules\Account\Contact\Contracts\ContactAddressRepositoryContract;
use Plenty\Modules\Authorization\Services\AuthHelper;
use Plenty\Modules\Category\Contracts\CategoryRepositoryContract;
use Plenty\Modules\Account\Contact\Contracts\ContactRepositoryContract as AccountContactRepository;
use Plenty\Modules\Property\V2\Contracts\PropertyRelationRepositoryContract;
use Plenty\Modules\Property\Contracts\PropertyRelationRepositoryContract as PropertyRelationV1;
use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;
use Plenty\Plugin\ConfigRepository;

/**
 * Punktspiel: Vereinswahl bei der Anmeldung.
 * - Partnervereine = Unterkategorien der Teamshop-Kategorie (Buchstaben-Gruppen werden durchlaufen).
 * - Partnerverein gewaehlt   -> Kundenklasse Punktspiel-Mitglied (Mitgliederpreis).
 * - "Mein Verein ist nicht dabei" -> normale Klasse, nur Punkte. Vereinsname freiwillig.
 * - Die Klasse wird nur geaendert, wenn der Kontakt in einer der erlaubten Klassen ist
 *   (Teamsport, Verbandskunden usw. bleiben unberuehrt).
 * - Gespeichert wird im Plugin-Speicher (punktspiel/kontakte/<id>.json) und zur Ansicht
 *   im Backend in den Kontakt-Eigenschaften "Punktspiel Verein" und "Punktspiel Verein (Freitext)".
 */
class PunktspielService
{
    const PLUGIN = 'S39Staffel';
    const LIST_KEY = 'punktspiel/vereine.json';
    const LIST_TTL = 21600; // 6 Stunden
    const AGB_VERSION = 'v8-2026-12-10';

    private $config;
    private $categories;
    private $contacts;
    private $relations;
    private $relationsV1;
    private $storage;
    private $auth;
    private $raw = false;

    public function __construct(
        ConfigRepository $config,
        CategoryRepositoryContract $categories,
        AccountContactRepository $contacts,
        PropertyRelationRepositoryContract $relations,
        PropertyRelationV1 $relationsV1,
        StorageRepositoryContract $storage,
        AuthHelper $auth
    ) {
        $this->config = $config;
        $this->categories = $categories;
        $this->contacts = $contacts;
        $this->relations = $relations;
        $this->relationsV1 = $relationsV1;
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

    /** aus | test | an */
    public function mode(): string
    {
        $m = (string)$this->cfg('psMode', 'aus');
        return in_array($m, ['aus', 'test', 'an'], true) ? $m : 'aus';
    }

    private function ints(string $key, string $default): array
    {
        $out = [];
        foreach (explode(',', (string)$this->cfg($key, $default)) as $p) {
            $p = (int)trim($p);
            if ($p > 0) {
                $out[] = $p;
            }
        }
        return $out;
    }

    private function memberClass(): int
    {
        return (int)$this->cfg('psMemberClassId', 5);
    }

    private function normalClass(): int
    {
        return (int)$this->cfg('psNormalClassId', 1);
    }

    /** Darf dieser Kontakt jetzt speichern? */
    /** Kundenklassen, die als Privatperson gelten (pkPrivatKlassen, Standard 0,1,5; 0 = ohne Klasse). @return int[] */
    private function privatKlassen(): array
    {
        $out = [];
        foreach (explode(',', (string)$this->cfg('pkPrivatKlassen', '0,1,5')) as $p) {
            $p = trim($p);
            if ($p !== '' && preg_match('/^\d+$/', $p)) {
                $out[] = (int)$p;
            }
        }
        return $out;
    }

    /** Ist die Kundenklasse eine Privatkunden-Klasse? Nur die duerfen teilnehmen und Punkte sammeln. */
    public function privatKlasse(int $classId): bool
    {
        return in_array($classId, $this->privatKlassen(), true);
    }

    private $klassen = [];

    /** Kundenklasse eines Kontakts (-1 = nicht lesbar), je Anfrage zwischengespeichert. */
    public function kontaktKlasse(int $contactId): int
    {
        if (isset($this->klassen[$contactId])) {
            return $this->klassen[$contactId];
        }
        $k = -1;
        $this->auth->processUnguarded(function () use ($contactId, &$k) {
            try {
                $c = $this->contacts->findContactById($contactId);
                $k = (int)($c->classId ?? 0);
            } catch (\Throwable $e) {
            }
        });
        $this->klassen[$contactId] = $k;
        return $k;
    }

    /** Privatperson? Nicht lesbare Klasse gilt als privat (Fehler der Schnittstelle soll niemanden aussperren). */
    public function privatKontakt(int $contactId): bool
    {
        $k = $this->kontaktKlasse($contactId);
        return $k < 0 || $this->privatKlasse($k);
    }

    /** Tage, die ein Partnerverein mindestens gewaehlt bleibt (Vereinswechsel hoechstens einmal pro Halbjahr). */
    private function wechselTage(): int
    {
        return max(0, (int)$this->cfg('pkVereinWechselTage', 182));
    }

    /** Ab wann der Kontakt seinen Partnerverein wieder wechseln darf ('' = sofort). */
    public function wechselAb(int $contactId): string
    {
        $s = $this->load($this->key($contactId));
        if (empty($s['seit']) || (int)($s['vereinId'] ?? 0) <= 0 || $this->wechselTage() <= 0) {
            return '';
        }
        if ($this->mode() === 'test' && in_array($contactId, $this->ints('psTestContacts', '2450'), true)) {
            return '';
        }
        $ab = strtotime((string)($s['vereinSeit'] ?? $s['seit'])) + $this->wechselTage() * 86400;
        return $ab > time() ? date('c', $ab) : '';
    }

    const GEB_KEY = 'punktspiel/geburtstage.json';

    /** Geburtstagsliste (Monat-Tag -> Kontakt-IDs) fuer den taeglichen Lauf pflegen. */
    private function geburtstagIndex(int $contactId, string $alt, string $neu): void
    {
        try {
            $ix = $this->load(self::GEB_KEY);
            $a = strlen($alt) >= 10 ? substr($alt, 5, 5) : '';
            $n = strlen($neu) >= 10 ? substr($neu, 5, 5) : '';
            if ($a !== '' && isset($ix[$a])) {
                $ix[$a] = array_values(array_diff((array)$ix[$a], [$contactId]));
                if (!$ix[$a]) {
                    unset($ix[$a]);
                }
            }
            if ($n !== '') {
                $ix[$n] = array_values(array_unique(array_merge((array)($ix[$n] ?? []), [$contactId])));
            }
            $this->save(self::GEB_KEY, $ix);
        } catch (\Throwable $e) {
        }
    }

    /** Kontakt-IDs mit Geburtstag an diesem Monat-Tag ("MM-DD"). @return int[] */
    public function geburtstagsKontakte(string $monatTag): array
    {
        $ix = $this->load(self::GEB_KEY);
        return array_map('intval', (array)($ix[$monatTag] ?? []));
    }

    /** E-Mail und Vorname eines Kontakts (fuer Punktspiel-Mails). */
    public function kontaktMail(int $contactId): array
    {
        $out = ['email' => '', 'vorname' => ''];
        $this->auth->processUnguarded(function () use ($contactId, &$out) {
            try {
                $c = $this->contacts->findContactById($contactId);
                $out = ['email' => trim((string)($c->email ?? '')), 'vorname' => trim((string)($c->firstName ?? ''))];
            } catch (\Throwable $e) {
            }
        });
        return $out;
    }

    public function allowed(int $contactId): bool
    {
        $m = $this->mode();
        if ($m === 'an') {
            return true;
        }
        if ($m === 'test') {
            return in_array($contactId, $this->ints('psTestContacts', '2450'), true);
        }
        return false;
    }

    /* ---------------- Vereinsliste ---------------- */

    private function arr($x): array
    {
        if (is_array($x)) {
            return $x;
        }
        $a = json_decode(json_encode($x), true);
        return is_array($a) ? $a : [];
    }

    private function detail(array $cat): array
    {
        $d = $cat['details'] ?? [];
        if (isset($d[0]) && is_array($d[0])) {
            foreach ($d as $row) {
                if (($row['lang'] ?? '') === 'de') {
                    return $row;
                }
            }
            return $d[0];
        }
        return is_array($d) ? $d : [];
    }

    private function rootId(): int
    {
        $id = (int)$this->cfg('psTeamshopRootId', 0);
        if ($id > 0) {
            return $id;
        }
        // Fallback: Elternkategorie eines bekannten Teamshops (Aerzener Schwimmverein, 810)
        $c = $this->arr($this->categories->get((int)$this->cfg('psTeamshopSampleId', 810), 'de'));
        return (int)($c['parentCategoryId'] ?? 0);
    }

    /** Details passend zu Sprache und Mandant (Name und Bild koennen je Mandant verschieden sein) */
    private function detailFor(array $cat): array
    {
        $plentyId = (int)$this->cfg('psPlentyId', 59881);
        $rows = $cat['details'] ?? [];
        if (!isset($rows[0])) {
            $rows = [$rows];
        }
        $best = [];
        $score = -1;
        foreach ($rows as $row) {
            $row = $this->arr($row);
            if (!$row) {
                continue;
            }
            $sc = 0;
            if ((int)($row['plentyId'] ?? 0) === $plentyId) {
                $sc += 4;
            }
            if (($row['lang'] ?? '') === 'de') {
                $sc += 2;
            }
            if (!empty($row['imagePath'])) {
                $sc += 1;
            }
            if ($sc > $score) {
                $score = $sc;
                $best = $row;
            }
        }
        return $best;
    }

    private function children(int $id): array
    {
        $out = [];
        $page = 1;
        do {
            $res = $this->categories->search(null, $page, 50, ['details', 'clients'], ['parentId' => $id]);
            $rows = $this->arr($res->getResult());
            $last = count($rows) < 50;
            foreach ($rows as $c) {
                $c = $this->arr($c);
                if (!isset($c['id'])) {
                    continue;
                }
                $d = $this->detailFor($c);
                $clients = [];
                foreach (($c['clients'] ?? []) as $cl) {
                    $cl = $this->arr($cl);
                    $clients[] = (int)($cl['plentyId'] ?? 0);
                }
                $out[] = [
                    'id' => (int)$c['id'],
                    'name' => trim((string)($d['name'] ?? '')),
                    'img' => (string)($d['imagePath'] ?? ''),
                    'img2' => (string)($d['image2Path'] ?? ''),
                    'linklist' => (string)($c['linklist'] ?? ''),
                    'right' => (string)($c['right'] ?? ''),
                    'sitemap' => (string)($c['sitemap'] ?? ''),
                    'clients' => $clients,
                ];
            }
            $page++;
        } while (!$last && $page < 40);
        return $out;
    }

    private function visible(array $c): bool
    {
        if ($c['name'] === '' || $c['right'] === 'customer' || $c['linklist'] === 'N') {
            return false;
        }
        $plentyId = (int)$this->cfg('psPlentyId', 59881);
        if (count($c['clients']) > 0 && !in_array($plentyId, $c['clients'], true)) {
            return false;
        }
        return !in_array($c['id'], $this->ints('psExcludeIds', ''), true);
    }

    private function buildList(): array
    {
        $root = $this->rootId();
        $list = [];
        if ($root <= 0) {
            return $list;
        }
        foreach ($this->children($root) as $c) {
            if ($c['name'] === '') {
                continue;
            }
            // Gruppen wie "A", "B", "0-9" durchlaufen
            if (mb_strlen($c['name']) <= 3) {
                foreach ($this->children($c['id']) as $v) {
                    $v['gruppe'] = $c['name'];
                    $list[] = $v;
                }
                continue;
            }
            $list[] = $c;
        }
        $out = [];
        $seen = [];
        foreach ($list as $v) {
            if (isset($seen[$v['id']])) {
                continue;
            }
            $seen[$v['id']] = true;
            if (!$this->raw && !$this->visible($v)) {
                continue;
            }
            $img = $v['img'] !== '' ? $v['img'] : $v['img2'];
            if ($img !== '' && strpos($img, 'http') !== 0 && strpos($img, '/') !== 0) {
                $img = '/documents/' . $img;
            }
            $row = ['id' => $v['id'], 'name' => $v['name'], 'img' => $img];
            if ($this->raw) {
                $row['linklist'] = $v['linklist'];
                $row['right'] = $v['right'];
                $row['sitemap'] = $v['sitemap'];
                $row['clients'] = $v['clients'];
                $row['sichtbar'] = $this->visible($v);
            }
            $out[] = $row;
        }
        usort($out, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        return $out;
    }

    /** Diagnose: alle Unterkategorien mit Sichtbarkeits-Feldern, ohne Zwischenspeicher */
    public function vereineRoh(): array
    {
        $this->raw = true;
        $list = [];
        $this->auth->processUnguarded(function () use (&$list) {
            $list = $this->buildList();
        });
        $this->raw = false;
        return $list;
    }

    public function vereine(bool $fresh = false): array
    {
        if (!$fresh) {
            $c = $this->load(self::LIST_KEY);
            if (isset($c['at'], $c['list']) && (time() - (int)$c['at']) < self::LIST_TTL && count($c['list']) > 0) {
                return $c['list'];
            }
        }
        $list = [];
        $this->auth->processUnguarded(function () use (&$list) {
            $list = $this->buildList();
        });
        if (count($list) > 0) {
            $this->save(self::LIST_KEY, ['at' => time(), 'list' => $list]);
        }
        return $list;
    }

    private function findVerein(int $id)
    {
        foreach ($this->vereine() as $v) {
            if ((int)$v['id'] === $id) {
                return $v;
            }
        }
        foreach ($this->vereine(true) as $v) {
            if ((int)$v['id'] === $id) {
                return $v;
            }
        }
        return null;
    }

    /* ---------------- Status und Anmeldung ---------------- */

    private function key(int $contactId): string
    {
        return 'punktspiel/kontakte/' . $contactId . '.json';
    }

    public function status(int $contactId, int $classId): array
    {
        $s = $this->load($this->key($contactId));
        return [
            'angemeldet' => !empty($s['seit']),
            'seit' => $s['seit'] ?? null,
            'verein' => isset($s['vereinId']) && (int)$s['vereinId'] > 0 ? ['id' => (int)$s['vereinId'], 'name' => (string)($s['vereinName'] ?? '')] : null,
            'nichtDabei' => !empty($s['seit']) && empty($s['vereinId']),
            'freitext' => (string)($s['freitext'] ?? ''),
            'mitgliederpreis' => $classId === $this->memberClass(),
            'klasseAenderbar' => in_array($classId, $this->ints('psAllowedClasses', '1,5'), true),
            'privat' => $this->privatKlasse($classId),
            'wechselAb' => $this->wechselAb($contactId),
            'modus' => $this->mode(),
            'darfSpeichern' => $this->allowed($contactId),
        ];
    }

    /**
     * @param string|int $verein Kategorie-ID eines Partnervereins oder "nicht"
     */
    /** Persoenlicher Werbe-Code eines Teilnehmers: Kontakt-ID + Pruefzahl, z. B. "2450x412". */
    public function werbeCode(int $contactId): string
    {
        return $contactId . 'x' . (($contactId * 7919 + 13) % 997);
    }

    /** Werbe-Code pruefen -> Kontakt-ID des Werbers (0 = ungueltig). */
    public function werberAusCode(string $code): int
    {
        if (!preg_match('/^(\d{1,9})x(\d{1,3})$/', trim($code), $m)) {
            return 0;
        }
        $cid = (int)$m[1];
        return $cid > 0 && $this->werbeCode($cid) === trim($code) ? $cid : 0;
    }

    public function anmelden(int $contactId, int $classId, $verein, string $freitext, string $werbeCode = '', string $vereinLink = ''): array
    {
        if (!$this->allowed($contactId)) {
            return ['ok' => false, 'error' => 'Punktspiel ist noch nicht freigeschaltet.'];
        }
        if (!$this->privatKlasse($classId)) {
            return ['ok' => false, 'error' => 'Das Punktspiel ist für Privatpersonen. Vereins-, Firmen- und Verbandskonten nehmen nicht teil.'];
        }
        $freitext = trim(mb_substr(strip_tags($freitext), 0, 120));
        $vereinId = 0;
        $vereinName = '';
        if ((string)$verein !== 'nicht') {
            $v = $this->findVerein((int)$verein);
            if ($v === null) {
                return ['ok' => false, 'error' => 'Verein nicht gefunden.'];
            }
            $vereinId = (int)$v['id'];
            $vereinName = (string)$v['name'];
            $freitext = '';
        }

        $s = $this->load($this->key($contactId));
        $now = date('c');
        $altVerein = (int)($s['vereinId'] ?? 0);
        if (!empty($s['seit']) && $altVerein > 0 && $altVerein !== $vereinId) {
            $ab = $this->wechselAb($contactId);
            if ($ab !== '') {
                return ['ok' => false, 'error' => 'Den Partnerverein kannst du höchstens einmal pro Halbjahr wechseln. Der nächste Wechsel ist ab dem ' . date('d.m.Y', strtotime($ab)) . ' möglich.'];
            }
        }
        if (empty($s['seit']) || $altVerein !== $vereinId) {
            $s['vereinSeit'] = $now;
        }
        if (empty($s['seit']) && $werbeCode !== '') {
            $w = $this->werberAusCode($werbeCode);
            if ($w > 0 && $w !== $contactId && !empty($this->anmeldung($w))) {
                $s['werber'] = $w; // nur bei der ersten Anmeldung
            }
        }
        if (empty($s['seit']) && empty($s['werber']) && $vereinId > 0 && (int)$vereinLink === $vereinId) {
            $s['vereinLink'] = $vereinId; // ueber den Einladungslink des eigenen Vereins
        }
        $s['seit'] = $s['seit'] ?? $now;
        $s['geaendert'] = $now;
        $s['agb'] = self::AGB_VERSION;
        $s['vereinId'] = $vereinId;
        $s['vereinName'] = $vereinName;
        $s['freitext'] = $freitext;
        $s['verlauf'] = array_slice(array_merge($s['verlauf'] ?? [], [['am' => $now, 'vereinId' => $vereinId, 'freitext' => $freitext]]), -20);

        // Kundenklasse
        $newClass = $classId;
        $klasse = 'unveraendert';
        if (in_array($classId, $this->ints('psAllowedClasses', '1,5'), true)) {
            $newClass = $vereinId > 0 ? $this->memberClass() : ($classId === $this->memberClass() ? $this->normalClass() : $classId);
        }
        $err = [];
        $rel = $s['rel'] ?? [];
        $this->auth->processUnguarded(function () use ($contactId, $classId, $newClass, &$klasse, &$err, &$rel, $vereinName, $vereinId, $freitext) {
            if ($newClass !== $classId) {
                try {
                    $this->contacts->updateContact(['classId' => $newClass], $contactId);
                    $klasse = $classId . ' -> ' . $newClass;
                } catch (\Throwable $e) {
                    $err[] = 'Klasse: ' . $e->getMessage();
                }
            }
            $props = [
                (int)$this->cfg('psPropVerein', 144) => $vereinId > 0 ? $vereinName : 'nicht dabei',
                (int)$this->cfg('psPropFreitext', 145) => $freitext,
            ];
            foreach ($props as $pid => $val) {
                if ($pid <= 0) {
                    continue;
                }
                try {
                    if (!empty($rel[$pid])) {
                        try {
                            $this->relationsV1->deleteRelation((int)$rel[$pid]);
                        } catch (\Throwable $e) {
                            try {
                                $this->relations->delete((int)$rel[$pid]);
                            } catch (\Throwable $e2) {
                            }
                        }
                        unset($rel[$pid]);
                    }
                    if ($val === '') {
                        continue;
                    }
                    $id = $this->createRelation($pid, $contactId, $val, $err);
                    if ($id > 0) {
                        $rel[$pid] = $id;
                    }
                } catch (\Throwable $e) {
                    $err[] = 'Eigenschaft ' . $pid . ': ' . $e->getMessage();
                }
            }
        });
        $s['rel'] = $rel;
        $s['klasse'] = $newClass;
        $this->save($this->key($contactId), $s);

        return [
            'ok' => true,
            'mitgliederpreis' => $newClass === $this->memberClass(),
            'klasse' => $klasse,
            'hinweise' => $err,
            'status' => $this->status($contactId, $newClass),
        ];
    }

    /** Name eines Kontakts (Controllcenter). */
    public function kontaktName(int $contactId): string
    {
        $out = '';
        $this->auth->processUnguarded(function () use ($contactId, &$out) {
            try {
                $c = $this->contacts->findContactById($contactId);
                $out = trim((string)($c->firstName ?? '') . ' ' . (string)($c->lastName ?? ''));
                if ($out === '') {
                    $out = (string)($c->email ?? '');
                }
            } catch (\Throwable $e) {
            }
        });
        return $out;
    }

    /** Darf der Kontakt das Controllcenter nutzen? pkVerwalter, im Testmodus auch die Testkontakte. */
    public function verwalter(int $contactId): bool
    {
        if ($contactId <= 0) {
            return false;
        }
        if (in_array($contactId, $this->ints('pkVerwalter', ''), true)) {
            return true;
        }
        return $this->mode() === 'test' && in_array($contactId, $this->ints('psTestContacts', '2450'), true);
    }

    /** Anlagedatum des Kontakts (fuer "nur Neukunden" beim Freunde werben). */
    public function kontaktAngelegt(int $contactId): string
    {
        $out = '';
        $this->auth->processUnguarded(function () use ($contactId, &$out) {
            try {
                $c = $this->contacts->findContactById($contactId);
                $out = (string)($c->createdAt ?? '');
            } catch (\Throwable $e) {
            }
        });
        return $out;
    }

    /**
     * Geburtsdatum fuers Punktspiel festschreiben: das erste bekannte Datum gilt,
     * der Kunde darf es genau einmal aendern. Weitere Aenderungen greifen erst,
     * wenn die Kontakt-ID in pkGeburtstagFreigabe steht (auf Antrag).
     */
    public function geburtstagFest(int $contactId, string $kontakt): array
    {
        $neu = preg_match('/^(\d{4}-\d{2}-\d{2})/', $kontakt, $m) && (int)substr($m[1], 0, 4) >= 1900 ? $m[1] : '';
        $s = $this->load($this->key($contactId));
        if (empty($s['seit'])) {
            return ['datum' => $neu, 'aenderungen' => 0, 'gesperrt' => false];
        }
        $alt = (string)($s['gebDatum'] ?? '');
        $n = (int)($s['gebAenderungen'] ?? 0);
        $frei = in_array($contactId, $this->ints('pkGeburtstagFreigabe', ''), true);
        $gesperrt = false;
        if ($neu !== '' && $neu !== $alt) {
            if ($alt === '') {
                $s['gebDatum'] = $neu;
                $s['gebIndex'] = 1;
                $this->save($this->key($contactId), $s);
                $this->geburtstagIndex($contactId, '', $neu);
            } elseif ($n < 1 || $frei) {
                $s['gebDatum'] = $neu;
                $s['gebAenderungen'] = $frei ? 1 : $n + 1;
                $s['gebVorher'] = $alt;
                $s['gebGeaendert'] = date('c');
                $s['gebIndex'] = 1;
                $this->save($this->key($contactId), $s);
                $this->geburtstagIndex($contactId, $alt, $neu);
            } else {
                $gesperrt = true;
            }
        }
        if (!empty($s['gebDatum']) && empty($s['gebIndex'])) {
            // aeltere Konten einmalig in die Geburtstagsliste aufnehmen
            $s['gebIndex'] = 1;
            $this->save($this->key($contactId), $s);
            $this->geburtstagIndex($contactId, '', (string)$s['gebDatum']);
        }
        return ['datum' => (string)($s['gebDatum'] ?? ''), 'aenderungen' => (int)($s['gebAenderungen'] ?? 0), 'gesperrt' => $gesperrt];
    }

    /** Erlaubte Profilwerte (Sportarten, Schuhgroessen EU 20-52 in halben Schritten, Textilgroessen Kinder/Erwachsene). */
    public function profilWerte(): array
    {
        $schuh = [];
        for ($i = 40; $i <= 104; $i++) {
            $schuh[] = ($i % 2 === 0) ? (string)($i / 2) : (string)(($i - 1) / 2) . '.5';
        }
        return [
            'sport' => ['Handball', 'Leichtathletik', 'Laufen', 'Fußball', 'Volleyball', 'Basketball', 'Fitness', 'Andere'],
            'schuh' => $schuh,
            'textil' => ['104', '116', '128', '140', '152', '164', '176', 'XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL', '5XL'],
        ];
    }

    /** Profil (Sportarten, Groessen) aus dem Plugin-Speicher. */
    public function profil(int $contactId): array
    {
        $s = $this->load($this->key($contactId));
        $p = is_array($s['profil'] ?? null) ? $s['profil'] : [];
        return ['sport' => is_array($p['sport'] ?? null) ? array_values($p['sport']) : [], 'schuh' => (string)($p['schuh'] ?? ''),
            'oben' => (string)($p['oben'] ?? ''), 'hose' => (string)($p['hose'] ?? '')];
    }

    /** Profilangaben (Sportarten, Groessen) auf Wunsch loeschen; Verein und Geburtsdatum bleiben. */
    public function profilLoeschen(int $contactId): array
    {
        $s = $this->load($this->key($contactId));
        if (empty($s['seit'])) {
            return ['fehler' => 'Bitte melde dich zuerst beim Punktspiel an.'];
        }
        $s['profil'] = ['sport' => [], 'schuh' => '', 'oben' => '', 'hose' => '', 'geaendert' => date('c'), 'geloescht' => date('c')];
        $this->save($this->key($contactId), $s);
        return ['ok' => true];
    }

    /** Profil speichern; nur erlaubte Werte, unbekannte werden verworfen. */
    public function profilSpeichern(int $contactId, string $sport, string $schuh, string $oben, string $hose, string $geb = ''): array
    {
        $s = $this->load($this->key($contactId));
        if (empty($s['seit'])) {
            return ['fehler' => 'Bitte melde dich zuerst beim Punktspiel an.'];
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $geb, $g)) {
            $ok = (int)$g[1] >= 1900 && date('Y-m-d', (int)strtotime($geb)) === $geb && $geb <= date('Y-m-d');
            if (!$ok) {
                return ['fehler' => 'Bitte ein gültiges Geburtsdatum eintragen.'];
            }
            $alt = (string)($s['gebDatum'] ?? '');
            if ($alt === '') {
                $s['gebDatum'] = $geb;
            } elseif ($alt !== $geb) {
                $frei = in_array($contactId, $this->ints('pkGeburtstagFreigabe', ''), true);
                if ((int)($s['gebAenderungen'] ?? 0) >= 1 && !$frei) {
                    return ['fehler' => 'Das Geburtsdatum kannst du nur einmal ändern. Schreib uns dafür an online@sport39.de.'];
                }
                $s['gebVorher'] = $alt;
                $s['gebDatum'] = $geb;
                $s['gebAenderungen'] = $frei ? 1 : (int)($s['gebAenderungen'] ?? 0) + 1;
                $s['gebGeaendert'] = date('c');
            }
        }
        $w = $this->profilWerte();
        $sp = [];
        foreach (explode(',', $sport) as $x) {
            $x = trim($x);
            if ($x !== '' && in_array($x, $w['sport'], true) && !in_array($x, $sp, true)) {
                $sp[] = $x;
            }
        }
        // Einmal ausgefuellte Angaben koennen geaendert, aber nicht wieder geleert werden.
        $alt = is_array($s['profil'] ?? null) ? $s['profil'] : [];
        $neu = ['sport' => $sp, 'schuh' => in_array($schuh, $w['schuh'], true) ? $schuh : '',
            'oben' => in_array($oben, $w['textil'], true) ? $oben : '', 'hose' => in_array($hose, $w['textil'], true) ? $hose : ''];
        if (count($neu['sport']) === 0 && !empty($alt['sport']) && is_array($alt['sport'])) {
            $neu['sport'] = array_values($alt['sport']);
        }
        foreach (['schuh', 'oben', 'hose'] as $f) {
            if ($neu[$f] === '' && (string)($alt[$f] ?? '') !== '') {
                $neu[$f] = (string)$alt[$f];
            }
        }
        $neu['geaendert'] = date('c');
        $s['profil'] = $neu;
        $this->save($this->key($contactId), $s);
        return ['ok' => true];
    }

    /** Anschriften eines Kontakts als Vergleichsschluessel (PLZ + Strasse + Hausnummer). */
    public function anschriften(int $contactId): array
    {
        $out = [];
        $this->auth->processUnguarded(function () use ($contactId, &$out) {
            try {
                $list = pluginApp(ContactAddressRepositoryContract::class)->getAddresses($contactId);
                foreach ($list as $a) {
                    $a = $this->arr($a);
                    $str = (string)preg_replace('/stra(ss|\x{00DF})e|str\.?/iu', 'str', (string)($a['address1'] ?? ''));
                    $key = preg_replace('/[^A-Za-z0-9]/', '', (string)($a['postalCode'] ?? '') . $str . (string)($a['address2'] ?? ''));
                    if (strlen((string)$key) >= 6) {
                        $out[] = (string)$key;
                    }
                }
            } catch (\Throwable $e) {
            }
        });
        return $out;
    }

    /** Haben zwei Kontakte eine gemeinsame Anschrift? */
    public function gleicheAnschrift(int $a, int $b): bool
    {
        $lb = $this->anschriften($b);
        foreach ($this->anschriften($a) as $ka) {
            foreach ($lb as $kb) {
                if (preg_match('/^' . $ka . '$/i', $kb)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Automatisch alle Punkte an die Vereinskasse (an/aus). */
    public function setzeAuto(int $contactId, bool $an): bool
    {
        $s = $this->load($this->key($contactId));
        if (empty($s['seit'])) {
            return false;
        }
        $s['auto'] = $an;
        $s['autoGeaendert'] = date('c');
        $this->save($this->key($contactId), $s);
        return true;
    }

    /** Wahl im Konto: Sammelziel (zielId, leer = Verein allgemein) und Zustimmung zur Bestenliste im Verein. */
    public function setzeWahl(int $contactId, array $w): bool
    {
        $s = $this->load($this->key($contactId));
        if (empty($s['seit'])) {
            return false;
        }
        if (isset($w['zielId'])) {
            $s['zielId'] = substr((string)preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$w['zielId']), 0, 40);
            $s['zielGeaendert'] = date('c');
        }
        if (isset($w['bestenliste'])) {
            $s['bestenliste'] = !empty($w['bestenliste']);
            $s['bestenlisteGeaendert'] = date('c');
        }
        $this->save($this->key($contactId), $s);
        return true;
    }

    /** Vorname und erster Buchstabe des Nachnamens (Bestenliste im Verein). Leer, wenn kein Vorname hinterlegt ist. */
    public function kontaktKurz(int $contactId): string
    {
        $out = '';
        $this->auth->processUnguarded(function () use ($contactId, &$out) {
            try {
                $c = $this->contacts->findContactById($contactId);
                $vor = trim((string)($c->firstName ?? ''));
                $nach = trim((string)($c->lastName ?? ''));
                if ($vor !== '') {
                    $out = $vor . ($nach !== '' ? ' ' . mb_substr($nach, 0, 1) . '.' : '');
                }
            } catch (\Throwable $e) {
            }
        });
        return $out;
    }

    /** Gespeicherte Anmeldung eines Kontakts (leer = nicht angemeldet). */
    public function anmeldung(int $contactId): array
    {
        $s = $this->load($this->key($contactId));
        return empty($s['seit']) ? [] : $s;
    }

    /** Diagnose nur fuer Testkontakte: gespeicherte Relation-IDs und was Plenty dazu liefert. */
    public function diag(int $contactId): array
    {
        if (!in_array($contactId, $this->ints('psTestContacts', '2450'), true)) {
            return ['error' => 'nur Testkontakt'];
        }
        $s = $this->load($this->key($contactId));
        $out = ['rel' => $s['rel'] ?? [], 'v1' => [], 'v2' => [], 'liste' => null];
        $this->auth->processUnguarded(function () use ($contactId, $s, &$out) {
            foreach (($s['rel'] ?? []) as $pid => $id) {
                try {
                    $out['v1'][$pid] = $this->arr($this->relationsV1->getRelation((int)$id));
                } catch (\Throwable $e) {
                    $out['v1'][$pid] = 'Fehler: ' . $e->getMessage();
                }
                try {
                    $out['v2'][$pid] = $this->arr($this->relations->get((int)$id));
                } catch (\Throwable $e) {
                    $out['v2'][$pid] = 'Fehler: ' . $e->getMessage();
                }
            }
            try {
                $this->relationsV1->setFilters(['relationTargetId' => $contactId, 'relationTypeIdentifier' => 'contact']);
                $out['liste'] = $this->arr($this->relationsV1->listRelations());
            } catch (\Throwable $e) {
                $out['liste'] = 'Fehler: ' . $e->getMessage();
            }
        });
        return $out;
    }

    /** Eine Kontakt-Eigenschaft setzen (alte Relation entfernen, neue anlegen). */
    public function eigenschaftSetzen(int $contactId, int $pid, string $val): bool
    {
        if ($contactId <= 0 || $pid <= 0) {
            return false;
        }
        $key = $this->key($contactId);
        $s = $this->load($key);
        $rel = $s['rel'] ?? [];
        $err = [];
        $ok = false;
        $this->auth->processUnguarded(function () use ($contactId, $pid, $val, &$rel, &$err, &$ok) {
            if (!empty($rel[$pid])) {
                try {
                    $this->relationsV1->deleteRelation((int)$rel[$pid]);
                } catch (\Throwable $e) {
                    try {
                        $this->relations->delete((int)$rel[$pid]);
                    } catch (\Throwable $e2) {
                    }
                }
                unset($rel[$pid]);
            }
            if ($val === '') {
                $ok = true;
                return;
            }
            $id = $this->createRelation($pid, $contactId, $val, $err);
            if ($id > 0) {
                $rel[$pid] = $id;
                $ok = true;
            }
        });
        $s = $this->load($key);
        $s['rel'] = $rel;
        $this->save($key, $s);
        return $ok;
    }

    /** Legt die Eigenschaft am Kontakt an. Plenty akzeptiert je nach Version unterschiedliche Feldnamen. */
    private function createRelation(int $pid, int $contactId, string $val, array &$err): int
    {
        $variants = [
            ['relationTargetId' => $contactId, 'propertyId' => $pid, 'relationTypeIdentifier' => 'contact',
                'relationValues' => [['lang' => 'de', 'value' => $val]]],
            ['targetId' => $contactId, 'propertyId' => $pid, 'type' => 'contact',
                'values' => [['lang' => 'de', 'value' => $val]]],
            ['relationTargetId' => $contactId, 'propertyId' => $pid, 'relationTypeIdentifier' => 'contact',
                'relationValues' => [['lang' => 'de', 'value' => $val, 'description' => '']]],
        ];
        $msgs = [];
        try {
            $r = $this->arr($this->relationsV1->createRelation($variants[0]));
            if (!empty($r['id'])) {
                return (int)$r['id'];
            }
            $msgs[] = 'Alt: keine ID';
        } catch (\Throwable $e) {
            $msgs[] = 'Alt: ' . $e->getMessage();
        }
        foreach ($variants as $i => $data) {
            try {
                $r = $this->arr($this->relations->create($data));
                if (!empty($r['id'])) {
                    return (int)$r['id'];
                }
                $msgs[] = 'V' . ($i + 1) . ': keine ID';
            } catch (\Throwable $e) {
                $msgs[] = 'V' . ($i + 1) . ': ' . $e->getMessage();
            }
        }
        $err[] = 'Eigenschaft ' . $pid . ': ' . implode(' | ', $msgs);
        return 0;
    }

    /* ---------------- Speicher ---------------- */

    private function load(string $key): array
    {
        try {
            if (!$this->storage->doesObjectExist(self::PLUGIN, $key)) {
                return [];
            }
            $obj = $this->storage->getObject(self::PLUGIN, $key);
            $data = json_decode((string)$obj->body, true);
            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function save(string $key, array $data)
    {
        $this->storage->uploadObject(self::PLUGIN, $key, json_encode($data), false, ['content-type' => 'application/json']);
    }
}
