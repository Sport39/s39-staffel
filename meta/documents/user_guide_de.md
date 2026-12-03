# S39 Staffelpreise

Rechnet Staffelpreise im Warenkorb über alle Größen (Varianten) eines Artikels zusammen.

Beispiel: Staffel „ab 10 Stück“ – ein Verein bestellt 4× S, 3× M und 5× L desselben Trikots.
Plenty rechnet je Größe (4, 3, 5 → kein Staffelpreis). Mit diesem Plugin zählt die Gesamtmenge (12 → Staffelpreis für alle drei Positionen).

Zusätzlich kopiert das Plugin beim Anlegen eines Auftrags vom Kunden hochgeladene Dateien (Auftragsmerkmale vom Typ „Datei“, z. B. Vereinslogos) in die Auftragsdokumente („Externe Dokumente“). So können sie in E-Mail-Vorlagen unter „Dynamische Anhänge » Externe Dokumente“ mitgesendet werden.

## Einstellungen
- **Staffelpreise über alle Größen zusammenrechnen**: Ja/Nein
- **Hochgeladene Dateien in die Auftragsdokumente kopieren**: Ja/Nein
- **Ausführliches Protokoll**: schreibt jeden Lauf ins Log (Daten » Log, Plugin S39Staffel). Nur zur Fehlersuche einschalten.

## Hinweise
- Es werden die normalen Verkaufspreise/Staffelpreise des Artikels verwendet, inkl. Kundenklasse, Land und Währung.
- Artikelsets werden nicht angefasst.
- Greift keine Staffel (mehr), rechnet Plenty wieder wie gewohnt.

## Mitgliederpreis Shop (Punktspiel)
Plenty nimmt für die Kundenklasse „Punktspiel-Mitglied“ immer den Mitgliederpreis (VK 19 = UVP × 0,8), auch wenn der normale Shop-Preis günstiger ist. Deshalb gilt VK 19 nur an der Kasse. Für den Shop pflegt das Plugin einen eigenen Verkaufspreis „Mitgliederpreis Shop“:
- Mitgliederpreis günstiger als der normale Shop-Preis (so, wie ihn ein Gast sieht, inkl. Sale) → „Mitgliederpreis Shop“ = Mitgliederpreis
- sonst → „Mitgliederpreis Shop“ wird gelöscht, das Mitglied zahlt den normalen Preis.

Läuft alle 15 Minuten seitenweise über alle Varianten mit VK 19, danach wieder von vorn. Protokoll: Daten » Log, „S39Staffel: Mitgliederpreis …“.

Einstellungen: Modus (Aus / Nur prüfen / Umstellen), Verkaufspreis-ID Quelle (19) und Ziel (Mitgliederpreis Shop), Vergleichs-Kundenklasse (0 = Gast), Herkunft (1), Mandant, Lieferland, Seiten pro Lauf.

Diagnose (nur lesen): `/rest/s39staffel/mitgliederpreis?variationId=…`

## Punktspiel: Vereinswahl bei der Anmeldung

- **Punktspiel-Anmeldung (Vereinswahl):** *Aus*, *Test* (nur die Test-Kontakt-IDs dürfen speichern) oder *An*.
- Routen: `GET /rest/s39staffel/punktspiel/vereine` (Partnervereine aus den Teamshop-Kategorien, 6 Stunden zwischengespeichert, `?neu=1` lädt neu), `GET /rest/s39staffel/punktspiel` (Status des angemeldeten Kunden), `POST /rest/s39staffel/punktspiel` mit `verein` (Kategorie-ID oder `nicht`), `freitext`, `agb=1`.
- Partnerverein gewählt: Kundenklasse wird *Punktspiel-Mitglied* (Mitgliederpreis). „Mein Verein ist nicht dabei“: Klasse *ohne Partnerverein* (nur Punkte). Die Klasse wird nur bei Kontakten in den eingestellten Klassen geändert (Standard 1 und 5), Teamsport und Verbandskunden bleiben unberührt.
- Die Wahl steht im Plugin-Speicher (`punktspiel/kontakte/<Kontakt-ID>.json`) und zur Ansicht in den Kontakt-Eigenschaften 144 „Punktspiel Verein“ und 145 „Punktspiel Verein (Freitext)“.

## Punktspiel: Punktekonto (ab Version 0.8.0)

