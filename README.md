# IPSDanfossECL 0.9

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

## Verständliche Statusseite und vollständiger Modulbestand (0.8)

Die Live-Übersicht zeigt Fernwärme, Fußbodenheizung, Warmwasser, Führungskreis,
Reglerausgänge, Verbrauch, Zeitprogramme und Alarmstatus in getrennten Bereichen.
Alle Register sind zusätzlich nach ihrer Funktionsgruppe aufklappbar, mit
Wert, Rohwert, Qualität, Bedeutung und Variablen-ID. Nicht gelesene Daten
sind keine Nullwerte. Der Gesamtanalyseexport enthält zusätzlich alle
nicht bereits in den nativen Adressinstanzen enthaltenen Variablen unter der
Modulinstanz und verifizierte bestehende Verbrauchsvariablen. Große Modul-JSONs
werden per Referenz ausgewiesen, nicht redundant kopiert; beliebige String-
Inhalte werden aus Datenschutzgründen nicht exportiert.

## Fernwärmeverbrauch mit vorhandenen Variablen (0.8)

Die zwei bisherigen berechneten Float-Variablen bleiben erhalten. Es werden
keine neuen Verbrauchs-IDs erzeugt, keine Archive oder Profile verändert und
keine Skripte oder Ereignisse gelöscht. Installationsvorschlag: Archiv 17597,
PNU 6014 / Zähler 55983, heute 59458 (Skript 21940), gestern 12046 (Skript 54388).
Die Funktion ist standardmäßig deaktiviert. Alle IDs und die Zeitzone sind
konfigurierbar; beim Aktivieren werden Zählerzuordnung, kWh-Layout (Typ 0/2),
Skalierung 0,1, Logging und die passiven Float-Ziele geprüft.

* Heute: frischer Zählerstand minus letzter archivierter Zählerstand an der
  heutigen lokalen Mitternachtsgrenze.
* Gestern: Differenz der letzten archivierten Zählerstände an den beiden
  Mitternachtsgrenzen. Keine Stundenmittelwerte, kein pauschales 24h-Intervall.
* Zeitpunkte stammen aus den Rohdaten. Ohne Messung genau um Mitternacht wird
  der letzte vorhandene Stand verwendet (Abtast-/Zeitzuordnungsunsicherheit).
  Fehlende/sehr alte Grenzwerte (>48h), Zählerrückgänge, widersprüchliche Daten
  oder auf 10.000 Datensätze begrenzte Abfragen werden nicht als 0 kWh ausgegeben.
  Bei einer ungültigen Periode bleibt der bisherige Wert dieser Zielvariable
  unverändert und der Status zeigt den Grund.
* Zunächst **Verbrauchsvorschau erstellen**. In der JSON-Variable stehen
  Ziel-IDs, bisherige und berechnete Werte, Grenzstände und Ereignisstatus.
  Anschließend beide alten Skriptereignisse manuell deaktivieren (nicht löschen)
  und die Verbrauchsauswertung aktivieren. Alte Skripte auch nicht manuell
  ausführen oder über andere externe Ereignisse starten. Aktive Ereignisse
  unter den Zielvariablen oder ihren Skripten blockieren die Übernahme.
* Eigener Timer alle 60 Sekunden. Nur die beiden explizit ausgewählten passiven
  Float-Variablen werden aktualisiert; keine Modbus-Schreibbefehle. Vorschau und
  Gesamtanalyse verändern diese Werte nicht. Zurückwechseln: Modul-Auswertung
  deaktivieren, anschließend die alten Skriptereignisse wieder aktivieren.

## Alte Verbrauchsskripte endgültig entfernen (0.9)

Wenn die beiden bisherigen Berechnungsskripte nach erfolgreicher Übernahme
manuell gelöscht wurden, fordert das Modul eine ausdrückliche Bestätigung.
Vorher Sicherung erstellen, externe Skripte/Ereignisse und Verweise auf die
alten Skripte prüfen und veraltete Schreiber beenden. Die Zielvariablen und
ihre IDs unbedingt behalten. Verbrauchsauswertung zunächst deaktivieren,
die Option **Alte Berechnungsskripte endgültig entfernt – keine weiteren
Schreiber (manuell geprüft)** auswählen, Einstellungen übernehmen und
Verbrauchsvorschau erstellen. Erst bei korrekten Werten wieder aktivieren.
Die alte Skript-ID darf als Nachweis konfiguriert bleiben (oder 0 sein, falls
die Auswahl in Symcon leer ist). Bestehende ausgewählte Skripte müssen wie
bisher direkt zur jeweiligen Zielvariable gehören. Aktive Ereignisse unter
den Zielvariablen oder ihren direkten Skripten blockieren weiterhin.
Keine automatische Löschung, keine Änderungen an bestehenden Referenzen.
Externe Schreiber sind vom Betreiber zu prüfen; der Modulcheck kann sie
nicht vollständig erkennen. Die Gesamtanalyse meldet Verbrauchsfehler auch
in der übergeordneten Hinweis-Liste.

