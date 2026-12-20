# Fertigmelder für IP-Symcon

Erkennt anhand der Leistungsaufnahme, wann Waschmaschine, Trockner, Spülmaschine & Co. fertig sind,
und sagt das über Alexa an, mit frei wählbaren Echo-Geräten und eigener Lautstärke je Echo.

Unterstützte Messaktoren:

| Aktor | System | Messkanal |
|---|---|---|
| HM-ES-PMSw1-Pl | HomeMatic (Funk) | Kanal 2 (POWER, ENERGY_COUNTER), Schalter Kanal 1 |
| HmIP-PSM / HmIP-PSM-2 | HomeMatic IP | Kanal 6 (POWER, ENERGY_COUNTER), Schalter Kanal 3 |
| HmIP-BSM, HmIP-FSM, HmIP-FSM16 usw. | HomeMatic IP | Messkanal über die automatische Suche |
| Jede andere Leistungsvariable in W | beliebig | Variable manuell wählen |

Dokumentation des Moduls: [Fertigmelder/README.md](Fertigmelder/README.md)
