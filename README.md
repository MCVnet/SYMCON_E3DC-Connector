# E3/DC Connector für IP-Symcon

Der E3/DC Connector bindet ein einzelnes Hauskraftwerk oder eine E3/DC-Farm mit bis zu zwei konfigurierten Hauskraftwerken an IP-Symcon an. Live-Daten, Zubehör, Tageswerte und unterstützte Steuerbefehle laufen über **lokales RSCP**. Der Connector enthält eine animierte Energiefluss-Kachel und kann eine bearbeitbare Ansicht aus nativen IPSView-Elementen erstellen.


## Beispielansichten

Die folgenden Abbildungen zeigen den Konfigurator und die Sperrzeitenverwaltung mit fiktiven Daten.

![Konfigurator mit fünf Geräteübersichten](docs/konfigurator-demo.png)

![Lade- und Entladesperrzeiten mit zwei fiktiven Zeitfenstern](docs/sperrzeiten-demo.png)

## Einrichtung ab Version 1.1

Der Konfigurator, der RSCP-Splitter und die Geräteinstanzen bilden den empfohlenen Einstieg. Die bisherige **E3/DC Connector**-Instanz bleibt für bestehende Installationen verfügbar.

1. In der Symcon-Modulverwaltung das Repository `https://github.com/MCVnet/SYMCON_E3DC-Connector` mit dem Zweig `main` hinzufügen.
2. **E3/DC Connector - Konfigurator** anlegen. Über seine Gateway-Konfiguration den **E3/DC Connector - Splitter** öffnen. Falls noch keine Verbindung besteht, einen Splitter anlegen und dem Konfigurator als Gateway zuordnen.
3. Im Splitter Betriebsart, Geräte-IP, lokalen RSCP-Benutzer, Passwort und Verschlüsselungsschlüssel eintragen. Im Farmbetrieb gilt standardmäßig Port 5034 für den Farmcontroller und 5033 für Einzelgeräte. Zweites Farmgerät und abweichende Anmeldung am Einzelgeräte-Port des Farmmasters sind optional.
4. Einstellungen übernehmen. Mit **Geräte im LAN suchen** lassen sich anhand der gespeicherten RSCP-Anmeldung Geräte suchen. Eindeutige Treffer werden ins Formular eingetragen und durch **Änderungen übernehmen** gespeichert. Im Splitter stehen außerdem **RSCP-Verbindungen testen** und **Jetzt auslesen** zur Verfügung.
5. Im **E3/DC Connector - Konfigurator** auf **Nach Geräten suchen** klicken. Die fünf Hauptzeilen **Energieübersicht und Visualisierung**, **Batterien**, **Wallboxen**, **Leistungsmesser** und **Wechselrichter** mit dem Zusatz **- Übersicht** legen auf Wunsch jeweils eine Anlagenübersicht an. Unter jeder Hauptzeile lassen sich die einzelnen Geräte separat anlegen. Die Hierarchie dient der Auswahl im Formular. Symcon legt die gewählten Instanzen nebeneinander an.
6. Prüfe **Messwerte aktuell**, die Leistungswerte und die Variable **Energiefluss**. Alle Variablen liegen direkt unter der jeweiligen Messinstanz.

Der Splitter fragt jedes konfigurierte Ziel zentral ab. Mehrere Messinstanzen teilen sich die Antworten. Die Energieübersicht und Visualisierung sowie die Batterieübersicht nutzen im Farmbetrieb die Werte des Farmcontrollers. Die Übersichten für Zubehör zeigen die Werte je Ziel und Index. Leistungsmesser werden nicht zu einer Summe kombiniert, da Messbereiche sich überschneiden können. Zubehördetails werden standardmäßig alle 300 Sekunden gelesen, wenn eine passende Übersicht oder Einzelinstanz angelegt ist. Neue oder umgestellte Übersichten werden bei der nächsten Live-Abfrage berücksichtigt. Fehlt das Geräteinventar, startet der Splitter die Zubehörsuche automatisch, sobald eine Übersicht sie benötigt. Bei einem Detailintervall von 0 startet die Abfrage über **Details jetzt auslesen**.