- Eigene Tabelle `PunkteBuchung` (wird beim Bereitstellen angelegt).
- Neue Aufträge (Typ Auftrag) angemeldeter Teilnehmer bekommen Punkte: volle Euro Warenwert (ohne Versand und Gutscheinkäufe, nach Rabatten) × „Punkte je vollem Euro“. Status „vorgemerkt“.
- Freischaltung nach „Tage bis zur Freischaltung“ – ohne Zeitplan: beim Aufruf des Kontos oder über `/rest/s39staffel/punktspiel/lauf`. Storniert = keine Punkte, noch nicht versendet = 7 Tage später erneut.
- Gutschriften (Typ 4) zu einem Auftrag ziehen Punkte anteilig ab.
- Bei der Freischaltung bekommt der gewählte Partnerverein den eingestellten Anteil (Mannschaftskasse).
- Willkommenspunkte einmalig bei der Anmeldung; Verfall nach „Verfall nach Monaten ohne Einkauf“.
- Nur Aufträge mit erlaubter Herkunft (referrerId) zählen; Marktplätze bleiben draußen.
- Im Modus „Test“ gilt alles nur für die Test-Kontakte.

## Punktspiel: Punkte einlösen (ab Version 0.9.0)
- Einlösen ab 500 Punkten in Schritten von 5 €, höchstens die Hälfte des Warenwerts.
- Vorlage ist die Gutschein-Kampagne aus *pkEinloesenVorlage* (Standard 29 „Punktspiel 5 €“: Aktionsgutschein, Festbetrag 5 €, mehrere Codes, einmalige Einlösung, nur Einzelbestellungen, Mindestbestellwert 10 €, alle Kategorien außer 54 Gutschein, Mandanten Standard und Sport39.de, Klassen Onlinekunde und Punktspiel-Mitglied). Für 10 €, 15 € … legt das Plugin beim ersten Bedarf eine Kopie mit gleichen Filtern und Mindestbestellwert = 2 × Wert an („Punktspiel 10 €“ usw.). Die Zuordnung steht in `punktspiel/kampagnen.json`. **Vorlage nicht löschen.** Änderungen an den Filtern der Vorlage gelten nur für neu angelegte Stufen.
- `POST /rest/s39staffel/punktspiel/einloesen {euro, warenkorb}`: erzeugt einen Einmal-Code (PS…), zieht die Punkte sofort ab und legt den Code in den Warenkorb (warenkorb=0: Code für die Kasse).
- Nicht genutzte Codes werden nach *pkEinloesenMinuten* (Standard 120) gesperrt, die Punkte gehen zurück (beim Kontoaufruf und im Lauf). `POST …/einloesen/zurueck {code}` nimmt einen Code sofort zurück.
- Diagnose (Testkontakt im Testmodus): `GET /rest/s39staffel/punktspiel/kampagne`.
- Ab 0.9.3: Das Plugin legt eine Stufen-Kopie nur an, wenn es die Filter der Vorlage vollständig lesen und übertragen kann (sonst Fehlermeldung, keine Kopie). Alternativ feste Zuordnung in *pkEinloesenStufen*, z. B. `10:31,15:32`.
- Ab 0.9.4: Stufen 10–50 € sind als eigene Kampagnen 30–38 angelegt (Kopien von 29 mit gleichen Filtern, Mindestbestellwert = 2 × Wert) und im Plugin hinterlegt. Mehr als 50 € je Einkauf gibt es nicht.
- Ab 0.9.5: Rückgabe einer Bestellung mit eingelösten Punkten bucht die eingelösten Punkte anteilig zurück (erstatteter Warenwert / Warenwert des Auftrags).
- Ab 0.9.6: Wird eine Bestellung mit eingelösten Punkten storniert (Status 8.x), gehen die eingelösten Punkte beim nächsten Kontoaufruf zurück.
- Ab 0.9.7: Vorgemerkte Kaufpunkte einer stornierten Bestellung werden beim nächsten Kontoaufruf sofort als „storniert“ ausgebucht (nicht erst nach 30 Tagen).
- Ab 0.9.8: Der Punktspiel-Lauf startet automatisch alle 15 Minuten (Cron „PunkteCron“): fällige Punkte freischalten, abgelaufene Einlöse-Codes sperren und Punkte zurückgeben. Letzter Lauf steht in `punktspiel/lauf.json`; `GET /rest/s39staffel/punktspiel/lauf` zeigt ihn („zu frueh“ + letzter), wenn er weniger als 5 Minuten her ist.
- Ab 0.9.9: Newsletter-Punkte (Einstellung `pkNewsletter`, Standard 200): einmal je Kunde, sobald ein Newsletter-Empfänger mit der E-Mail des Kontos per Double-Opt-in bestätigt ist (Prüfung beim Kontoaufruf). Auch wer schon vor der Punktspiel-Anmeldung bestätigt hatte, bekommt sie. Konto liefert `newsletterPunkte` (schon bekommen) und `newsletterWert`.

