# Fertigmelder

Ein Fertigmelder pro Gerät: Jede Instanz überwacht ein Haushaltsgerät (Waschmaschine, Trockner,
Spülmaschine, Kaffeemaschine …) über die Leistungsmessung eines HomeMatic- oder HomeMatic-IP-Aktors
und meldet Start und Ende per Alexa.

## Funktionen

- Zuverlässige Erkennung von Start und Ende mit Start-/Stoppschwelle und Verzögerung
- Mindestlaufzeit gegen Fehlstarts, Toleranz für kurze Leistungsspitzen (z. B. Knitterschutz)
- Vorlagen für Waschmaschine, Trockner, Wärmepumpentrockner, Spülmaschine, Kaffeemaschine
- Automatische Suche von POWER, ENERGY_COUNTER und STATE über alle Kanäle eines HM/HmIP-Aktors
- Alexa-Ausgabe über das Modul **Echo Remote**: beliebig viele Echos, je Echo eigene Lautstärke,
  danach automatische Wiederherstellung der vorherigen Lautstärke
- Wahlweise Sprachausgabe auf den gewählten Echos oder Ankündigung mit Gong im ganzen Haushalt
- Ansagetexte mit Platzhaltern (Laufzeit, Verbrauch, Kosten, Uhrzeit, voraussichtliches Ende)
- Erinnerungen in einstellbarem Abstand, bis quittiert wird
- Ruhezeit (z. B. 22–7 Uhr): Meldung verwerfen oder danach nachholen
- Quittieren per WebFront/Visualisierung, Türkontakt, Ausschalten oder automatisch nach X Minuten
- Statistik: Laufzeit, Energie, Kosten je Durchgang, Anzahl Durchgänge, voraussichtliches Ende
  (Mittel der letzten 5 Läufe)
- Optionales eigenes Skript bei Start/Fertig (z. B. Push-Nachricht, Telegram)

## Voraussetzungen

- IP-Symcon ab 6.0
- HomeMatic-Socket mit eingerichtetem Mess-Aktor (z. B. HM-ES-PMSw1-Pl) oder HomeMatic-IP-Aktor
- Für Alexa: Modul **Echo Remote** aus dem Module Store, mit eingerichteten Echo-Geräten

## Installation