Unter **Energieübersicht und Visualisierung → Visualisierung** kannst du das Farbschema und eigenes CSS für die Energiefluss-Kachel einstellen. **IPSView Energiefluss anlegen oder erneuern** erzeugt unter **Visualisierung** nach der ersten erfolgreichen Live-Abfrage eine dunkle, bearbeitbare Energiefluss-Ansicht. Beim Erneuern bleibt die Objekt-ID der vom Modul erzeugten Ansicht erhalten und ihre Vorlage wird ersetzt. Der Gesamtverbrauch lässt sich in Hausverbrauch und Zusatzverbrauch aufteilen. Bei leerem Zählerfeld verwendet der Splitter einen eindeutig erkannten RSCP-Zusatzverbrauchszähler (Zählertyp 4). Starte dafür **Nach Geräten suchen** und anschließend bei Bedarf **Details jetzt auslesen**. Eine manuell gewählte Watt-Variable hat Vorrang. Erneuere die IPSView, wenn sich die Zählerzuordnung ändert. Unter **Solarprognose** kann eine vorhandene numerische Symcon-Variable mit der Tagesprognose in kWh gewählt werden. Die Prognose wird bei der Live-Aktualisierung übernommen. Ist die Quelle ungültig, zeigt **Solarprognose verfügbar** den Fehler an. Tageswerte und automatische Batteriekapazitätsabfrage sind in der bisherigen Connector-Instanz verfügbar. Die Aufteilung auf neue Geräteinstanzen übernimmt bestehende Variablen-IDs und Archive nicht automatisch.

### Batteriesteuerung und Sperrzeiten

Schreibbefehle sind standardmäßig aus. In der jeweiligen Batterieinstanz zuerst **Lokale RSCP-Schreibbefehle freigeben** übernehmen.

1. Unter **Lade- und Entladesperrzeiten** das Ziel wählen und **Sperrzeiten vom Gerät lesen** anklicken. Die Batterieübersicht zeigt bei **Farm – alle Geräte** die Einträge beider konfigurierten Einzelgeräte.
2. Eine eindeutige Beschreibung eingeben, **Laden** oder **Entladen** wählen und die Wochentage, das Zeitfenster und den Status einstellen. Mit unterschiedlichen Beschreibungen sind mehrere Zeitfenster am selben Tag möglich.
3. **Sperrzeit speichern** anklicken. Eine vorhandene Beschreibung wird auf dem ausgewählten Gerät aktualisiert. Andere Einträge bleiben erhalten. Der Connector liest die Liste nach dem Schreiben erneut vom Gerät und meldet das Ergebnis pro Ziel.
4. Zum Entfernen unter **Vorhandene Sperrzeit zum Löschen auswählen** den Eintrag und das angezeigte Gerät prüfen und **Sperrzeit löschen** bestätigen. In der Farmübersicht wird jeder Geräteeintrag einzeln gelöscht. Wenn ein Gerät nicht antwortet, bleiben die Einträge des erreichbaren Geräts sichtbar. Gemeinsames Schreiben ist dann gesperrt.

Die Funktion benötigt RSCP V2 und passende Schreibrechte. Der Status **Sperrzeit aktiv** gilt für den einzelnen Eintrag. Der globale Geräteschalter für die Anwendung aller Sperrzeiten wird durch das Speichern eines Eintrags nicht geändert. Ob das E3/DC-Webportal lokal geschriebene Einträge in seiner Farmansicht anzeigt, ist für diesen Stand noch nicht verifiziert.

### Zusätzliche Gerätevariablen

In jeder Geräteinstanz lässt sich unter **Zusätzliche Variablen** die Option **Gerätedetails, Phasenwerte und RSCP-Rohdaten** einschalten. Standardmäßig erscheinen die Grundwerte. Bei aktivierter Option werden verfügbare Phasenwerte einzeln angelegt und die dekodierte RSCP-Antwort als JSON bereitgestellt. Die nächste Detailabfrage übernimmt die Auswahl, **Details jetzt auslesen** startet sie manuell. Beim Abschalten bleiben vorhandene Variablen für Archive erhalten und werden ausgeblendet.

### Batteriekapazität der Übersicht

Im Konfigurator ist die Hauptzeile **Batterien - Übersicht** die Batterieübersicht der Farm. In den darunter aufgeführten Batterieinstanzen **Hauptgerät** und **Zweites Farmgerät** jeweils die gesamte installierte Kapazität des betreffenden Hauskraftwerks in kWh eingeben. Der Farmcontroller zeigt die Summe, sobald beide Geräte einen eindeutigen positiven Wert haben. Für ein Einzelgerät wird die konfigurierte Kapazität des Hauptgeräts angezeigt.

## Voraussetzungen

