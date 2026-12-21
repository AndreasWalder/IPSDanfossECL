# IPSDanfossECL 0.2

Eigenständiges, passives Modul für IP-Symcon >= 8.1 und Danfoss ECL Comfort 310 mit
Applikationsschlüssel **P330.15**. Kein Wechsel der Regelstrategie, keine Modbus-
oder KNX-Schreibbefehle. Unabhängig von IPSAdaptiveHeating 0.23.

## Installation und erste Inbetriebnahme

1. ZIP entpacken; der Ordner `IPSDanfossECL` mit `library.json` und dem gleichnamigen
   Modulunterordner muss unterhalb des Symcon-Modulverzeichnisses liegen (lokale
   Modulinstallation entsprechend der Symcon-Dokumentation). Alternativ den
   Inhalt in ein Git-Repository übernehmen und im Modul-Control als URL eintragen.
2. Instanz **IPSDanfossECL** erstellen. Im Konfigurationsformular das bereits
   vorhandene ModBus Gateway Danfoss wählen. Das Gateway und die Geräteadresse
   werden nicht automatisch geändert.
3. Änderungen übernehmen und auf „Live-Daten auswerten / Registerplan aktualisieren“
   klicken. Zunächst werden ausschließlich vorhandene native Lesevariablen
   ausgewertet. Das Modul schreibt intern nur eigene Anzeigevariablen.
4. Geräte-/Applikationsdaten und Registerplan überprüfen. Die P330.15-Bestätigung
   gilt für die ausgewählte Anlage. Bei einer vom Regler erkannten anderen
   Applikation werden P330.15-Werte gesperrt.
5. Optional: PNU-Liste bearbeiten oder die vorausgewählten Register nutzen.
   Erst nach Bestätigung von Gateway und Applikation „Bis zu 12 ausgewählte
   fehlende Leseinstanzen anlegen“ klicken. Neue Adressinstanzen werden als
   Kinder des Moduls mit Schreibfunktion 0 angelegt. Bestehende Adressen werden
   nicht ersetzt, skaliert, gelöscht oder zum Archiv hinzugefügt. Nach jedem
   Durchgang die nativen Instanzstatus und Werte prüfen; dann bei Bedarf
   erneut anlegen. Nicht jedes dokumentierte Register antwortet auf jeder
   Firmware. Wenn eine teilweise neue Instanz fehlschlägt, wird ihre Abfrage
   nach Möglichkeit deaktiviert und ihre ID im Ergebnis angegeben.
6. Im JSON `Anlagensignale für IPSAdaptiveHeating` sind Signalname, PNU, Quelle,
   normalisierter Wert, Qualität und Zeitstempel enthalten. Eine weitere
   Anpassung von IPSAdaptiveHeating ist **noch nicht enthalten**; die bestehende
   Version und ihre Archive bleiben unverändert.

## Zuordnung der Referenzinstallation (Beispiel)

Die folgenden IDs dienen nur als Orientierung und werden nicht fest im Modul hinterlegt:

| Objekt | IP-Symcon-ID |
| --- | ---: |
| Vorhandenes ModBus Gateway Danfoss | 27526 |
| S4 Vorlauf Heizkreis (Variable) | 46944 |
| S6 Rücklauf Heizkreis (Variable; Fühler nicht verifiziert) | 24303 |

Modbus-Geräteadresse im bestehenden Gateway: 15. Die Verbindungseinstellungen,
IP-Adressen, Zugangsdaten und Messwerte werden nicht eingecheckt.

## Gesamtanalyse als ein JSON (ab 0.2)

Im Konfigurationsformular auf **Gesamtanalyse für ChatGPT (JSON) erstellen und anzeigen**
klicken. Der identische JSON-Text wird in der String-Variable **Gesamtanalyse für
ChatGPT (JSON)** gespeichert; bei großen Ausgaben den Wert dieser Variablen kopieren
oder `echo IPSECL_ExportAnalysis($InstanzID);` in einem lokalen Skript ausführen.

Der Export enthält Modulkonfiguration, aktuelle Auswertung, vollständigen Registerplan,
Identität, Zeitprogramme, Begrenzer, Alarme, Anlagensignale, sämtliche nativen
Adressinstanzen am ausgewählten Gateway einschließlich ihrer Lese-/Schreibdefinitionen,
Instanzstatus, Werte und Aktualisierungszeitpunkte sowie den kompletten Katalog.
Nicht erstmals aktualisierte Variablen liefern keinen fälschlichen Nullwert.
Für ausgewählte relevante Temperatur-, Sollwert-, Pumpen- und Zählerquellen enthält
der Export zusätzlich bis zu sieben Tage Tagesarchive (max. acht Tagesdatensätze
pro Quelle, max. 48 Quellen), sofern bereits ein Archivlogging existiert.
Archivwerte bleiben in der nativen Variablenskalierung und können historische
Fehlerwerte enthalten. Der Export legt nichts an und löst keine Modbus-Abfrage aus.
Er enthält keine Socket-/Netzwerkkonfiguration, Zugangsdaten oder nativen Stringwerte.
Exportierte Live-Messdaten sind zur persönlichen Analyse bestimmt, nicht zur Veröffentlichung.

## Was integriert ist