1. Den Ordner `IPSymconFertigmelder` in den Modul-Ordner von IP-Symcon kopieren
   - Linux / SymBox: `/var/lib/symcon/modules/`
   - Windows: `C:\ProgramData\Symcon\modules\`
   - macOS: `/Library/Application Support/Symcon/modules/`
2. IP-Symcon-Dienst neu starten (oder in der Modulverwaltung neu laden).
   Alternativ den Ordner in ein eigenes Git-Repository legen und dessen URL in der Modulverwaltung eintragen.
3. Neue Instanz anlegen: **Fertigmelder** (je Gerät eine Instanz).

## Einrichtung

1. **Gerätetyp** wählen: Schwellwerte und Texte werden vorbelegt.
2. **HomeMatic-Aktor** wählen (beliebiger Kanal des Geräts) und **Variablen automatisch suchen** klicken.
   Leistung, Energiezähler und Schaltzustand werden eingetragen.
3. Unter **Alexa-Ansage** die Echo-Geräte hinzufügen und je Gerät die Lautstärke einstellen
   (0 = Lautstärke nicht verändern).
4. **Änderungen übernehmen**, dann mit **Fertigmeldung testen** prüfen.

## Erkennung

| Status | Bedeutung |
|---|---|
| Aus | Leistung unter „Gerät aus“-Schwelle |
| Bereit | Gerät im Standby |
| Läuft | Leistung war mindestens *Start-Verzögerung* lang über der *Startschwelle* |
| Fertig | Leistung war mindestens *Stopp-Verzögerung* lang unter der *Stoppschwelle* |

- Läuft ein Gerät kürzer als die **Mindestlaufzeit**, gilt es als Fehlstart: keine Meldung, kein Zähler.
- Steigt die Leistung in der Ende-Phase nur kurz an (kürzer als **Spitzen ignorieren**), läuft die
  Ende-Erkennung weiter. Länger anhaltende Leistung bedeutet: das Programm läuft noch.
- Laufzeit wird vom Start bis zum tatsächlichen Absinken der Leistung gerechnet, nicht bis zur Meldung.

### Startwerte der Vorlagen

| Gerät | Start | Ende | Mindestlaufzeit |
|---|---|---|---|
| Waschmaschine | ≥ 15 W für 60 s | < 4 W für 5 min | 10 min |
| Trockner | ≥ 100 W für 60 s | < 20 W für 3 min | 10 min |
| Wärmepumpentrockner | ≥ 50 W für 60 s | < 10 W für 4 min | 15 min |
| Spülmaschine | ≥ 15 W für 60 s | < 3 W für 10 min | 20 min |
| Kaffeemaschine | ≥ 500 W für 5 s | < 20 W für 1 min | 1 min |

Tipp: Eigene Werte findet man am schnellsten über das Archiv der POWER-Variable eines kompletten Durchgangs.
Die Spülmaschine braucht oft eine lange Stopp-Verzögerung, weil die Trocknungsphase kaum Strom zieht.

Hinweis HM-ES-PMSw1-Pl: Der Aktor sendet Leistungswerte nur bei Änderung und zyklisch.
Der Fertigmelder prüft deshalb zusätzlich alle 15 Sekunden selbst, damit das Ende auch ohne neue
Messwerte rechtzeitig erkannt wird.

## Platzhalter in Ansagetexten

| Platzhalter | Beispiel |
|---|---|
| `{name}` | Waschmaschine |
| `{dauer}` | 1 Stunde und 25 Minuten |
| `{energie}` | 0,85 (kWh) |
| `{kosten}` | 30 Cent / 1 Euro 20 |
| `{start}` | 14:05 |
| `{uhrzeit}` | 15:30 (Ende) |
| `{ende}` | 15:35 Uhr (voraussichtlich, für den Start-Text) |
| `{seit}` | 20 Minuten (für Erinnerungen) |

Beispiel: `Die {name} ist fertig. Sie lief {dauer} und hat {kosten} Strom verbraucht.`

## Variablen

| Ident | Name | Typ |
|---|---|---|
| Status | Status (Aus/Bereit/Läuft/Fertig) | Integer |
| Runtime | Laufzeit in Minuten | Integer |
| StartTime | Gestartet | Zeitstempel |
| ExpectedEnd | Voraussichtliches Ende | Zeitstempel |
| EndTime | Zuletzt fertig | Zeitstempel |
| Energy | Energie des Durchgangs (kWh) | Float |
| Cost | Kosten des Durchgangs (€) | Float |
| Cycles | Anzahl Durchgänge | Integer |
| AnnouncementsEnabled | Ansagen aktiv (schaltbar) | Boolean |
| Acknowledge | Quittieren (schaltbar) | Integer |

## PHP-Befehle

```php
FMELD_Acknowledge(int $InstanceID): bool        // Fertigmeldung quittieren
FMELD_Speak(int $InstanceID, string $Text): bool // Text sofort auf den Echos ausgeben
FMELD_TestAnnouncement(int $InstanceID): bool   // Fertigmeldung mit Beispielwerten
FMELD_GetState(int $InstanceID): int            // 0 Aus, 1 Bereit, 2 Läuft, 3 Fertig
FMELD_SimulatePower(int $InstanceID, float $Watt) // Messwert simulieren (Test)
```

## Eigenes Skript

Im ausgewählten Skript stehen folgende Werte bereit:
`$_IPS['FM_EVENT']` (Start/Finished), `$_IPS['FM_INSTANCE']`, `$_IPS['FM_NAME']`, `$_IPS['FM_TEXT']`,
`$_IPS['FM_DURATION']` (Sekunden), `$_IPS['FM_ENERGY']` (kWh), `$_IPS['FM_COST']` (€).

```php
<?php
if ($_IPS['FM_EVENT'] === 'Finished') {
    VISU_PostNotification(12345 /* Visualisierung */, $_IPS['FM_NAME'], $_IPS['FM_TEXT'], 'Ok', 0);
}
```

## Fehlersuche

Im Debug-Fenster der Instanz werden alle Schwellwert-Übergänge, Statuswechsel und Ansagen protokolliert.
Mit **Leistung simulieren** lassen sich Abläufe auch ohne laufendes Gerät durchspielen.