- IP-Symcon ab **9.0** und ein vom Symcon-Server erreichbares E3/DC-Gerät mit lokalem RSCP.
- Ein für RSCP berechtigtes Konto und der am Gerät eingestellte RSCP-Verschlüsselungsschlüssel. Das Benutzerpasswort und der Verschlüsselungsschlüssel sind getrennte Werte.
- Für die native IPSView-Ansicht ein eingerichteter IPSView Designer. Die Vorlage verwendet Steuerelemente und ein Datenformat von **IPSView 6.5**.
- Die vom Gerät gelieferten Daten und erlaubten Schreibbefehle hängen von Modell, Firmware, Betriebsart und Benutzerrechten ab. Das E3/DC one wurde mit dem Connector erfolgreich im Einzelbetrieb und in einer Farm mit zwei E3/DC one getestet. Weitere Modelle können einen anderen Funktionsumfang liefern.

## Bestehende Installationen mit der bisherigen Connector-Instanz

Die folgenden Abschnitte beschreiben die bisherige Instanz **E3/DC Connector** und ihre Skripte. Wer auf die Geräteinstanzen umstellt, kann die vorhandene Instanz für ihre Archive behalten und die regelmäßige Abfrage dort deaktivieren, sobald der Splitter läuft. Für benannte Sperrzeiten mit mehreren Zeitfenstern die RSCP-V2-Funktion der neuen Batterieinstanzen verwenden. Version 1.2 blockiert ältere V1-Schreibbefehle, wenn V2-Sperrzeiten vorhanden sind oder ihr Bestand nicht sicher gelesen werden kann. Geräte, die V2 ausdrücklich als nicht unterstützt melden, können V1 weiter nutzen.

1. In der Symcon-**Modulverwaltung** das Repository `https://github.com/MCVnet/SYMCON_E3DC-Connector` hinzufügen. Der Entwicklungszweig ist `main`.
2. Im Objektbaum eine Instanz **E3/DC Connector** erstellen und **Instanz aktiv** einschalten.
3. Unter **Anlage und RSCP-Verbindung → RSCP-Zugangsdaten** die lokale RSCP-Verbindung aktivieren. Für das Offline-Konto lautet der Benutzer `local.user`. Benutzerpasswort und RSCP-Schlüssel übernehmen.
4. Die Betriebsart passend zur Anlage wählen und die IP-Adresse eintragen. Für die automatische Suche die Zugangsdaten zuerst speichern.
5. **RSCP-Verbindungen testen** und **Jetzt auslesen** ausführen. Der Verbindungsstatus und die Live-Werte stehen im Objektbaum. **Dokumentation auf GitHub** in der Instanz öffnet diese Anleitung.

### Einzelgerät

**Betriebsart → Einzelgerät (Standalone)** wählen und unter **Hauptgerät oder Farmcontroller (IP)** die Geräte-IP eingeben. Das Gerät wird über den Einzelgeräte-Port abgefragt, standardmäßig **5033**. Farmgeräte- und Farmcontroller-Einstellungen werden in dieser Betriebsart ignoriert. Wenn das Konto `local.user` am Einzelgerät abgewiesen wird, können die vom Gerät unterstützten Zugangsdaten in der gemeinsamen **RSCP-Anmeldung** eingetragen werden.

Bei der LAN-Suche wird in dieser Betriebsart nur der Einzelgeräte-Port geprüft. Wenn mehrere Geräte gefunden werden, die gewünschte IP vorgeben. Die Variablen für das Einzelgerät und den Energiefluss erscheinen direkt unter der Instanz.

### Farm

**Betriebsart → Farm** wählen. Den Farmmaster als Hauptgerät setzen und das weitere Hauskraftwerk unter **Zweites Farmgerät** eintragen. Die Suche prüft Einzelgeräte-Port und Farmcontroller-Port getrennt. Eine eindeutige Zuordnung wird übernommen. Mit **Jetzt auslesen** kannst du die bereits eingetragenen Adressen auch ohne erneute Suche prüfen.

| RSCP-Endpunkt | Standardport | Zweck |
| --- | --- | --- |
| Farmcontroller am Farmmaster | 5034 | Live-Gesamtwerte und Tagessummen der Anlage |
| Farmmaster als Einzelgerät | 5033 | Eigene Leistung, Batterie, Wechselrichter und Zubehör |
| Zweites Farmgerät | 5033 | Eigene Messwerte und Zubehör dieses Geräts |