### Punktspiel-Aktionen (ab 1.0.0)

In den Einstellungen gibt es 10 Felder **Punktspiel-Aktion 1–10**. Je Feld eine Aktion im Format

`von;bis;Faktor;gilt für;Titel`

- **von/bis:** Datum JJJJ-MM-TT, beide Tage einschließlich. „bis“ darf leer bleiben (offen).
- **Faktor:** `x2`, `x3` … (Mehrfachpunkte) oder `+300` (Extrapunkte je Stück).
- **gilt für:** `alle` · `kat:12,34` (inkl. Unterkategorien) · `marke:Asics,Kempa` (Groß/klein egal) · `art:22072` (Artikel-ID) · `var:356408` (Varianten-ID) · `verein:476` (Mitglieder dieses Partnervereins, z. B. Erfolgswoche).
- **Titel:** erscheint im Shop und im Punkteverlauf.

Beispiele:
- `2026-12-01;2026-12-24;x2;alle;Doppelte Punkte im Advent`
- `2027-01-15;2027-02-15;x2;kat:123;Doppelte Punkte auf Hallenschuhe`
- `2026-12-01;;+300;art:22072;+300 Bonuspunkte`
- `2027-03-01;2027-03-07;x2;verein:476;Erfolgswoche Barleber HC`

Mehrere passende Aktionen: der höchste Faktor zählt, Extrapunkte werden addiert. Die Zusatzpunkte stecken in der Einkaufsbuchung („Einkauf 12345 (inkl. +38 Aktionspunkte: …)“) und werden wie normale Kaufpunkte vorgemerkt, freigeschaltet, bei Rückgabe anteilig und bei Storno ganz abgezogen. Maßgeblich ist das Bestelldatum. Gutscheinkäufe zählen nicht; Rabatte werden anteilig auf die Artikel verteilt.

Shop: `GET /rest/s39staffel/punktspiel/aktion?v=Varianten-IDs` liefert die aktiven Aktionen und je Variante Faktor/Extrapunkte (für die Anzeige auf Artikelseite und im Warenkorb).

Lauf: `GET /rest/s39staffel/punktspiel/lauf` zeigt jetzt `quelle` und `letzterCron` (Zeitpunkt des letzten automatischen Laufs).

Ab 1.0.1: Weil Plugin-Crons in Set 37 bisher nicht starten (auch Mitgliederpreis und Lieferzeit nicht), wird der Punktspiel-Lauf zusätzlich bei jedem neuen Auftrag und bei jedem Aufruf eines Punktekontos angestoßen (höchstens alle 5 Minuten). `quelle` im Lauf zeigt, wer ihn zuletzt gestartet hat (cron, auftrag, konto, rest).

### Takt (ab 1.1.0) – Ersatz für die Crons

Plugin-Crons starten in Set 37 nicht. `GET /rest/s39staffel/takt` erledigt bei jedem Aufruf höchstens einen fälligen Job: Punktspiel-Lauf, Lieferzeit (alle 15 Min., täglich ab 3 Uhr Volllauf), Mitgliederpreis (alle 15 Min.). Jobs mit Modus „Aus“ tun nichts. Sperre 3 Minuten, solange ein Job läuft. `?nur=stand` zeigt nur, wann welcher Job zuletzt lief. Die Adresse muss regelmäßig aufgerufen werden (z. B. alle 5 Minuten durch einen Cronjob auf dem Strato-Server oder einen Taktgeber im Shop).

### Zusatzaktionen (ab 1.2.0)

- **Abholung im Laden:** Online-Bestellung (Herkunft 1) mit Versandprofil „Abholung/Selbstabholer“ bekommt `pkAbholPunkte` (Standard 50) zusätzlich, eingerechnet in die Einkaufsbuchung („inkl. +50 Aktionspunkte: Abholung im Laden“). Erkennung über `pkAbholProfile` (IDs) oder, wenn leer, über den Profilnamen mit „abhol“.
- **Geburtstag:** `pkGeburtstag` (Standard 250) einmal je Kalenderjahr, gutgeschrieben beim Kontoaufruf am Geburtstag oder bis 30 Tage danach (Geburtstag aus dem Kundenkonto). Konto liefert `geburtstag` {bekannt, gebucht, punkte}.
- **Stempelkarte:** je freigeschaltetem Einkauf ab `pkStempelMin` (50 €) ein Stempel, je `pkStempelAnzahl` (5) Stempel `pkStempelPunkte` (250), ab 1.4.0 je Saison (1.7.–30.6., Bestelldatum zählt). Konto liefert `stempelkarte` {stempel, offen (noch vorgemerkt), ziel, punkte, ab, karten}.
- **Mannschaftskasse:** 2 % jetzt nur auf die Einkaufspunkte (Warenwert × 2), nicht auf Aktions-/Abholpunkte.

