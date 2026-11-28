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