Die Verbindung zum Farmmaster auf Port 5033 ist optional. Unter **RSCP-Zugangsdaten → Farmmaster als Einzelgerät** können Portal-E-Mail und Portalpasswort für diese **lokalen Leseabfragen** hinterlegt werden. Der Connector nutzt dafür den eingetragenen RSCP-Schlüssel. Für den Farmcontroller und das zweite Farmgerät gilt das gemeinsame RSCP-Konto.

**Automatisch** verwendet die vorhandene Gerätezuordnung. Bei der LAN-Suche sind zwei Antworten allein kein Hinweis darauf, dass die Geräte gemeinsam eine Farm bilden. Für abweichende Ports, Docker-Netze oder VLANs lassen sich unter **Erweiterte Verbindungseinstellungen** Suchnetz und Ports angeben. Die Suche arbeitet mit IPv4-/24-Netzen.

## Messwerte und Objektbaum

Der Connector legt seine Variablen direkt unter der Instanz ab. Beim Update versucht er, bestehende Modulvariablen und IPSView-Medien aus der bisherigen Ordnerstruktur mit ihren Objekt-IDs zu übernehmen. Archive und Referenzen bleiben bei erfolgreicher Übernahme erhalten. Bei einer Kennungskollision verbleibt das alte Objekt an seinem ursprünglichen Ort.

- Im **Farmbetrieb** stehen die Live-Bilanz und die Messwerte der konfigurierten Farmgeräte zur Verfügung. Die Farm-Gesamtleistung stammt vom Farmcontroller.
- Im **Einzelbetrieb** stehen die Messwerte des Hauptgeräts mit Leistung und Speicher zur Verfügung.
- Der Connector veröffentlicht Messwerte per RSCP erkannter Zähler, Wechselrichter und Wallboxen mit dem jeweiligen Gerätenamen als Präfix. Anzeigenamen und Sichtbarkeit sind in der Zubehörliste einstellbar. Ein eindeutiger Zusatzverbrauchszähler wird im Farmbetrieb für die Aufteilung des Verbrauchs verwendet. Er kann beispielsweise **Wärmepumpe** heißen.
- Statusvariablen zeigen Betriebsart, Einrichtung und Verbindungszustand. Externe Systeme können über vorhandene numerische Symcon-Variablen in W oder kW eingebunden werden und stehen als eigene Messpunkte zur Verfügung.

Unter **Zusätzliche Variablen** lassen sich **Tageswerte und Solarprognose**, **Gerätedetails, Phasenwerte und RSCP-Rohdaten** sowie **erweiterte Verbindungsdiagnose** einzeln aktivieren. Bei Neuinstallation sind diese Optionen aus. Wenn eine Option deaktiviert oder die Betriebsart gewechselt wird, erhält der Connector bestehende Objekte und deren Archive. Ausgeblendete Objekte können in der Verwaltungskonsole je nach Filter weiter sichtbar sein.

### Tageswerte und Solarprognose

Die Anzeige unterscheidet direkte RSCP-Tagessummen von den aus Symcon-Live-Werten integrierten kWh. Der Solarertrag bevorzugt die direkte RSCP-Tagesabfrage. Die Kennzeichnung **Datenquelle Solarproduktion** zeigt, welches Ergebnis verwendet wird. Die lokale Verbrauchs- und Netzbilanz beginnt mit dem ersten gültigen Messwert und setzt sich bei Datenlücken aus den tatsächlich erfassten Intervallen zusammen. **Tageserfassung seit** hilft beim Vergleich mit dem E3/DC-Portal.

Die Solarprognose kann über eine vorhandene numerische Symcon-Variable in **kWh** eingebunden werden. Das lokale Auslesen der E3/DC-Portalprognose ist derzeit ungeklärt.

### Batteriekapazität und Ladezustand

Der Connector liest die installierte Kapazität des Geräts aus dem EMS. Bei fehlender oder unplausibler Antwort kann unter **Installierte Batteriekapazität** ein bestätigter Wert je Hauskraftwerk in **Wh** eingetragen werden. Im Farmbetrieb hat **Farm gesamt (Wh)** Vorrang vor der Summe bestätigter Einzelwerte. Beispiel: **41,30 kWh = 41.300 Wh**.

Der Farm-Ladezustand stammt nach Möglichkeit vom Farmcontroller. Fehlt er, kann der Connector beide Gerätewerte nach ihren bestätigten Einzelkapazitäten gewichten. Die angezeigte Restenergie ist eine Schätzung aus Kapazität und Ladezustand. **Batterieindizes prüfen** liest die Indizes 0 bis 3 je Gerät zur Diagnose. Gerätenamen, Modulanzahl und Spezifikationswerte aus dieser Prüfung dienen der Zuordnung. Ein Batterieindex kann mehrere physische Batteriemodule umfassen.