## Bestandsübernahme (0.7)

Bestehende Modbus-Adressinstanzen werden bereits über das ausgewählte Gateway
gelesen; eine zweite Instanz pro Adresse ist nicht nötig. Die Übernahme verschiebt
die **vollständige native Adressinstanz** in die Modulinstanz, nicht ihre einzelnen
Variablen. IDs, Kinder, archivierte Werte, Verknüpfungen und die Modbus-Konfiguration
bleiben bestehen. Keine Modbus-Schreibbefehle, keine automatische Löschung.

1. Symcon-Sicherung vor der Übernahme erstellen. Unter „Bestehende Danfoss-Instanzen
   übernehmen“ den alten Danfoss-Ordner auswählen. Falls erforderlich die
   Übernahme bisher schreibfähiger Instanzen ausdrücklich erlauben; dies erhält
   ihre bisherige Schreibkonfiguration, schaltet aber nichts.
2. Einstellungen übernehmen. „Übernahmeplan erstellen (nur prüfen)“ drücken.
   Die JSON-Variable **Übernahmeplan (JSON)** listet konkrete Instanz- und
   Variablen-IDs, ursprüngliche Eltern, Konflikte und Schreibfähigkeit.
3. Den geprüften Plan innerhalb von 15 Minuten ausdrücklich ausführen.
   Änderungen am Plan oder an der Konfiguration sperren die Ausführung.
   Doppelte Leseadressen, kollidierende Idents, Testinstanzen und andere
   Gateways werden nicht übernommen. S6 wird weiterhin nicht als
   Heizungsrücklauf ausgewertet.
4. Links, Alexa/RoomsCatalog, Skripte (besonders pfadbasierte Zugriffe),
   Visualisierungen und Heizungsdiagnose überprüfen. Nur vorhandene
   Modbusinstanzen werden verschoben; sonstige Objekte bleiben an ihrem Ort.
   Eine Rücknahme ist über das Übernahmejournal möglich, solange alte Eltern
   bestehen und die Instanzen unverändert sind. Keine Kategorien automatisch löschen.
   Ist eine alte Kategorie nach der Prüfung wirklich leer, kann sie manuell
   entfernt werden; damit entfällt die Rücknahme an diesen Pfad.

## Live-Datenkorrektur (0.6)

- PNU 3995–3997: geschätzte Motorpositionen werden im Anzeige-Bereich 0–100 %
  ausgewertet. Das ECL Tool liefert eine Katalog-Obergrenze von 78,13 %, die
  von tatsächlich beobachteten ECL-Anzeigen überschritten wird. Die ursprüngliche
  Definition bleibt unverändert; dies ist keine Freigabe zur Ventilansteuerung.
- Die geschätzten Motorpositionen werden mit Quelle und Qualitätsstatus als
  Anlagensignale exportiert. Geschützte Testinstanzen werden nicht erneut zur
  manuellen Anlage angeboten.
- Kein neuer Vollscan nötig. Bestehende Instanzen und Einstellungen bleiben bestehen.

## Kompakter Gesamtanalyseexport (0.5)

Symcon begrenzt String-Variablen auf 1024 KiB; auch der Ausgabepuffer des
Konfigurationsdialogs kann bei 1.048.576 Bytes abbrechen. Beim vollständigen
Vollscan kann das ungekürzte JSON mit mehrfach enthaltenen Katalogdaten diese
Grenze überschreiten. Version 0.5 verwendet daher einen kompakten JSON-Export
(Schema 3) mit einem Sicherheitslimit von 900.000 Bytes. Enthalten bleiben
alle aktuellen gecachten Messwerte, nativen Lese-/Schreibdefinitionen,
Variablen-IDs, Zeitprogramme, Analyse-/Anlagensignale, ausgewählten
Archive und der Prüfstatus jedes PNU mit letztem Prüfwert. Der vollständige
statische Katalog, vorgeschlagene Registerkonfigurationen und alle einzelnen
Prüfversuche bleiben in ihren eigenen JSON-Variablen. Sie werden nicht noch
einmal in den Gesamtbericht kopiert.