### Freunde werben (ab 1.3.0)

- Jeder Teilnehmer hat einen Werbe-Code (Kontakt-ID + Prüfzahl, z. B. `2450x412`), Konto liefert `werben` {code, punkte, geworben}. Link im Shop: `/punktspiel/?w=CODE`.
- Wer sich mit dem Code **zum ersten Mal** beim Punktspiel anmeldet (`POST /rest/s39staffel/punktspiel` mit `werber`), wird dem Werber zugeordnet. Eigener Code zählt nicht.
- Sobald der erste Einkauf des Geworbenen freigeschaltet ist (30 Tage, ohne Rückgabe), bekommen beide `pkWerben` (100) Punkte. Nur Neukunden: Kundenkonto höchstens `pkWerbenNeuTage` (30) vor der Anmeldung angelegt; sonst Vermerk ohne Punkte.
- Schutz: Der erste Einkauf muss nach Retouren mindestens `pkWerbenMin` (20 €) Warenwert haben, sonst zählt erst ein späterer Einkauf. Gleiche Anschrift wie der Werber gibt keine Punkte. Je Werber höchstens `pkWerbenMax` (20) Gutschriften pro Jahr, danach Meldung in „Auffällig“.
- Schutz gegen Punkte ohne Einkauf (1.13.2): Einlösen und Übertragen an die Mannschaftskasse erst nach dem ersten freigeschalteten Einkauf. Geburtstagspunkte nur, wenn der Geburtstag mindestens 30 Tage nach der Anmeldung liegt. Veranstaltungen: optionales Zeitfenster (von/bis) fürs Einchecken per QR-Code; das Scannen der Clubkarte durch Mitarbeiter geht den ganzen Tag.
- Nur Privatpersonen (1.14.0): Teilnehmen und Punkte sammeln können nur Kontakte der Klassen aus `pkPrivatKlassen` (0,1,5). Vereins-, Firmen- und Verbandskonten (Klassen 2, 3, 4) sammeln keine Punkte; der Ansprechpartner eines Vereins sieht die Mannschaftskasse ohne Teilnahme.
- Aktionen (1.14.1): Extrapunkte („+300“) gelten je Aktion einmal pro Bestellung, nicht je Stück. Aktions- und Coupon-Punkte zusammen höchstens `pkZusatzMaxProzent` (30) % des Warenwerts. Im Controllcenter höchstens x10 bzw. +5000.
- Vereinswechsel: ein gewählter Partnerverein bleibt `pkVereinWechselTage` (182) Tage, danach ist ein Wechsel möglich. Ohne Partnerverein kann jederzeit einer gewählt werden.
- Täglicher Lauf (im Takt, einmal pro Tag): Geburtstagspunkte werden automatisch gebucht (optional Mail, `pkGeburtstagMail` aus/newsletter/alle, Standard newsletter), Punkte verfallen automatisch, 3 Monate vor dem Verfall geht einmal eine Erinnerungsmail raus (Warteschlange, 20 Mails je Lauf alle 15 Minuten).
- Auftrag nach der Bestellung geändert: bei der Freischaltung werden die Punkte an den aktuellen Warenwert angepasst.
- Freischaltung: 30 Tage ab Warenausgang (Statushistorie, erster Status 7.x), nicht ab Bestelldatum.
- Retouren: Gutschriften ziehen die Punkte des Einkaufs anteilig ab, inklusive Aktions-, Coupon- und Abholpunkten; bei bereits freien Punkten auch den Anteil der Mannschaftskasse. Stempelkarte, Abzeichen und Freunde werben zählen nur den Warenwert nach Retouren.
- Nicht geprüft wird: gleiche Anschrift (laut Konzept gewünscht, noch offen).