## Visualisierung

### Symcon-Kachelvisualisierung

Die Webinhalt-Variable **Energiefluss** liegt direkt unter der Instanz. Sie kann als eigene Kachel in Symcon platziert oder über einen Link in eine bestehende Visualisierung eingebunden werden. Die Ansicht zeigt PV, Netzleistung, Batterie und Ladezustand, Wallbox, Verbrauch und Momentanautarkie. In der Farm kann ein erkannter Zusatzverbrauchszähler wie eine Wärmepumpe separat erscheinen. Animierte Leitungen zeigen die Flussrichtung. Die Kachel zeichnet sich bei veränderten Anzeigen neu.

Unter **Visualisierung → Farbschema** stehen **Hell**, **Dunkel** und **Automatisch** zur Wahl. Eigene CSS-Regeln überschreiben die Standardwerte. Verwende `.e3dc-flow`, um die Regeln auf die Energiefluss-Kachel zu begrenzen.

```css
.e3dc-flow {
  --e3dc-bg-start: #ffffff;
  --e3dc-bg-end: #ffffff;
  --e3dc-card-tint: 18%;
}

.e3dc-flow .e3dc-value {
  font-size: 25px;
}
```

### IPSView

Unter **Visualisierung → IPSView → IPSView Energiefluss anlegen** lässt sich eine separate, bearbeitbare View erstellen. Der Connector ordnet die Variablen der aktiven Betriebsart zu und legt das Medienobjekt direkt unter der Instanz ab. Die Darstellung nutzt native IPSView-Wertfelder, Formen und Energiefluss-Linien. Ein erneuter Klick verwendet die vorhandene View. Bei einem späteren Wechsel der Betriebsart kann für die neue Betriebsart eine eigene View angelegt werden.

## Lokale Steuerung und Skriptfunktionen

**Lokale Steuerung → Lokale RSCP-Schreibbefehle freigeben** aktiviert die Schreibschnittstelle. Erst ein konkreter Aufruf oder eine Aktion sendet einen Befehl. Schreibaktionen gehen an das ausgewählte Einzelgerät und verwenden das gemeinsame RSCP-Konto. Das Gerät muss den Befehl unterstützen und das Konto zum Schreiben berechtigen.

| Funktion | Zweck |
| --- | --- |
| `E3DCF_Poll($id)` | Live-Messwerte aktualisieren |
| `E3DCF_RefreshMeasurements($id)` | Live-Werte einschließlich einer neuen Kapazitätsabfrage aktualisieren |
| `E3DCF_TestRscpConnections($id, false)` | Die konfigurierten RSCP-Verbindungen testen |
| `E3DCF_ScanRscpAccessories($id)` | Zubehör neu erkennen |
| `E3DCF_CheckBatteryIndices($id)` | Batterieindizes der Einzelgeräte lesend prüfen |
| `E3DCF_PollRscpSolar($id)` | Direkte Tagesdaten aktualisieren, sofern die Tageswerte aktiviert sind |
| `E3DCF_RefreshRscpDetails($id)` | Zubehör und aktivierte Gerätedetails aktualisieren |
| `E3DCF_CreateIpsViewEnergyFlow($id)` | Native IPSView für die aktuelle Betriebsart erstellen |
| `E3DCF_SetBatteryPower($id, $secondDevice, $watts)` | Batterie-Sollleistung in W. Positiv lädt, negativ entlädt, 0 fordert Leerlauf an. |
| `E3DCF_StopBatteryControl($id, $secondDevice)` | Gerät auf Automatik zurückstellen |
| `E3DCF_SetRscpSetting($id, $secondDevice, $setting, $value)` | Eine unterstützte Einstellung senden |
| `E3DCF_SetRscpIdlePeriod($id, $secondDevice, $type, $day, $active, $start, $end)` | Lade- oder Entladesperrzeit setzen |

`$id` ist die Symcon-Instanz-ID. `$secondDevice = false` steht für das Hauptgerät oder den Farmmaster auf seinem Einzelgeräte-Port. `true` wählt das zweite Hauskraftwerk im Farmbetrieb.