Im Konfigurationsformular **Gesamtanalyse für ChatGPT (JSON) erstellen**
drücken. Der Dialog meldet nur noch den Status und die Größe; das vollständige
kompakte JSON steht in der String-Variable **Gesamtanalyse für ChatGPT (JSON)**.
Die neue Variable **Gesamtanalyse Exportstatus** zeigt Zeitstempel, Größe
und Erfolg an. Der alte Export wird bei einem neuen Exportversuch durch
eine eindeutige Statusmeldung ersetzt; bei einem Fehler bleibt kein alter
Bericht als scheinbar aktueller Bericht stehen. Falls auch der kompakte
Bericht zu groß ist, meldet der Export dies ausdrücklich und verweist auf
die getrennten JSON-Variablen.

Nach Update von 0.4 ist kein erneuter Vollscan nötig. Die angelegten
Adressinstanzen und der Prüfbericht bleiben unverändert.

## Korrektur des Vollscans (0.4)

Ein auf echter Hardware beobachtetes Verhalten der nativen Modbus-Adressinstanz
ist, dass `VariableUpdated` nach einer erneuten Abfrage mit unverändertem Wert
nicht zwingend steigt. Version 0.3 konnte dadurch gültige, konstante Werte
fälschlich verwerfen. Ein erfolgreicher Funktionsrückgabewert allein genügt
nicht als Nachweis eines frischen Messwerts.

Version 0.4 erzeugt **für jeden Bestätigungsversuch eine eigenständige,
zunächst leere Testinstanz**. Die beiden erwarteten gültigen Antworten pro
Funktionscode müssen beide über eine neu aktualisierte native Wertvariable
nachgewiesen werden; ein identischer Messwert ist zulässig. Beim Wechsel der
Lesefunktion wird ebenfalls eine neue Testinstanz verwendet. Der Prüfverlauf
enthält Versuch und temporäre ID. Alle Testobjekte außer dem bestätigten, der
übernommen wird, werden wie zuvor geschützt bereinigt. Eine nicht sicher
löschbare Instanz bleibt unter Schutz erhalten.

Nach dem Update von 0.3 **Vollscan starten / fortsetzen** erneut drücken. Ein
abgeschlossener alter Scan startet neu; ein pausierter älterer Scan mit
temporärem Objekt muss zunächst zurückgesetzt werden. Die veralteten
Ablehnungen sperren die manuelle Registeranlage nicht mehr. Nach dem Abschluss
wird zusätzlich der vollständige Analyseexport automatisch frisch erzeugt,
damit der zuvor gespeicherte JSON-Text nicht mit dem neuen Scan verwechselt wird.

## Automatischer Vollscan (ab 0.3)

Nach dem Modulupdate Gateway und P330.15-Bestätigung kontrollieren, Änderungen
übernehmen und **Vollscan starten / fortsetzen (alle Register)** drücken.
Die bestehende PNU-Auswahlliste muss nicht geändert werden.

- Der Vollscan berücksichtigt alle 828 eindeutigen PNUs des Katalogs (831
  Definitionen). 652 PNUs besitzen eine eindeutig lesbare Definition; S6
  bleibt im Interesse der Datenqualität ausgeschlossen. Netzwerk-, Befehls-,
  reservierte und nicht eindeutig dokumentierte Register bleiben Metadaten.
- Bestehende gültige Quellen werden übernommen, nicht verändert. Bei mehreren
  numerischen Kindern hat das native `Value`-Ident Vorrang; zusätzlich
  umgerechnete Variablen bleiben erhalten. Bei mehreren Adressinstanzen wird
  nur eine eindeutig gültige Quelle verwendet. Wenn mehrere aktuell gültig
  sind, bleibt die Zuordnung mehrdeutig.
- Pro Test ein neues, zunächst verstecktes natives Leseobjekt mit Poller 0;
  höchstens eine aktive Prüfung und ein expliziter Lesevorgang pro Timer-Tick
  (3 Sekunden). Zwei unabhängig erzeugte, frische, dekodierbare Werte pro Lesefunktion sind nötig,
  auch bei einem echten Nullwert. Bei Bedarf wird FC03 statt FC04 (bzw.
  umgekehrt) getestet. Fehlende Antwort ist nicht gleichbedeutend mit
  einem defekten oder nicht eingebauten Bauteil.
