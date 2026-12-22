# ChargerHub

**Deutsch** · [English](README.en.md)

![Modul Version](https://img.shields.io/badge/Modul_Version-0.13.0-blue)
![Symcon Version](https://img.shields.io/badge/Symcon_Version-9.0%2B-blue)
![License](https://img.shields.io/badge/License-PolyForm_Noncommercial_1.0.0-lightgrey)
[![Check Style](https://github.com/DG65/NRGChargerHub/actions/workflows/check-style.yml/badge.svg)](https://github.com/DG65/NRGChargerHub/actions/workflows/check-style.yml)
[![PayPal](https://img.shields.io/badge/PayPal-Me-blue?logo=paypal)](https://paypal.me/DietmarGureth)

IP-Symcon-Modul für Wallboxen (Ladestationen für Elektrofahrzeuge) verschiedener Hersteller
per Modbus (TCP, bei ABL ASCII über einen seriellen Wandler) — analog zu
[InverterHub](https://github.com/DG65/NRGInverterHub) (Wechselrichter) und
[MeterHub](https://github.com/DG65/NRGMeterHub) (Energiezähler).

Teil des **NRG-Stack** — dem Energie-Modulverbund von DG65.

**Hinweis zur Hardware-Prüfung:** Die Register-Zuordnungen basieren auf den öffentlich verfügbaren
Modbus-Dokumentationen der Hersteller, sind aber — mit Ausnahme von go-eCharger (siehe unten) —
**noch nicht an echter Hardware verifiziert**. Rückmeldungen zu falschen/fehlenden Werten sind
willkommen — bitte mit Wallbox-Typ und betroffenem Register melden.

Das Modul folgt der Sprache der Symcon-Installation (Deutsch oder Englisch): Variablennamen, Profile, Meldungen und das
Konfigurationsformular. Bezeichner (Idents) und der Vertrag `CHUB_GetFunctions` sind in beiden Sprachen gleich.

## Unterstützte Wallboxen

| Wallbox | Umfang | Anmerkung |
|---|---|---|
| **KEBA KeContact P30/P40** | Ladestatus, Kabelstatus, Ladeleistung, Energie gesamt + akt. Sitzung, optional Strom/Spannung je Phase, Seriennummer/Firmware, Steuerung (Ladefreigabe, Stromlimit 6–63 A) | Holding-Register (FC 0x03) ab 1000, alle Werte U32 über 2 Register, Unit-ID standardmäßig 255. Gegen die evcc-Referenzimplementierung (an realer Hardware erprobt) abgeglichen. P40: Ladefreigabe läuft über das Stromlimit (5004), Register 5014 existiert dort nicht — noch nicht gesondert behandelt. |
| **Alfen Eve Single/Double Pro-line, NG9xx** | Sockel-Status, Ladeleistung, angewandtes Stromlimit, optional Spannung/Strom je Phase, Steuerung (Ladefreigabe, Stromlimit), Phasenumschaltung 1/3 (Register 1215) | Holding-Register (FC 0x03), Float32 Big-Endian. Nur Sockel 1 (Basisadresse ohne Offset) wird bedient. |
| **Heidelberg Energy Control** | Ladestatus, Leistung, optional Strom/Spannung je Phase, PCB-Temperatur, Steuerung (Ladefreigabe, Stromlimit 6–32 A) | Holding-Register (FC 0x03), Unit-ID standardmäßig 1. |
| **go-eCharger Gemini/HOME+** | Ladestatus, Ladeleistung, Energie akt. Sitzung/gesamt, optional Spannung/Strom/Leistung je Phase (+ N), genutzte Phasen nach Schütz, Kabel-Codierung, Adapter, RFID-Karte, Fehlercode, Seriennummer/Firmware; Steuerung: Ladefreigabe (FORCE_STATE), Stromlimit (AMPERE_VOLATILE 6–32 A), **Phasenumschaltung** (Auto/1-/3-phasig), Zugangskontrolle, Kabelverriegelung, Energie-Limit je Ladevorgang, LED-Helligkeit — Steuerwerte werden vom Gerät zurückgelesen | Gegen die offizielle Herstellerdoku ([go-eCharger-API-v2](https://github.com/goecharger/go-eCharger-API-v2), modbus-de.md) geprüft. FC 0x06 wird von go-e nicht unterstützt, Schreibzugriffe laufen über FC 0x16. Firmware 60.3 hatte einen dokumentierten Byte-Order-Bug (Schalter „Byte-Reihenfolge getauscht"), seit 60.4 behoben. **Modbus muss erst per App/HTTP-API aktiviert werden** (`men=true`) — sonst bleibt Port 502 geschlossen. ⚠️ **Zwei-Regler-Warnung:** Regelt ein go-e Controller, OCPPHub (oder ein anderes OCPP-Backend) oder sonst etwas die Wallbox bereits selbst (Lastmanagement/Überschussladen), schließen sich EMS-Steuerung und die fremde Regelung gegenseitig aus — eins von beiden deaktivieren, oder in der Instanz beim Auswahlfeld „Wer regelt diesen Ladepunkt?" den richtigen Wert wählen (wird als `managedBy`/`externallyManaged` über `CHUB_GetFunctions` gemeldet, per Modbus ist der Lastmanagement-Status nicht auslesbar). **Live-Vorfall (01.09.2026):** Ladefreigabe „Aus" setzt beim go-eCharger geräteseitig `FORCE_STATE=1` (erzwungen aus) — das blockiert laut go-e-Firmware JEDEN anderen Kanal (App, OCPP-Backend) hart, bis es wieder freigegeben wird. Beim Wechsel von „Niemand" auf einen anderen Regler gibt ChargerHub eine zuvor gesetzte Zwangs-Aus-Sperre automatisch frei (`FORCE_STATE=0`) — bei älteren Ständen ohne diesen Fix ggf. einmalig manuell in der go-e-App oder per Modbus-Tool zurücksetzen. |
| 🧪 **ABL eMH1/eMH2/eMH3** | Ladestatus, Strom je Phase (1 A-Auflösung), Ladeleistung + Energie gesamt (beide **geschätzt/aufintegriert** — kein Leistungs-/Energieregister in diesem API-Auszug), Steuerung (Ladefreigabe, Stromlimit 6–32 A) | **Kein binäres Modbus TCP** — ABL spricht Modbus ASCII über einen reinen RS485-zu-Ethernet-Wandler (kein Protokoll-Gateway), eigener Transport-Client `CHUB_ModbusAsciiClient` (Hex-Text-Framing mit LRC-Prüfsumme). Registeradressen aus dem öffentlichen ABL-Dokument „EVCC2/3 API subset for external applications" (05 0015 20 Rev. B). Ladefreigabe nutzt bewusst NUR das dokumentierte Icmax-Register (100 % Duty-Cycle = „kein Strom erlaubt") statt der internen Zustandsmaschine (Register 0x0005) — ein falscher Zustandswechsel ohne Testhardware wäre ein Sicherheitsrisiko. Zustands-Byte-Werte (0xA0…0xF0) stammen aus einem community-erstellten Symcon-Template, nicht aus dem PDF selbst — **ungetestet an echter Hardware**, Rückmeldungen ausdrücklich willkommen. |
| 🧪 **DaheimLader** (Smart V1/V2, Touch, Smart/Touch/Business PRO) | Ladestatus, Kabelstatus, Fehlercode, Strom/Leistung/Spannung je Phase, Zählerstand, Sitzungsenergie, Ladezeit, Seriennummer, Steuerung (Ladefreigabe über Start/Stopp-Befehl, Stromlimit); bei PRO-Modellen zusätzlich Phasenumschaltung | Ganz normales binäres Modbus TCP (Standard-MBAP, FC 0x03/0x10), Unit-ID standardmäßig 255, Port 502. Registeradressen aus dem öffentlichen Hersteller-PDF „DaheimLader Modbus/TCP-Spezifikation" (28.07.2026) — deutlich vollständigeres/saubereres Protokoll als bei den anderen Herstellern. **Ungetestet an echter Hardware.** |
| 🧪 **Fox ESS EV Charger** (Modelle A/L/C) | Ladestatus, Spannung/Strom je Phase, Ladeleistung, Energie (gesamt + aktuelle Sitzung), Systemfehler-Bitmaske, Modellcode, Seriennummer, Firmware-Version, Steuerung (Ladefreigabe, Stromlimit), optionale Phasenumschaltung (nur mit externer Phasenumschalt-Box) | Ganz normales binäres Modbus TCP, Unit-ID standardmäßig 1, Port 502. Registeradressen aus dem öffentlichen Hersteller-PDF „Fox ESS EV Charger Modbus TCP Protocol 1.6" (12.08.2024). Das PDF widerspricht sich selbst beim Register „Current Phase Sequence" (Fließtext nennt UINT32, die Registerliste weist nur 1 Register zu) — der in sich widerspruchsfreien Registerliste gefolgt. **Ungetestet an echter Hardware.** |
| 🧪 **Peblar Home/Home Plus/Business** (auch ChargeLine) — **experimentell** | Ladestatus (CP A–F), Leistung, Energie gesamt, Leistung/Spannung/Strom je Phase, Seriennummer/Produkt/Firmware, „Begrenzt durch", Kabelsperre; Steuerung: Ladefreigabe (= Modbus-Stromlimit 0), Stromlimit, Einphasig erzwingen (nur mit unabhängigem Relais) | Binäres Modbus TCP, Unit-ID 1 (an echter Hardware bestätigt; 255 laut Beispielclient nicht geprüft), Port 502, Firmware 1.6+, Modbus-Server im Web-Interface aktivieren, Smart-Charging auf „Standard". Messwerte Input-Register (FC 0x04) ab 30000, Steuerung Holding ab 40000. Registerkarte gegen Peblars offiziellen Beispielclient und evcc gegengelesen. **Lesen, Ladefreigabe, Stromlimit und Phasenumschaltung an echter Hardware bestätigt (Forum-Tester, 20.09.2026).** |
| 🧪 **Phoenix Contact CHARX SEC-3xxx** (Ladesteuerung) — **experimentell** | Ladestatus (IEC 61851-1, ASCII), Leistung, Energie gesamt + aktueller Ladevorgang, Spannung/Strom je Phase, Kennung/Software-Version, Freigabe-Art, Fehlercode; Steuerung: Ladefreigabe (x300) und Stromlimit 6–80 A (x301) | Binäres Modbus TCP, Unit-ID 1, Port 502, 16-Bit-Holding-Register (Holding und Input identisch), 32-Bit-Werte MSW zuerst. Ein Registerblock je Ladepunkt (Startadresse = Nummer × 1000, 1000–48000): in ChargerHub „Nummer des Ladepunkts“ einstellen, eine Instanz je Ladepunkt. Im WBM Modbus-Server aktivieren, Port 502 freigeben, für die Steuerung die Freigabe-Art „Modbus“ wählen; Startadressen besser fest vergeben (bei „automatisch“ können sie sich nach einem Neustart ändern). Registerkarte aus dem Handbuch CHARX SEC-XXXX (109999_en_09, Anhang 8.4). **Noch nicht an echter Hardware bestätigt.** Nicht umgesetzt: Watchdog (x306/x307), Phasenumschaltung (nicht dokumentiert). |
| 🧪 **openWB software2 Primary** (HTTP-simpleAPI) — **experimentell** | Ladeleistung, Energie gesamt, Steckzustand, Spannung/Strom je Phase, Ladestatus, Fehlercode, zugeordnetes Fahrzeug mit Ladezustand; **standardmäßig nur lesend**, optional Sofortladen/Stopp und Stromlimit 6–32 A nur nach ausdrücklicher Freigabe | Nur die **Primary** eintragen, nie direkt eine von ihr gesteuerte Pro. Ladepunkt-ID ausdrücklich wählen. Beitrag von Dirk Allard (Forum „dallard“). **Lesen an einer realen Anlage bestätigt, Schreiben nicht an Hardware getestet.** Details: [docs/OPENWB_PRIMARY.md](docs/OPENWB_PRIMARY.md). |

Registeradressen stehen im **Beschreibungsfeld** jeder Variable (Objekt-Manager, Spalte
„Beschreibung") — praktisch zum Abgleich mit dem Herstellerhandbuch.

ℹ️ Der **go-e Controller** (Energiemess-Zentrale) wird nicht hier, sondern von
[MeterHub](https://github.com/DG65/NRGMeterHub) unterstützt (ab 0.14.0, inkl. automatischer
Erkennung in der dortigen Zählersuche) — er ist ein Energiezähler, keine Wallbox.

## Ziel

Ein Modul, ein Auswahlfeld „Wallbox-Hersteller" — je nach Auswahl werden die passenden Register
und Bedienelemente freigeschaltet. Im Unterschied zu MeterHub (nur lesen) braucht ChargerHub auch
Schreibzugriff: Ladefreigabe setzen, Stromlimit setzen — das macht die Anbindung näher an
InverterHub als an MeterHub.

## PV-Überschussladen (Fallback ohne EMS)

Im Panel „Steuerungshoheit & Sicherheit“ lässt sich „Überschussladen selbst regeln“ einschalten. Es ist ein
**Fallback ohne EMS**: „Wer regelt?“ auf „Niemand“, kein aktives EMS und genau eine ChargerHub-Instanz mit
angestecktem Fahrzeug. Die Regelung schaltet bei Bedarf zwischen 1 und 3 Phasen (mit Hysterese) und kann einen
Prozentanteil des Überschusses für einen Speicher reservieren. Sie startet bei etwa 1,4 kW Überschuss (6 A einphasig).

**Woher der Netzwert kommt (in dieser Reihenfolge):**
1. **Netzleistung direkt aus einer Variablen** (ohne MeterHub): beliebige Symcon-Variable, z. B. per MQTT befüllt oder der
   Netz-/Smartmeter-Wert eines InverterHub. Einzustellen sind Vorzeichen (`+ = Bezug` wie bei MeterHub oder `+ = Einspeisung`),
   Einheit (W oder kW) und das **maximale Alter des Werts** (Standard 30 s). **Ist der Wert älter oder ungültig, stoppt die
   Regelung eine laufende Ladung** (Fail-Safe: kein Weiterladen mit einem eingefrorenen Messwert) und startet wieder, sobald
   aktuelle Werte kommen. Die Statuszeile zeigt Wert, Alter und den daraus berechneten Überschuss. *Vorzeichen prüfen:*
   Wird bei Einspeisung ein Überschuss größer 0 W angezeigt, stimmt es.
2. Eine gewählte MeterHub-Instanz (Zähler oder „Virtueller Zähler“) oder, wenn leer, automatisch der MeterHub-Vertrag
   (Funktion `grid`, Echtzeit, `+ = Bezug`).

Nicht enthalten: Modi wie „Hybrid“, „PV-Anteil“ oder eine 15-Minuten-Spitzenbegrenzung (Aufgabe des künftigen EMS).

## Symbox-Gateway (eingebauter RS485-Port)

Zusätzlich zum direkten TCP-Weg kann ChargerHub über Symcons natives **ModBus-Gateway** (z. B. eingebauter Symbox-RS485-Port) lesen. Der Weg läuft über eine eigene Brücken-Instanz (**„NRG-Stack ChargerHub Brücke (ModBus-Gateway)"**, Modul `ChargerHubBridge`), damit normale Direkt-Instanzen keine übergeordnete Instanz brauchen.

1. In der ChargerHub-Instanz „Verbindungsweg" auf **Symbox-Gateway** stellen.
2. Das native ModBus-Gateway auswählen, **„Brücke anlegen und verbinden"** klicken (legt die Brücke an bzw. verwendet eine vorhandene am selben Gateway wieder), dann **„Übernehmen"**.
3. Die Unit-ID steht am Gateway (**„DeviceID"**), nicht am Hub. **Eine Brücke bedient genau eine Unit-ID** — mehrere Wallboxen mit verschiedenen Unit-IDs brauchen je ein eigenes Gateway und eine eigene Brücke.

Stand: **Lesen** funktioniert, **Schreiben** (Ladefreigabe/Stromlimit) ist noch ungetestet. Modbus ASCII (ABL) läuft immer über den direkten Weg. Wer den Gateway-Weg mit früheren Beta-Ständen direkt am Hub eingerichtet hatte: Instanz und Historie bleiben, Gateway wählen, Knopf klicken, übernehmen.

## Installation

1. In der IP-Symcon-Konsole: **Modulverwaltung → Hinzufügen** und die URL dieses Repositories
   eintragen: `https://github.com/DG65/NRGChargerHub` (Branch **main**).
2. Eine neue Instanz vom Typ **„ChargerHub"** anlegen — oder **„ChargerHub Suche"**
   (ChargerHubDiscovery) für einen automatischen Netzwerk-Scan.

## Netzwerk-Suche

Das Modul **ChargerHubDiscovery** durchsucht einen IP-Bereich nach den oben genannten
Wallbox-Typen (Modbus-TCP-Port 502) und legt gefundene Geräte per Klick als ChargerHub-Instanz
mit vorausgefüllter IP-Adresse, Unit-ID und Hersteller an — analog zu InverterHubDiscovery/
MeterHubDiscovery.

## Gleichzeitiges Lesen und Schreiben, Schreibstatus

Viele Wallboxen und RS485-Gateways nehmen nur **eine** Modbus-TCP-Verbindung gleichzeitig an. Damit der Lese-Timer und ein Steuerbefehl sich nicht gegenseitig abweisen, sperren sich Lesen und Schreiben je Gerät (Host und Port) gegeneinander; ein Lesezyklus nutzt eine Verbindung, und ein Steuerbefehl, der an einem Verbindungs- oder Zeitüberschreitungsfehler scheitert, wird einmal wiederholt. Das gilt für den direkten Weg (Modbus TCP und ABL), nicht für das Symbox-Gateway und nicht für openWB.

Ob Befehle ankommen, zeigen vier Variablen: `ctl_write_fail_count` (Anzahl), `ctl_write_fail_time`, `ctl_write_fail_text` (Grund) und `ctl_write_ok_time`. „Hängt“ heißt `ctl_write_fail_time` > `ctl_write_ok_time`; das EMS wertet sie aus. Der Fehlergrund (z. B. „Connection refused“) steht außerdem im Meldungen-Log.

## Wallbox nicht erreichbar, neue IP-Adresse

Antwortet eine Wallbox drei Lesezyklen lang nicht, zeigt die Instanz den Status 201 („nicht erreichbar“) mit einer Meldung samt Adresse und Zeitpunkt. Die zuletzt gelesenen Werte bleiben stehen; ob sie aktuell sind, sagen der Status und `lastSeenAt`.

**go-eCharger** meldet sich per mDNS (`_go-e_go-eCharger._tcp`) mit seiner Seriennummer. ChargerHub merkt sich diese beim ersten Kontakt und sucht bei einem Ausfall (höchstens alle 5 Minuten) über Symcons DNS-SD-Instanz danach. Die neue Adresse wird verwendet und im Formular und im Meldungen-Log genannt; dein Eintrag „IP-Adresse“ wird nicht verändert. Meldet sich unter der eingetragenen Adresse eine **andere** go-e (Adresstausch), werden ihre Werte nicht gelesen, und es wird nichts an sie geschrieben. Voraussetzung sind eine DNS-SD-Instanz in Symcon und eine direkte Verbindung (nicht über das Symbox-Gateway). Andere Hersteller werden nicht gesucht. Am besten bleibt trotzdem eine feste Adresse im Router.

## Archivierung

Der ChargerHub archiviert Messwerte und Zähler **nur, wenn der Nutzer es einschaltet** (Formular, Panel „Polling“: „Variablen archivieren“, Standard aus). Das Dashboard (Verlaufsgrafiken, Ladesitzungen, Kosten) und der MigrationsHub bei einem Gerätewechsel brauchen archivierte Werte. Kumulative Energiezähler (Gesamtenergie, Energie je RFID-Karte) werden als Zähler (Aggregationstyp 1) archiviert. Instanzen, die schon vor dieser Einstellung archivierten, archivieren wie bisher weiter; dort erscheint zusätzlich „Archivierung deaktivieren“. Eine von außen eingeschaltete Archivierung (etwa durch die Geräte-Übernahme) schaltet der ChargerHub nicht ab.

## Migration vom go-eCharger-Modul (IPSCoyote/GO-eCharger)

Wer von diesem verbreiteten Fremdmodul (github.com/IPSCoyote/GO-eCharger, GUID
`{B4624A42-...}`) auf ChargerHub umsteigt, kann über **MigrationsHub** die Historie
übernehmen (siehe „Einbindung in den Modul-Verbund" unten). Folgende Ident-Zuordnung wurde am
Quellcode des Fremdmoduls verifiziert (Stand 03.08.2026, MigrationsHub-Sitzung). Das Alt-Modul speichert die Leistung in kW, der ChargerHub in W: `CHUB_GetIdentMapping` liefert dafür je Leistungs-Ident das additive Feld `archiveFactor` (1000.0), der Übernehmende multipliziert jeden archivierten Wert der Alt-Variable damit (fehlt das Feld, gilt 1.0):

| Alt-Ident (GO-eCharger) | Neu-Ident (ChargerHub)    | Hinweis                              |
| ------------------------ | -------------------------- | ------------------------------------- |
| `status`                 | `state`                    |                                        |
| `powerToCarLineL1/L2/L3` | `power_l1`/`power_l2`/`power_l3` | Alt-Modul in kW → `archiveFactor` 1000 |
| `powerToCarTotal`        | `power`                     | Alt-Modul in kW → `archiveFactor` 1000 |
| `ampToCarLineL1/L2/L3`   | `current_l1`/`current_l2`/`current_l3` |                            |
| `energyTotal`            | `energy_total`              |                                        |
| `energyLoadCycle`        | `energy_session`            |                                        |
| `serialID`               | `dev_serial`                |                                        |
| `error`                  | `dev_error`                 |                                        |
| `supplyLineN`            | `voltage_n`                 |                                        |
| `supplyLineL1/L2/L3`     | `voltage_l1`/`voltage_l2`/`voltage_l3` |                             |
| `adapterAttached`        | `adapter`                   |                                        |
| `unlockedByRFID`         | `unlocked_by`                |                                       |
| `cableUnlockMode`        | `ctl_cable_lock`             |                                       |
| `accessControl`          | `ctl_access`                 |                                       |
| `cableCapability`        | `cable_current`              |                                       |
| `energyChargedCard1`…`10`| `card0_energy`…`card9_energy` | **Achtung Index-Offset**: Alt-Modul zählt Karten 1-basiert (1–10), ChargerHub 0-basiert (0–9) — `energyChargedCard1` entspricht `card0_energy`, nicht `card1_energy`. |

**Kein Alt-Gegenpart vorhanden** (im Fremdmodul-Quellcode nicht enthalten, keine Migration
nötig/möglich): `carConnected`, `firmwareVersion`. Diese Werte liest ChargerHub trotzdem — nur
eben ohne übertragbare Alt-Historie. `carConnected`/`vehicle_plugged` ließe sich im Prinzip aus
dem Alt-Ident `status` ableiten (z. B. status≠1 → verbunden) — das ist aber eine
Werte-Transformation, kein reiner Ident-Bezug, und müsste bei Bedarf in ChargerHub selbst gelöst
werden, nicht über MigrationsHubs generisches Ident-Matching.

**RFID-Kartennamen** (z. B. „Karte 0: Name") hat das Fremdmodul nicht als eigene Variable —
diese kommen bei ChargerHub ausschließlich über den neuen MQTT-Kartenzähler (siehe oben,
„RFID-Kartenzähler"), nicht aus einer Migration.

## Einbindung in den Modul-Verbund

ChargerHub bietet analog zu `MHUB_GetFunctions` eine Funktion `CHUB_GetFunctions($id)` an, über
die ein EMS oder eine Kachel Ladepunkte, Momentanleistung und Steuerungsmöglichkeiten abfragen
kann. Der Vertrag ist **mit der EMS-Entwicklung abgestimmt** (Version 1.3); je Ladepunkt ein Eintrag:

| Feld | Typ | Bedeutung |
|---|---|---|
| `contractVersion` | string | Vertragsversion `Major.Minor` (aktuell `'1.16'`); Konsumenten prüfen die Major, additive Felder erhöhen nur die Minor. Fehlt das Feld, gilt konservativ `'1.0'` |
| `function` | string | `'charger'` |
| `label` | string | Instanzname |
| `powerID` | int | Variablen-ID Ladeleistung (W); 0 falls nicht verfügbar |
| `energyImportID` | int | Variablen-ID Energiezähler (kWh, kumulativ — `energy_total` bevorzugt); 0 falls nicht verfügbar |
| `measured` | bool | `true` (echte Messwerte) |
| `chargeEnableID` | int | Variablen-ID Ladefreigabe (Bool, per `RequestAction` schreibbar) — **nur fürs EMS**, nicht für Anzeigemodule |
| `currentLimitID` | int | Variablen-ID Stromlimit (A, per `RequestAction` schreibbar) — **nur fürs EMS**; Summenlimit, phasengetrennte Limits ggf. später additiv |
| `plugStateID` | int | Variablen-ID „Fahrzeug verbunden" (Bool); 0 wenn die Wallbox es nicht liefert (z. B. Alfen) |
| `minCurrent` | int | Wert (A): kleinster gültiger Ladestrom (6 A). Fällt das EMS-Budget darunter, pausiert es über `chargeEnableID` statt ein ungültiges Limit zu setzen |
| `maxCurrent` | int | Wert (A): wirksame Obergrenze = min(Hardware-Limit des Herstellers, Property „Maximaler Anschlussstrom"). Jeder Schreibzugriff wird im Treiber zusätzlich hart darauf geklemmt |
| `managedBy` | string | Wer hat die Hoheit über den Ladepunkt: `none`, `ems`, `goe-controller`, `tibber`, `p14a`, `marketer`, `other`. Bei allem außer `none`/`ems` steuert das EMS **nicht** selbst; `tibber` gilt als harte Sperre (Regelenergie, Pönale-Risiko). In der Instanz als Auswahlfeld, je Hersteller passende Teilmenge (`goe-controller` nur beim go-eCharger) |
| `externallyManaged` | bool | Abgeleitet aus `managedBy` (`true`, sobald ein anderer Regler als `none`/`ems` die Hoheit hat). Bleibt aus Kompatibilität zu Vertrag 1.0 erhalten |
| `vehicleNameID` | int | Variablen-ID „Zugeordnetes Fahrzeug" (String, leer wenn keins zugeordnet) — wird ausschließlich von außen per `CHUB_SetVehicleName()` gesetzt, ChargerHub rät selbst nie |
| `lastSeenAt` | int | Unix-Timestamp des letzten erfolgreichen Lesezyklus (0 = noch nie). Additiv seit 1.3: unterscheidet „gerade 0 W" von „liefert seit Langem keine frische Messung mehr" — eine deaktivierte oder hängende Instanz reicht sonst unbemerkt ihren letzten bekannten Wert weiter. Fehlt das Feld (Vertrag < 1.3), unverändertes Verhalten |
| `deviceSerial` | string | Seriennummer des Geräts, leer wenn der Hersteller keine liefert (Alfen/Heidelberg) — für Dubletten-Erkennung, wenn dieselbe Wallbox mehrfach angebunden ist (z. B. gleichzeitig ChargerHub UND OCPPHub) |
| `deviceHost` | string | IP-Adresse/Hostname (Property „Host") — bei JEDEM Hersteller vorhanden, daher der zuverlässigere Abgleichspunkt als `deviceSerial` |
| `manufacturer` | string | Interner Hersteller-Schlüssel (`goe`/`keba`/`alfen`/`heidelberg`/`abl`/`daheimlader`/`foxess`/`peblar`/`charx`) |
| `duplicateOf` | array\|null | Weicher Dubletten-Marker (`null` = zählt normal), sonst `{"source": "chargerhub"\|"ocpphub", "instanceID": int}` — zeigt auf die Instanz, die für dasselbe physische Gerät zählt. Ausschließlich vom Nutzer im Formular gesetzt, nie automatisch geraten. Betrifft NUR die Zählung (Summen/Sitzungen/Leistung) — wer ans Gerät schreibt, entscheidet weiterhin ausschließlich `managedBy`; eine Instanz kann gleichzeitig Dublette fürs Zählen UND aktiver Regler sein. Konsumenten überspringen als Dublette markierte Einträge beim Messen/Summieren/Sitzungen |
| `phases` | int | **Optional (1.6), fehlt = unbekannt.** Aktuell genutzte Phasenzahl (1 oder 3), nur wenn das Gerät sie selbst meldet (Peblar: Register 30092; go-e: nur bei erzwungenem 1-/3-phasigem Modus, im Automatikmodus fehlt das Feld). Nie aus Verkabelung oder Messwerten geraten |
| `phasesSwitchable` | bool | **Optional (1.6), fehlt = unbekannt.** Gerät kann zwischen 1 und 3 Phasen umschalten, nur bei Nachweis durch das Gerät (Peblar: unabhängiges Relais, Register 30093; go-e: Umschaltregister antwortet). Fehlt es, heißt das NICHT „nicht umschaltbar“ |
| `pluggedInAtID` | int | **Optional (1.7).** Variablen-ID „Angesteckt um“ (`plugged_in_at`, Unix-Zeitstempel); 0 = nicht vorhanden (nur mit Option „Angesteckt-/Abgesteckt-Zeit“ und bei Herstellern mit „Fahrzeug verbunden“, nicht Alfen). Vom Modul aus dem Wechsel von „Fahrzeug verbunden“ abgeleitet (Genauigkeit = Lese-Intervall); Wert 0 = noch nie gewechselt (unbekannt) |
| `pluggedOutAtID` | int | **Optional (1.7).** Variablen-ID „Abgesteckt um“ (`plugged_out_at`), sonst wie `pluggedInAtID` |
| `chargeTimeSecID` | int | **Optional (1.7).** Variablen-ID „Ladezeit (Sek.)“ (`ladezeit_sek`), 0 = nicht vorhanden. Nur Hersteller, die die Zeit selbst melden (CHARX, DaheimLader) |
| `connectionTimeSecID` | int | **Optional (1.7).** Variablen-ID „Verbindungszeit (Sek.)“ (`connection_time_sek`), 0 = nicht vorhanden. Nur CHARX |
| `phaseModeID` | int | **Optional (1.8).** Variablen-ID von `ctl_phase_mode` (Phasenumschaltung), **0 = nicht umschaltbar oder nicht belegt**. Nur > 0, wenn die Umschaltung vom Gerät belegt ist (go-e: `psm` lesbar; Peblar: unabhängiges Relais; DaheimLader: Register 184 lesbar, nur PRO; Alfen: Phasenzahl lesbar). Fox ESS und KEBA/Heidelberg/ABL/CHARX liefern 0 |
| `phaseModeValues` | object | **Nur bei `phaseModeID` > 0 (1.8).** Werte, die in `ctl_phase_mode` zu schreiben sind: `{"one": int, "three": int, "auto": int\|null}`. go-e `{1, 2, 0}`, DaheimLader/Peblar/Alfen `{1, 3, null}` (`null` = kein Automatikwert) |
| `phaseSwitchPauseSec` | int | **1.8.** Ladepause durch eine Phasenumschaltung in Sekunden; nur belegt bei DaheimLader (120 laut Doku), sonst 0 = unbekannt |
| `currentStepA` | float | **1.8.** Kleinste Stromstufe des Sollwerts `currentLimitID`: 1,0 (ganzzahlige Variable), bei Alfen 0,1 |
| `controlOwner` | string | **1.9.** Wer regelt den Ladepunkt gerade: `none`, `ems`, `surplus` (eigene Überschussregelung des ChargerHub), `goe-controller`, `tibber`, `p14a`, `marketer`, `other`. Reine Auskunft, abgeleitet aus `managedBy`, EMS-Aktivität und Überschussregelung |
| `controlSource` | string | **1.9.** Herkunft der Aussage: `einstellung` (Formular „Wer regelt?“), `ems`, `ueberschuss`, `manuell` (diese vier Werte sind feste Vertragsschlüssel und bleiben deutsch) |
| `controlReason` | string | **1.9.** Grund als Klartext in der Sprache der Symcon-Installation (für Anzeige gedacht, nicht maschinell auswerten) |
| `controlSince` | int | **1.9.** Unix-Zeitstempel des letzten Besitzerwechsels (0 = seit Start nicht gewechselt/unbekannt) |
| `sessionEnergyID` | int | **1.10.** Variablen-ID „Energie akt. Sitzung“ (`energy_session`, kWh); 0 = nicht vorhanden (Alfen, Heidelberg, ABL). Springt je Sitzung zurück, daher **kein Zählerstand** (dafür `energyImportID`) |
| `energyLimitID` | int | **1.10.** Variablen-ID „Energie-Limit Ladevorgang“ (`ctl_energy_limit`, hartes Limit der Wallbox, per `RequestAction` schreibbar); 0 = nicht vorhanden. Nur go-e |
| `chargingStateID` | int | **1.10.** Variablen-ID „Lädt“ (`charging_active`, Bool): Ladeleistung über 100 W. Unterscheidet „freigegeben“ von „es fließt Strom“ |
| `stateID` | int | **1.11.** Variablen-ID „Ladestatus“ (`state`, Integer); 0 = nicht vorhanden. Wertebedeutung je Hersteller (Variablenprofil `CHB.*State`), nicht herstellerübergreifend vergleichbar |
| `errorCodeID` | int | **1.11.** Variablen-ID „Fehlercode“ (`error_code`); 0 = nicht vorhanden. Nur DaheimLader, Fox ESS und CHARX melden einen Fehlercode (0 = kein Fehler); bei Fox ESS und CHARX ein Bitfeld |
| `planInfoID` | int | **1.12.** Variablen-ID „Plan (was als Nächstes passiert)“ (`control_plan`, String), von außen mit `CHUB_SetPlanInfo($id, $text, $validUntil)` befüllt (z. B. vom EMS). Reine Auskunft, der ChargerHub regelt danach nicht. `$validUntil` (Unix-Zeit, 0 = ohne Ablauf): danach wird der Text gelöscht |
| `contractType` | string | **1.13.** Immer `'charger'`; ein Konsument erkennt den Eintrag daran auch ohne Modulkenntnis (ältere Konsumenten erkennen ihn weiter über `function`) |
| `failsafeSec` | int | **1.13.** Sekunden bis zum Rückfall, wenn der Konsument keinen Sollwert mehr schreibt; `0` = kein Rückfall. **Bei ChargerHub immer 0:** das Modul fällt nicht von selbst zurück, wenn ein Regler ausfällt (beim Alfen erneuert es einen eigenen Sollwert selbst). Wichtig für Fremdmodule: Das EMS gibt das Schreiben dort nur bei `failsafeSec` größer 0 frei (siehe [docs/EIGENES_WALLBOX_MODUL.md](docs/EIGENES_WALLBOX_MODUL.md)) |
| `groupName` | string | **1.14.** Vom Nutzer in der Instanz gesetzter Gruppenname („Garage“, „Ladepark“), `''` = keine Gruppe (höchstens 60 Zeichen). Der Konsument (z. B. der Dashboard-Energiefluss) fasst Ladepunkte mit demselben Namen unter einem Knoten zusammen. Rein organisatorisch, ändert nichts an Messung oder Steuerung. Andere Verbraucher können dasselbe Feld anbieten |
| `calibrating` | bool | **1.15.** `true`, solange die Messung der Ladegeschwindigkeit läuft. Ein Regler (EMS) fasst die Wallbox dann nicht an: ChargerHub ignoriert in dieser Zeit Steuerbefehle von außen (Freigabe, Stromlimit, Phasenmodus) |
| `measuredMaxPowerW` | int | **1.15.** Höchste beim angesteckten Fahrzeug gemessene Ladeleistung in W, `0` = unbekannt. Wird beim Abstecken gelöscht (das nächste Fahrzeug kann anders laden). Grundlage für einen Planer, wie viele Viertelstunden eine Ladung braucht |
| `measuredPhases` | int | **1.15.** Aus der Messung geschätzte Phasenzahl (1, 2 oder 3), `0` = unbekannt. Eine Schätzung aus der Leistung, **nicht** vom Gerät gemeldet (dafür gibt es `phases`) |
| `measuredAt` | int | **1.15.** Unix-Zeit der letzten Messung, `0` = noch nie bzw. gelöscht |
| `planWindows` | array | **1.15.** Geplante Ladefenster, von außen mit `CHUB_SetPlanWindows($id, $windows, $validUntil)` gesetzt (z. B. vom EMS): Liste von `{"from": Unixzeit, "to": Unixzeit, "powerW": optional}`, nur noch nicht beendete und nicht abgelaufene Fenster. Reine Auskunft, ChargerHub regelt danach nicht. Ein Dashboard kann sie als Balken im Tagesplan zeigen |
| `energyMeasured` | bool | **1.16.** Nur vorhanden, wenn `false`: der Energiezähler (`energyImportID`) ist aus der Leistung hochgerechnet, kein echter Zählerstand (derzeit ABL). Fehlt das Feld, ist es ein echter Zählerstand. Beim ABL ist außerdem `measured` = `false`, weil auch die Leistung aus den Phasenströmen geschätzt ist: solche Werte dienen der Anzeige und Abrechnung nur mit Vorbehalt, nie der Regelung |
| `controlLatencySec` | int | **1.8.** Typische Zeit vom Sollwert bis zur Wirkung auf die Leistung. **Bei keinem Gerät gemessen: immer 0 = unbekannt** |

Vertragsversion (`contractVersion`): aktuell **`1.16`** (1.16: Feld `energyMeasured`, ABL meldet `measured` false; 1.15: Felder `calibrating`/`measuredMaxPowerW`/`measuredPhases`/`measuredAt` und `planWindows`; 1.14: optionales Feld `groupName`; 1.13: Felder `contractType` und `failsafeSec`; 1.12: optionales Feld `planInfoID`, Plantext von außen per `CHUB_SetPlanInfo`; 1.11: optionale Referenzfelder `stateID`/`errorCodeID`, damit das EMS Status und Fehler automatisch verbindet; 1.10: optionale Referenzfelder `sessionEnergyID`/`energyLimitID`/`chargingStateID` für Ladeziel und Frist im EMS; 1.9: optionale Auskunftsfelder `controlOwner`/`controlSource`/`controlReason`/`controlSince`, zentrale Anzeige „wer regelt, warum“; 1.8: optionale Steuerfelder `phaseModeID`/`phaseModeValues`/`phaseSwitchPauseSec`/`currentStepA`/`controlLatencySec`, EMS-Anfrage 21.10.2026; 1.7: optionale Referenzfelder `pluggedInAtID`/`pluggedOutAtID`/`chargeTimeSecID`/`connectionTimeSecID`, Dashboard-Anfrage 06.10.2026; 1.6: optionale Felder `phases`/`phasesSwitchable`, siehe Tabelle; 1.1: `managedBy`; 1.2: `vehicleNameID`; 1.3: `lastSeenAt` — EMS-Vorfall 12.09.2026, Grid Rewards hielt eine eingefrorene 0-W-Messung für gültig und lud die Hausbatterie ins Auto leer; 1.4: `deviceSerial`/`deviceHost`/`manufacturer`; 1.5: `duplicateOf` — beide MeterHub-Anfrage 13.09.2026, Dubletten-Erkennung bei doppelt angebundenen Wallboxen, harter Weg `CHUB_SetActive()` plus weicher Marker `duplicateOf`).

**Festschreibung Steuerwerte (1.8, auf Wunsch des EMS):**
- `currentLimitID` ist ein **schreibbarer Sollwert in A** im Bereich `minCurrent` bis `maxCurrent` (ganzzahlig; Alfen mit 0,1 A). ChargerHub begrenzt Werte auf diesen Bereich. **0 ist kein gültiger Pausewert:** go-e, DaheimLader, Fox ESS, Peblar, CHARX und ABL heben Werte unter `minCurrent` auf `minCurrent` an, KEBA, Heidelberg und Alfen schreiben 0 als Sperre ans Gerät. **Zum Pausieren immer `chargeEnableID` = false schreiben.**
- Freigabe und Limit sind getrennte Stellgrößen, **Start immer erst `chargeEnableID` = true, dann `currentLimitID`.** Bei Geräten, bei denen beides im selben Register steckt (ABL, Peblar, CHARX), wird ein Limit bei gesperrter Freigabe nur gemerkt und nicht geschrieben. Bei KEBA, Heidelberg und Alfen kann das Schreiben eines Limits größer 0 eine gesperrte Wallbox freigeben (gleiches Register).
- `phases` (1.6) = die vom Gerät **gemeldete aktuelle** Phasenzahl, nie aus Messwerten geraten: go-e aus der Phasenmaske nach dem Schütz (Register 205, auch im Automatikmodus; sonst erzwungener Modus), DaheimLader aus Register 184 (PRO), Alfen aus Register 1215 (zuletzt eingestellt), Peblar aus Register 30092 (Phasenzahl des Geräts, nicht zwingend ladend). Fehlt das Feld, ist die Phasenzahl unbekannt.
- `powerID` = Gesamtleistung des Ladepunkts in W.

**Sicherheitsnetz zu `duplicateOf`** (EMS-Auftrag, 13.09.2026): Da `duplicateOf` bewusst nicht
übers Schreibrecht entscheidet, kann eine als Dublette markierte Instanz gleichzeitig aktiver
Regler sein — was aber auch bedeutet, dass eine versehentliche Markierung unbemerkt zu zwei
gleichzeitigen Reglern führen könnte. Ist `duplicateOf` gesetzt, prüft die Instanz bei jedem
Poll den `managedBy`-Wert der Zielinstanz (per `CHUB_GetFunctions`/`OHUB_GetFunctions`,
Letzteres `function_exists`-abgesichert). Haben beide Seiten `managedBy` `none`/`ems`, zeigt
die Instanz einen Warnstatus (Instanzstatus 206, Variable „Dubletten-Warnung") — rein
sichtbar, keine automatische Sperre. Die Entscheidung bleibt beim Nutzer.

Die Regler-Hoheit („Wer regelt?“) lässt sich auch ohne Formular umstellen, z. B. von der Wallbox-Detailseite des Dashboards: `CHUB_GetManagedByOptions($id): array` liefert die für diesen Hersteller zulässigen Werte als `[{value, label}]` (`goe-controller` nur beim go-e), `CHUB_SetManagedBy($id, string $value): array` setzt und übernimmt einen zulässigen Wert und liefert `{ok, error, previous, current}`. Unzulässige Werte werden abgelehnt und ändern nichts. Die Übergabelogik der Formular-Umstellung läuft dabei mit, jede Umstellung steht mit alt/neu im Meldungsprotokoll. Aufrufer sichern beide Funktionen mit `function_exists()` ab.

Für dieselbe Dubletten-Situation gibt es außerdem die öffentliche Methode `CHUB_SetActive($id, bool): string` — deaktiviert (oder reaktiviert) Messung UND Steuerung einer Instanz vollständig, mit sichtbarer Rückmeldung. Beim Deaktivieren wird zusätzlich automatisch eine zuvor gesetzte go-e-Zwangs-Aus-Sperre freigegeben und, sofern „Wer regelt?" noch auf dem Default „Niemand" steht, auf „Anderer" umgestellt (ein bewusst gesetzter anderer Wert bleibt unangetastet). Eine laufende Ladung wird dadurch NICHT unterbrochen — nur die eigene Beobachtung/Steuerung endet.

**Eigenes Wallbox-Modul anbinden:** Wer ein eigenes Wallbox-Modul hat und es für das EMS und die Anzeigemodule sichtbar machen möchte, findet den Vertrag, die Pflichtfelder, das Steuern über `IPS_RequestAction` und ein minimales Beispiel in [docs/EIGENES_WALLBOX_MODUL.md](docs/EIGENES_WALLBOX_MODUL.md).

**Ladegeschwindigkeit messen:** `CHUB_MeasureChargeCurve($id)` fährt die Stromstufen von 6 A bis zum erlaubten Maximum ab (je Stufe etwa 50 Sekunden, insgesamt ein paar Minuten), liest die Leistung des angesteckten Fahrzeugs und meldet das Ergebnis im Vertrag (`measuredMaxPowerW`). Voraussetzungen: Fahrzeug angesteckt, `managedBy` = `none` oder `ems`, die Wallbox ist steuerbar. Während der Messung ignoriert ChargerHub Steuerbefehle von außen (Vertragsfeld `calibrating`) und stellt danach Freigabe und Limit wie vorher wieder her. Beim Abstecken wird das Ergebnis gelöscht. `CHUB_CancelChargeCurve($id)` bricht ab. Auch als Schaltfläche „Ladegeschwindigkeit messen“ im Panel „Bedienung“. **Ladefenster:** `CHUB_SetPlanWindows($id, $windows, $validUntil)` nimmt die geplanten Ladefenster eines Planers auf und meldet sie als `planWindows`.

Siehe [CLAUDE.md](CLAUDE.md) für die Konventionen des Verbunds.

### go-e: Eco und PV-Daten über die HTTP-API (seit 0.11.0)

Neben Modbus kennt die go-e die Schlüssel `ids`, `fup`, `lmo` und `lpsc` nur über die **HTTP-API v2** (in der go-e-App einschalten).
Der ChargerHub nutzt sie auf Wunsch in zwei getrennten Einstellungen (Panel „go-e: Eco und PV-Daten“, beide **standardmäßig aus**,
nur im direkten Verbindungsweg, nicht im Symbox-Gateway-Weg):

- **Netz-, PV- und Speicherleistung an die Wallbox senden** (`ids`, alle 5 s, Werte gelten 10 s): `pGrid` aus dem MeterHub-Netzzähler
  oder der eigenen Netz-Variable (+ = Bezug, − = Einspeisung), `pPv` (PV-Erzeugung) und `pAkku` (Batterie, negativ = lädt) aus dem
  InverterHub, soweit vorhanden. Damit kann die Wallbox den PV-Überschuss selbst regeln (Eco) und bucht die Energieherkunft im
  go-e-Portal. **Fail-Safe:** ohne aktuelle Netzleistung wird nichts gesendet, die Wallbox beendet den Überschuss dann nach 10 s selbst.
  Der Status steht in der Variable „PV-Daten an die Wallbox“ und im Meldungsprotokoll (nur bei Wechsel).
- **Eco-Status der Wallbox lesen** (alle 30 s): `fup` (PV-Überschuss nutzen), `lmo` (Logikmodus) und `lpsc` (letzte
  PV-Überschussrechnung). Ändert sich `lpsc` und ist `fup` an, gilt „Wallbox rechnet PV-Überschuss selbst“ und „Regelung (wer, warum)“
  zeigt den go-e Controller.

`fup` und den Logikmodus schaltet der ChargerHub **nicht** selbst, das bleibt in der go-e-App. Rechnet die Wallbox selbst, sollte kein
zweiter Regler (EMS, eigenes Überschussladen) zusätzlich das Stromlimit schreiben; das Formular und der Status weisen darauf hin.

## Lizenz

PolyForm Noncommercial 1.0.0 — privat/nicht-kommerziell frei, gewerbliche Nutzung lizenzpflichtig (Kontakt: DG65). Siehe [LICENSE](LICENSE).