In der Instanz sind unter **RSCP-Ladeeinstellungen** unter anderem Lade- und Entladelimits, Entladeschwelle, Stromsparmodus, wetterbasiertes Laden und Wallbox-Priorisierung verfügbar. Die Unterstützung ist geräteabhängig. Die manuelle Ladung kann Netzbezug auslösen. Ein Notstromtest kann die Stromversorgung unterbrechen. Die direkte Wallbox-Ladefreigabe und der direkte Wechsel des Wallbox-Lademodus sind über den Connector derzeit nicht verfügbar.

## Beta-Funktionen

- `E3DCF_SetTimedBatteryPower($id, $secondDevice, $watts, $seconds, $allowGridCharging)` erneuert die Sollleistung im Abstand von etwa fünf Sekunden. Nach 1 bis 3600 Sekunden fordert der Connector Automatik an. Bei einer Verbindungsstörung endet die Wiederholung. Das Gerät fällt gemäß RSCP-Protokoll nach seinem eigenen Zeitlimit in den Normalbetrieb zurück. `E3DCF_StopBatteryControl` beendet die Vorgabe vorzeitig.
- Positive Sollleistung verwendet RSCP-Modus 3. AC- und Hybridanlagen können dabei Netzstrom beziehen. Deshalb verlangt die zeitgesteuerte Funktion bei positiven Werten eine ausdrückliche Freigabe über `$allowGridCharging`. Die bisherige Funktion `E3DCF_SetBatteryPower` sendet weiterhin einen einzelnen Befehl und kann ebenfalls Netzbezug auslösen.
- Wallbox-Einzelinstanzen können eine vom Gerät gemeldete **Fahrzeug-ID der Wallbox-Sitzung** anzeigen, wenn die RSCP-Antwort eine offene Sitzung ausweist. Bei aktivierten Gerätedetails enthält die RSCP-Detailvariable auch die vom Gerät gelieferten Sitzungswerte, etwa Ladeenergie und Solar-Ladeenergie. Die Fahrzeug-ID ist geräteabhängig und entspricht nicht zwingend einer VIN oder einem Modellnamen.

## Fehlerdiagnose

| Symptom | Prüfen |
| --- | --- |
| Verbindung abgewiesen | Benutzerpasswort, Verschlüsselungsschlüssel, Ziel-IP und Port getrennt prüfen. |
| Farmwerte vorhanden, Einzelwerte des Masters fehlen | Den Verbindungstest für den Einzelgeräte-Port des Farmmasters prüfen und gegebenenfalls die optionale lokale Anmeldung hinterlegen. |
| Gerät fehlt in der LAN-Suche | Geräte-IP manuell eintragen. Prüfen, ob Symcon das Geräte-LAN erreicht und das richtige Suchnetz verwendet. |
| Tageswert weicht vom Portal ab | Datenquelle und Erfassungsbeginn prüfen. Berechnete Symcon-Werte können einen kürzeren Zeitraum abdecken. |
| Kapazität fehlt | Die Kapazitätsprüfung starten oder einen bestätigten Nennwert in Wh hinterlegen. |
| Zusätzliche Messwerte fehlen | Die entsprechende Option unter **Zusätzliche Variablen** einschalten und **Jetzt auslesen** ausführen. |

## Aufbau des Quellcodes

- `E3DCSplitter/module.php` verwaltet die zentrale RSCP-Verbindung, die Abfragen und die Schreibbefehle.
- `E3DCKonfigurator/module.php` erzeugt die Installationsübersicht für Farm und Einzelgeräte.
- `E3DCDevice/module.php` veröffentlicht die Mess-, Steuerungs- und Visualisierungsdaten der jeweiligen Geräteinstanz.
- `E3DCConnector/module.php` verwaltet die Betriebsart, Symcon-Objekte, Timer, Variablen und Schreibfreigabe.
- `E3DCConnector/form.json` definiert die Instanzkonfiguration und ihre Aktionen.
- `libs/FarmRscp.php` implementiert den lokalen RSCP-Transport, Authentifizierung, Dekodierung und Geräteabfragen.
- `libs/RscpDetailCatalog.php` enthält die Geräteabfragen und RSCP-Bezeichnungen.
- `libs/EnergyFlowTile.php` und `libs/IpsViewEnergyFlow.php` erzeugen die beiden Visualisierungen.

Autor: Matthias Vogel. Protokollreferenzen: [RSCPGui](https://github.com/rxhan/RSCPGui), [python-e3dc](https://github.com/fsantini/python-e3dc) und [ioBroker.e3dc-rscp](https://github.com/git-kick/ioBroker.e3dc-rscp).