### Saison-Stempelkarte, Geburtsdatum, Anschriftsprüfung (ab 1.4.0)
- **Stempelkarte je Saison** 1.7.–30.6.: 5 Einkäufe ab 50 € = 250 Punkte. Volle Karten der Vorsaison werden noch nachgebucht. Konto liefert zusätzlich `saison` und `bis`.
- **Geburtsdatum nur einmal änderbar:** Das erste bekannte Geburtsdatum wird beim Punktspiel gespeichert. Eine Änderung im Kundenkonto wird einmal übernommen, danach gilt das gespeicherte Datum (`geburtstag.gesperrt` = true). Auf Antrag: Kontakt-ID in `pkGeburtstagFreigabe` eintragen, Datum im Kontakt ändern, Kunde ruft Konto auf, ID wieder entfernen.
- **Freunde werben:** Haben Werber und Geworbener eine gemeinsame Anschrift (PLZ + Straße + Hausnummer), gibt es keine Punkte; Eintrag im Log „Freunde werben abgelehnt (gleiche Anschrift)“.

### Lieferzeit-Prüfbericht (ab 1.4.2)
- `GET /rest/s39staffel/takt?nur=lieferzeit` zeigt, was die Lieferzeit-Automatik umstellt bzw. im Modus „Nur prüfen“ umstellen würde: Zahlen des letzten Volllaufs (täglich ab 3:00), Zahlen seit dem Volllauf und die letzten 40 Beispiele (Variante, Artikel, Nummer, von/auf). Hintergrund: Plugin-Infos landen nicht im Plenty-Log, solange dort keine Protokollierung für das Plugin eingeschaltet ist.

### Vereinsbausteine (ab 1.5.0)
- **Punkte an die Mannschaftskasse:** `POST /rest/s39staffel/punktspiel/ueberlassen {punkte}` (0 = alle). Unwiderruflich, Buchung `ueberlassen` (Kunde minus, Verein plus).
- **Automatisch alles an den Verein:** `POST /rest/s39staffel/punktspiel/auto {an:1|0}`. Nach jeder Freischaltung werden alle freien Punkte übertragen.
- **Sammelziel:** Einstellung `pkVereinZiele` („VereinsID;Titel;Punkte“, mehrere mit |). Später kann auch der Verein selbst pflegen.
- **Rangliste:** `GET /rest/s39staffel/punktspiel/rangliste` (öffentlich, 10 Min. zwischengespeichert). Alle Partnervereine mit Punkten in der laufenden Saison (1.7.–30.6.), sortiert nach gesammelten Punkten. Ausblenden über `pkVereinAus`.
- **Einladungslink:** `https://www.sport39.de/punktspiel/?v=VereinsID`. Verein ist bei der Anmeldung vorausgewählt; `pkVereinLink` (100) Punkte beim ersten freigeschalteten Einkauf, nur wenn kein Freunde-werben-Werber dahinter steht.
- **Einlösen durch den Verein:** Ansprechpartner in `pkVereinKontakte` („VereinsID:KontaktID“). Im Konto sieht er die Kasse und erstellt ab `pkVereinMin` (2.500) Punkten in 5-€-Schritten einen Code (gültig `pkVereinCodeTage`, 180 Tage) für die nächste Vereinsbestellung. Voraussetzung: Vorlage-Kampagne `pkVereinVorlage`. Je Betrag wird eine Kopie angelegt.
- Konto liefert `verein` {punkte, saison, sammler, deinBeitrag, ziel, platz, auto, link} und `kasse` (nur Ansprechpartner).

## Punktspiel: Monatsauswertung für die Buchhaltung (ab 1.7.0)

Am Tag `pkAuswertungTag` (Standard 5) jedes Monats schickt der Takt eine Mail an `pkAuswertungMail` (Standard buchhaltung@sport39.de) mit der Auswertung des Vormonats, als Tabelle in der Mail und als CSV-Datei (Excel) im Anhang. Erster Monat: `pkAuswertungAb` (Standard 2027-01). Inhalt nur Summen (keine Kundendaten): vergebene Punkte nach Herkunft (online, Laden) und Aktion, Abzüge (Retoure, Verfall, Korrektur), Einlösungen, Übertragungen an Vereine und der Bestand am Monatsende mit der offenen Verpflichtung in Euro (100 Punkte = 1 EUR) als Grundlage für die Rückstellung.

Test (nur Testkontakte im Testmodus): `GET /rest/s39staffel/punktspiel/auswertung?monat=JJJJ-MM` (JSON, `&format=csv` als Datei), `POST /rest/s39staffel/punktspiel/auswertung/senden {monat, an}` (Testmail).