- 831 ECL-Tool-Definitionen, 56 Gruppen und 828 eindeutige PNUs im Katalog.
  Doppelte Definitionen sind erhalten, aber nicht automatisch zugeordnet.
  Keine tatsächlichen Konfigurationswerte aus der exportierten ECL-Datei.
- Erkennung vorhandener ModBus-Adressinstanzen über das gewählte Gateway
  (keine Namensheuristik), Abgleich von PNU, Datentyp, Faktor, Byte-/Wortreihenfolge,
  VariableUpdated, Poller sowie Instanzstatus. Doppelte Quellen sind mehrdeutig.
- PNU = Modbus-Adresse + 1. FC04 standardmäßig, wahlweise FC03 für neue Adressen.
- Fühler, Sollwerte, Heizkurve, Regelkreise, Zeitprogramme (drei Perioden pro Tag),
  Ferienprogramm-Metadaten, Optimierung, Begrenzung, Alarmmasken, Fühlerüberwachung,
  Relais, Triacs, Hand-/Override-Status, geschätzte Ventilposition, Geräteidentität,
  M-Bus und Erweiterungsmodule. Die Darstellung nicht eindeutig dokumentierter
  Parameter bleibt generisch, anstatt eine Bedeutung zu erfinden.
- 32-Bit-Zähler aus zwei Registern (High Word zuerst), Gültigkeit abhängig von
  M-Bus-Adresse und Datensatztyp. Datensatztyp 1/3 Energie in MWh statt kWh.
  Typ 4 sowie typabhängige erweiterte Werte verbleiben zunächst ohne Live-Auswertung.
- Fehlende, alte, mehrdeutige, manuell abgefragte und fehlerhafte Quellen
  werden gekennzeichnet, niemals als Nullwerte ersetzt.
- Datensatz 10206 (S6) wird vorsorglich nicht als verifizierter Rücklauffühler behandelt;
  der Rohwert 19200 darf weder als 192 °C noch via fehlerhafter Skalierung
  als 19,2 °C in die Heizungsanalyse gelangen.
- Keine automatische Pumpenanimation auf Basis nicht verifizierter Relais.
  Generische P330-Ausgangskandidaten: P1/R1, P2/R2, P5/R5, P8/ECA32 R8.
  Diese müssen mit dem ECL-Livebild abgeglichen werden. Relaisstatus ist
  kein echter Durchfluss- oder Drehrichtungsnachweis.
- Ein generischer Export der Parameterdefinitionen ist im Modul als JSON
  verfügbar. `config/generate_catalog.py` reproduziert den Katalog aus
  einem lokalen ECL Tool Export, ohne dessen Ist-/Sollwerte zu veröffentlichen.
  Kein automatischer M-Bus-Scan, keine Alarmquittierung, keine Änderung von
  Netzwerkparametern.

## Quellen und ausgewerteter Stand

- Danfoss ECL Comfort 310, P330 Betriebsanleitung, AQ120086463710de-000601,
  besonders P330.15 und die allgemeinen elektrischen Anschlüsse:
  https://assets.danfoss.com/documents/latest/238551/AQ120086463710de-000601.pdf
- Danfoss Kommunikationsbeschreibung AQ074886472234de-000601 (August 2022):
  https://assets.eshop-live.com/11815_e7ffeeb0e6b0621a4aeee9a09e9cdcf2_de.pdf
- Home Assistant Custom Integration:
  https://github.com/k3mpaxl/ecl310-hacs
  (Stand fbe71d6c2526ca9eac65dfa9d375138bb3a3e1d8)
  sowie zugehöriges Python-Modbus-Modell:
  https://github.com/k3mpaxl/ecl310-modbus
  (Stand f89e7efd893ffbfe4b171631091f26b5d2ffed87).
  Analysiert: Adressierung, Profile, Eingänge, Ausgangs-/Übersteuerungsmodell,
  Zeitprogramme, Begrenzer, Geräteidentität. Die dort aufgeführten sieben
  A-Profile enthalten kein P330.15-Profil. Der hiesige Profilkatalog stammt
  daher aus dem ECL Tool Export, nicht aus einer Übernahme eines A-Profils.
  Kein fremder Quellcode übernommen.
- Symcon Modbus-Referenz und Datentypen:
  https://www.symcon.de/de/service/dokumentation/modulreferenz/geraete/modbus-rtu-tcp/
  https://www.symcon.de/en/service/documentation/module-reference/devices/modbus-rtu-tcp/templates/
- P330.15-Parameterdefinitionen ohne Ist-Einstellungen, Messwerte,
  Gerätekennungen oder Netzwerkdaten einer konkreten Installation.

## Teststand

`python3 tests/validate.py`: Katalog, Struktur, Einheiten, Offset,
Wochentagsbereiche, JSON-Dateien sowie statische Lese-Sicherheitsprüfung.
PHP-Tests und PHP-Lint sind als GitHub Actions
vorbereitet, konnten in der Arbeitsumgebung ohne PHP-Laufzeit noch nicht
ausgeführt werden. Keine Installation oder Live-Abfrage am tatsächlichen
Symcon-Regler erfolgt. Vor einer produktiven Registeranlage zuerst PHP-Lint und
Tests ausführen und zunächst den reinen Auswertemodus verwenden.