- Nicht antwortende bestehende Adressen können eine separat geprüfte
  alternative Leseinstanz erhalten. Die ursprüngliche Adresse, ihre ID,
  Kinder und Archive bleiben unverändert. Neu bestätigte Instanzen werden
  sichtbar und regelmäßig gelesen (relevante Live-Signale ca. 60 Sekunden,
  sonst stündlich, abhängig von der Auswertungseinstellung).
- Nicht bestätigte temporäre Testobjekte werden verworfen. Bevor ein
  vollständig nicht antwortendes Objekt gelöscht wird, muss ein anderer,
  unabhängig abgefragter Referenzfühler frisch antworten. Veränderte,
  referenzierte, verlinkte oder archivierte Testobjekte bleiben geschützt;
  sie werden im JSON als solche gekennzeichnet. Automatisch gelöscht
  werden ausschließlich eindeutig diesem Scan zugehörige temporäre Objekte.
- M-Bus-Werte werden erst nach Prüfung von Adresse und Datensatztyp 0–3
  angelegt. Nicht bestätigte Zählerlayouts werden dokumentiert, aber nicht
  blind abgefragt. Keine M-Bus-Suche oder Regler-Schreibbefehle.
- Bei fehlenden frischen Referenzwerten, Profilkonflikt, Gatewaywechsel oder
  Konfigurationsfehler wird der Vollscan pausiert. Das Gleiche gilt bei
  Übernahme von Einstellungen bzw. einem Neustart. Start/Fortsetzen nimmt
  die gespeicherte Prüfung wieder auf. Reset verwirft die laufende Prüfung
  (wenn sicher möglich nur ihr temporäres Objekt); vorhandene und bereits
  bestätigte Instanzen bleiben erhalten. Nach Abschluss kann ein neuer Lauf
  gestartet werden, um nicht bestätigte Register erneut zu prüfen.
- Der Scan benötigt je nach Zahl der Antworten mehrere Stunden; die
  Variable **Vollscan Fortschritt** zeigt den Stand. **Vollscan Ergebnisse
  (JSON)** enthält sämtliche Zustände, Antwortversuche, Funktionscodes,
  Zeiten und IDs. Der Gesamtexport enthält denselben Prüfbericht.
- Das Gesamt-JSON enthält seit 0.3 zusätzlich bis zu 48 Stunden
  Stundenaggregate vorhandener relevanter Archive. S6-Archivdaten sind
  ausdrücklich nicht zur Heizungsanalyse freigegeben. Keine automatische
  Änderung von Archivlogging oder Heizungsreglern.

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

Im Konfigurationsformular auf **Gesamtanalyse für ChatGPT (JSON) erstellen**
klicken. Der identische JSON-Text wird in der String-Variable **Gesamtanalyse für
ChatGPT (JSON)** gespeichert; bei großen Ausgaben den Wert dieser Variablen kopieren
oder `echo IPSECL_ExportAnalysis($InstanzID);` in einem lokalen Skript ausführen.

Der Export enthält Modulkonfiguration, aktuelle Auswertung, vollständigen Registerplan,
Identität, Zeitprogramme, Begrenzer, Alarme, Anlagensignale, sämtliche nativen
Adressinstanzen am ausgewählten Gateway einschließlich ihrer Lese-/Schreibdefinitionen,
Instanzstatus, Werte und Aktualisierungszeitpunkte sowie eine Katalogzusammenfassung (vollständige Definitionen in der separaten Variable).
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
  VariableUpdated, Poller sowie Instanzstatus. Mehrere zugleich gültige Quellen sind mehrdeutig.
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
PHP 8.4: Lint, Modelltests, Exporttests und simulierte Discovery-Tests.
Die Tests prüfen auch FC04/FC03-Fallback, echte Nullwerte, unveränderte Werte ohne erneuten Variablen-Zeitstempel, Quellenauswahl,
Pausierung bei Verbindungsverlust sowie Schutz bestehender/referenzierter
Objekte. Keine Installation oder Live-Abfrage am tatsächlichen Symcon-Regler
erfolgt. Vor der ersten Vollprüfung bestehende Live-Werte kontrollieren.
