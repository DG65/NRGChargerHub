<?php

// ===========================================================================
// ChargerHub — generisches Modbus-TCP-Framework für Wallboxen verschiedener
// Hersteller. Ein Modul, ein Auswahlfeld „Wallbox-Typ" — je nach Auswahl
// werden die passenden Register und Bedienelemente freigeschaltet.
//
// Aufbau analog zu InverterHub/MeterHub:
//   CHUB_ModbusTcpClient        — gemeinsame Modbus-TCP-Grundfunktionen
//   ChargerDriverInterface — Vertrag, den jeder Wallbox-Treiber erfüllt
//   KebaDriver / AlfenDriver / HeidelbergDriver / GoeChargerDriver
//   ChargerHub              — Hauptmodul, lädt den Treiber laut Manufacturer-Property
//
// WICHTIG: Alle Registeradressen der vier Treiber stammen aus den jeweiligen
// öffentlichen Hersteller-Dokumentationen, sind aber NOCH NICHT an echter
// Hardware verifiziert (anders als bei InverterHub/MeterHub, wo viele Quirks
// live bestätigt sind). Vor Produktiveinsatz bitte die Werte gegen ein reales
// Gerät prüfen und Rückmeldungen einpflegen.
//
// Schreibzugriff (Ladefreigabe, Stromlimit) ist Kernfunktion von ChargerHub
// (Unterschied zu MeterHub, das nur liest) — das Interface ist daher näher an
// InverterHub. Der endgültige CHUB_GetFunctions-Schreib-Vertrag (welche Felder
// EMS zum Steuern nutzt) ist laut CLAUDE.md noch offen und mit der EMS-Sitzung
// abzustimmen; die hier registrierten Ident-Namen sind ein erster, änderbarer
// Vorschlag.
// ===========================================================================

require_once __DIR__ . '/../libs/CHUB_Text.php';
require_once __DIR__ . '/../libs/CHUB_Calib.php';
require_once __DIR__ . '/../libs/CHUB_Find.php';

class CHUB_ModbusTcpClient
{
    public $host;
    public $port;
    public $unitId;

    // Klartext-Grund des letzten fehlgeschlagenen Schreibzugriffs (writeSingle/
    // writeMultiple) — von der aufrufenden Instanz nach jedem Schreibversuch
    // auslesbar, damit ein stiller false-Rückgabewert nicht mehr unbegründet bleibt.
    public $lastWriteError = '';

    // Roh-Protokoll der Schreibzugriffe dieses Clients (Anfrage/Antwort als Hex) für die
    // Fehlersuche; die Instanz gibt es nur aus, wenn „Schreibbefehle protokollieren“ an ist.
    public $writeTrace = [];

    // Grund des letzten fehlgeschlagenen Verbindungsaufbaus (errstr/errno von fsockopen), damit das Log nicht nur
    // „fehlgeschlagen“ sagt (SUITE.md Stolperstein 31 d). $writeRetryable: der letzte Schreibfehler war ein
    // Verbindungs-/Zeitüberschreitungsfehler, ein Wiederholversuch ist sinnvoll (eine Modbus-Exception ist es nicht).
    public $connectError = '';
    public $writeRetryable = false;

    // Dauerhafte statt einer für jeden Zugriff neuen Verbindung (Property „PersistentConnection“,
    // von GetModbusClient() gesetzt). Fund sieckendieck, 22.09.2026: eine DaheimLader Touch PRO
    // ließ sich per ChargerHub trotz bit-identischer Schreibanfrage nicht starten/stoppen — mit
    // sehr langem Lese-Intervall (kaum noch Verbindungen) ging es sofort. Das ständige Verbinden/
    // Trennen brachte offenbar den kleinen Modbus-Server der Box aus dem Tritt. Die Verbindung wird
    // über Host+Port geteilt (auch über mehrere ChargerHub-Instanzen zum selben Gerät hinweg, z. B.
    // mehrere CHARX-Ladepunkte an einer IP), Zugriffe darauf per IPS-Semaphore serialisiert.
    public $persistent = false;

    private $batchSock = null;
    private static array $persistentSockets = [];

    public function beginBatch()
    {
        $this->endBatch();
        $s = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
        if ($s !== false) {
            stream_set_timeout($s, 3);
            $this->batchSock = $s;
        } else {
            $this->connectError = sprintf('%s (%d)', (string)$errstr, (int)$errno);
        }
    }

    public function endBatch()
    {
        if ($this->batchSock !== null) {
            @fclose($this->batchSock);
            $this->batchSock = null;
        }
    }

    public function __construct($host, $port, $unitId)
    {
        $this->host   = $host;
        $this->port   = $port;
        $this->unitId = $unitId;
    }

    public function readHolding($startReg, $count)
    {
        return $this->modbusRead(0x03, $startReg, $count);
    }

    public function readInput($startReg, $count)
    {
        return $this->modbusRead(0x04, $startReg, $count);
    }

    private function persistentKey(): string
    {
        return $this->host . ':' . $this->port;
    }

    // Liefert eine offene, noch nutzbare dauerhafte Verbindung zu Host+Port (neu verbunden, falls
    // keine vorhanden oder die vorhandene tot ist) — geteilt über alle Client-Objekte, die auf
    // dasselbe Gerät zeigen, damit ein zweiter Poll oder eine zweite Instanz sie weiterverwendet
    // statt selbst erneut zu verbinden.
    private function getPersistentSocket()
    {
        $key = $this->persistentKey();
        $s   = self::$persistentSockets[$key] ?? null;
        if (is_resource($s)) {
            $meta = @stream_get_meta_data($s);
            if ($meta !== false && empty($meta['eof']) && empty($meta['timed_out'])) {
                return $s;
            }
            @fclose($s);
            unset(self::$persistentSockets[$key]);
        }
        $s = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
        if ($s !== false) {
            stream_set_timeout($s, 3);
            self::$persistentSockets[$key] = $s;
        } else {
            $this->connectError = sprintf('%s (%d)', (string)$errstr, (int)$errno);
        }
        return $s;
    }

    // Verwirft eine als kaputt erkannte dauerhafte Verbindung, damit der nächste Zugriff neu
    // verbindet statt eine tote Verbindung wiederzuverwenden.
    private function dropPersistentSocket(): void
    {
        $key = $this->persistentKey();
        if (isset(self::$persistentSockets[$key])) {
            @fclose(self::$persistentSockets[$key]);
            unset(self::$persistentSockets[$key]);
        }
    }

    // Führt $body($sock) aus und kümmert sich um Verbindungsaufbau/-abbau je nach Modus:
    // Batch (bestehende Verbindung, siehe beginBatch()) > dauerhaft (geteilt, per Semaphore
    // serialisiert, bei Fehler verworfen) > wie bisher eine frische Verbindung je Aufruf.
    private function withSocket(callable $body)
    {
        if ($this->batchSock !== null) {
            return $body($this->batchSock, false);
        }
        if (!$this->persistent) {
            $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
            if ($sock === false) {
                $this->connectError = sprintf('%s (%d)', (string)$errstr, (int)$errno);
                return $body(false, false);
            }
            stream_set_timeout($sock, 3);
            $result = $body($sock, false);
            @fclose($sock);
            return $result;
        }

        $sem = 'CHUB_Modbus_' . $this->persistentKey();
        if (!@IPS_SemaphoreEnter($sem, 5000)) {
            return $body(false, false); // Gerät gerade anderweitig belegt — kein Grund, ewig zu warten.
        }
        try {
            $sock = $this->getPersistentSocket();
            $result = $body($sock, true);
            if ($result === null || $result === false) {
                $this->dropPersistentSocket();
            }
            return $result;
        } finally {
            @IPS_SemaphoreLeave($sem);
        }
    }

    private function modbusRead($fc, $startReg, $count)
    {
        return $this->withSocket(function ($sock, bool $isPersistent) use ($fc, $startReg, $count) {
            if ($sock === false) {
                return null;
            }

            $tid  = mt_rand(1, 65535);
            $pdu  = pack('Cnn', $fc, $startReg, $count);
            $mbap = pack('nnn', $tid, 0, strlen($pdu) + 1) . chr($this->unitId);

            @fwrite($sock, $mbap . $pdu);

            $response = '';
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline) {
                $chunk = @fread($sock, 512);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $response .= $chunk;
                if (strlen($response) >= 9) {
                    if (ord($response[7]) & 0x80) {
                        break; // Modbus-Exception (9-Byte-Antwort)
                    }
                    $byteCount = ord($response[8]);
                    if (strlen($response) >= 9 + $byteCount) {
                        break;
                    }
                }
            }

            if (strlen($response) < 9) {
                return null;
            }

            // Transaktions-ID prüfen (MBAP-Header, erste 2 Bytes) — Fund der
            // InverterHub-Sitzung (12.09.2026) an ihrer eigenen, unabhängigen
            // Modbus-Basisklasse: im Batch-/dauerhaften Modus (eine wiederverwendete
            // Verbindung für mehrere Zugriffe, siehe beginBatch()/$persistent) wurde
            // dort nie geprüft, ob eine eintreffende Antwort tatsächlich zur
            // zuletzt gestellten Anfrage gehört. Trifft die Antwort eines
            // vorherigen, bereits als Timeout gewerteten Reads verspätet doch
            // noch ein, würde sie sonst dem nächsten Read im selben Zyklus als
            // Ergebnis untergeschoben — zwei fremde Registerhälften könnten so
            // als High-/Low-Wort eines 32-Bit-Werts zusammengesetzt werden (bei
            // InverterHub real beobachtet: 261,5 MW PV-Leistung nachts).
            $rtid = (ord($response[0]) << 8) | ord($response[1]);
            if ($rtid !== $tid) {
                return null;
            }

            $rfc = ord($response[7]);
            if ($rfc & 0x80 || $rfc !== $fc) {
                return null;
            }

            $byteCount = ord($response[8]);
            $data      = substr($response, 9, $byteCount);

            $regs = [];
            for ($i = 0; $i < $count && ($i * 2 + 1) < strlen($data); $i++) {
                $regs[$i] = (ord($data[$i * 2]) << 8) | ord($data[$i * 2 + 1]);
            }
            return $regs;
        });
    }

    public function writeSingle($reg, $value)
    {
        $this->lastWriteError = '';
        $this->writeRetryable = false;
        $this->connectError = '';
        $pdu  = pack('Cnn', 0x06, $reg, $value & 0xFFFF);
        $mbap = pack('nnn', mt_rand(1, 65535), 0, strlen($pdu) + 1) . chr($this->unitId);
        $resp = $this->withSocket(function ($sock) use ($mbap, $pdu) {
            if ($sock === false) {
                $this->lastWriteError = $this->connectError !== ''
                    ? CHUB_Text::t('Connection failed: %s', $this->connectError)
                    : CHUB_Text::t('Connection failed');
                $this->writeRetryable = true;
                return false;
            }
            @fwrite($sock, $mbap . $pdu);
            return @fread($sock, 64);
        });
        $this->writeTrace[] = CHUB_Text::t('FC06 reg %d value %d | unit %d | request %s | response %s', $reg, $value & 0xFFFF, $this->unitId, bin2hex($mbap . $pdu), bin2hex((string)$resp));

        return $this->CheckWriteResponse($resp, 0x06);
    }

    public function writeMultiple($startReg, $values)
    {
        $this->lastWriteError = '';
        $this->writeRetryable = false;
        $this->connectError = '';
        $count     = count($values);
        $byteCount = $count * 2;
        $dataPart  = '';
        foreach ($values as $v) {
            $dataPart .= pack('n', $v & 0xFFFF);
        }
        $pdu  = pack('CnnC', 0x10, $startReg, $count, $byteCount) . $dataPart;
        $mbap = pack('nnn', mt_rand(1, 65535), 0, strlen($pdu) + 1) . chr($this->unitId);
        $resp = $this->withSocket(function ($sock) use ($mbap, $pdu) {
            if ($sock === false) {
                $this->lastWriteError = $this->connectError !== ''
                    ? CHUB_Text::t('Connection failed: %s', $this->connectError)
                    : CHUB_Text::t('Connection failed');
                $this->writeRetryable = true;
                return false;
            }
            @fwrite($sock, $mbap . $pdu);
            return @fread($sock, 64);
        });
        $this->writeTrace[] = CHUB_Text::t('FC16 reg %d values [%s] | unit %d | request %s | response %s', $startReg, implode(',', array_map(fn ($v) => $v & 0xFFFF, $values)), $this->unitId, bin2hex($mbap . $pdu), bin2hex((string)$resp));

        return $this->CheckWriteResponse($resp, 0x10);
    }

    // Wertet die Modbus-TCP-Antwort auf einen Schreibzugriff aus und trägt bei
    // Misserfolg eine Klartext-Ursache in $lastWriteError ein (Timeout, leere
    // Antwort, oder eine echte Modbus-Exception mit Exception-Code laut
    // Spezifikation) — bislang wurde jeder dieser Fälle undiagnostizierbar als
    // simples false durchgereicht.
    private function CheckWriteResponse($resp, int $expectedFc): bool
    {
        // Schon ein Verbindungsfehler (mit errstr/errno) eingetragen: nicht durch „keine Antwort“ überschreiben
        // — bisher ging so der eigentliche Grund (z. B. „Connection refused“) verloren.
        if (($resp === false || $resp === '') && $this->lastWriteError !== '') {
            return false;
        }
        if ($resp === false || $resp === '') {
            $this->lastWriteError = CHUB_Text::t('No response from the device (timeout)');
            $this->writeRetryable = true;
            return false;
        }
        if (strlen($resp) < 8) {
            $this->lastWriteError = CHUB_Text::t('Response too short (%d bytes)', strlen($resp));
            return false;
        }
        $fc = ord($resp[7]);
        if ($fc === $expectedFc) {
            return true;
        }
        if ($fc === ($expectedFc | 0x80) && strlen($resp) >= 9) {
            $excCode = ord($resp[8]);
            $labels = [
                1 => CHUB_Text::t('Illegal Function (function code not supported)'),
                2 => CHUB_Text::t('Illegal Data Address (register does not exist)'),
                3 => CHUB_Text::t('Illegal Data Value (value outside the permitted range)'),
                4 => CHUB_Text::t('Slave Device Failure'),
                6 => CHUB_Text::t('Slave Device Busy'),
            ];
            $this->lastWriteError = CHUB_Text::t('Modbus exception code %d (%s)', $excCode, $labels[$excCode] ?? CHUB_Text::t('unknown'));
            return false;
        }
        $this->lastWriteError = CHUB_Text::t('Unexpected function code in response: 0x%s', dechex($fc));
        return false;
    }

    public function u16($regs, $offset)
    {
        return isset($regs[$offset]) ? ($regs[$offset] & 0xFFFF) : 0;
    }

    public function s16($regs, $offset)
    {
        $v = $this->u16($regs, $offset);
        return $v > 32767 ? $v - 65536 : $v;
    }

    public function u32($regs, $offset)
    {
        return (($this->u16($regs, $offset) << 16) | $this->u16($regs, $offset + 1));
    }

    public function s32($regs, $offset)
    {
        $v = $this->u32($regs, $offset);
        return $v > 2147483647 ? $v - 4294967296 : $v;
    }

    // 32-Bit mit getauschter Wortreihenfolge (CDAB) — go-eCharger-Firmware 60.3
    // hatte laut offizieller Modbus-Doku vertauschte Bytes, seit 60.4 behoben.
    public function u32sw($regs, $offset)
    {
        return (($this->u16($regs, $offset + 1) << 16) | $this->u16($regs, $offset));
    }

    public function readStr($regs, $offset, int $regCount)
    {
        $s = '';
        for ($i = 0; $i < $regCount; $i++) {
            $r  = $this->u16($regs, $offset + $i);
            $s .= chr(($r >> 8) & 0xFF) . chr($r & 0xFF);
        }
        return rtrim($s, "\x00 ");
    }

    // IEEE-754 Float32 über 2 Register, Big-Endian (ABCD) — Standard bei Alfen.
    public function readFloat32($regs, $offset)
    {
        $hi  = $this->u16($regs, $offset);
        $lo  = $this->u16($regs, $offset + 1);
        $raw = pack('nn', $hi, $lo);
        $val = unpack('G', $raw);
        return (float)($val[1] ?? 0.0);
    }

    public function writeFloat32($startReg, float $value)
    {
        $raw  = pack('G', $value);
        $w    = unpack('n2', $raw);
        return $this->writeMultiple($startReg, [$w[1], $w[2]]);
    }

    public function writeDouble64($startReg, float $value)
    {
        $raw = pack('E', $value);
        $w   = unpack('n4', $raw);
        return $this->writeMultiple($startReg, [$w[1], $w[2], $w[3], $w[4]]);
    }

    // IEEE-754 Float64 (Double) über 4 Register, Big-Endian (Reserve für
    // künftige Treiber mit Float64-Energiezählern, wie PAC2200 in MeterHub).
    public function readDouble64($regs, $offset)
    {
        $raw = pack(
            'nnnn',
            $this->u16($regs, $offset),
            $this->u16($regs, $offset + 1),
            $this->u16($regs, $offset + 2),
            $this->u16($regs, $offset + 3)
        );
        $val = unpack('E', $raw);
        return (float)($val[1] ?? 0.0);
    }
}

// ---------------------------------------------------------------------------
// CHUB_ModbusAsciiClient — Modbus ASCII über einen rohen TCP-Socket, für ABL
// eMH1/eMH2/eMH3 (Fund der Community, 15.09.2026, Forum-Thread ChargerHub):
// ABL spricht KEIN binäres Modbus TCP, sondern Modbus ASCII über RS485 —
// Nutzer binden das über einen reinen RS485-zu-Ethernet-Wandler ein, der die
// seriellen ASCII-Bytes 1:1 durchreicht (kein Protokoll-Gateway). Frame:
// ":" + Hex-Text-Payload + Hex-LRC + CRLF. Erbt von CHUB_ModbusTcpClient nur
// wegen der gemeinsamen u16/u32/Konstruktor-Helfer — die eigentliche
// Übertragung (readHolding/writeSingle/writeMultiple) ist komplett neu, da
// das Byte-Format nichts mit MBAP/binärem Modbus zu tun hat.
class CHUB_ModbusAsciiClient extends CHUB_ModbusTcpClient
{
    // Longitudinal Redundancy Check: Zweierkomplement der Bytesumme modulo
    // 256 — Standard-Prüfsumme von Modbus ASCII (per Hand gegen das
    // PDF-Beispiel „:010300030001F8" nachgerechnet: Summe 0x08, LRC 0xF8).
    private function lrc(string $bytes): int
    {
        $sum = 0;
        for ($i = 0; $i < strlen($bytes); $i++) {
            $sum += ord($bytes[$i]);
        }
        return (0x100 - ($sum & 0xFF)) & 0xFF;
    }

    private function buildFrame(string $pdu): string
    {
        return ':' . strtoupper(bin2hex($pdu)) . strtoupper(sprintf('%02X', $this->lrc($pdu))) . "\r\n";
    }

    // Liest einen vollständigen Frame bis CRLF, entfernt das Start-Zeichen
    // und prüft die LRC. Start-Zeichen laut Modbus-ASCII-Standard ist ":" für
    // BEIDE Richtungen — manche ABL-Geräte weichen laut Community-Berichten
    // vom Standard ab und senden in Antworten wohl ">" statt ":" (das
    // ABL-eigene Protokoll-PDF selbst nutzt ">" nur als Lesehilfe für
    // "Antwort", nicht zwangsläufig als echtes Wire-Byte — deshalb werden
    // hier vorsichtshalber beide Zeichen akzeptiert statt nur eines).
    private function readAsciiFrame($sock): ?string
    {
        $buf      = '';
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $chunk = @fread($sock, 512);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
            if (strpos($buf, "\r\n") !== false) {
                break;
            }
        }
        $pos = strpos($buf, "\r\n");
        if ($pos === false) {
            return null;
        }
        $line = ltrim(substr($buf, 0, $pos), ':>');
        if (strlen($line) < 4 || strlen($line) % 2 !== 0) {
            return null;
        }
        $bytes = @hex2bin($line);
        if ($bytes === false || strlen($bytes) < 2) {
            return null;
        }
        $lrcByte = ord(substr($bytes, -1));
        $payload = substr($bytes, 0, -1);
        if ($this->lrc($payload) !== $lrcByte) {
            return null; // Prüfsumme falsch -> Frame verwerfen, nicht raten
        }
        return $payload;
    }

    public function readHolding($startReg, $count)
    {
        return $this->asciiRead(0x03, $startReg, $count);
    }

    public function readInput($startReg, $count)
    {
        return $this->asciiRead(0x04, $startReg, $count);
    }

    private function asciiRead($fc, $startReg, $count)
    {
        $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
        if ($sock === false) {
            return null;
        }
        stream_set_timeout($sock, 3);

        $pdu = chr($this->unitId) . chr($fc) . pack('n', $startReg) . pack('n', $count);
        @fwrite($sock, $this->buildFrame($pdu));
        $response = $this->readAsciiFrame($sock);
        fclose($sock);

        if ($response === null || strlen($response) < 3) {
            return null;
        }
        $rFc = ord($response[1]);
        if ($rFc & 0x80 || $rFc !== $fc) {
            return null;
        }
        $byteCount = ord($response[2]);
        $data      = substr($response, 3, $byteCount);

        $regs = [];
        for ($i = 0; $i < $count && ($i * 2 + 1) < strlen($data); $i++) {
            $regs[$i] = (ord($data[$i * 2]) << 8) | ord($data[$i * 2 + 1]);
        }
        return $regs;
    }

    // ABL unterstützt laut Protokoll-PDF nur FC 0x03 (read) und 0x10 (write
    // multiple) — kein FC 0x06. Ein Einzelregister-Schreiben läuft deshalb
    // (wie beim go-eCharger) über writeMultiple() mit einem Wert.
    public function writeSingle($reg, $value)
    {
        return $this->writeMultiple($reg, [$value]);
    }

    public function writeMultiple($startReg, $values)
    {
        $this->lastWriteError = '';
        $this->writeRetryable = false;
        $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
        if ($sock === false) {
            $this->lastWriteError = CHUB_Text::t('Connection failed: %s (%d)', $errstr, $errno);
            $this->writeRetryable = true;
            return false;
        }
        stream_set_timeout($sock, 3);

        $count    = count($values);
        $dataPart = '';
        foreach ($values as $v) {
            $dataPart .= pack('n', $v & 0xFFFF);
        }
        $pdu = chr($this->unitId) . chr(0x10) . pack('n', $startReg) . pack('n', $count) . chr($count * 2) . $dataPart;
        @fwrite($sock, $this->buildFrame($pdu));
        $response = $this->readAsciiFrame($sock);
        fclose($sock);

        if ($response === null) {
            $this->lastWriteError = CHUB_Text::t('No response from the device (timeout or checksum error)');
            $this->writeRetryable = true;
            return false;
        }
        if (strlen($response) < 2) {
            $this->lastWriteError = CHUB_Text::t('Response too short');
            return false;
        }
        $rFc = ord($response[1]);
        if ($rFc === 0x10) {
            return true;
        }
        if ($rFc === 0x90 && strlen($response) >= 3) {
            $this->lastWriteError = CHUB_Text::t('Modbus exception code %d', ord($response[2]));
            return false;
        }
        $this->lastWriteError = CHUB_Text::t('Unexpected function code in response: 0x%s', dechex($rFc));
        return false;
    }
}

// ---------------------------------------------------------------------------
// CHUB_ModbusGatewayClient — Fassade für Symcons NATIVES Modbus-Gateway-Modul
// (SendDataToParent/ForwardData) als ZUSÄTZLICHER Verbindungsweg für Nutzer
// mit eingebautem Symbox-RS485-Port, siehe SUITE.md 9j — ERSETZT NICHT den
// bestehenden direkten Socket-Weg (CHUB_ModbusTcpClient), nur eine Option
// mehr (Property "ConnectionType").
//
// Verbund-Abstimmung mit InverterHub/MeterHub (17./18.09.2026): identisches
// Interface wie CHUB_ModbusTcpClient (readHolding/readInput/writeSingle/
// writeMultiple/Konstruktor), damit KEIN Treiber angepasst werden muss —
// nur GetModbusClient() wählt die Klasse. Modbus ASCII (ABL) bleibt bewusst
// außen vor: Symcons natives Modul kennt laut eigener Doku nur „RTU
// (seriell binär) und TCP/IP", kein ASCII-Framing.
//
// LESEZUGRIFF (18.09.2026): Schema für Function 3/4 verbundweit geklärt und
// gegen das offizielle Symcon-Referenzmodul verifiziert (github.com/symcon/
// SymconBC/blob/master/EM24-DIN/module.php) — MeterHub hat denselben Weg
// bereits live (0.29.8-beta.1). WICHTIG, live an echter Hardware von
// MeterHub bestätigt: die Unit-/Slave-ID steht NICHT im Anfrage-Buffer,
// sondern ist Property ("DeviceID") einer dazwischenliegenden nativen
// Gateway-Splitter-Instanz — unsere eigene "UnitId"-Property greift im
// Symbox-Modus NICHT, der Nutzer muss die ChargerHub-Instanz stattdessen im
// Objektbaum unter die passende Splitter-Instanz hängen (I/O-Auswahl oben
// im Instanz-Formular). Wie diese Verknüpfung technisch hergestellt werden
// soll (ConnectParent() ist laut InverterHub ungeeignet — legt ungefragt
// eine neue Parent-Instanz an), ist noch offen.
//
// SCHREIBZUGRIFF weiterhin STUB: Das offizielle Referenzmodul deckt nur
// lesende Zugriffe ab (reiner Zähler), keine Schreib-Beispiele — die
// "Data"-Kodierung für Function 16 ist damit nicht belegt, nur eine
// Vermutung. Wird erst übernommen, sobald MeterHub/InverterHub das anhand
// eines eigenen Tests bestätigen — ein falsch kodierter Schreibzugriff wäre
// an echter Hardware ein echtes Risiko.
class CHUB_ModbusGatewayClient extends CHUB_ModbusTcpClient
{
    // Vom aufrufenden Modul übergebener Aufruf von $this->SendDataToParent() —
    // diese Client-Klasse ist bewusst kein IPSModule (siehe Konstruktor-
    // Kompatibilität mit CHUB_ModbusTcpClient), kann die SDK-Methode also
    // nicht selbst aufrufen. Siehe GetModbusClient().
    private $sendDataToParent;

    private static bool $writeStubLoggedOnce = false;

    // Vom aufrufenden Modul gesetzter Log-Callback (diese Klasse hat kein $this->LogMessage):
    // function (string $text). Store-Review-Konvention 12.10.2026: Logging nur über die
    // Modulklasse, nie direkt über die globale Log-Funktion.
    public $logger = null;

    public function __construct($host, $port, $unitId, ?callable $sendDataToParent = null)
    {
        parent::__construct($host, $port, $unitId);
        $this->sendDataToParent = $sendDataToParent;
    }

    private function logWriteStub(): void
    {
        if (self::$writeStubLoggedOnce) {
            return;
        }
        self::$writeStubLoggedOnce = true;
        if ($this->logger !== null) {
            ($this->logger)(CHUB_Text::t('Symbox gateway: write access through the "Symbox gateway" is not implemented yet - the official Symcon reference module only covers read access (see SUITE.md 9j). Charging enable and current limit do not work through this connection type yet.'));
        }
    }

    private function gatewayRead(int $function, $startReg, int $count): ?array
    {
        if ($this->sendDataToParent === null) {
            return null;
        }
        $payload = json_encode([
            'DataID'   => '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}',
            'Function' => $function,
            'Address'  => $startReg,
            'Quantity' => $count,
            'Data'     => '',
        ]);
        try {
            $response = ($this->sendDataToParent)($payload);
        } catch (\Throwable $e) {
            // Kein Parent verknüpft, oder Parent nicht bereit — kein Fatal,
            // wie bei den anderen Clients ein stiller null-Rückgabewert.
            return null;
        }
        if ($response === false || $response === null || $response === '') {
            return null;
        }
        // Laut Referenzmodul: rohe Binärdaten, die ersten 2 Byte übersprungen
        // (vermutlich Byte-Count wie bei binärem Modbus), Rest als 16-Bit-
        // Worte big-endian.
        $words = @unpack('n*', substr((string)$response, 2));
        if ($words === false) {
            return null;
        }
        $regs = array_values($words); // unpack() liefert 1-indiziert
        if (count($regs) < $count) {
            return null;
        }
        return array_slice($regs, 0, $count);
    }

    public function readHolding($startReg, $count)
    {
        return $this->gatewayRead(3, $startReg, $count);
    }

    public function readInput($startReg, $count)
    {
        return $this->gatewayRead(4, $startReg, $count);
    }

    public function writeSingle($reg, $value)
    {
        $this->logWriteStub();
        $this->lastWriteError = CHUB_Text::t('Write access through the "Symbox gateway" is not implemented yet (see SUITE.md 9j).');
        return false;
    }

    public function writeMultiple($startReg, $values)
    {
        $this->logWriteStub();
        $this->lastWriteError = CHUB_Text::t('Write access through the "Symbox gateway" is not implemented yet (see SUITE.md 9j).');
        return false;
    }
}

// ---------------------------------------------------------------------------
// ChargerDriverInterface — Vertrag, den jeder Wallbox-Treiber erfüllt
// ---------------------------------------------------------------------------

// openWB Primary (software2): HTTP/simpleAPI, never the Pro's Modbus port.
// Keep the standard ChargerHub driver interface; this client deliberately has
// no Modbus read/write implementation. A subclass is used only to preserve
// the existing GetModbusClient() return type and logging contract.
class CHUB_OpenWBHttpClient extends CHUB_ModbusTcpClient
{
    private int $chargePointId;
    private bool $https;
    private string $bearerToken;
    private string $lastError = '';
    // Wartezeit je HTTP-Anfrage in Sekunden. Fund Dirk Allard (27.11.2026): nach dem Update auf openWB 2.4 alpha-1 antwortet
    // die Primary langsamer, mit festen 3 s scheiterte jede Anfrage („Connection failed“).
    private float $timeout;

    public function __construct(string $host, int $port, int $chargePointId, bool $https = false, string $bearerToken = '', float $timeout = 8.0)
    {
        parent::__construct($host, $port, 0);
        $this->chargePointId = $chargePointId;
        $this->https = $https;
        $this->bearerToken = $bearerToken;
        $this->timeout = max(1.0, min(60.0, $timeout));
    }

    public function getTimeout(): float
    {
        return $this->timeout;
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    // Protected transport boundary makes offline fixture tests possible.
    // No redirect is followed (in particular, never forward a bearer token).
    protected function httpRequest(string $method, array $parameters): ?string
    {
        if ($this->bearerToken !== '' && !$this->https) {
            $this->lastError = CHUB_Text::t('Bearer authentication requires HTTPS.');
            return null;
        }
        $url = ($this->https ? 'https://' : 'http://') . $this->host . ':' . $this->port
            . '/openWB/simpleAPI/simpleapi.php';
        $payload = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $headers = ['Accept: application/json'];
        if ($this->bearerToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->bearerToken;
        }
        if ($method === 'GET') {
            $url .= '?' . $payload;
        } else {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $method === 'POST' ? $payload : '',
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $startedAt = microtime(true);
        $body = @file_get_contents($url, false, $context);
        $elapsed = microtime(true) - $startedAt;
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        foreach ($responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $m)) {
                $status = (int)$m[1];
            }
        }
        if ($body === false) {
            // PHP meldet eine ausbleibende Antwort nur als „HTTP request failed!“: als Zeitüberschreitung gilt, wenn die Anfrage
            // die Wartezeit praktisch ausgeschöpft hat (eine abgelehnte Verbindung scheitert sofort).
            $detail = (string)(error_get_last()['message'] ?? '');
            $this->lastError = ($elapsed >= $this->timeout - 0.3 || stripos($detail, 'timed out') !== false)
                ? CHUB_Text::t('HTTP request timed out after %d s: increase the timeout in the instance (openWB can answer slowly after an update).', (int)$this->timeout)
                : CHUB_Text::t('HTTP connection failed (address, port, TLS or timeout).');
            return null;
        }
        if ($status < 200 || $status >= 300) {
            $this->lastError = CHUB_Text::t('HTTP status %s from openWB Primary.', $status);
            return null;
        }
        $this->lastError = '';
        return (string)$body;
    }

    public function getChargePoint(): ?array
    {
        if ($this->chargePointId < 0) {
            $this->lastError = CHUB_Text::t('An explicit openWB chargepoint ID is required.');
            return null;
        }
        $body = $this->httpRequest('GET', ['get_chargepoint_all' => $this->chargePointId]);
        if ($body === null) {
            return null;
        }
        $decoded = json_decode($body, true);
        $key = 'chargepoint_' . $this->chargePointId;
        $data = is_array($decoded) ? ($decoded[$key] ?? null) : null;
        // No partial "healthy" snapshot: otherwise an absent meter or plug
        // field would leave a plausible-looking zero in the EMS/Dashboard.
        if (!is_array($data) || !isset($data['power'], $data['imported'])
            || !is_numeric($data['power']) || !is_numeric($data['imported'])
            || !is_finite((float)$data['power']) || !is_finite((float)$data['imported'])
            || (float)$data['power'] < 0 || (float)$data['imported'] < 0
            || !in_array($data['plug_state'] ?? null, [true, false, 0, 1, '0', '1'], true)) {
            $this->lastError = CHUB_Text::t('Invalid openWB response (power/imported/plug_state incomplete).');
            return null;
        }
        $this->lastError = '';
        return $data;
    }

    private function postCommand(string $name, $value): bool
    {
        $this->lastWriteError = '';
        if ($this->chargePointId < 0) {
            $this->lastWriteError = CHUB_Text::t('No chargepoint ID configured.');
            return false;
        }
        $params = [$name => $value, 'chargepoint_nr' => $this->chargePointId];
        $body = $this->httpRequest('POST', $params);
        if ($body === null) {
            $this->lastWriteError = $this->lastError;
            return false;
        }
        $reply = json_decode($body, true);
        if (is_array($reply) && (isset($reply['error']) && $reply['error'] !== ''
            || array_key_exists('ok', $reply) && $reply['ok'] === false
            || array_key_exists('success', $reply) && $reply['success'] === false)) {
            $this->lastWriteError = CHUB_Text::t('openWB Primary rejected %s.', $name);
            return false;
        }
        $this->writeTrace[] = CHUB_Text::t('openWB Primary: %s=%s (chargepoint_nr=%s, HTTP 2xx)', $name, (string)$value, $this->chargePointId);
        return true;
    }

    public function setChargeMode(string $mode): bool
    {
        if (!in_array($mode, ['instant', 'stop'], true)) {
            $this->lastWriteError = CHUB_Text::t('Only explicit instant/stop control is supported.');
            return false;
        }
        return $this->postCommand('set_chargemode', $mode);
    }

    public function setCurrent(int $amps): bool
    {
        if ($amps < 6 || $amps > 32) {
            $this->lastWriteError = CHUB_Text::t('Current outside openWB simpleAPI range (6–32 A).');
            return false;
        }
        return $this->postCommand('chargecurrent', $amps);
    }
}

interface ChargerDriverInterface
{
    /**
     * Immer aktive Basisvariablen.
     * [ident, caption, type(F/I/B/S), profile, archive, group, reg]
     */
    public function getBaseVars();

    /**
     * Optionale Variablengruppen, je Property-Name (Checkbox in der Instanz).
     * ['GroupXYZ' => ['caption' => '...', 'vars' => [...]]]
     */
    public function getOptionalGroups();

    /** Custom-Profile, die dieser Treiber anlegt: [name => [type, suffix, min, max, step, digits]] */
    public function getProfiles();

    /** Enum-Profile (Assoziationen): [name => [wert => [label, farbe]]] */
    public function getEnumProfiles();

    /** Liest alle Werte. Rückgabe: Verbindung erfolgreich? */
    public function readValues($mb, $hub);

    /** Verarbeitet einen Schreibzugriff (RequestAction) auf ein Steuer-Ident. */
    public function writeControl($mb, $hub, string $ident, $value);
}

// ---------------------------------------------------------------------------
// CHUB_MqttMiniClient — minimaler MQTT-3.1.1-Client (nur QoS 0, keine
// Persistenz zwischen Aufrufen) für die go-e-RFID-Kartenzähler, die nur über
// MQTT verfügbar sind (siehe GoeChargerDriver-Kommentar). Bewusst KEINE
// Abhängigkeit von einer fremden Symcon-"MQTT Client"-Instanz (Splitter) —
// exakt dasselbe Prinzip wie CHUB_ModbusTcpClient: eigener roher Socket,
// Verbindung wird bei jedem Poll neu aufgebaut (kein Zustand über
// Timer-Aufrufe hinweg, siehe dortiger Kommentar). Da go-e seine Werte als
// RETAINED Topics veröffentlicht, liefert der Broker den aktuellen Stand
// sofort nach dem SUBSCRIBE — ein Neuaufbau pro Poll ist dafür ausreichend.
// PUBACK für QoS 1 wird bewusst NICHT gesendet (kurzlebige Verbindung, der
// Broker liefert beim nächsten Poll ohnehin erneut — unschädlich, da wir nur
// den letzten Stand je Topic übernehmen, keine Zustellgarantie brauchen).
class CHUB_MqttMiniClient
{
    private $host;
    private $port;
    private $lastError = '';

    public function __construct(string $host, int $port)
    {
        $this->host = $host;
        $this->port = $port;
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    // Verbindet, abonniert $topicFilters, sammelt für $budgetSec Sekunden
    // eingehende PUBLISH-Nachrichten und trennt wieder. Rückgabe:
    // [['topic' => string, 'payload' => string], ...]
    public function fetch(array $topicFilters, string $clientId, string $username = '', string $password = '', float $budgetSec = 2.5): array
    {
        $this->lastError = '';
        $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
        if ($sock === false) {
            $this->lastError = CHUB_Text::t('Connection failed: %s (%d)', $errstr, $errno);
            return [];
        }
        stream_set_timeout($sock, 3);

        @fwrite($sock, $this->buildConnect($clientId, $username, $password));
        $connAck = $this->readPacket($sock, 3.0);
        if ($connAck === null || $connAck['type'] !== 2) {
            $this->lastError = CHUB_Text::t('CONNACK failed (no or incomplete response)');
            @fclose($sock);
            return [];
        }
        $returnCode = ord($connAck['body'][1] ?? "\xFF");
        if ($returnCode !== 0) {
            $labels = [
                1 => CHUB_Text::t('protocol version not accepted'),
                2 => CHUB_Text::t('client ID rejected'),
                3 => CHUB_Text::t('server unavailable'),
                4 => CHUB_Text::t('wrong user name or password'),
                5 => CHUB_Text::t('not authorized'),
            ];
            $this->lastError = CHUB_Text::t('CONNACK error code %d (%s)', $returnCode, $labels[$returnCode] ?? CHUB_Text::t('unknown'));
            @fclose($sock);
            return [];
        }

        @fwrite($sock, $this->buildSubscribe($topicFilters, 1));
        // SUBACK abwarten, aber Inhalt nicht auswerten — reicht als Bestätigung,
        // dass der Broker die Anfrage verarbeitet hat.
        $this->readPacket($sock, 2.0);

        $results = [];
        $deadline = microtime(true) + $budgetSec;
        while (microtime(true) < $deadline) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }
            $pkt = $this->readPacket($sock, $remaining);
            if ($pkt === null) {
                break; // Timeout ohne weitere Daten — fertig.
            }
            if ($pkt['type'] === 3) { // PUBLISH
                $parsed = $this->parsePublish($pkt['flags'], $pkt['body']);
                if ($parsed !== null) {
                    $results[] = $parsed;
                }
            }
        }

        @fclose($sock);
        return $results;
    }

    private function buildConnect(string $clientId, string $username = '', string $password = ''): string
    {
        $protoName = $this->encodeStr('MQTT');
        $flags     = 0x02; // Clean Session
        $payload   = $this->encodeStr($clientId);
        if ($username !== '') {
            $flags   |= 0x80; // Username Flag
            $payload .= $this->encodeStr($username);
            if ($password !== '') {
                $flags   |= 0x40; // Password Flag
                $payload .= $this->encodeStr($password);
            }
        }
        $keepAlive = pack('n', 60);
        $varHeader = $protoName . "\x04" . chr($flags) . $keepAlive;
        $remaining = $this->encodeLength(strlen($varHeader) + strlen($payload));
        return "\x10" . $remaining . $varHeader . $payload;
    }

    private function buildSubscribe(array $topicFilters, int $packetId): string
    {
        $varHeader = pack('n', $packetId);
        $payload   = '';
        foreach ($topicFilters as $t) {
            $payload .= $this->encodeStr($t) . "\x00"; // QoS 0 angefragt
        }
        $remaining = $this->encodeLength(strlen($varHeader) + strlen($payload));
        return "\x82" . $remaining . $varHeader . $payload;
    }

    private function parsePublish(int $flags, string $body)
    {
        if (strlen($body) < 2) {
            return null;
        }
        $topicLen = (ord($body[0]) << 8) | ord($body[1]);
        if (strlen($body) < 2 + $topicLen) {
            return null;
        }
        $topic  = substr($body, 2, $topicLen);
        $offset = 2 + $topicLen;
        $qos    = ($flags >> 1) & 0x03;
        if ($qos > 0) {
            $offset += 2; // Packet Identifier überspringen (nicht benötigt)
        }
        $payload = substr($body, $offset);
        return ['topic' => $topic, 'payload' => $payload];
    }

    // Liest genau EIN vollständiges MQTT-Kontrollpaket (Fixed Header +
    // Remaining Length + Body) oder gibt null zurück, wenn innerhalb von
    // $timeoutSec nichts Vollständiges ankommt.
    private function readPacket($sock, float $timeoutSec)
    {
        $deadline = microtime(true) + max($timeoutSec, 0.1);
        $first = $this->readExact($sock, 1, $deadline);
        if ($first === null) {
            return null;
        }
        $type  = (ord($first) >> 4) & 0x0F;
        $flags = ord($first) & 0x0F;

        $multiplier = 1;
        $remaining  = 0;
        do {
            $b = $this->readExact($sock, 1, $deadline);
            if ($b === null) {
                return null;
            }
            $byte = ord($b);
            $remaining += ($byte & 0x7F) * $multiplier;
            $multiplier *= 128;
        } while (($byte & 0x80) !== 0);

        $body = $remaining > 0 ? $this->readExact($sock, $remaining, $deadline) : '';
        if ($body === null) {
            return null;
        }
        return ['type' => $type, 'flags' => $flags, 'body' => $body];
    }

    private function readExact($sock, int $len, float $deadline)
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0 || feof($sock)) {
                return null;
            }
            stream_set_timeout($sock, (int)max(1, ceil($remaining)));
            $chunk = @fread($sock, $len - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = @stream_get_meta_data($sock);
                if (!empty($meta['timed_out'])) {
                    return null;
                }
                continue;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function encodeStr(string $s): string
    {
        return pack('n', strlen($s)) . $s;
    }

    private function encodeLength(int $len): string
    {
        $out = '';
        do {
            $byte = $len % 128;
            $len  = intdiv($len, 128);
            if ($len > 0) {
                $byte |= 0x80;
            }
            $out .= chr($byte);
        } while ($len > 0);
        return $out;
    }
}

// ---------------------------------------------------------------------------
// KebaDriver — KEBA KeContact P30/P40, Modbus TCP, Unit-ID standardmäßig 255.
// Registeradressen und Eigenheiten gegen die evcc-Referenzimplementierung
// (charger/keba-modbus.go, an realer Hardware erprobt) abgeglichen:
// - ALLE Werte sind 32-Bit-Werte über 2 Register (auch Status/Kabelstatus) —
//   ein 1-Register-Read liefert nur das (immer leere) High-Word.
// - Gelesen wird per FC 0x03 (Holding), geschrieben per FC 0x06.
// - KEBA unterstützt keine Block-Reads über Wertegrenzen hinweg — jeder
//   Datenpunkt wird einzeln gelesen.
// - 1036 ist die GESAMT-Energie, die Sitzungsenergie liegt auf 1502.
// - Ladefreigabe: Holding 5014 (P30). P40-Geräte haben kein 5014 und werden
//   über das Stromlimit 5004 freigegeben/gesperrt (evcc-Erkenntnis) — hier
//   noch nicht gesondert behandelt.
// Weiterhin UNGETESTET an echter Hardware in diesem Modul.
// ---------------------------------------------------------------------------

// openWB software2 Primary: a Pro remains paired to its Primary. Only the
// Primary is queried/commanded; no direct Modbus/OCPP access to the Pro.
// Source: https://wiki.openwb.de/doku.php?id=openwb:vc:2.3.x:simpleapi
class OpenWBPrimaryDriver implements ChargerDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['connected', 'Connection', 'B', '~Alert.Reversed', true, 'errors', 'openWB Primary simpleAPI GET'],
            ['vehicle_plugged', 'Vehicle connected', 'B', 'CHB.Connected', true, 'device', 'plug_state'],
            ['power', 'Charging power', 'F', 'NRG.Watt', true, 'device', 'power (W)'],
            ['energy_total', 'Total energy', 'F', 'NRG.kWh', true, 'device', 'imported (Wh converted to kWh)'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Voltage/current per phase', 'vars' => [
                ['voltage_l1', 'Voltage L1', 'F', 'NRG.Volt', true, 'phases', 'voltages[0]'],
                ['voltage_l2', 'Voltage L2', 'F', 'NRG.Volt', true, 'phases', 'voltages[1]'],
                ['voltage_l3', 'Voltage L3', 'F', 'NRG.Volt', true, 'phases', 'voltages[2]'],
                ['current_l1', 'Current L1', 'F', 'NRG.Ampere', true, 'phases', 'currents[0]'],
                ['current_l2', 'Current L2', 'F', 'NRG.Ampere', true, 'phases', 'currents[1]'],
                ['current_l3', 'Current L3', 'F', 'NRG.Ampere', true, 'phases', 'currents[2]'],
            ]],
            'GroupOpenWBStatus' => ['caption' => 'openWB charging/status information', 'vars' => [
                ['openwb_mode', 'openWB charging mode', 'S', '', true, 'device', 'chargemode'],
                ['openwb_state_text', 'Charging status text', 'S', '', true, 'device', 'state_str'],
                ['openwb_soc', 'SoC of vehicle assigned in openWB', 'F', 'CHB.OpenWBSoc', true, 'device', 'soc / soc.soc: assigned vehicle, even when unplugged; not pro_soc'],
                ['openwb_soc_available', 'Assigned-vehicle SoC available', 'B', '', true, 'device', 'false = unknown; true does not imply that a vehicle is plugged in'],
                ['openwb_vehicle_name', 'Vehicle from openWB', 'S', '', true, 'device', 'vehicle_name'],
                ['error_code', 'openWB fault code', 'I', '', true, 'errors', 'fault_state'],
                ['openwb_fault_text', 'openWB fault description', 'S', '', true, 'errors', 'fault_str'],
            ]],
            'GroupDevice' => ['caption' => 'Device information', 'vars' => [
                ['dev_serial', 'Serial number', 'S', '', false, 'device', 'serial_number'],
                ['dev_firmware', 'Firmware version', 'S', '', false, 'device', 'version'],
            ]],
            // Explicit opt-in. The Primary remains the only low-level EVSE
            // regulator. The NRG EMS may set its high-level instant mode
            // only after the user consciously transfers the policy authority.
            'GroupOpenWBControl' => ['caption' => 'Enable NRG EMS commands via openWB Primary (advanced; default off)', 'default' => false, 'vars' => [
                ['ctl_enable', 'Charging enable', 'B', '~Switch', true, 'control', 'set_chargemode=instant/stop'],
                ['ctl_curr_limit', 'Current limit (A)', 'I', 'CHB.Ampere6to32', true, 'control', 'chargecurrent (only in instant mode)'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt' => [VARIABLETYPE_FLOAT, ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.kWh' => [VARIABLETYPE_FLOAT, ' kWh', 0.0, 9999999.0, 0.01, 2],
            'NRG.Volt' => [VARIABLETYPE_FLOAT, ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere' => [VARIABLETYPE_FLOAT, ' A', 0.0, 80.0, 0.1, 1],
            'CHB.Ampere6to32' => [VARIABLETYPE_INTEGER, ' A', 0, 32, 1, 0],
            'CHB.OpenWBSoc' => [VARIABLETYPE_FLOAT, ' %', 0.0, 100.0, 0.1, 1],
        ];
    }

    public function getEnumProfiles()
    {
        return [];
    }

    private static function number(array $data, string $key): ?float
    {
        if (!isset($data[$key]) || !is_numeric($data[$key])) {
            return null;
        }
        $v = (float)$data[$key];
        return is_finite($v) ? $v : null;
    }

    private static function boolean($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1 || $value === '0' || $value === '1') {
            return (bool)$value;
        }
        return null;
    }

    // The GET status reports 'instant_charging' (as confirmed on a live
    // openWB Primary); the simpleAPI POST parameter is instead 'instant'.
    // Accept older/alternate read representations without changing the
    // read-only status variable or the documented POST command.
    private static function isInstantMode(string $mode): bool
    {
        return in_array($mode, ['instant_charging', 'instant'], true);
    }

    public function readValues($mb, $hub)
    {
        if (!($mb instanceof CHUB_OpenWBHttpClient)) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $data = $mb->getChargePoint();
        $hub->SetVarBool('connected', $data !== null);
        if ($data === null) {
            $hub->SetOpenWBError($mb->getLastError());
            return false;
        }
        $hub->SetOpenWBError('');
        $hub->SetVarFloat('power', (float)$data['power']);
        $importWh = self::number($data, 'imported');
        if ($importWh !== null && $importWh >= 0) {
            $hub->SetVarFloat('energy_total', $importWh / 1000.0);
        }
        $plug = self::boolean($data['plug_state'] ?? null);
        if ($plug !== null) {
            $hub->SetVarBool('vehicle_plugged', $plug);
        }
        $phases = self::number($data, 'phases_in_use');
        $hub->SetPhaseInfo($phases !== null ? (int)$phases : 0, -1);
        if ($hub->GroupActive('GroupPhases')) {
            foreach (['voltage' => 'voltages', 'current' => 'currents'] as $prefix => $apiKey) {
                $values = $data[$apiKey] ?? null;
                if (!is_array($values)) {
                    continue;
                }
                foreach ([0 => 'l1', 1 => 'l2', 2 => 'l3'] as $index => $phase) {
                    $v = $values[$index] ?? null;
                    if (is_numeric($v) && is_finite((float)$v)) {
                        $hub->SetVarFloat($prefix . '_' . $phase, (float)$v);
                    }
                }
            }
        }
        if ($hub->GroupActive('GroupOpenWBStatus')) {
            foreach (['chargemode' => 'openwb_mode', 'state_str' => 'openwb_state_text',
                'vehicle_name' => 'openwb_vehicle_name', 'fault_str' => 'openwb_fault_text'] as $apiKey => $ident) {
                if (isset($data[$apiKey]) && is_string($data[$apiKey])) {
                    $hub->SetVarStr($ident, $data[$apiKey]);
                }
            }
            $fault = self::number($data, 'fault_state');
            if ($fault !== null) {
                $hub->SetVarInt('error_code', (int)$fault);
            }
            // This is the SoC of the vehicle assigned to the chargepoint in
            // openWB. It is NOT proof of a physical cable connection and is
            // NOT the Pro's independent 'pro_soc' measurement. Keep the value
            // when unplugged; 'vehicle_plugged' is the authoritative flag.
            $soc = $data['soc'] ?? null;
            if (is_array($soc)) {
                $soc = $soc['soc'] ?? null;
            }
            if (is_numeric($soc) && is_finite((float)$soc) && (float)$soc >= 0 && (float)$soc <= 100) {
                $hub->SetVarFloat('openwb_soc', (float)$soc);
                $hub->SetVarBool('openwb_soc_available', true);
            } else {
                $hub->SetVarBool('openwb_soc_available', false);
            }
        }
        if ($hub->GroupActive('GroupDevice')) {
            foreach (['serial_number' => 'dev_serial', 'version' => 'dev_firmware'] as $apiKey => $ident) {
                if (isset($data[$apiKey]) && is_string($data[$apiKey])) {
                    $hub->SetVarStr($ident, $data[$apiKey]);
                }
            }
        }
        if ($hub->GroupActive('GroupOpenWBControl')) {
            $mode = $data['chargemode'] ?? null;
            if (is_string($mode)) {
                $hub->SetVarBool('ctl_enable', $mode !== 'stop');
            }
            $current = self::number($data, 'instant_charging_current');
            if ($current !== null && $current >= 6 && $current <= 32) {
                $hub->SetVarInt('ctl_curr_limit', (int)$current);
            }
        }
        return true;
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        if (!($mb instanceof CHUB_OpenWBHttpClient) || !$hub->OpenWBWritesAllowed()) {
            if ($mb instanceof CHUB_OpenWBHttpClient) {
                $mb->lastWriteError = CHUB_Text::t('openWB is read-only; enable NRG control and assign authority to EMS.');
            }
            return;
        }
        if ($ident === 'ctl_enable') {
            $enabled = (bool)$value;
            if ($mb->setChargeMode($enabled ? 'instant' : 'stop')) {
                $hub->SetVarBool('ctl_enable', $enabled);
                $hub->SetVarStr('openwb_mode', $enabled ? 'instant_charging' : 'stop');
            }
        } elseif ($ident === 'ctl_curr_limit') {
            if (!self::isInstantMode((string)$hub->GetVarValue('openwb_mode'))) {
                $mb->lastWriteError = CHUB_Text::t('Set openWB charging mode to instant before changing its current.');
                return;
            }
            if ($hub->GetMaxCurrentA() < 6) {
                $mb->lastWriteError = CHUB_Text::t('Configured maximum current below 6 A; no safe charging current can be sent.');
                return;
            }
            $amps = max(6, min(32, $hub->GetMaxCurrentA(), (int)$value));
            if ($mb->setCurrent($amps)) {
                $hub->SetVarInt('ctl_curr_limit', $amps);
            }
        }
    }
}

class KebaDriver implements ChargerDriverInterface
{
    // Holding-Register (FC 0x03), alle Werte U32 über 2 Register
    const REG_STATE        = 1000; // 0=Startet,1=Nicht bereit,2=Bereit,3=Lädt,4=Fehler,5=Unterbrochen
    const REG_CABLE_STATE  = 1004; // 0=kein Kabel,1=Kabel an Station,3=verriegelt,5=+Fahrzeug,7=verriegelt+Fahrzeug
    const REG_CURRENTS     = 1008; // 1008/1010/1012 = L1/L2/L3 in mA (je einzeln lesen!)
    const REG_SERIAL       = 1014;
    const REG_FIRMWARE     = 1018;
    const REG_POWER        = 1020; // mW
    const REG_ENERGY_TOTAL = 1036; // 0,1 Wh (P40 < FW 1.2.1: fälschlich Wh)
    const REG_VOLTAGES     = 1040; // 1040/1042/1044 = L1/L2/L3 in V
    const REG_ENERGY_SESS  = 1502; // 0,1 Wh — Energie der aktuellen Ladesitzung

    // Schreibbare Holding-Register (FC 0x06)
    const REG_CURR_LIMIT   = 5004; // mA, 0 oder 6000–63000
    const REG_ENABLE       = 5014; // 0/1 — Ladefreigabe (P30)

    const STATES = [
        0 => 'Starting', 1 => 'Not ready', 2 => 'Ready', 3 => 'Charging',
        4 => 'Error', 5 => 'Interrupted',
    ];

    const CABLE_STATES = [
        0 => 'No cable', 1 => 'Cable at station', 3 => 'Cable locked',
        5 => 'Cable + vehicle', 7 => 'Locked + vehicle',
    ];

    // Einzelner U32-Datenpunkt (2 Register). KEBA lehnt Reads über
    // Wertegrenzen ab, daher kein Block-Read.
    private function u32At($mb, int $reg)
    {
        $r = $mb->readHolding($reg, 2);
        if ($r === null) {
            return null;
        }
        $v = $mb->u32($r, 0);
        // 0xFFFFFFFF = unbelegtes Register (Füllwert statt Exception, wie an
        // go-e-Firmware beobachtet) — nicht als Messwert übernehmen.
        return ($v === 0xFFFFFFFF) ? null : $v;
    }

    public function getBaseVars()
    {
        return [
            ['connected',      'Connection',           'B', '~Alert.Reversed',  true, 'errors', ''],
            ['state',          'Charging status',            'I', 'CHB.KebaState',   true,  'device', 'Holding 1000-1001 (U32)'],
            ['cable_state',    'Cable status',           'I', 'CHB.KebaCable',   true, 'device', 'Holding 1004-1005 (U32)'],
            ['vehicle_plugged','Vehicle connected',    'B', 'CHB.Connected',   true, 'device', 'derived: cable status >= 5'],
            ['power',          'Charging power',          'F', 'NRG.Watt',        true,  'device', 'Holding 1020-1021 (mW)'],
            ['energy_total',   'Total energy',        'F', 'NRG.kWh',         true,  'device', 'Holding 1036-1037 (0.1 Wh)'],
            ['energy_session', 'Energy current session',  'F', 'CHB.kWhSession',  true,  'device', 'Holding 1502-1503 (0.1 Wh)'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Current/voltage per phase', 'vars' => [
                ['current_l1', 'Current L1',    'F', 'NRG.Ampere', true, 'phases', 'Holding 1008-1009 (mA)'],
                ['current_l2', 'Current L2',    'F', 'NRG.Ampere', true, 'phases', 'Holding 1010-1011 (mA)'],
                ['current_l3', 'Current L3',    'F', 'NRG.Ampere', true, 'phases', 'Holding 1012-1013 (mA)'],
                ['voltage_l1', 'Voltage L1', 'F', 'NRG.Volt',   true, 'phases', 'Holding 1040-1041 (V)'],
                ['voltage_l2', 'Voltage L2', 'F', 'NRG.Volt',   true, 'phases', 'Holding 1042-1043 (V)'],
                ['voltage_l3', 'Voltage L3', 'F', 'NRG.Volt',   true, 'phases', 'Holding 1044-1045 (V)'],
            ]],
            'GroupDevice' => ['caption' => 'Device information', 'vars' => [
                ['dev_serial',   'Serial number',     'S', '', false, 'device', 'Holding 1014-1015 (U32)'],
                ['dev_firmware', 'Firmware version', 'S', '', false, 'device', 'Holding 1018-1019 (U32)'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit)', 'vars' => [
                ['ctl_enable',       'Charging enable',   'B', '~Switch',          true,  'control', 'RW Holding 5014 (P30)'],
                ['ctl_curr_limit',   'Current limit (A)', 'I', 'CHB.Ampere10to63', true,  'control', 'RW Holding 5004 (mA)'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'         => [VARIABLETYPE_FLOAT,   ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.kWh'          => [VARIABLETYPE_FLOAT,   ' kWh', 0.0, 9999999.0, 0.01, 2],
            // Eigenes Suffix, damit die MeterHub-Zählersuche (matcht auf
            // normalisiertes Suffix "kwh") den Sitzungswert NICHT als
            // Energiezähler aufnimmt — der springt je Ladevorgang zurück.
            'CHB.kWhSession'   => [VARIABLETYPE_FLOAT,   ' kWh (session)', 0.0, 999.0, 0.01, 2],
            'NRG.Volt'         => [VARIABLETYPE_FLOAT,   ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere'       => [VARIABLETYPE_FLOAT,   ' A', 0.0, 80.0, 0.1, 1],
            'CHB.Ampere10to63' => [VARIABLETYPE_INTEGER, ' A', 0, 63, 1, 0],
        ];
    }

    public function getEnumProfiles()
    {
        $states = [];
        foreach (self::STATES as $k => $label) {
            $color = ($k === 3) ? 0x27D07F : (($k === 4) ? 0xE74C3C : 0x7A8A99);
            $states[$k] = [$label, $color];
        }
        $cable = [];
        foreach (self::CABLE_STATES as $k => $label) {
            $cable[$k] = [$label, in_array($k, [5, 7], true) ? 0x27D07F : 0x7A8A99];
        }
        return ['CHB.KebaState' => $states, 'CHB.KebaCable' => $cable];
    }

    public function readValues($mb, $hub)
    {
        $state = $this->u32At($mb, self::REG_STATE);
        $ok    = ($state !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }
        $hub->SetVarInt('state', $state);

        $cable = $this->u32At($mb, self::REG_CABLE_STATE);
        if ($cable !== null) {
            $hub->SetVarInt('cable_state', $cable);
            // 5/7 = Kabel an Station UND Fahrzeug angesteckt
            $hub->SetVarBool('vehicle_plugged', $cable >= 5);
        }

        $power = $this->u32At($mb, self::REG_POWER);
        if ($power !== null) {
            $hub->SetVarFloat('power', $power / 1000.0); // mW -> W
        }

        $etot = $this->u32At($mb, self::REG_ENERGY_TOTAL);
        if ($etot !== null) {
            $hub->SetVarFloat('energy_total', $etot / 10000.0); // 0,1 Wh -> kWh
        }

        $esess = $this->u32At($mb, self::REG_ENERGY_SESS);
        if ($esess !== null) {
            $hub->SetVarFloat('energy_session', $esess / 10000.0);
        }

        if ($hub->GroupActive('GroupPhases')) {
            foreach ([1, 2, 3] as $ph) {
                $i = $this->u32At($mb, self::REG_CURRENTS + ($ph - 1) * 2);
                if ($i !== null) {
                    $hub->SetVarFloat('current_l' . $ph, $i / 1000.0); // mA -> A
                }
                $u = $this->u32At($mb, self::REG_VOLTAGES + ($ph - 1) * 2);
                if ($u !== null) {
                    $hub->SetVarFloat('voltage_l' . $ph, (float)$u);
                }
            }
        }

        if ($hub->GroupActive('GroupDevice')) {
            $sn = $this->u32At($mb, self::REG_SERIAL);
            if ($sn !== null) {
                $hub->SetVarStr('dev_serial', (string)$sn);
            }
            $fw = $this->u32At($mb, self::REG_FIRMWARE);
            if ($fw !== null) {
                // U32 wie 30107 = Version 3.1.7 (evcc-Deutung: Ziffernfolge)
                $hub->SetVarStr('dev_firmware', (string)$fw);
            }
        }

        return true;
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        switch ($ident) {
            case 'ctl_enable':
                $val = (bool)$value ? 1 : 0;
                if ($mb->writeSingle(self::REG_ENABLE, $val)) {
                    $hub->SetVarBool('ctl_enable', (bool)$value);
                }
                break;

            case 'ctl_curr_limit':
                $amp = max(0, min($hub->GetMaxCurrentA(), (int)$value));
                $mA  = ($amp === 0) ? 0 : max(6000, $amp * 1000);
                if ($mb->writeSingle(self::REG_CURR_LIMIT, $mA)) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// AlfenDriver — Alfen Eve Single/Double Pro-line, NG9xx. Registeradressen
// laut Alfen "Modbus TCP/RTU Slave Register Table", in 0.9.96 gegen die
// funktionierende Symcon-Vorlage eines Forum-Nutzers (Eve Single) korrigiert.
// Schreibzugriffe (Limit/Freigabe/Phasen) von uns noch nicht an Hardware
// geprüft; das Register-Schema (1210 Float FC16, 1215 U16 FC6) stammt aus der
// Vorlage. Nur Sockel 1 (Basisadresse ohne Offset) wird bedient; Eve Double
// bräuchte für Sockel 2 dieselben Adressen +0x80, das ist hier bewusst noch
// nicht umgesetzt.
// ---------------------------------------------------------------------------

class AlfenDriver implements ChargerDriverInterface
{
    // Meter-Register (FC 0x03, lesend), Basis 300 — Float32 (2 Register).
    // Adressen korrigiert in 0.9.96 nach Alfens Registertabelle (Vorlage von tkpage,
    // Forum 20.09.2026): L1-N/L2-N/L3-N = 306/308/310, Strom L1/L2/L3 = 320/322/324.
    // Die früheren Adressen 308.. bzw. 322.. lagen je ein Register zu weit.
    const REG_VOLTAGE_L1  = 306;
    const REG_VOLTAGE_L2  = 308;
    const REG_VOLTAGE_L3  = 310;
    const REG_CURRENT_L1  = 320;
    const REG_CURRENT_L2  = 322;
    const REG_CURRENT_L3  = 324;
    const REG_POWER_SUM   = 344; // W

    // Sockel-Status (Basis 1200), Sockel 1
    const REG_AVAILABILITY   = 1200; // U16: 0=nicht betriebsbereit,1=betriebsbereit,2=in Betrieb
    const REG_ACTUAL_CURRENT = 1206; // Float32, tatsächlich angewandtes Stromlimit (A)
    const REG_SETPOINT_TTL   = 1208; // U32, verbleibende Gültigkeit des Sollwerts (s), zählt rückwärts (nur gelesen)
    const REG_SETPOINT_CURR  = 1210; // Float32, Modbus-Slave-Stromlimit (A) — schreiben (FC 0x10)
    // Läuft die Gültigkeit ab, fällt die Box auf ihren Standard-/Sicherheitsstrom zurück (Auskunft
    // tkpage, 21.09.2026; Dauer an der Box einstellbar). Deshalb wird ein von uns gesetzter Sollwert
    // kurz vor Ablauf erneuert.
    const REFRESH_BELOW_S    = 120;
    // 1208 (U32 Gültigkeitsdauer des Setpoints), 1212 (Float32 Sicherheitsstrom des Lastmanagements)
    // und 1214 (U16 „Sollwert berücksichtigt“) werden bewusst NICHT geschrieben: 1212/1214 sind
    // laut Registertabelle nur lesbar; der frühere Schreibzugriff darauf war falsch.
    const REG_PHASES         = 1215; // U16, RW: 1 = einphasig, 3 = dreiphasig laden (FC 0x06)

    const AVAIL_LABELS = [0 => 'Not operational', 1 => 'Operational', 2 => 'In operation'];

    public function getBaseVars()
    {
        return [
            ['connected',   'Connection',        'B', '~Alert.Reversed', true, 'errors', ''],
            ['state',       'Socket status',      'I', 'CHB.AlfenAvail',  true,  'device', 'Holding 1200'],
            ['power',       'Charging power',       'F', 'NRG.Watt',        true,  'device', 'Holding 344'],
            ['actual_curr', 'Applied limit',  'F', 'NRG.Ampere',      true, 'device', 'Holding 1206'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Voltage/current per phase', 'vars' => [
                ['voltage_l1', 'Voltage L1', 'F', 'NRG.Volt',   true, 'phases', 'Holding 306'],
                ['voltage_l2', 'Voltage L2', 'F', 'NRG.Volt',   true, 'phases', 'Holding 308'],
                ['voltage_l3', 'Voltage L3', 'F', 'NRG.Volt',   true, 'phases', 'Holding 310'],
                ['current_l1', 'Current L1',    'F', 'NRG.Ampere', true, 'phases', 'Holding 320'],
                ['current_l2', 'Current L2',    'F', 'NRG.Ampere', true, 'phases', 'Holding 322'],
                ['current_l3', 'Current L3',    'F', 'NRG.Ampere', true, 'phases', 'Holding 324'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit)', 'vars' => [
                ['ctl_enable',     'Charging enable',   'B', '~Switch',    true,  'control', 'RW Holding 1210'],
                ['ctl_curr_limit', 'Current limit (A)', 'F', 'NRG.Ampere', true,  'control', 'RW Holding 1210'],
            ]],
            // Erprobt an einer Eve Single (tkpage): 1 = einphasig, 3 = dreiphasig in Register 1215.
            'GroupPhaseSwitch' => ['caption' => 'Phase switching (1/3 phases)', 'vars' => [
                ['ctl_phase_mode', 'Phase mode', 'I', 'CHB.AlfenPhaseMode', true, 'control', 'RW Holding 1215 (1 = single-phase, 3 = three-phase)'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'   => [VARIABLETYPE_FLOAT, ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.Volt'   => [VARIABLETYPE_FLOAT, ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere' => [VARIABLETYPE_FLOAT, ' A', 0.0, 80.0, 0.1, 1],
        ];
    }

    public function getEnumProfiles()
    {
        $avail = [];
        foreach (self::AVAIL_LABELS as $k => $label) {
            $avail[$k] = [$label, $k === 2 ? 0x27D07F : 0x7A8A99];
        }
        return [
            'CHB.AlfenAvail'     => $avail,
            'CHB.AlfenPhaseMode' => [1 => ['Single-phase (fixed)', 0x7A8A99], 3 => ['Three-phase (fixed)', 0x27D07F]],
        ];
    }

    public function readValues($mb, $hub)
    {
        $state = $mb->readHolding(self::REG_AVAILABILITY, 1);
        $ok    = ($state !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }
        $hub->SetVarInt('state', $mb->u16($state, 0));

        $power = $mb->readHolding(self::REG_POWER_SUM, 2);
        if ($power !== null) {
            $hub->SetVarFloat('power', $mb->readFloat32($power, 0));
        }

        $actual = $mb->readHolding(self::REG_ACTUAL_CURRENT, 2);
        if ($actual !== null) {
            $hub->SetVarFloat('actual_curr', $mb->readFloat32($actual, 0));
        }

        if ($hub->GroupActive('GroupPhases')) {
            $v1 = $mb->readHolding(self::REG_VOLTAGE_L1, 2);
            $v2 = $mb->readHolding(self::REG_VOLTAGE_L2, 2);
            $v3 = $mb->readHolding(self::REG_VOLTAGE_L3, 2);
            $i1 = $mb->readHolding(self::REG_CURRENT_L1, 2);
            $i2 = $mb->readHolding(self::REG_CURRENT_L2, 2);
            $i3 = $mb->readHolding(self::REG_CURRENT_L3, 2);
            if ($v1 !== null) { $hub->SetVarFloat('voltage_l1', $mb->readFloat32($v1, 0)); }
            if ($v2 !== null) { $hub->SetVarFloat('voltage_l2', $mb->readFloat32($v2, 0)); }
            if ($v3 !== null) { $hub->SetVarFloat('voltage_l3', $mb->readFloat32($v3, 0)); }
            if ($i1 !== null) { $hub->SetVarFloat('current_l1', $mb->readFloat32($i1, 0)); }
            if ($i2 !== null) { $hub->SetVarFloat('current_l2', $mb->readFloat32($i2, 0)); }
            if ($i3 !== null) { $hub->SetVarFloat('current_l3', $mb->readFloat32($i3, 0)); }
        }

        // Sollwert erneuern, solange er von uns stammt: gültig (Restzeit > 0), bald ablaufend und
        // der Wert in Register 1210 entspricht dem, den wir zuletzt geschrieben haben (Freigabe an:
        // Limit, mindestens 6 A; Freigabe aus: 0 A). Ein fremder Sollwert wird nicht verlängert.
        if ($hub->GroupActive('GroupControl')) {
            $ttl = $mb->readHolding(self::REG_SETPOINT_TTL, 2);
            $sp  = $mb->readHolding(self::REG_SETPOINT_CURR, 2);
            if ($ttl !== null && $sp !== null) {
                $remaining = $mb->u32($ttl, 0);
                $current   = $mb->readFloat32($sp, 0);
                $ours      = ((bool)$hub->GetVarValue('ctl_enable'))
                    ? max(6.0, (float)$hub->GetVarValue('ctl_curr_limit')) : 0.0;
                if ($remaining > 0 && $remaining < self::REFRESH_BELOW_S && abs($current - $ours) < 0.05) {
                    $mb->writeFloat32(self::REG_SETPOINT_CURR, $ours);
                }
            }
        }

        if ($hub->GroupActive('GroupPhaseSwitch')) {
            $ph = $mb->readHolding(self::REG_PHASES, 1);
            if ($ph !== null && in_array($mb->u16($ph, 0), [1, 3], true)) {
                $hub->SetVarInt('ctl_phase_mode', $mb->u16($ph, 0));
                $hub->SetPhaseInfo($mb->u16($ph, 0), -1);
            }
        }

        return true;
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        switch ($ident) {
            case 'ctl_enable':
                $enable = (bool)$value;
                // Ladefreigabe = Stromlimit-Sollwert (0 A, wenn Freigabe entzogen wird).
                $limit = $enable ? max(6.0, (float)$hub->GetVarValue('ctl_curr_limit')) : 0.0;
                if ($mb->writeFloat32(self::REG_SETPOINT_CURR, $limit)) {
                    $hub->SetVarBool('ctl_enable', $enable);
                }
                break;

            case 'ctl_curr_limit':
                $amp = max(0.0, min((float)$hub->GetMaxCurrentA(), (float)$value));
                if ($mb->writeFloat32(self::REG_SETPOINT_CURR, $amp)) {
                    $hub->SetVarFloat('ctl_curr_limit', $amp);
                }
                break;

            case 'ctl_phase_mode':
                $mode = ((int)$value === 1) ? 1 : 3;
                if ($mb->writeSingle(self::REG_PHASES, $mode)) {
                    $hub->SetVarInt('ctl_phase_mode', $mode);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// HeidelbergDriver — Heidelberg Energy Control. Registeradressen laut
// Heidelberg "Modbus Register Map" (offizielles PDF, weit verbreitet u. a.
// in evcc/openWB) — UNGETESTET an echter Hardware, bitte verifizieren.
// Standard Unit-ID 1, alle Register FC 0x03 lesend / FC 0x06 schreibend.
// ---------------------------------------------------------------------------

class HeidelbergDriver implements ChargerDriverInterface
{
    const REG_VERSION      = 4;
    const REG_STATE        = 5;  // 2=Kein Fahrzeug,3=Fahrzeug erkannt,4=bereit,5=lädt,6=Fehler,7=lädt(reduziert),8=lädt(abgeschlossen)
    const REG_CURRENTS     = 6;  // 6/7/8 = L1/L2/L3, 0,1 A
    const REG_TEMP         = 9;  // 0,1 °C
    const REG_VOLTAGES     = 10; // 10/11/12 = L1/L2/L3, V
    const REG_POWER        = 14; // W

    const REG_STANDBY_CTL  = 257; // 4 = Standby-Steuerung aktivieren (einmalig setzen)
    const REG_CURR_LIMIT   = 261; // 0,1 A: 0=Laden gesperrt, 60–320 = 6,0–32,0 A

    const STATES = [
        2 => 'No vehicle', 3 => 'Vehicle detected', 4 => 'Ready', 5 => 'Charging',
        6 => 'Error', 7 => 'Charging (reduced)', 8 => 'Charging (completed)',
    ];

    public function getBaseVars()
    {
        return [
            ['connected', 'Connection',  'B', '~Alert.Reversed', true, 'errors', ''],
            ['state',     'Charging status',  'I', 'CHB.HdbState',    true,  'device', 'Holding 5'],
            ['vehicle_plugged', 'Vehicle connected', 'B', 'CHB.Connected', true, 'device', 'derived: state 3-8 (without 6)'],
            ['power',     'Power',    'F', 'NRG.Watt',        true,  'device', 'Holding 14'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Voltage/current per phase + temperature', 'vars' => [
                ['current_l1', 'Current L1',      'F', 'NRG.Ampere', true, 'phases', 'Holding 6'],
                ['current_l2', 'Current L2',      'F', 'NRG.Ampere', true, 'phases', 'Holding 7'],
                ['current_l3', 'Current L3',      'F', 'NRG.Ampere', true, 'phases', 'Holding 8'],
                ['voltage_l1', 'Voltage L1',   'F', 'NRG.Volt',   true, 'phases', 'Holding 10'],
                ['voltage_l2', 'Voltage L2',   'F', 'NRG.Volt',   true, 'phases', 'Holding 11'],
                ['voltage_l3', 'Voltage L3',   'F', 'NRG.Volt',   true, 'phases', 'Holding 12'],
                ['pcb_temp',   'PCB temperature','F', 'NRG.Celsius',true, 'device', 'Holding 9'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit)', 'vars' => [
                ['ctl_enable',     'Charging enable',   'B', '~Switch',   true,  'control', 'RW Holding 261'],
                ['ctl_curr_limit', 'Current limit (A)', 'I', 'CHB.Ampere6to32', true,  'control', 'RW Holding 261'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'          => [VARIABLETYPE_FLOAT,   ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.Volt'          => [VARIABLETYPE_FLOAT,   ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere'        => [VARIABLETYPE_FLOAT,   ' A', 0.0, 80.0, 0.1, 1],
            'NRG.Celsius'       => [VARIABLETYPE_FLOAT,   ' °C', -20.0, 100.0, 0.1, 1],
            'CHB.Ampere6to32'   => [VARIABLETYPE_INTEGER, ' A', 0, 32, 1, 0],
        ];
    }

    public function getEnumProfiles()
    {
        $states = [];
        foreach (self::STATES as $k => $label) {
            $color = in_array($k, [5, 7, 8], true) ? 0x27D07F : (($k === 6) ? 0xE74C3C : 0x7A8A99);
            $states[$k] = [$label, $color];
        }
        return ['CHB.HdbState' => $states];
    }

    public function readValues($mb, $hub)
    {
        $state = $mb->readHolding(self::REG_STATE, 1);
        $ok    = ($state !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }
        $st = $mb->u16($state, 0);
        $hub->SetVarInt('state', $st);
        // 2 = kein Fahrzeug; 3-8 = Fahrzeug erkannt/lädt/fertig (6 = Fehler,
        // dort ist der Steckzustand unbekannt -> nicht als verbunden werten).
        $hub->SetVarBool('vehicle_plugged', in_array($st, [3, 4, 5, 7, 8], true));

        $power = $mb->readHolding(self::REG_POWER, 1);
        if ($power !== null) {
            $hub->SetVarFloat('power', (float)$mb->u16($power, 0));
        }

        if ($hub->GroupActive('GroupPhases')) {
            $curr = $mb->readHolding(self::REG_CURRENTS, 3);
            if ($curr !== null) {
                $hub->SetVarFloat('current_l1', $mb->u16($curr, 0) / 10.0);
                $hub->SetVarFloat('current_l2', $mb->u16($curr, 1) / 10.0);
                $hub->SetVarFloat('current_l3', $mb->u16($curr, 2) / 10.0);
            }
            $volt = $mb->readHolding(self::REG_VOLTAGES, 3);
            if ($volt !== null) {
                $hub->SetVarFloat('voltage_l1', (float)$mb->u16($volt, 0));
                $hub->SetVarFloat('voltage_l2', (float)$mb->u16($volt, 1));
                $hub->SetVarFloat('voltage_l3', (float)$mb->u16($volt, 2));
            }
            $temp = $mb->readHolding(self::REG_TEMP, 1);
            if ($temp !== null) {
                $hub->SetVarFloat('pcb_temp', $mb->s16($temp, 0) / 10.0);
            }
        }

        return true;
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        // Standby-Steuerung vor dem ersten Schreibzugriff einmalig aktivieren
        // (laut Heidelberg-Doku Voraussetzung für externe Stromvorgabe).
        $mb->writeSingle(self::REG_STANDBY_CTL, 4);

        switch ($ident) {
            case 'ctl_enable':
                $enable = (bool)$value;
                $limit  = $enable ? max(6, (int)$hub->GetVarValue('ctl_curr_limit')) : 0;
                if ($mb->writeSingle(self::REG_CURR_LIMIT, $limit * 10)) {
                    $hub->SetVarBool('ctl_enable', $enable);
                }
                break;

            case 'ctl_curr_limit':
                // 0 = Laden sperren (siehe Profil CHB.Ampere6to32, das 0 erlaubt);
                // sonst laut Doku nur 6–32 A gültig.
                $amp = (int)$value === 0 ? 0 : max(6, min($hub->GetMaxCurrentA(), (int)$value));
                if ($mb->writeSingle(self::REG_CURR_LIMIT, $amp * 10)) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// GoeChargerDriver — go-eCharger Gemini/HOME+ (API v2, Modbus TCP; muss laut
// offizieller Doku erst über App/HTTP-API aktiviert werden). Registeradressen
// gemäß offizieller Doku https://github.com/goecharger/go-eCharger-API-v2
// (modbus-de.md, Stand des dortigen main-Branchs), am 2026-07-22 abgerufen —
// im Unterschied zu den anderen drei Treibern also gegen die verbindliche
// Herstellerquelle geprüft, aber weiterhin NICHT an echter Hardware getestet.
//
// Wichtige Eigenheiten laut Doku:
// - FC 0x06 (Preset Single Register) wird NICHT unterstützt — Schreiben
//   erfolgt immer über FC 0x16 (writeMultiple), auch für ein einzelnes
//   Register.
// - Registeradressen hier sind die "wire format"-Adressen (Wert in Klammern
//   in der Doku, z. B. 200 für ALLOW/40201) — dieselbe 0-basierte Konvention
//   wie bei den anderen drei Treibern.
// - Firmware 60.3 hatte laut Doku eine vertauschte Byte-Reihenfolge bei
//   32-Bit-Werten, seit 60.4 behoben; die API-Doku nennt außerdem die
//   einstellbaren Optionen msb/msr. Eine vertauschte Wortreihenfolge wird seit
//   0.9.119 an der Netzspannung erkannt (detectWordOrder()) und gemeldet, aber nicht
//   ausgeglichen; die Option „getauscht erzwingen" bleibt als manuelle Übersteuerung.
// - Ladefreigabe: FORCE_STATE (Register 337) ist laut HTTP-API-Doku (api key
//   "frc") die für Automatisierung vorgesehene R/W-Steuerung
//   (Neutral=0, Off=1, On=2) — nicht das ebenfalls vorhandene ALLOW-Register
//   (200), das laut HTTP-API nur lesend ("alw") als reiner Status gedacht ist.
// ---------------------------------------------------------------------------

class GoeChargerDriver implements ChargerDriverInterface
{
    // Holding-Register (FC 0x03 lesend, FC 0x16 schreibend)
    const REG_ALLOW           = 200; // U16, RO-Status laut HTTP-API (alw) — nur informativ
    const REG_ACCESS_STATE    = 201; // U16: 0=Offen,1=RFID/App,2=Strompreis/automatisch,3=Scheduler
    const REG_CABLE_LOCK_MODE = 204; // U16: 0=Verriegelt solange Auto an,1=Autom. entriegeln,2=Immer verriegelt
    const REG_AMPERE_MAX      = 211; // U16, absolutes Maximum (App-Einstellung)
    const REG_LED_BRIGHTNESS  = 206; // U16, 0-255
    const REG_AMPERE_VOLATILE = 299; // U16, 6-32A, NICHT im EEPROM gespeichert — für Automatisierung vorgesehen
    const REG_PHASE_SWITCH    = 332; // U16 (api key psm): 0=Auto,1=1-phasig,2=3-phasig (ab FW 55.5)
    const REG_ENERGY_LIMIT    = 333; // Float64, 4 Register (api key dwo): Wh, Inf = kein Limit (ab FW 55.5)
    const REG_FORCE_STATE     = 337; // U16: 0=Neutral (automatisch/App),1=Aus (erzwungen),2=An (erzwungen)

    // Input-Register (FC 0x04, nur lesend)
    const REG_CAR_STATE   = 100; // U16: 0=unbekannt/defekt,1=bereit(kein Fzg),2=lädt,3=wartet auf Fzg,4=beendet(Fzg verbunden)
    const REG_PP_CABLE    = 101; // U16: 13-32=Kabel-Ampere-Codierung, 0=kein Kabel
    const REG_FWV         = 105; // ASCII, 2 Register (4 Byte)
    const REG_ERROR       = 107; // U16: 1=RCCB,3=Phasenstörung,8=Erdungsfehler,10=INTERNAL(Standard bei Fehler)
    const REG_VOLT_L1     = 108; // U32, 2 Register, V
    const REG_VOLT_L2     = 110;
    const REG_VOLT_L3     = 112;
    const REG_AMP_L1      = 114; // U32, 2 Register, 0,1 A
    const REG_AMP_L2      = 116;
    const REG_AMP_L3      = 118;
    const REG_POWER_TOTAL = 120; // U32, 2 Register, 0,01 W
    const REG_ENERGY_TOTAL  = 128; // U32, 2 Register, 0,1 kWh (Gesamt seit Inbetriebnahme)
    const REG_ENERGY_CHARGE = 132; // U32, 2 Register, Deka-Wattsekunden (Ws*10) — aktuelle/letzte Ladesitzung
    const REG_VOLT_N      = 144;
    const REG_POWER_L1    = 146; // U32, 2 Register, 0,1 W (die Doku nennt 0,1 kW, die Geräte liefern aber 0,1 W: Archivwerte WB 2 Firmware 60.6 und Rohwerte baraka Firmware 56.2, 20.10.2026)
    const REG_POWER_L2    = 148;
    const REG_POWER_L3    = 150;
    const REG_ADAPTER     = 202; // U16: 0=kein Adapter, 1=16A-Adapter
    const REG_UNLOCKED_BY = 203; // U16: Nummer der RFID-Karte des akt. Ladevorgangs
    const REG_PHASES      = 205; // U16 Bitmaske: Bits 0-2 = L1/L2/L3 NACH dem Schütz
    const REG_SNR         = 304; // ASCII, 6 Register (12 Byte)

    const CAR_STATES = [
        0 => 'Unknown / charging station defective', 1 => 'Ready, no vehicle', 2 => 'Vehicle charging',
        3 => 'Waiting for vehicle', 4 => 'Charging finished, vehicle connected',
    ];

    const ERRORS = [
        0 => 'No error', 1 => 'RCCB (residual-current circuit breaker)', 3 => 'Phase fault',
        8 => 'Earth fault', 10 => 'Internal error',
    ];

    const PHASE_MODES = [0 => 'Automatic', 1 => 'Single-phase', 2 => 'Three-phase'];
    const ACCESS_MODES = [0 => 'Open', 1 => 'RFID/app', 2 => 'Electricity price/automatic', 3 => 'Scheduler'];
    const CABLE_LOCK_MODES = [0 => 'Locked as long as the car is plugged in', 1 => 'Unlock after charging', 2 => 'Always locked'];

    // U32 mit optionalem Wort-Swap. Rückgabe null bei 0xFFFFFFFF: Unbelegte
    // Register beantwortet die go-e-Firmware mit 0xFF-Füllwerten statt einer
    // Modbus-Exception (an echtem go-e Controller verifiziert, MeterHub-
    // Befund) — ungefiltert landete daraus z. B. eine Leistung von
    // 42.949.672,95 W in einer archivierten Variable.
    private function u32($mb, $hub, $regs, $offset)
    {
        if ($hub->GroupActive('GoeWordSwap')) {
            $v = $mb->u32sw($regs, $offset);
        } elseif ($hub->GetDriverFlag('goe_order_mismatch')) {
            // Gerät sendet die Wörter vertauscht und der Nutzer hat nichts ausgeglichen: keine
            // Phantasiewerte (Spannung 14 Mio. V) in Variablen und Archiv schreiben, siehe detectWordOrder().
            return null;
        } else {
            $v = $mb->u32($regs, $offset);
        }
        return ($v === 0xFFFFFFFF) ? null : $v;
    }

    // Leistungsregister sind VORZEICHENBEHAFTET: das Gerät meldet im Leerlauf kleine negative Werte (Messoffset,
    // z. B. −10 = −0,1 W). Als U32 gelesen wurde daraus 0xFFFFFFF6 = 42.949.672,86 W — ein einzelner Archivwert
    // dieser Größe machte in der Ladesitzungs-Auswertung aus einer kleinen Ladung 288 kWh (Fund Paul,
    // 24.10.2026). Rückgabe null wie u32() bei unbelegten Registern; negative Leistung gilt als 0 (eine Wallbox
    // speist nicht ein).
    private function powerRaw($mb, $hub, $regs, $offset)
    {
        $v = $this->u32($mb, $hub, $regs, $offset);
        if ($v === null) {
            return null;
        }
        if ($v > 0x7FFFFFFF) {
            $v -= 0x100000000;
        }
        return max(0, $v);
    }

    // Erkennt, ob das Gerät 32-Bit-Werte mit vertauschter Wortreihenfolge sendet (Fund baraka/Adam,
    // 20.10.2026: Spannung 224 V erschien als 14 680 064 = 224 x 65 536, Gesamtenergie als
    // 194 124 185,7 kWh statt 9 515,7 kWh). Die go-e-API nennt dafür die Einstellungen msb/msr (Bytes
    // bzw. Register vertauschen, seit Firmware 60.4 einstellbar; Firmware 60.3 hatte es vertauscht).
    // Es wird NICHT automatisch ausgeglichen (Entscheidung Dietmar, 20.10.2026: Ursache am Gerät
    // beheben, keine Folgeprobleme durch halb korrigierte Werte): bei erkannter Vertauschung werden die
    // betroffenen 32-Bit-Werte nicht in Variablen geschrieben (u32() liefert null), im Formular steht
    // ein Hinweis (siehe GoeOrderHintItems()) und einmal ein Eintrag im Meldungen-Log. Maßstab ist die
    // Netzspannung (100-300 V): normal [0, V], vertauscht [V, 0]. Nur eindeutige Muster entscheiden;
    // 0 V oder gemischte Werte lassen den bisherigen Stand unverändert. Die Prüfung läuft bei jedem
    // Lesezyklus, damit eine am Gerät korrigierte Einstellung ohne „Übernehmen“ folgt. Wer die
    // Einstellung am Gerät nicht ändern kann, setzt die Option „Wortreihenfolge getauscht erzwingen“;
    // sie hat Vorrang und schaltet die Erkennung ab.
    private function detectWordOrder($mb, $hub): void
    {
        if ($hub->GroupActive('GoeWordSwap')) {
            return;
        }
        $vr = $mb->readInput(self::REG_VOLT_L1, 6); // L1, L2, L3 je 2 Register
        if ($vr === null) {
            return;
        }
        $swapped = 0;
        $normal  = 0;
        for ($i = 0; $i < 3; $i++) {
            $w0 = $mb->u16($vr, $i * 2);
            $w1 = $mb->u16($vr, $i * 2 + 1);
            if ($w1 === 0 && $w0 >= 100 && $w0 <= 300) {
                $swapped++;
            } elseif ($w0 === 0 && $w1 >= 100 && $w1 <= 300) {
                $normal++;
            }
        }
        $mismatch = $hub->GetDriverFlag('goe_order_mismatch');
        if ($swapped > 0 && $normal === 0 && !$mismatch) {
            $hub->SetDriverFlag('goe_order_mismatch', true);
            $hub->LogNote('go-e: The device sends 32-bit values with swapped word order (voltage arrives as the value x 65536). The affected values are not adopted. Please switch off “Swap registers” and “Swap bytes” in the go-e app under Settings > API settings (default) or set “Force swapped word order” in ChargerHub.');
        } elseif ($normal > 0 && $swapped === 0 && $mismatch) {
            $hub->SetDriverFlag('goe_order_mismatch', false);
            $hub->LogNote('go-e: The word order of the 32-bit values is correct again (setting changed on the device); the values are adopted again.');
        }
    }

    public function getBaseVars()
    {
        return [
            ['connected',      'Connection',            'B', '~Alert.Reversed', true, 'errors', ''],
            ['state',          'Charging status',             'I', 'CHB.GoeCarState', true,  'device', 'Input 100'],
            ['vehicle_plugged','Vehicle connected',     'B', 'CHB.Connected',   true, 'device', 'derived: CAR_STATE 2/3/4'],
            ['power',          'Charging power',           'F', 'NRG.Watt',        true,  'device', 'Input 120-121 (0.01 W)'],
            ['energy_session', 'Energy current session',   'F', 'CHB.kWhSession',  true,  'device', 'Input 132-133 (decawatt-seconds)'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Voltage/current/power per phase', 'vars' => [
                ['voltage_l1', 'Voltage L1', 'F', 'NRG.Volt',   true, 'phases', 'Input 108-109 (V)'],
                ['voltage_l2', 'Voltage L2', 'F', 'NRG.Volt',   true, 'phases', 'Input 110-111 (V)'],
                ['voltage_l3', 'Voltage L3', 'F', 'NRG.Volt',   true, 'phases', 'Input 112-113 (V)'],
                ['voltage_n',  'Voltage N',  'F', 'NRG.Volt',   true, 'phases', 'Input 144-145 (V)'],
                ['current_l1', 'Current L1',    'F', 'NRG.Ampere', true, 'phases', 'Input 114-115 (0.1 A)'],
                ['current_l2', 'Current L2',    'F', 'NRG.Ampere', true, 'phases', 'Input 116-117 (0.1 A)'],
                ['current_l3', 'Current L3',    'F', 'NRG.Ampere', true, 'phases', 'Input 118-119 (0.1 A)'],
                ['power_l1',   'Power L1', 'F', 'NRG.Watt',   true, 'phases', 'Input 146-147 (U32, 0.1 W)'],
                ['power_l2',   'Power L2', 'F', 'NRG.Watt',   true, 'phases', 'Input 148-149 (U32, 0.1 W)'],
                ['power_l3',   'Power L3', 'F', 'NRG.Watt',   true, 'phases', 'Input 150-151 (U32, 0.1 W)'],
                ['phases_charging', 'Phases in use (after contactor)', 'I', 'CHB.GoePhaseCount', true, 'phases', 'Input 205 (bit mask)'],
            ]],
            'GroupDevice' => ['caption' => 'Device information', 'vars' => [
                ['dev_serial',    'Serial number',        'S', '', false, 'device', 'Input 304-309 (ASCII)'],
                ['dev_firmware',  'Firmware version',    'S', '', false, 'device', 'Input 105-106 (ASCII)'],
                ['energy_total',  'Total energy',      'F', 'NRG.kWh', true, 'device', 'Input 128-129 (0.1 kWh)'],
                ['dev_error',     'Error code',          'I', 'CHB.GoeError', true, 'errors', 'Input 107'],
                ['cable_current', 'Cable current limit','I', 'CHB.Ampere6to32', true, 'device', 'Input 101 (13-32, 0=no cable)'],
                ['adapter',       'Adapter attached',  'B', '~Switch', true, 'device', 'Input 202 (1=16A-Adapter)'],
                ['unlocked_by',   'Unlocked by RFID card', 'I', '', true, 'device', 'Input 203'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit, phases, energy limit …)', 'vars' => [
                ['ctl_enable',       'Charging enable',        'B', '~Switch',           true,  'control', 'RW Holding 337 (FORCE_STATE)'],
                ['ctl_curr_limit',   'Current limit (A)',      'I', 'CHB.Ampere6to32',   true,  'control', 'RW Holding 299 (AMPERE_VOLATILE)'],
                ['ctl_phase_mode',   'Phase switching',   'I', 'CHB.GoePhaseMode',  true,  'control', 'RW Holding 332 (psm, from FW 55.5)'],
                ['ctl_access',       'Access control',    'I', 'CHB.GoeAccess',     false, 'control', 'RW Holding 201 (ACCESS_STATE)'],
                ['ctl_cable_lock',   'Cable lock',   'I', 'CHB.GoeCableLock',  false, 'control', 'RW Holding 204'],
                ['ctl_energy_limit', 'Energy limit charging session', 'F', 'CHB.kWhLimit', true,  'control', 'RW Holding 333-336 (dwo, Float64 Wh) — enter 0 or a negative value to disable the limit'],
                ['ctl_led',          'LED brightness',      'I', 'CHB.Led255',        false, 'control', 'RW Holding 206 (0-255)'],
            ]],
            // Keine eigenen Variablen — reine Konfigurations-Checkbox (nutzt die
            // generische Datenpunkt-Gruppen-Infrastruktur mit). Default AUS, da
            // nur die veraltete Firmware 60.3 betroffen ist.
            'GoeWordSwap' => ['caption' => 'Force swapped word order (only if “Swap registers” cannot be switched off in the go-e app; otherwise ChargerHub shows a notice when the word order is swapped)', 'vars' => [], 'default' => false],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'        => [VARIABLETYPE_FLOAT,   ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.kWh'         => [VARIABLETYPE_FLOAT,   ' kWh', 0.0, 9999999.0, 0.01, 2],
            // Eigenes Suffix: hält die MeterHub-Zählersuche vom rückspringenden
            // Sitzungswert fern (siehe KebaDriver::getProfiles).
            'CHB.kWhSession'  => [VARIABLETYPE_FLOAT,   ' kWh (session)', 0.0, 999.0, 0.01, 2],
            'NRG.Volt'        => [VARIABLETYPE_FLOAT,   ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere'      => [VARIABLETYPE_FLOAT,   ' A', 0.0, 80.0, 0.1, 1],
            'CHB.Ampere6to32' => [VARIABLETYPE_INTEGER, ' A', 0, 32, 1, 0],
            // Suffix bewusst NICHT " kWh": hält die MeterHub-Zählersuche fern
            // (Limit-Sollwert, kein Zählerstand).
            'CHB.kWhLimit'    => [VARIABLETYPE_FLOAT,   ' kWh (limit)', 0.0, 200.0, 0.5, 1],
            'CHB.Led255'      => [VARIABLETYPE_INTEGER, '', 0, 255, 5, 0],
        ];
    }

    public function getEnumProfiles()
    {
        $states = [];
        foreach (self::CAR_STATES as $k => $label) {
            $states[$k] = [$label, $k === 2 ? 0x27D07F : (($k === 0) ? 0xE74C3C : 0x7A8A99)];
        }
        $errors = [];
        foreach (self::ERRORS as $k => $label) {
            $errors[$k] = [$label, $k === 0 ? 0x7A8A99 : 0xE74C3C];
        }
        $mk = function (array $map, $activeColor = 0x2BB3C0) {
            $out = [];
            foreach ($map as $k => $label) {
                $out[$k] = [$label, $k === 0 ? 0x7A8A99 : $activeColor];
            }
            return $out;
        };
        return [
            'CHB.GoeCarState'   => $states,
            'CHB.GoeError'      => $errors,
            'CHB.GoePhaseMode'  => $mk(self::PHASE_MODES),
            'CHB.GoeAccess'     => $mk(self::ACCESS_MODES),
            'CHB.GoeCableLock'  => $mk(self::CABLE_LOCK_MODES),
            'CHB.GoePhaseCount' => [
                0 => ['0 phases', 0x7A8A99], 1 => ['1 phase', 0x2BB3C0],
                2 => ['2 phases', 0x2BB3C0], 3 => ['3 phases', 0x27D07F],
            ],
        ];
    }

    public function readValues($mb, $hub)
    {
        $car = $mb->readInput(self::REG_CAR_STATE, 1);
        $ok  = ($car !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }
        $this->detectWordOrder($mb, $hub);
        $carState = $mb->u16($car, 0);
        $hub->SetVarInt('state', $carState);
        // 2=lädt, 3=wartet auf Fahrzeug(-Freigabe), 4=Ladung beendet+verbunden
        $hub->SetVarBool('vehicle_plugged', in_array($carState, [2, 3, 4], true));

        $power = $mb->readInput(self::REG_POWER_TOTAL, 2);
        $p     = ($power !== null) ? $this->powerRaw($mb, $hub, $power, 0) : null;
        if ($p !== null) {
            $hub->SetVarFloat('power', $p / 100.0); // 0,01 W -> W
        }

        $energy = $mb->readInput(self::REG_ENERGY_CHARGE, 2);
        $e      = ($energy !== null) ? $this->u32($mb, $hub, $energy, 0) : null;
        if ($e !== null) {
            // Deka-Wattsekunden (Ws*10) -> kWh: Ws = Rohwert*10, kWh = Ws/3.600.000
            $hub->SetVarFloat('energy_session', $e * 10.0 / 3600000.0);
        }

        $phMask = null; // Phasenmaske nach dem Schütz (Register 205), falls gelesen
        if ($hub->GroupActive('GroupPhases')) {
            foreach ([1, 2, 3] as $ph) {
                $vr = $mb->readInput(self::REG_VOLT_L1 + ($ph - 1) * 2, 2);
                $v  = ($vr !== null) ? $this->u32($mb, $hub, $vr, 0) : null;
                if ($v !== null) {
                    $hub->SetVarFloat('voltage_l' . $ph, (float)$v);
                }
                $ir = $mb->readInput(self::REG_AMP_L1 + ($ph - 1) * 2, 2);
                $i  = ($ir !== null) ? $this->u32($mb, $hub, $ir, 0) : null;
                if ($i !== null) {
                    $hub->SetVarFloat('current_l' . $ph, $i / 10.0);
                }
                $pr = $mb->readInput(self::REG_POWER_L1 + ($ph - 1) * 2, 2);
                $pw = ($pr !== null) ? $this->powerRaw($mb, $hub, $pr, 0) : null;
                if ($pw !== null) {
                    // Einheit 0,1 W (nicht 0,1 kW wie in der Doku): vorher 1000-fach zu große Werte, z. B.
                    // 4 000 000 W statt 4 000 W (Archiv Dietmar, Firmware 60.6; Rohwerte baraka, Firmware 56.2).
                    $hub->SetVarFloat('power_l' . $ph, $pw / 10.0); // 0,1 W -> W
                }
            }
            $nr = $mb->readInput(self::REG_VOLT_N, 2);
            $nv = ($nr !== null) ? $this->u32($mb, $hub, $nr, 0) : null;
            if ($nv !== null) {
                $hub->SetVarFloat('voltage_n', (float)$nv);
            }
            $phm = $mb->readInput(self::REG_PHASES, 1);
            if ($phm !== null && $mb->u16($phm, 0) !== 0xFFFF) {
                // Bits 0-2 = L1/L2/L3 NACH dem Schütz -> Anzahl aktiver Phasen
                $mask = $mb->u16($phm, 0) & 0x07;
                $phMask = $mask;
                $hub->SetVarInt('phases_charging', substr_count(decbin($mask), '1'));
            }
        }

        if ($hub->GroupActive('GroupDevice')) {
            $sn = $mb->readInput(self::REG_SNR, 6);
            if ($sn !== null) {
                $hub->SetVarStr('dev_serial', $mb->readStr($sn, 0, 6));
            }
            $fw = $mb->readInput(self::REG_FWV, 2);
            if ($fw !== null) {
                // Die 4-Byte-Zeichenkette hängt an derselben Wortreihenfolge wie die 32-Bit-Werte: bei
                // einer go-e mit Firmware 56.2 und vertauschter Reihenfolge kam „.256“ statt „56.2“ an
                // (Fund baraka/Adam, 20.10.2026). Erzwungene Option: Wörter tauschen; erkannte Vertauschung
                // ohne Ausgleich: nicht übernehmen (wie die 32-Bit-Werte).
                if ($hub->GroupActive('GoeWordSwap')) {
                    $hub->SetVarStr('dev_firmware', $mb->readStr([$mb->u16($fw, 1), $mb->u16($fw, 0)], 0, 2));
                } elseif (!$hub->GetDriverFlag('goe_order_mismatch')) {
                    $hub->SetVarStr('dev_firmware', $mb->readStr($fw, 0, 2));
                }
            }
            $etotR = $mb->readInput(self::REG_ENERGY_TOTAL, 2);
            $etot  = ($etotR !== null) ? $this->u32($mb, $hub, $etotR, 0) : null;
            if ($etot !== null) {
                $hub->SetVarFloat('energy_total', $etot / 10.0);
            }
            $err = $mb->readInput(self::REG_ERROR, 1);
            if ($err !== null && $mb->u16($err, 0) !== 0xFFFF) {
                $hub->SetVarInt('dev_error', $mb->u16($err, 0));
            }
            $pp = $mb->readInput(self::REG_PP_CABLE, 1);
            if ($pp !== null && $mb->u16($pp, 0) !== 0xFFFF) {
                $hub->SetVarInt('cable_current', $mb->u16($pp, 0));
            }
            $ad = $mb->readInput(self::REG_ADAPTER, 1);
            if ($ad !== null && $mb->u16($ad, 0) !== 0xFFFF) {
                $hub->SetVarBool('adapter', $mb->u16($ad, 0) === 1);
            }
            $ub = $mb->readInput(self::REG_UNLOCKED_BY, 1);
            if ($ub !== null && $mb->u16($ub, 0) !== 0xFFFF) {
                $hub->SetVarInt('unlocked_by', $mb->u16($ub, 0));
            }
        }

        // Steuerwerte vom Gerät zurücklesen — so zeigen die ctl_*-Variablen
        // auch Änderungen aus App/Cloud/anderen Reglern, nicht nur eigene.
        if ($hub->GroupActive('GroupControl')) {
            $frc = $mb->readHolding(self::REG_FORCE_STATE, 1);
            if ($frc !== null && $mb->u16($frc, 0) !== 0xFFFF) {
                // FORCE_STATE: 0=Neutral (Gerät/App entscheidet), 1=Aus, 2=An.
                // Als Bool: nur der erzwungene Aus-Zustand gilt als "gesperrt".
                $hub->SetVarBool('ctl_enable', $mb->u16($frc, 0) !== 1);
            }
            $amp = $mb->readHolding(self::REG_AMPERE_VOLATILE, 1);
            if ($amp !== null && $mb->u16($amp, 0) !== 0xFFFF) {
                $hub->SetVarInt('ctl_curr_limit', $mb->u16($amp, 0));
            }
            $psm = $mb->readHolding(self::REG_PHASE_SWITCH, 1);
            if ($psm !== null && $mb->u16($psm, 0) <= 2) {
                $hub->SetVarInt('ctl_phase_mode', $mb->u16($psm, 0));
                // psm 1 = einphasig, 2 = dreiphasig erzwungen; 0 = Auto, dann ist die
                // aktuelle Phasenzahl aus diesem Register nicht ablesbar (unbekannt).
                // Vertragsfeld 'phases' = tatsächlich ladende Phasen: bevorzugt aus der Phasenmaske nach dem
                // Schütz (Register 205, auch im Automatikmodus), sonst der erzwungene Modus (psm 1/2).
                if ($phMask === null) {
                    $phm2 = $mb->readInput(self::REG_PHASES, 1);
                    if ($phm2 !== null && $mb->u16($phm2, 0) !== 0xFFFF) {
                        $phMask = $mb->u16($phm2, 0) & 0x07;
                    }
                }
                $actualPh = ($phMask !== null) ? substr_count(decbin($phMask), '1') : 0;
                $forcedPh = $mb->u16($psm, 0) === 1 ? 1 : ($mb->u16($psm, 0) === 2 ? 3 : 0);
                $hub->SetPhaseInfo(($actualPh === 1 || $actualPh === 3) ? $actualPh : $forcedPh, 1);
            }
            $acc = $mb->readHolding(self::REG_ACCESS_STATE, 1);
            if ($acc !== null && $mb->u16($acc, 0) <= 3) {
                $hub->SetVarInt('ctl_access', $mb->u16($acc, 0));
            }
            $cul = $mb->readHolding(self::REG_CABLE_LOCK_MODE, 1);
            if ($cul !== null && $mb->u16($cul, 0) <= 2) {
                $hub->SetVarInt('ctl_cable_lock', $mb->u16($cul, 0));
            }
            $led = $mb->readHolding(self::REG_LED_BRIGHTNESS, 1);
            if ($led !== null && $mb->u16($led, 0) <= 255) {
                $hub->SetVarInt('ctl_led', $mb->u16($led, 0));
            }
            $lim = $mb->readHolding(self::REG_ENERGY_LIMIT, 4);
            if ($lim !== null) {
                $wh = $mb->readDouble64($lim, 0);
                // Live bestätigt (26.08.2026): 0 als Anzeige für "kein Limit"
                // war nicht von einem ECHTEN 0-Wh-Limit ("Dein Limit von 0 kWh
                // wurde erreicht" in der go-e-App, Ladung komplett blockiert)
                // zu unterscheiden — beides zeigte "0,0 kWh". -1 als Sentinel
                // für "kein Limit" (Inf/NaN laut Doku), da 0 ein gültiger,
                // ECHTER Limit-Wert ist. Zusammen mit der neuen Profil-
                // Assoziation unten zeigt das jetzt eindeutig "Kein Limit" an.
                //
                // Live erneut aufgetreten (27.08.2026): das Register selbst
                // stand wieder auf echtem 0 Wh und blockierte das Laden in der
                // go-e-App, OHNE dass unser eigener Schreibpfad (RequestAction
                // 'ctl_energy_limit', schreibt bei 0/negativ immer Inf) das
                // ausgelöst hätte. Der go-e fällt selbstständig (Neustart,
                // Firmware, o. ä.) auf sein Werks-Default 0 zurück. Da unsere
                // eigene Oberfläche eine echte 0 als Limit gar nicht zulässt
                // (0/negativ bedeutet bei uns immer "deaktivieren" -> Inf),
                // ist ein gelesenes echtes 0 hier IMMER ein Geräte-Rücksprung,
                // nie ein gewollter Nutzerwert — automatisch heilen.
                if ($wh === 0.0) {
                    $mb->writeDouble64(self::REG_ENERGY_LIMIT, INF);
                    $wh = INF;
                }
                $hub->SetVarFloat('ctl_energy_limit', is_finite($wh) ? $wh / 1000.0 : -1.0);
            }
        }

        return true;
    }

    // go-e unterstützt FC 0x06 nicht (siehe Klassenkommentar) — jeder
    // Schreibzugriff muss über writeMultiple (FC 0x16) laufen, auch für ein
    // einzelnes Register.
    public function writeControl($mb, $hub, string $ident, $value)
    {
        switch ($ident) {
            case 'ctl_enable':
                $val = (bool)$value ? 2 : 1; // FORCE_STATE: 1=Aus (erzwungen), 2=An (erzwungen)
                if ($mb->writeMultiple(self::REG_FORCE_STATE, [$val])) {
                    $hub->SetVarBool('ctl_enable', (bool)$value);
                }
                break;

            case 'ctl_curr_limit':
                $amp = max(6, min($hub->GetMaxCurrentA(), (int)$value));
                if ($mb->writeMultiple(self::REG_AMPERE_VOLATILE, [$amp])) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                }
                break;

            case 'ctl_phase_mode':
                $val = (int)$value;
                if ($val < 0 || $val > 2) { return; }
                if ($mb->writeMultiple(self::REG_PHASE_SWITCH, [$val])) {
                    $hub->SetVarInt('ctl_phase_mode', $val);
                }
                break;

            case 'ctl_access':
                $val = (int)$value;
                if ($val < 0 || $val > 3) { return; }
                if ($mb->writeMultiple(self::REG_ACCESS_STATE, [$val])) {
                    $hub->SetVarInt('ctl_access', $val);
                }
                break;

            case 'ctl_cable_lock':
                $val = (int)$value;
                if ($val < 0 || $val > 2) { return; }
                if ($mb->writeMultiple(self::REG_CABLE_LOCK_MODE, [$val])) {
                    $hub->SetVarInt('ctl_cable_lock', $val);
                }
                break;

            case 'ctl_energy_limit':
                $kwh = max(0.0, (float)$value);
                // 0 = Limit deaktivieren -> laut Doku Float64 Inf schreiben.
                $wh  = ($kwh <= 0.0) ? INF : $kwh * 1000.0;
                if ($mb->writeDouble64(self::REG_ENERGY_LIMIT, $wh)) {
                    $hub->SetVarFloat('ctl_energy_limit', $kwh);
                }
                break;

            case 'ctl_led':
                $val = max(0, min(255, (int)$value));
                if ($mb->writeMultiple(self::REG_LED_BRIGHTNESS, [$val])) {
                    $hub->SetVarInt('ctl_led', $val);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// AblDriver — ABL eMH1/eMH2/eMH3, Modbus ASCII (siehe CHUB_ModbusAsciiClient).
// Registeradressen aus dem öffentlichen ABL-Dokument "EVCC2/3 API subset for
// external applications" (05 0015 20 Rev. B) — UNGETESTET an echter Hardware,
// entstanden aus einer konkreten Forum-Anfrage (15.09.2026, tissenm/Michael).
//
// Bewusste Auslassung: das Register 0x0005 "Modify state" (Sprung zwischen
// internen Zuständen A1/E0/E2/F1) wird NICHT implementiert — ein falscher
// Zustandswechsel ohne Testhardware wäre ein echtes Sicherheitsrisiko, nicht
// nur ein falscher Messwert. Ladefreigabe läuft stattdessen ausschließlich
// über das gut dokumentierte Icmax-Register (0x0014): laut ABL-Doku
// "Definition of current" indiziert der Wert 100% (0x03E8) explizit "kein
// Strom erlaubt" — ein sauberer, dokumentierter Weg zum Pausieren, ohne die
// Zustandsmaschine anzufassen.
//
// Kein Energiezähler in diesem API-Auszug — 'power' wird daher aus den drei
// Phasenströmen geschätzt (Annahme 230 V, keine echte Leistungsmessung).
// Der Zustands-Byte-Wert (0xA0.."0xF0) stammt aus einem community-erstellten
// Symcon-JSON-Template, NICHT aus Abschnitt 3.4 des ABL-PDFs (das eine
// andere, nicht direkt passende Zustandsliste A1/B1/B2/C2.../F11 nennt) —
// vor Produktiveinsatz gegen echte Hardware verifizieren.
// ---------------------------------------------------------------------------

class AblDriver implements ChargerDriverInterface
{
    // R2, Bits siehe PDF 0x0001 — hier nur für device_id/config ungenutzt,
    // Haupt-Lesezugriff läuft über 0x0033 (State + Ströme, 1A-Auflösung).
    const REG_READ_CURRENT_AMPS = 0x0033; // R3: State + Ic1/Ic2/Ic3 in A
    const REG_SET_ICMAX         = 0x0014; // W1: Duty-Cycle Icmax in 0,1 %

    // Register-Wert 0x03E8 (100,0 %) heißt laut ABL-Doku explizit "kein
    // Strom erlaubt" — das ist unser "Ladefreigabe aus", kein Ladestrom-Wert.
    const ICMAX_OFF = 0x03E8;

    // Byte-Wert aus dem community-Template (siehe Klassenkommentar oben),
    // nicht aus Abschnitt 3.4 des offiziellen PDFs.
    const STATES = [
        0x00 => 'State unknown',
        0xA0 => 'A0 – Outlet blocked, EV is being detected',
        0xA1 => 'A1 – Outlet waiting for vehicle',
        0xA2 => 'A2 – Outlet reserved',
        0xB0 => 'B0 – Vehicle detected, authentication failed',
        0xB1 => 'B1 – Vehicle detected, authentication',
        0xB2 => 'B2 – Outlet can supply energy',
        0xB3 => 'B3 – Vehicle has finished or interrupted charging',
        0xC2 => 'C2 – Outlet charging',
        0xE0 => 'E0 – Outlet blocked, no vehicle detected',
        0xE2 => 'E2 – Outlet booting',
        0xF0 => 'F – Error',
    ];

    private function iCmaxRegisterFor(int $amps): int
    {
        // IEC 61851-1 Duty-Cycle-Tabelle (ABL-PDF Annex 3.2): zwei lineare
        // Abschnitte, Register = Duty-Cycle-% * 10.
        $duty = ($amps <= 51) ? ($amps / 0.6) : (($amps / 2.5) + 64);
        $reg  = (int)round($duty * 10);
        return max(0x0050, min(0x03E8, $reg));
    }

    public function getBaseVars()
    {
        return [
            ['connected',       'Connection',        'B', '~Alert.Reversed', true, 'errors', ''],
            ['state',           'Charging status',        'I', 'CHB.AblState',    true, 'device', 'Holding 0x0033 (Byte 1)'],
            ['vehicle_plugged', 'Vehicle connected','B', 'CHB.Connected',   true, 'device', 'derived: state B*/C*'],
            ['power',           'Charging power (estimated)', 'F', 'NRG.Watt', true, 'device', 'estimated from Ic1..Ic3 × 230 V (no power register in this API extract)'],
            ['energy_total',    'Total energy (estimated/integrated)', 'F', 'NRG.kWh', true, 'device', 'integrated from the estimated power (no energy meter register in this API extract) — not a device measurement'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Current per phase', 'vars' => [
                ['current_l1', 'Current L1', 'F', 'NRG.Ampere', true, 'phases', 'Holding 0x0033 (Byte 3)'],
                ['current_l2', 'Current L2', 'F', 'NRG.Ampere', true, 'phases', 'Holding 0x0034 (Byte 0)'],
                ['current_l3', 'Current L3', 'F', 'NRG.Ampere', true, 'phases', 'Holding 0x0034 (Byte 1)'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit)', 'vars' => [
                ['ctl_enable',     'Charging enable',   'B', '~Switch',          true, 'control', 'RW Holding 0x0014 (100.0 % = no current allowed)'],
                ['ctl_curr_limit', 'Current limit (A)', 'I', 'CHB.Ampere10to63', true, 'control', 'RW Holding 0x0014 (duty cycle according to IEC 61851-1)'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'         => [VARIABLETYPE_FLOAT,   ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.kWh'          => [VARIABLETYPE_FLOAT,   ' kWh', 0.0, 9999999.0, 0.01, 2],
            'NRG.Ampere'       => [VARIABLETYPE_FLOAT,   ' A', 0.0, 80.0, 0.1, 1],
            'CHB.Ampere10to63' => [VARIABLETYPE_INTEGER, ' A', 0, 63, 1, 0],
        ];
    }

    public function getEnumProfiles()
    {
        $states = [];
        foreach (self::STATES as $k => $label) {
            $color = ($k === 0xC2) ? 0x27D07F : (($k === 0xF0) ? 0xE74C3C : 0x7A8A99);
            $states[$k] = [$label, $color];
        }
        return ['CHB.AblState' => $states];
    }

    public function readValues($mb, $hub)
    {
        $r = $mb->readHolding(self::REG_READ_CURRENT_AMPS, 3);
        $ok = ($r !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }

        $state = $mb->u16($r, 1) >> 8; // Register 1, oberes Byte
        $hub->SetVarInt('state', $state);
        $hub->SetVarBool('vehicle_plugged', ($state & 0xF0) === 0xB0 || ($state & 0xF0) === 0xC0);

        // Ströme (0x50 = 80 dezimal = "Phasenstrommesser nicht verfügbar/State A", nicht als 80 A übernehmen).
        $i1raw = $mb->u16($r, 1) & 0xFF;
        $i2raw = $mb->u16($r, 2) >> 8;
        $i3raw = $mb->u16($r, 2) & 0xFF;
        $i1 = ($i1raw <= 0x50) ? $i1raw : null;
        $i2 = ($i2raw <= 0x50) ? $i2raw : null;
        $i3 = ($i3raw <= 0x50) ? $i3raw : null;

        if ($hub->GroupActive('GroupPhases')) {
            if ($i1 !== null) {
                $hub->SetVarFloat('current_l1', (float)$i1);
            }
            if ($i2 !== null) {
                $hub->SetVarFloat('current_l2', (float)$i2);
            }
            if ($i3 !== null) {
                $hub->SetVarFloat('current_l3', (float)$i3);
            }
        }

        $sumA = ($i1 ?: 0) + ($i2 ?: 0) + ($i3 ?: 0);
        $powerW = $sumA * 230.0;
        $hub->SetVarFloat('power', $powerW);

        // Kein Energiezählerregister in diesem API-Auszug — Software-
        // Energiezählung durch Aufintegrieren der (bereits geschätzten)
        // Leistung, siehe ChargerHub::IntegrateEnergyWh(). Bleibt eine
        // Schätzung, keine Gerätemessung.
        $wh = $hub->IntegrateEnergyWh($powerW);
        $hub->SetVarFloat('energy_total', $wh / 1000.0);

        return true;
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        switch ($ident) {
            case 'ctl_enable':
                if ((bool)$value) {
                    // Zuletzt bekanntes Stromlimit (oder Minimum) wieder anfordern.
                    $amp = max(6, (int)$hub->GetVarValue('ctl_curr_limit'));
                    $ok  = $mb->writeMultiple(self::REG_SET_ICMAX, [$this->iCmaxRegisterFor($amp)]);
                } else {
                    $ok = $mb->writeMultiple(self::REG_SET_ICMAX, [self::ICMAX_OFF]);
                }
                if ($ok) {
                    $hub->SetVarBool('ctl_enable', (bool)$value);
                }
                break;

            case 'ctl_curr_limit':
                $amp = max(6, min($hub->GetMaxCurrentA(), (int)$value));
                // Solange die Ladefreigabe aus ist (Register steht auf "kein Strom
                // erlaubt"), nur den gemerkten Wert aktualisieren, nicht ans Gerät
                // schreiben — sonst würde das Setzen des Stromlimits versehentlich
                // die Ladefreigabe wieder aktivieren (dasselbe Register regelt beides).
                if (!$hub->GetVarValue('ctl_enable')) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                    break;
                }
                if ($mb->writeMultiple(self::REG_SET_ICMAX, [$this->iCmaxRegisterFor($amp)])) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// DaheimLaderDriver — DaheimLader Smart/Touch/Smart PRO/Touch PRO/Business PRO
// (Hersteller DaheimLaden GmbH), aus einer Forum-Anfrage entstanden
// (15.09.2026, sieckendieck). Anders als ABL ganz normales binäres Modbus TCP
// (Standard-MBAP, FC 0x03/0x10) — läuft über den gemeinsamen
// CHUB_ModbusTcpClient wie KEBA/Alfen/Heidelberg. Registeradressen aus dem
// öffentlichen Hersteller-PDF "DaheimLader Modbus/TCP-Spezifikation"
// (28.07.2026) — UNGETESTET an echter Hardware.
//
// Ladezustand/Kabelstatus/Fehlercode/Ströme/Leistungen/Zählerstand/Spannungen
// liegen als ein zusammenhängender Registerblock 0..113 — ein einziger
// Lesezugriff deckt fast alles ab. Nur die Phasenumschaltung (184..188, laut
// Doku PRO-exklusiv) braucht einen zweiten, optionalen Lesezugriff.
// ---------------------------------------------------------------------------

class DaheimLaderDriver implements ChargerDriverInterface
{
    const REG_BLOCK_START = 0;
    const REG_BLOCK_COUNT = 114; // deckt Register 0..113 ab

    const REG_SERIAL       = 38; // Länge lt. Doku 16 Byte, Registerlücke bis 54 legt aber 16 Register nahe
    const REG_CARD_ID      = 54;
    const REG_SAFE_CURRENT = 87; // WR, 0,1 A — nicht bei PRO
    const REG_TIMEOUT      = 89; // WR, Sekunden — nicht bei PRO
    const REG_CURR_LIMIT   = 91; // WR, 0,1 A
    const REG_CHARGE_MODE  = 93; // WR — 0=Plug&Charge, 1=Authentifizierung
    const REG_CHARGE_CMD   = 95; // WO — 1=Start, 2=Stopp

    const REG_PHASE_STATUS = 184; // RO, nur PRO
    const REG_PHASE_CMD    = 186; // WR, nur PRO
    const REG_PHASE_RESULT = 188; // RO, nur PRO

    // W/R, 0=aus/1=an, Standard AN laut Doku — NICHT auf PRO beschränkt
    // (anders als 184/186/188, die explizit "nur PRO" gekennzeichnet sind).
    // Fund aus dem Forum (sieckendieck/Mike, 15.09.2026): die Wallbox regelt
    // die Phasenzahl werkseitig selbst nach der aktuellen Ladeleistung
    // (>=4,2 kW dreiphasig, 1,4-4,2 kW einphasig, <1,4 kW Pause) — das
    // könnte einen manuellen Umschaltbefehl über ctl_phase_mode kurz danach
    // wieder überschreiben, wenn diese Automatik aktiv bleibt.
    const REG_AUTO_PHASE_SWITCH = 0x300A;

    const STATES = [
        1 => 'Standby', 2 => 'Connected', 3 => 'Ready to start', 4 => 'Charging active',
        5 => 'Start error', 6 => 'End of charging', 7 => 'System error',
        8 => 'Scheduled charging', 9 => 'Firmware upgrade', 10 => 'Switching on',
    ];

    const ERRORS = [
        0 => 'No error', 11 => 'CP voltage fault', 12 => 'Emergency stop pressed',
        13 => 'Undervoltage', 14 => 'Overvoltage', 15 => 'Overtemperature',
        16 => 'Meter error', 17 => 'Faulty earthing/leakage',
        18 => 'Output short circuit', 19 => 'Overcurrent', 21 => 'Vehicle not charging',
        22 => 'Vehicle not detected', 23 => 'Relay stuck',
        24 => 'Leakage tester defective', 25 => 'PE fault', 26 => 'Start failed',
    ];

    public function getBaseVars()
    {
        return [
            ['connected',       'Connection',          'B', '~Alert.Reversed',   true,  'errors', ''],
            ['state',           'Charging status',          'I', 'CHB.DaheimState',   true,  'device', 'Holding 0'],
            ['vehicle_plugged', 'Vehicle connected',  'B', 'CHB.Connected',     true,  'device', 'Holding 2 (cable status)'],
            ['error_code',      'Error code',          'I', 'CHB.DaheimError',   true,  'errors', 'Holding 4'],
            ['power',           'Charging power',        'F', 'NRG.Watt',          true,  'device', 'Holding 12-13 (U32, W)'],
            ['energy_total',    'Total energy',      'F', 'NRG.kWh',           true,  'device', 'Holding 28-29 (U32, 0.1 kWh)'],
            ['energy_session',  'Energy current session','F', 'CHB.kWhSession',    true,  'device', 'Holding 72 (0.1 kWh)'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Current/voltage/power per phase', 'vars' => [
                ['current_l1', 'Current L1',    'F', 'NRG.Ampere', true, 'phases', 'Holding 6 (0.1 A)'],
                ['current_l2', 'Current L2',    'F', 'NRG.Ampere', true, 'phases', 'Holding 8 (0.1 A)'],
                ['current_l3', 'Current L3',    'F', 'NRG.Ampere', true, 'phases', 'Holding 10 (0.1 A)'],
                ['power_l1',   'Power L1', 'F', 'NRG.Watt',   true, 'phases', 'Holding 16-17 (U32, W)'],
                ['power_l2',   'Power L2', 'F', 'NRG.Watt',   true, 'phases', 'Holding 20-21 (U32, W)'],
                ['power_l3',   'Power L3', 'F', 'NRG.Watt',   true, 'phases', 'Holding 24-25 (U32, W)'],
                ['voltage_l1', 'Voltage L1', 'F', 'NRG.Volt',   true, 'phases', 'Holding 109 (0.1 V)'],
                ['voltage_l2', 'Voltage L2', 'F', 'NRG.Volt',   true, 'phases', 'Holding 111 (0.1 V)'],
                ['voltage_l3', 'Voltage L3', 'F', 'NRG.Volt',   true, 'phases', 'Holding 113 (0.1 V)'],
            ]],
            'GroupDevice' => ['caption' => 'Device information', 'vars' => [
                ['dev_serial',   'Serial number',     'S', '', false, 'device', 'Holding 38 onwards (string)'],
                ['ladezeit_sek', 'Charging time (sec.)',  'I', '', true,  'device', 'Holding 78-79 (U32, seconds)'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit)', 'vars' => [
                ['ctl_enable',            'Charging enable',   'B', '~Switch', true, 'control', 'WO Holding 95 (1=start, 2=stop)'],
                ['ctl_curr_limit',        'Current limit (A)', 'I', 'CHB.Ampere10to63', true, 'control', 'RW Holding 91 (0.1 A)'],
                ['ctl_auto_phase_switch', '🆕 Automatic phase switching (on by default)', 'B', '~Switch', true, 'control', 'RW Holding 0x300A (0=off, 1=on). Not available on every model: if the register cannot be read, the variable is hidden'],
            ]],
            // Nur Smart PRO/Touch PRO/Business PRO — auf Nicht-PRO-Geräten
            // liefert der Lesezugriff schlicht keine gültigen Werte (Register
            // existiert dort laut Doku nicht), Variablen bleiben dann leer.
            'GroupPhaseSwitch' => ['caption' => 'Phase switching (PRO models only)', 'vars' => [
                ['phase_status', 'Active phases',       'I', 'CHB.DaheimPhaseStatus', true, 'device',  'Holding 184 (PRO only)'],
                // Gruppe 'control' (nicht 'phaseswitch'!) ist Pflicht, sonst
                // bindet weder RegisterVar() noch SetControlActions() eine
                // Aktion — Symptom: Ident lässt sich zwar per Skript
                // schreiben, in Konsole/WebFront fehlt aber jeder Schalter
                // (Fund aus dem Forum, sieckendieck/Mike, 15.09.2026:
                // "Phasenwechsel funktioniert nicht" — Ursache war NICHT die
                // Wallbox, sondern diese falsche Gruppen-Zuordnung).
                ['ctl_phase_mode', 'Phase mode (1/3)', 'I', 'CHB.DaheimPhaseCmd',    true, 'control', 'WR Holding 186 (PRO only)'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'         => [VARIABLETYPE_FLOAT,   ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.kWh'          => [VARIABLETYPE_FLOAT,   ' kWh', 0.0, 9999999.0, 0.01, 2],
            'CHB.kWhSession'   => [VARIABLETYPE_FLOAT,   ' kWh (session)', 0.0, 999.0, 0.01, 2],
            'NRG.Volt'         => [VARIABLETYPE_FLOAT,   ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere'       => [VARIABLETYPE_FLOAT,   ' A', 0.0, 80.0, 0.1, 1],
            'CHB.Ampere10to63' => [VARIABLETYPE_INTEGER, ' A', 0, 63, 1, 0],
        ];
    }

    public function getEnumProfiles()
    {
        $states = [];
        foreach (self::STATES as $k => $label) {
            $color = ($k === 4) ? 0x27D07F : (in_array($k, [5, 7], true) ? 0xE74C3C : 0x7A8A99);
            $states[$k] = [$label, $color];
        }
        $errors = [];
        foreach (self::ERRORS as $k => $label) {
            $errors[$k] = [$label, ($k === 0) ? 0x7A8A99 : 0xE74C3C];
        }
        return [
            'CHB.DaheimState'       => $states,
            'CHB.DaheimError'       => $errors,
            'CHB.DaheimPhaseStatus' => [1 => ['Single-phase', 0x7A8A99], 3 => ['Three-phase', 0x27D07F]],
            'CHB.DaheimPhaseCmd'    => [1 => ['Single-phase', 0x7A8A99], 3 => ['Three-phase', 0x27D07F]],
        ];
    }

    public function readValues($mb, $hub)
    {
        $r  = $mb->readHolding(self::REG_BLOCK_START, self::REG_BLOCK_COUNT);
        $ok = ($r !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }

        $hub->SetVarInt('state', $mb->u16($r, 0));
        $hub->SetVarBool('vehicle_plugged', $mb->u16($r, 2) === 1);
        $hub->SetVarInt('error_code', $mb->u16($r, 4));
        $hub->SetVarFloat('power', (float)$mb->u32($r, 12));
        $hub->SetVarFloat('energy_total', $mb->u32($r, 28) / 10.0);
        $hub->SetVarFloat('energy_session', $mb->u16($r, 72) / 10.0);

        if ($hub->GroupActive('GroupPhases')) {
            $hub->SetVarFloat('current_l1', $mb->u16($r, 6) / 10.0);
            $hub->SetVarFloat('current_l2', $mb->u16($r, 8) / 10.0);
            $hub->SetVarFloat('current_l3', $mb->u16($r, 10) / 10.0);
            $hub->SetVarFloat('power_l1', (float)$mb->u32($r, 16));
            $hub->SetVarFloat('power_l2', (float)$mb->u32($r, 20));
            $hub->SetVarFloat('power_l3', (float)$mb->u32($r, 24));
            $hub->SetVarFloat('voltage_l1', $mb->u16($r, 109) / 10.0);
            $hub->SetVarFloat('voltage_l2', $mb->u16($r, 111) / 10.0);
            $hub->SetVarFloat('voltage_l3', $mb->u16($r, 113) / 10.0);
        }

        if ($hub->GroupActive('GroupDevice')) {
            $hub->SetVarStr('dev_serial', $mb->readStr($r, self::REG_SERIAL, 16));
            $hub->SetVarInt('ladezeit_sek', $mb->u32($r, 78));
        }

        // Freigabe über Stromlimit (Register 91): Zustand aus dem Register ablesen.
        if ($hub->GroupActive('GroupControl') && $hub->GetDaheimEnableVia() === 'limit') {
            $lim = $mb->u16($r, self::REG_CURR_LIMIT);
            $hub->SetVarBool('ctl_enable', $lim >= 60);
            if ($lim >= 60) {
                $hub->SetVarInt('ctl_curr_limit', (int)round($lim / 10));
            }
        }

        if ($hub->GroupActive('GroupPhaseSwitch')) {
            $ps = $mb->readHolding(self::REG_PHASE_STATUS, 1);
            if ($ps !== null) {
                $hub->SetVarInt('phase_status', $mb->u16($ps, 0));
                // Register 184 gibt es laut Doku nur bei PRO-Modellen und meldet die aktuelle Phasenzahl
                // (1 = einphasig, 3 = dreiphasig): damit sind Phasenzahl und Umschaltbarkeit vom Gerät belegt.
                if ($mb->u16($ps, 0) === 1 || $mb->u16($ps, 0) === 3) {
                    $hub->SetPhaseInfo($mb->u16($ps, 0), 1);
                }
            }
        }

        // Eigener Lesezugriff, da weit außerhalb des großen Blocks 0..113.
        if ($hub->GroupActive('GroupControl')) {
            // Nach dem ersten Fehlschlag nicht mehr pollen (bis zum nächsten „Übernehmen“): Seit
            // 0.9.79 lief dieser Lesezugriff bei jedem Poll ins Leere (Modbus-Exception 2, „Register
            // nicht vorhanden“, Touch PRO von sieckendieck), und ab da ließ sich die Box über
            // ChargerHub nicht mehr starten/stoppen — direkt per Modbus schon. Ob der Dauerfehler
            // die Ursache ist, ist noch nicht bestätigt; ein Register, das die Box nicht kennt,
            // muss aber ohnehin nicht ständig abgefragt werden.
            if (!$hub->GetDriverFlag('no_auto_phase_switch')) {
                $auto = $mb->readHolding(self::REG_AUTO_PHASE_SWITCH, 1);
                if ($auto !== null) {
                    $hub->SetVarBool('ctl_auto_phase_switch', $mb->u16($auto, 0) === 1);
                    $hub->SetVarHidden('ctl_auto_phase_switch', false);
                } else {
                    $hub->SetDriverFlag('no_auto_phase_switch', true);
                    $hub->SetVarHidden('ctl_auto_phase_switch', true);
                }
            } else {
                $hub->SetVarHidden('ctl_auto_phase_switch', true);
            }
        }

        return true;
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        switch ($ident) {
            case 'ctl_enable':
                if ($hub->GetDaheimEnableVia() === 'limit') {
                    // Wie evcc (charger/daheimladen.go): Freigabe = Stromlimit (mindestens 6 A),
                    // Sperre = 0,1 A. „0" wäre nach einem Neustart eine Freigabe (Autostart),
                    // deshalb 1. evcc wartet vorher 1 s, weil die Box zu schnelle Befehle verwirft.
                    usleep(1000000);
                    $amp10 = (bool)$value ? max(60, min($hub->GetMaxCurrentA(), max(6, (int)$hub->GetVarValue('ctl_curr_limit'))) * 10) : 1;
                    if ($mb->writeMultiple(self::REG_CURR_LIMIT, [$amp10])) {
                        $hub->SetVarBool('ctl_enable', (bool)$value);
                    }
                    break;
                }
                $cmd = (bool)$value ? 1 : 2; // 1=Start, 2=Stopp
                if ($mb->writeMultiple(self::REG_CHARGE_CMD, [$cmd])) {
                    $hub->SetVarBool('ctl_enable', (bool)$value);
                }
                break;

            case 'ctl_curr_limit':
                $amp = max(6, min($hub->GetMaxCurrentA(), (int)$value));
                // Im Limit-Modus ist das Register zugleich die Freigabe: bei gesperrter Freigabe
                // (0,1 A) nur merken, nicht schreiben, sonst würde das Limit die Ladung freigeben.
                if ($hub->GetDaheimEnableVia() === 'limit' && !$hub->GetVarValue('ctl_enable')) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                    break;
                }
                if ($mb->writeMultiple(self::REG_CURR_LIMIT, [$amp * 10])) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                }
                break;

            case 'ctl_phase_mode':
                $mode = ((int)$value === 1) ? 1 : 3;
                if ($mb->writeMultiple(self::REG_PHASE_CMD, [$mode])) {
                    $hub->SetVarInt('ctl_phase_mode', $mode);
                }
                break;

            case 'ctl_auto_phase_switch':
                $val = (bool)$value ? 1 : 0;
                if ($mb->writeMultiple(self::REG_AUTO_PHASE_SWITCH, [$val])) {
                    $hub->SetVarBool('ctl_auto_phase_switch', (bool)$value);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// FoxEssDriver — Fox ESS EV Charger (Modelle A/L/C, laut Forum-Anfrage),
// binäres Modbus TCP, Registeradressen aus dem öffentlichen Hersteller-PDF
// "Fox ESS EV Charger Modbus TCP Protocol 1.6" (12.08.2024) — UNGETESTET an
// echter Hardware. Alle gelesenen Register (0x1000..0x1031) liegen laut PDF
// lückenlos hintereinander — ein einziger Lesezugriff deckt alles ab, wie
// beim DaheimLader-Treiber.
//
// Fund beim Umsetzen: Das PDF widerspricht sich bei 0x1010 "Current Phase
// Sequence" selbst — der Fließtext (Abschnitt 2.17) nennt Type "UINT32",
// die Registerliste (Abschnitt 2, mit Reg Num/Len-Spalte) weist ihr aber
// nur 1 Register/2 Byte zu, UND das nächste Register (0x1011 Max Supported
// Power) folgt exakt eine Adresse später — bei echtem UINT32 gäbe es dort
// eine Kollision. Der Registerliste (in sich widerspruchsfrei) gefolgt,
// nicht dem vermutlich fehlerhaften Fließtext — bitte bei Gelegenheit an
// echter Hardware verifizieren.
// ---------------------------------------------------------------------------

class FoxEssDriver implements ChargerDriverInterface
{
    const REG_BLOCK_START = 0x1000;
    const REG_BLOCK_COUNT = 50; // deckt 0x1000..0x1031 ab (siehe Klassenkommentar)

    const REG_MAX_CURR_LIMIT = 0x3001; // W/R, 0,1 A
    const REG_CHARGE_CMD     = 0x4001; // W — 0=keine Aktion, 1=Start, 2=Stopp
    const REG_PHASE_CMD      = 0x4002; // W, nur wenn an Phasenumschalt-Box angeschlossen

    const STATES = [
        0 => 'Ready (no vehicle)', 1 => 'Connected', 2 => 'Starting',
        3 => 'Charging', 4 => 'Paused', 5 => 'Finished', 6 => 'Error',
        7 => 'Reserved', 8 => 'Locked',
    ];

    public function getBaseVars()
    {
        return [
            ['connected',       'Connection',         'B', '~Alert.Reversed', true, 'errors', ''],
            ['state',           'Charging status',         'I', 'CHB.FoxEssState', true, 'device', 'Holding 0x1003'],
            ['vehicle_plugged', 'Vehicle connected', 'B', 'CHB.Connected',   true, 'device', 'Holding 0x1005 (CC status)'],
            ['power',           'Charging power',       'F', 'NRG.Watt',       true, 'device', 'Holding 0x100E (0.1 kW)'],
            ['energy_total',    'Total energy',     'F', 'NRG.kWh',        true, 'device', 'Holding 0x1016-0x1017 (U32, 0.1 kWh)'],
            ['energy_session',  'Energy current session', 'F', 'CHB.kWhSession', true, 'device', 'Holding 0x1018-0x1019 (U32, 0.1 kWh)'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Voltage/current per phase', 'vars' => [
                ['voltage_l1', 'Voltage L1', 'F', 'NRG.Volt',   true, 'phases', 'Holding 0x1008 (0.1 V)'],
                ['voltage_l2', 'Voltage L2', 'F', 'NRG.Volt',   true, 'phases', 'Holding 0x1009 (0.1 V)'],
                ['voltage_l3', 'Voltage L3', 'F', 'NRG.Volt',   true, 'phases', 'Holding 0x100A (0.1 V)'],
                ['current_l1', 'Current L1',    'F', 'NRG.Ampere', true, 'phases', 'Holding 0x100B (0.1 A)'],
                ['current_l2', 'Current L2',    'F', 'NRG.Ampere', true, 'phases', 'Holding 0x100C (0.1 A)'],
                ['current_l3', 'Current L3',    'F', 'NRG.Ampere', true, 'phases', 'Holding 0x100D (0.1 A)'],
            ]],
            'GroupDevice' => ['caption' => 'Device information', 'vars' => [
                ['dev_serial',     'Serial number',        'S', '', false, 'device', 'Holding 0x1022 onwards (ASCII)'],
                ['dev_model',      'Model code',          'S', '', false, 'device', 'Holding 0x101E onwards (ASCII)'],
                ['dev_firmware',   'Firmware version',    'S', '', false, 'device', 'Holding 0x1001'],
                ['error_code',     'System error (bits)', 'I', '', true,  'errors', 'Holding 0x101A-0x101B (U32 bit mask, see PDF appendix 2)'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit)', 'vars' => [
                ['ctl_enable',     'Charging enable',   'B', '~Switch',          true, 'control', 'WO Holding 0x4001 (1=start, 2=stop)'],
                ['ctl_curr_limit', 'Current limit (A)', 'I', 'CHB.Ampere10to63', true, 'control', 'RW Holding 0x3001 (0.1 A)'],
            ]],
            // Nur wirksam, wenn die Wallbox an eine externe Phasenumschalt-Box
            // angeschlossen ist (laut PDF-Hinweis zu 0x1010/0x4002).
            'GroupPhaseSwitch' => ['caption' => 'Phase switching (only with phase switching box)', 'vars' => [
                ['phase_status',   'Active phases',     'I', 'CHB.FoxEssPhaseStatus', true, 'device', 'Holding 0x1010'],
                ['ctl_phase_mode', 'Phase mode',       'I', 'CHB.FoxEssPhaseCmd',    true, 'control', 'WO Holding 0x4002'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'         => [VARIABLETYPE_FLOAT,   ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.kWh'          => [VARIABLETYPE_FLOAT,   ' kWh', 0.0, 9999999.0, 0.01, 2],
            'CHB.kWhSession'   => [VARIABLETYPE_FLOAT,   ' kWh (session)', 0.0, 999.0, 0.01, 2],
            'NRG.Volt'         => [VARIABLETYPE_FLOAT,   ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere'       => [VARIABLETYPE_FLOAT,   ' A', 0.0, 80.0, 0.1, 1],
            'CHB.Ampere10to63' => [VARIABLETYPE_INTEGER, ' A', 0, 63, 1, 0],
        ];
    }

    public function getEnumProfiles()
    {
        $states = [];
        foreach (self::STATES as $k => $label) {
            $color = ($k === 3) ? 0x27D07F : (in_array($k, [6], true) ? 0xE74C3C : 0x7A8A99);
            $states[$k] = [$label, $color];
        }
        $phaseLabels = [0 => ['Three-phase (fixed)', 0x27D07F], 1 => ['L2', 0x7A8A99], 2 => ['L3', 0x7A8A99]];
        return [
            'CHB.FoxEssState'       => $states,
            'CHB.FoxEssPhaseStatus' => $phaseLabels,
            'CHB.FoxEssPhaseCmd'    => $phaseLabels,
        ];
    }

    public function readValues($mb, $hub)
    {
        $r  = $mb->readHolding(self::REG_BLOCK_START, self::REG_BLOCK_COUNT);
        $ok = ($r !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }

        $hub->SetVarInt('state', $mb->u16($r, 3));
        $hub->SetVarBool('vehicle_plugged', $mb->u16($r, 5) === 1);
        $hub->SetVarFloat('power', $mb->u16($r, 14) * 100.0); // 0,1 kW -> W
        $hub->SetVarFloat('energy_total', $mb->u32($r, 22) / 10.0);
        $hub->SetVarFloat('energy_session', $mb->u32($r, 24) / 10.0);

        if ($hub->GroupActive('GroupPhases')) {
            $hub->SetVarFloat('voltage_l1', $mb->u16($r, 8) / 10.0);
            $hub->SetVarFloat('voltage_l2', $mb->u16($r, 9) / 10.0);
            $hub->SetVarFloat('voltage_l3', $mb->u16($r, 10) / 10.0);
            $hub->SetVarFloat('current_l1', $mb->u16($r, 11) / 10.0);
            $hub->SetVarFloat('current_l2', $mb->u16($r, 12) / 10.0);
            $hub->SetVarFloat('current_l3', $mb->u16($r, 13) / 10.0);
        }

        if ($hub->GroupActive('GroupDevice')) {
            $hub->SetVarStr('dev_serial', $mb->readStr($r, 34, 16));
            $hub->SetVarStr('dev_model', $mb->readStr($r, 30, 4));
            $sw = $mb->u16($r, 1);
            $hub->SetVarStr('dev_firmware', (($sw >> 8) & 0xFF) . '.' . ($sw & 0xFF));
            $hub->SetVarInt('error_code', $mb->u32($r, 26));
        }

        if ($hub->GroupActive('GroupPhaseSwitch')) {
            $hub->SetVarInt('phase_status', $mb->u16($r, 16));
        }

        return true;
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        switch ($ident) {
            case 'ctl_enable':
                $cmd = (bool)$value ? 1 : 2; // 1=Start, 2=Stopp
                if ($mb->writeMultiple(self::REG_CHARGE_CMD, [$cmd])) {
                    $hub->SetVarBool('ctl_enable', (bool)$value);
                }
                break;

            case 'ctl_curr_limit':
                $amp = max(6, min($hub->GetMaxCurrentA(), (int)$value));
                if ($mb->writeMultiple(self::REG_MAX_CURR_LIMIT, [$amp * 10])) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                }
                break;

            case 'ctl_phase_mode':
                $mode = max(0, min(2, (int)$value));
                if ($mb->writeMultiple(self::REG_PHASE_CMD, [$mode])) {
                    $hub->SetVarInt('ctl_phase_mode', $mode);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// PeblarDriver — Peblar Home/Home Plus/Business (auch ChargeLine-Ausführungen),
// binäres Modbus TCP, EXPERIMENTELL bis zur Bestätigung an echter Hardware.
// Aufgenommen auf Dietmars Entscheidung (19.09.2026, Anlass: Forum-Tester
// Mstaudi baut künftig nur noch Peblar ein und ist als Hardware-Prüfer
// eingeplant).
//
// Registerkarte gegen ZWEI Quellen gegengelesen ("erst messen, dann glauben"):
// (1) Peblars offizieller Beispielclient github.com/Peblar/py-modbus-api-client
//     (peblar_modbusclient/registers.py, MIT) und (2) die evcc-Implementierung
//     (charger/peblar.go, läuft bei evcc-Nutzern an echter Hardware). Beide
//     stimmen bei Adressen, Funktionscodes, Datentypen und Einheiten überein:
//   - Unit-ID 255, Port 502, Firmware >= 1.6, Modbus-Server im Web-Interface
//     des Ladepunkts aktivieren, Smart-Charging-Strategien auf "Standard".
//   - Messwerte als INPUT-Register (FC 0x04) ab 30000, Steuerung als
//     HOLDING-Register (FC 0x03/0x06/0x10) ab 40000, Adressen 1:1 wie
//     dokumentiert (kein Offset).
//   - Energie gesamt INT64 in Wh, Leistung INT32 in W, Spannung INT32 in V,
//     Strom INT32 in mA, CP-Zustand als ASCII-Zeichencode ('A'/'B'/'C' ...).
//   - Stromlimit: UINT32 in mA über Holding 40000 (2 Register), 0 = kein Strom
//     (so schaltet evcc "aus"). Einphasig erzwingen: Holding 40002 (1 = ein
//     Phase), nur wirksam, wenn Register 30093 (unabhängiges Relais) = 1.
//   - Phase 2/3 (Leistung/Spannung/Strom) existieren nur bei mehrphasigen
//     Geräten — ein Lesezugriff darauf liefert bei Einphasern eine Exception,
//     daher wird immer nur so viel gelesen, wie Register 30092 (Phasenzahl)
//     hergibt (wie evcc).
// Bewusst NICHT übernommen: Sitzungsenergie (evcc hat sie nach Issue #25956
// gezielt entfernt, unzuverlässig), Fehler-/Warnungs-Bitfelder (30100..30109,
// Bedeutung der Bits nicht gegengelesen), "tatsächliches Stromlimit" 30113
// (Einheit nicht belegt).
// Offen für die Hardware-Prüfung: ob ein per Modbus gesetztes Stromlimit
// zyklisch erneuert werden muss (Watchdog) oder dauerhaft gilt.
// ---------------------------------------------------------------------------

class PeblarDriver implements ChargerDriverInterface
{
    const REG_ENERGY_TOTAL  = 30000; // INT64, Wh
    const REG_ENERGY_SESSION = 30004; // INT64, Wh (letzte/laufende Ladesitzung)
    const REG_POWER_PHASE   = 30008; // je INT32, W (nur vorhandene Phasen)
    const REG_POWER_TOTAL   = 30014; // INT32, W
    const REG_VOLTAGE       = 30016; // je INT32, V
    const REG_CURRENT       = 30022; // je INT32, mA
    const REG_SERIAL        = 30050; // 12 Register ASCII
    const REG_PRODUCT       = 30062; // 12 Register ASCII
    const REG_FIRMWARE      = 30074; // 12 Register ASCII
    const REG_PHASE_COUNT   = 30092; // UINT16 (+30093 unabhängiges Relais)
    const REG_CP_STATE      = 30110; // ASCII-Zeichencode (+30111 Sperre, +30112 Limit-Quelle)
    const REG_MB_CURRENT    = 40000; // UINT32, mA (2 Register)
    const REG_FORCE_1PHASE  = 40002; // UINT16, 1 = einphasig erzwingen

    const STATES = [
        65 => 'A - No vehicle', 66 => 'B - Vehicle connected', 67 => 'C - Charging',
        68 => 'D - Charging (ventilation)', 69 => 'E - Error', 70 => 'F - Not available',
    ];

    const LIMIT_SOURCES = [
        0 => 'Unknown', 1 => 'Fixed cable', 2 => 'Overtemperature', 3 => 'Installation limit',
        4 => 'Dynamic load balancing', 5 => 'Group load balancing', 6 => 'Charging cable',
        7 => 'Overcurrent protection', 8 => 'Hardware limit', 9 => 'Power factor',
        10 => 'OCPP Smart Charging', 11 => 'Phase imbalance', 12 => 'Local charging schedule',
        13 => 'Solar charging', 14 => 'Current limiter', 15 => 'Local REST API',
        16 => 'Local Modbus API', 17 => 'External power limit', 18 => 'Grid connection limit',
    ];

    public function getBaseVars()
    {
        return [
            ['connected',       'Connection',         'B', '~Alert.Reversed', true, 'errors', ''],
            ['state',           'Charging status',         'I', 'CHB.PeblarState', true, 'device', 'Input 30110 (ASCII character code A/B/C ...)'],
            ['vehicle_plugged', 'Vehicle connected', 'B', 'CHB.Connected',   true, 'device', 'derived: state B/C/D'],
            ['power',           'Charging power',       'F', 'NRG.Watt',        true, 'device', 'Input 30014-30015 (INT32, W)'],
            ['energy_total',    'Total energy',     'F', 'NRG.kWh',         true, 'device', 'Input 30000-30003 (INT64, Wh)'],
            ['energy_session',  'Energy current session', 'F', 'CHB.kWhSession', true, 'device', 'Input 30004-30007 (INT64, Wh)'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Power/voltage/current per phase', 'vars' => [
                ['power_l1',   'Power L1', 'F', 'NRG.Watt',   true, 'phases', 'Input 30008 (INT32, W)'],
                ['power_l2',   'Power L2', 'F', 'NRG.Watt',   true, 'phases', 'Input 30010 (multi-phase only)'],
                ['power_l3',   'Power L3', 'F', 'NRG.Watt',   true, 'phases', 'Input 30012 (multi-phase only)'],
                ['voltage_l1', 'Voltage L1', 'F', 'NRG.Volt',   true, 'phases', 'Input 30016 (INT32, V)'],
                ['voltage_l2', 'Voltage L2', 'F', 'NRG.Volt',   true, 'phases', 'Input 30018 (multi-phase only)'],
                ['voltage_l3', 'Voltage L3', 'F', 'NRG.Volt',   true, 'phases', 'Input 30020 (multi-phase only)'],
                ['current_l1', 'Current L1',    'F', 'NRG.Ampere', true, 'phases', 'Input 30022 (INT32, mA)'],
                ['current_l2', 'Current L2',    'F', 'NRG.Ampere', true, 'phases', 'Input 30024 (multi-phase only)'],
                ['current_l3', 'Current L3',    'F', 'NRG.Ampere', true, 'phases', 'Input 30026 (multi-phase only)'],
            ]],
            'GroupDevice' => ['caption' => 'Device information', 'vars' => [
                ['dev_serial',    'Serial number',      'S', '', false, 'device', 'Input 30050 onwards (ASCII)'],
                ['dev_product',   'Product number',     'S', '', false, 'device', 'Input 30062 onwards (ASCII)'],
                ['dev_firmware',  'Firmware version',  'S', '', false, 'device', 'Input 30074 onwards (ASCII)'],
                ['limit_source',  'Limited by',    'I', 'CHB.PeblarLimitSource', true, 'device', 'Input 30112 (source of the current limit)'],
                ['cable_locked',  'Cable locked',  'B', '', true, 'device', 'Input 30111'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit)', 'vars' => [
                ['ctl_enable',     'Charging enable',   'B', '~Switch',          true, 'control', 'RW Holding 40000 (limit 0 mA = off)'],
                ['ctl_curr_limit', 'Current limit (A)', 'I', 'CHB.Ampere10to63', true, 'control', 'RW Holding 40000-40001 (UINT32, mA)'],
            ]],
            // Nur wirksam, wenn das Gerät ein unabhängiges Relais hat (Input 30093 = 1).
            'GroupPhaseSwitch' => ['caption' => 'Phase switching (only with independent relay)', 'vars' => [
                ['ctl_phase_mode', 'Phase mode', 'I', 'CHB.PeblarPhaseMode', true, 'control', 'RW Holding 40002 (1 = force single-phase)'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'         => [VARIABLETYPE_FLOAT,   ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.kWh'          => [VARIABLETYPE_FLOAT,   ' kWh', 0.0, 9999999.0, 0.01, 2],
            'NRG.Volt'         => [VARIABLETYPE_FLOAT,   ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere'       => [VARIABLETYPE_FLOAT,   ' A', 0.0, 80.0, 0.1, 1],
            'CHB.kWhSession'   => [VARIABLETYPE_FLOAT,   ' kWh (session)', 0.0, 999.0, 0.01, 2],
            'CHB.Ampere10to63' => [VARIABLETYPE_INTEGER, ' A', 0, 63, 1, 0],
        ];
    }

    public function getEnumProfiles()
    {
        $states = [];
        foreach (self::STATES as $k => $label) {
            $states[$k] = [$label, ($k === 67) ? 0x27D07F : (in_array($k, [69, 70], true) ? 0xE74C3C : 0x7A8A99)];
        }
        $sources = [];
        foreach (self::LIMIT_SOURCES as $k => $label) {
            $sources[$k] = [$label, 0x7A8A99];
        }
        return [
            'CHB.PeblarState'       => $states,
            'CHB.PeblarLimitSource' => $sources,
            'CHB.PeblarPhaseMode'   => [1 => ['Single-phase (forced)', 0x7A8A99], 3 => ['Three-phase (automatic)', 0x27D07F]],
        ];
    }

    public function readValues($mb, $hub)
    {
        $cp = $mb->readInput(self::REG_CP_STATE, 3);
        $ok = ($cp !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }
        $state = $mb->u16($cp, 0);
        $hub->SetVarInt('state', $state);
        $hub->SetVarBool('vehicle_plugged', in_array($state, [66, 67, 68], true));

        // Phasenzahl zuerst: Phase 2/3 existieren nur bei mehrphasigen Geräten,
        // ein Lesezugriff darauf liefert sonst eine Modbus-Exception.
        $pc     = $mb->readInput(self::REG_PHASE_COUNT, 2);
        $phases = ($pc !== null && $mb->u16($pc, 0) >= 1 && $mb->u16($pc, 0) <= 3) ? $mb->u16($pc, 0) : 1;
        $indep  = ($pc !== null && $mb->u16($pc, 1) === 1);
        if ($pc !== null && $mb->u16($pc, 0) >= 1 && $mb->u16($pc, 0) <= 3) {
            // Gerät meldet Phasenzahl (Input 30092) und unabhängiges Relais (30093).
            $hub->SetPhaseInfo($mb->u16($pc, 0) === 1 ? 1 : 3, $mb->u16($pc, 1) === 1 ? 1 : 0);
        }

        $pw = $mb->readInput(self::REG_POWER_TOTAL, 2);
        if ($pw !== null) {
            $hub->SetVarFloat('power', (float)$mb->s32($pw, 0));
        }
        $en = $mb->readInput(self::REG_ENERGY_TOTAL, 4);
        if ($en !== null) {
            $wh = ($mb->u32($en, 0) << 32) | $mb->u32($en, 2);
            $hub->SetVarFloat('energy_total', $wh / 1000.0);
        }
        $es = $mb->readInput(self::REG_ENERGY_SESSION, 4);
        if ($es !== null) {
            $hub->SetVarFloat('energy_session', (($mb->u32($es, 0) << 32) | $mb->u32($es, 2)) / 1000.0);
        }

        if ($hub->GroupActive('GroupPhases')) {
            $pp = $mb->readInput(self::REG_POWER_PHASE, $phases * 2);
            $vv = $mb->readInput(self::REG_VOLTAGE, $phases * 2);
            $cc = $mb->readInput(self::REG_CURRENT, $phases * 2);
            for ($i = 0; $i < $phases; $i++) {
                if ($pp !== null) {
                    $hub->SetVarFloat('power_l' . ($i + 1), (float)$mb->s32($pp, $i * 2));
                }
                if ($vv !== null) {
                    $hub->SetVarFloat('voltage_l' . ($i + 1), (float)$mb->s32($vv, $i * 2));
                }
                if ($cc !== null) {
                    $hub->SetVarFloat('current_l' . ($i + 1), $mb->s32($cc, $i * 2) / 1000.0);
                }
            }
        }

        if ($hub->GroupActive('GroupDevice')) {
            $hub->SetVarInt('limit_source', $mb->u16($cp, 2));
            $hub->SetVarBool('cable_locked', $mb->u16($cp, 1) === 1);
            // Strings ändern sich nicht — nur lesen, solange noch leer.
            foreach ([['dev_serial', self::REG_SERIAL], ['dev_product', self::REG_PRODUCT], ['dev_firmware', self::REG_FIRMWARE]] as [$ident, $reg]) {
                if ((string)$hub->GetVarValue($ident) === '') {
                    $r = $mb->readInput($reg, 12);
                    if ($r !== null) {
                        $hub->SetVarStr($ident, $mb->readStr($r, 0, 12));
                    }
                }
            }
        }

        // Steuerwerte zurücklesen: Freigabe = Limit > 0, Limit in ganzen Ampere.
        // Ohne Rücklesen zeigte die Freigabe dauerhaft „Aus“, und ein Stromlimit
        // wurde dann nur gemerkt statt geschrieben (Fund Mstaudi, 20.09.2026).
        if ($hub->GroupActive('GroupControl')) {
            $lim = $mb->readHolding(self::REG_MB_CURRENT, 2);
            if ($lim !== null) {
                $mA = ($mb->u16($lim, 0) << 16) | $mb->u16($lim, 1);
                $hub->SetVarBool('ctl_enable', $mA > 0);
                if ($mA > 0) {
                    $hub->SetVarInt('ctl_curr_limit', (int)round($mA / 1000));
                }
            }
        }

        if ($indep && $hub->GroupActive('GroupPhaseSwitch')) {
            $f = $mb->readHolding(self::REG_FORCE_1PHASE, 1);
            if ($f !== null) {
                $hub->SetVarInt('ctl_phase_mode', $mb->u16($f, 0) === 1 ? 1 : 3);
            }
        }

        return true;
    }

    private function writeCurrentMa($mb, int $mA): bool
    {
        return (bool)$mb->writeMultiple(self::REG_MB_CURRENT, [($mA >> 16) & 0xFFFF, $mA & 0xFFFF]);
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        switch ($ident) {
            case 'ctl_enable':
                // Kein eigenes Freigabe-Register: aus = Limit 0, an = zuletzt
                // gewähltes Limit (mindestens 6 A), wie bei evcc.
                $amp = (bool)$value ? max(6, (int)$hub->GetVarValue('ctl_curr_limit')) : 0;
                if ($this->writeCurrentMa($mb, $amp * 1000)) {
                    $hub->SetVarBool('ctl_enable', (bool)$value);
                }
                break;

            case 'ctl_curr_limit':
                $amp = max(6, min($hub->GetMaxCurrentA(), (int)$value));
                // Bei ausgeschalteter Freigabe nur merken — dasselbe Register
                // regelt beides, ein Schreiben würde sonst wieder einschalten.
                if (!$hub->GetVarValue('ctl_enable')) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                    break;
                }
                if ($this->writeCurrentMa($mb, $amp * 1000)) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                }
                break;

            case 'ctl_phase_mode':
                $force = ((int)$value === 1) ? 1 : 0;
                if ($mb->writeSingle(self::REG_FORCE_1PHASE, $force)) {
                    $hub->SetVarInt('ctl_phase_mode', $force === 1 ? 1 : 3);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// CharxDriver — Phoenix Contact CHARX SEC-3xxx (Ladesteuerung, Modbus/TCP).
// Registerkarte aus dem Handbuch CHARX SEC-XXXX (UM EN CHARX SEC, 109999_en_09,
// Anhang 8.4 „Modbus communication and register overview"). Experimentell,
// noch nicht an echter Hardware bestätigt.
// Wichtige Eigenheiten laut Handbuch:
// - Unit-ID 1 (Modbus-Server-Adresse), Port 502, 16-Bit-Holding-Register;
//   Holding (0x03) und Input (0x04) liefern denselben Wert.
// - Je Ladepunkt ein Registerblock x000-x999 (x = Nummer des Ladepunkts in der
//   Gruppe; Startadressen Vielfache von 1000, von 1000 bis 48000). Bei „-1"
//   (automatisch) können sich die Startadressen nach einem Neustart ändern —
//   fest im WBM vergeben ist sicherer.
// - 32-Bit-Werte: erstes Register = höherwertiges Wort (MSW).
// - Ladefreigabe (x300) nur schreibbar, wenn die Freigabe-Art im WBM auf
//   „Modbus" steht (x120 = 5).
// ---------------------------------------------------------------------------

class CharxDriver implements ChargerDriverInterface
{
    // Offsets im Block eines Ladepunkts (Adresse = x*1000 + Offset)
    const OFF_RELEASE_MODE = 120; // 0 Dashboard,1 Whitelist,2 Extern,3 Dauerfreigabe,4 OCPP,5 Modbus
    const OFF_UID          = 113; // 3 Register ASCII
    const OFF_VOLTAGE      = 232; // je 2 Register (MSW zuerst), mV, L1/L2/L3 = 232/234/236
    const OFF_CURRENT      = 238; // je 2 Register, mA, L1/L2/L3 = 238/240/242
    const OFF_POWER        = 244; // 2 Register, mW
    const OFF_ENERGY       = 250; // 4 Register (INT64), Wh (Zählerstand Wirkenergie) — Handbuch nennt 2, Adressabstand zu x254 und der Praxistest sprechen für 4
    const OFF_CONN_TIME    = 285; // 2 Register, s (Verbindungszeit in Status B/C/D)
    const OFF_CHARGE_TIME  = 287; // 2 Register, s (Ladedauer in Status C/D, zurückgesetzt bei B->A)
    const OFF_ENERGY_SESS  = 289; // 4 Register, Wh (aktueller Ladevorgang)
    const OFF_APPLIED_CURR = 297; // 1 Register, A (aktuell von der Steuerung vorgegebener Ladestrom)
    const OFF_ERROR        = 293; // 2 Register (MSB zuerst)
    const OFF_VEHICLE      = 299; // 1 Register, 2 ASCII-Zeichen (A1..IN)
    const OFF_ENABLE       = 300; // R/(W wenn Modbus-Freigabe): 0/1
    const OFF_CURR_LIMIT   = 301; // R/W, A, 6-80
    const REG_FIRMWARE     = 110; // zentral, 4 Register ASCII

    const STATES = [
        10 => 'A1 - No vehicle', 11 => 'A2 - No vehicle',
        20 => 'B1 - Vehicle connected', 21 => 'B2 - Vehicle connected',
        30 => 'C1 - State C, charging not active', 31 => 'C2 - Charging',
        50 => 'E0 - Error', 60 => 'F0 - Not available', 70 => 'IN - Initialization',
    ];

    const RELEASE_MODES = [
        0 => 'Dashboard', 1 => 'Local whitelist', 2 => 'External control',
        3 => 'Permanent enable', 4 => 'OCPP', 5 => 'Modbus',
    ];

    public function getBaseVars()
    {
        return [
            ['connected',       'Connection',           'B', '~Alert.Reversed', true, 'errors', ''],
            ['state',           'Charging status',           'I', 'CHB.CharxState',  true, 'device', 'Register x299 (ASCII, IEC 61851-1)'],
            ['vehicle_plugged', 'Vehicle connected',   'B', 'CHB.Connected',   true, 'device', 'derived: state B/C/D'],
            ['power',           'Charging power',         'F', 'NRG.Watt',        true, 'device', 'x244 (INT32, mW)'],
            ['energy_total',    'Total energy',       'F', 'NRG.kWh',         true, 'device', 'x250 (INT32, Wh)'],
            ['energy_session',  'Energy current session', 'F', 'CHB.kWhSession',  true, 'device', 'x289 (INT64, Wh)'],
            ['actual_curr',     'Applied limit',    'F', 'NRG.Ampere',      true, 'device', 'x297 (A, currently specified charging current)'],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupPhases' => ['caption' => 'Voltage/current per phase', 'vars' => [
                ['voltage_l1', 'Voltage L1', 'F', 'NRG.Volt',   true, 'phases', 'x232 (mV)'],
                ['voltage_l2', 'Voltage L2', 'F', 'NRG.Volt',   true, 'phases', 'x234 (mV)'],
                ['voltage_l3', 'Voltage L3', 'F', 'NRG.Volt',   true, 'phases', 'x236 (mV)'],
                ['current_l1', 'Current L1',    'F', 'NRG.Ampere', true, 'phases', 'x238 (mA)'],
                ['current_l2', 'Current L2',    'F', 'NRG.Ampere', true, 'phases', 'x240 (mA)'],
                ['current_l3', 'Current L3',    'F', 'NRG.Ampere', true, 'phases', 'x242 (mA)'],
            ]],
            'GroupDevice' => ['caption' => 'Device information', 'vars' => [
                ['dev_serial',    'Identifier (UID)',        'S', '', false, 'device', 'x113 onwards (ASCII)'],
                ['dev_firmware',  'Software version',     'S', '', false, 'device', 'Register 110 onwards (ASCII)'],
                ['release_mode',  'Enable mode',         'I', 'CHB.CharxReleaseMode', true, 'device', 'x120'],
                ['error_code',    'Error code',           'I', '', true, 'device', 'x293-x294 (bit field)'],
                ['connection_time_sek', 'Connection time (sec.)', 'I', '', true, 'device', 'x285 (s, time in state B/C/D)'],
                ['ladezeit_sek',        'Charging time (sec.)',        'I', '', true, 'device', 'x287 (s, charging duration in state C/D)'],
            ]],
            'GroupControl' => ['caption' => 'Control (charging enable, current limit)', 'vars' => [
                ['ctl_enable',     'Charging enable',   'B', '~Switch',           true, 'control', 'RW x301 (enable = current setpoint, lock = 0, like evcc)'],
                ['ctl_curr_limit', 'Current limit (A)', 'I', 'CHB.Ampere6to80',   true, 'control', 'RW x301 (6-80 A)'],
            ]],
        ];
    }

    public function getProfiles()
    {
        return [
            'NRG.Watt'         => [VARIABLETYPE_FLOAT,   ' W', 0.0, 22000.0, 1.0, 0],
            'NRG.kWh'          => [VARIABLETYPE_FLOAT,   ' kWh', 0.0, 9999999.0, 0.01, 2],
            'NRG.Volt'         => [VARIABLETYPE_FLOAT,   ' V', 0.0, 260.0, 0.1, 1],
            'NRG.Ampere'       => [VARIABLETYPE_FLOAT,   ' A', 0.0, 80.0, 0.1, 1],
            'CHB.kWhSession'   => [VARIABLETYPE_FLOAT,   ' kWh (session)', 0.0, 999.0, 0.01, 2],
            'CHB.Ampere6to80'  => [VARIABLETYPE_INTEGER, ' A', 6, 80, 1, 0],
        ];
    }

    public function getEnumProfiles()
    {
        $states = [];
        foreach (self::STATES as $k => $label) {
            $states[$k] = [$label, ($k === 31) ? 0x27D07F : (in_array($k, [50, 60], true) ? 0xE74C3C : 0x7A8A99)];
        }
        $modes = [];
        foreach (self::RELEASE_MODES as $k => $label) {
            $modes[$k] = [$label, $k === 5 ? 0x27D07F : 0x7A8A99];
        }
        return ['CHB.CharxState' => $states, 'CHB.CharxReleaseMode' => $modes];
    }

    // Wandelt die zwei ASCII-Zeichen aus x299 in einen internen Statuscode.
    private function stateCode(int $word): int
    {
        $txt = chr(($word >> 8) & 0xFF) . chr($word & 0xFF);
        $map = ['A1' => 10, 'A2' => 11, 'B1' => 20, 'B2' => 21, 'C1' => 30, 'C2' => 31, 'E0' => 50, 'F0' => 60, 'IN' => 70];
        return $map[$txt] ?? 0;
    }

    public function readValues($mb, $hub)
    {
        $base = $hub->GetChargePointNo() * 1000;

        $veh = $mb->readHolding($base + self::OFF_VEHICLE, 1);
        $ok  = ($veh !== null);
        $hub->SetVarBool('connected', $ok);
        if (!$ok) {
            return false;
        }
        $code = $this->stateCode($mb->u16($veh, 0));
        $hub->SetVarInt('state', $code);
        $hub->SetVarBool('vehicle_plugged', in_array($code, [20, 21, 30, 31], true));

        $pw = $mb->readHolding($base + self::OFF_POWER, 2);
        if ($pw !== null) {
            $hub->SetVarFloat('power', $mb->u32($pw, 0) / 1000.0);
        }
        // Zählerstand Wirkenergie als INT64 über 4 Register (wie die Sitzungsenergie x289): das
        // Handbuch führt x250 mit 2 Worten, der Adressabstand zum nächsten Zähler (x254) beträgt aber 4.
        // Mit nur 2 Worten wurde das höherwertige Wort gelesen und „Energie gesamt“ blieb bei 0
        // (Fund Mstaudi, 05.10.2026: eigene Abfrage über Register 1250 zeigte 2317,6 kWh).
        $en = $mb->readHolding($base + self::OFF_ENERGY, 4);
        if ($en !== null) {
            $hub->SetVarFloat('energy_total', (($mb->u32($en, 0) << 32) | $mb->u32($en, 2)) / 1000.0);
        }
        // Aktuell vorgegebener Ladestrom: zeigt, ob ein gesetztes Limit tatsächlich gilt oder ob die
        // Steuerung (z. B. durch Rückfallstrom/Watchdog) davon abweicht.
        $ac = $mb->readHolding($base + self::OFF_APPLIED_CURR, 1);
        if ($ac !== null) {
            $hub->SetVarFloat('actual_curr', (float)$mb->u16($ac, 0));
        }
        $es = $mb->readHolding($base + self::OFF_ENERGY_SESS, 4);
        if ($es !== null) {
            $hub->SetVarFloat('energy_session', (($mb->u32($es, 0) << 32) | $mb->u32($es, 2)) / 1000.0);
        }

        if ($hub->GroupActive('GroupPhases')) {
            $vv = $mb->readHolding($base + self::OFF_VOLTAGE, 6);
            $cc = $mb->readHolding($base + self::OFF_CURRENT, 6);
            for ($i = 0; $i < 3; $i++) {
                if ($vv !== null) {
                    $hub->SetVarFloat('voltage_l' . ($i + 1), $mb->u32($vv, $i * 2) / 1000.0);
                }
                if ($cc !== null) {
                    $hub->SetVarFloat('current_l' . ($i + 1), $mb->u32($cc, $i * 2) / 1000.0);
                }
            }
        }

        if ($hub->GroupActive('GroupDevice')) {
            $rm = $mb->readHolding($base + self::OFF_RELEASE_MODE, 1);
            if ($rm !== null) {
                $hub->SetVarInt('release_mode', $mb->u16($rm, 0));
            }
            $ct = $mb->readHolding($base + self::OFF_CONN_TIME, 2);
            if ($ct !== null) {
                $hub->SetVarInt('connection_time_sek', $mb->u32($ct, 0));
            }
            $lt = $mb->readHolding($base + self::OFF_CHARGE_TIME, 2);
            if ($lt !== null) {
                $hub->SetVarInt('ladezeit_sek', $mb->u32($lt, 0));
            }
            $er = $mb->readHolding($base + self::OFF_ERROR, 2);
            if ($er !== null) {
                $hub->SetVarInt('error_code', $mb->u32($er, 0));
            }
            // Strings ändern sich nicht — nur lesen, solange noch leer.
            if ((string)$hub->GetVarValue('dev_serial') === '') {
                $r = $mb->readHolding($base + self::OFF_UID, 3);
                if ($r !== null) {
                    $hub->SetVarStr('dev_serial', $mb->readStr($r, 0, 3));
                }
            }
            if ((string)$hub->GetVarValue('dev_firmware') === '') {
                $r = $mb->readHolding(self::REG_FIRMWARE, 4);
                if ($r !== null) {
                    $hub->SetVarStr('dev_firmware', $mb->readStr($r, 0, 4));
                }
            }
        }

        // Steuerwerte zurücklesen, damit Änderungen aus WBM/anderen Reglern sichtbar sind.
        // Freigabe und Stromvorgabe laufen wie bei evcc (charger/phoenix-charx.go) beide über x301:
        // Freigabe = Stromvorgabe ungleich 0, Sperre = 0 (laut Handbuch wird die Freigabe entzogen,
        // wenn der Wert außerhalb 6-80 A liegt). x300 ist laut Handbuch nur schreibbar, wenn die
        // Freigabe-Art im WBM auf „Modbus" steht, und scheiterte bei Mstaudi (05.10.2026).
        if ($hub->GroupActive('GroupControl')) {
            $l = $mb->readHolding($base + self::OFF_CURR_LIMIT, 1);
            if ($l !== null) {
                $hub->SetVarBool('ctl_enable', $mb->u16($l, 0) !== 0);
                if ($mb->u16($l, 0) >= 6 && $mb->u16($l, 0) <= 80) {
                    $hub->SetVarInt('ctl_curr_limit', $mb->u16($l, 0));
                }
            }
        }

        return true;
    }

    public function writeControl($mb, $hub, string $ident, $value)
    {
        $base = $hub->GetChargePointNo() * 1000;
        switch ($ident) {
            case 'ctl_enable':
                // Wie evcc: Freigabe = zuletzt gewählte Stromvorgabe (mindestens 6 A) nach x301,
                // Sperre = 0 nach x301; mit FC 0x10 (WriteMultipleRegisters) wie dort.
                $amp = (bool)$value ? max(6, min($hub->GetMaxCurrentA(), max(6, (int)$hub->GetVarValue('ctl_curr_limit')))) : 0;
                if ($mb->writeMultiple($base + self::OFF_CURR_LIMIT, [$amp])) {
                    $hub->SetVarBool('ctl_enable', (bool)$value);
                }
                break;

            case 'ctl_curr_limit':
                // Laut Handbuch wird die Freigabe entzogen, wenn der Wert außerhalb 6-80 A liegt.
                $amp = max(6, min($hub->GetMaxCurrentA(), (int)$value));
                // x301 ist zugleich die Freigabe: bei gesperrter Freigabe (0) nur merken, nicht
                // schreiben, sonst würde das Limit die Ladung freigeben.
                if (!$hub->GetVarValue('ctl_enable')) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                    break;
                }
                if ($mb->writeMultiple($base + self::OFF_CURR_LIMIT, [$amp])) {
                    $hub->SetVarInt('ctl_curr_limit', $amp);
                }
                break;
        }
    }
}

// ---------------------------------------------------------------------------
// ChargerHub — Hauptmodul
// ---------------------------------------------------------------------------

class ChargerHub extends IPSModule
{
    private const ATTR_REVIEW_HINT_GONE = 'ReviewHintDismissed';

    // Name des zuletzt in FindGridSurplusW() gefundenen MeterHub-Zählers, für den
    // sichtbaren Status — nur innerhalb eines Poll-Durchlaufs gültig, kein State.
    private ?string $lastSurplusMeterName = null;

    // „Was ist neu"-Banner (siehe newsBanner()/AckNews()) — Verbund-Konvention
    // für die Formular-Optik (SUITE.md, Referenz InverterHub).
    private const NEWS_VERSION = '0.18.0';
    // Modulversion für die Anzeige im Doku-Panel (gleich library.json, Prüfstand vergleicht).
    private const VERSION = '0.18.1';
    private const MODBUS_GATEWAY_GUID = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';
    private const BRIDGE_GUID = '{70A95152-45C4-4E07-9563-FB3AF5D88A40}';
    private const LICENSE_URL = 'https://github.com/DG65/NRGChargerHub/blob/beta/LICENSE';
    private const PAYPAL_URL = 'https://paypal.me/DietmarGureth';
    private const FORUM_THREAD_URL = 'https://community.symcon.de/t/modul-nrg-stack-chargerhub-ein-modbus-tcp-modul-fuer-viele-wallboxen-netzwerksuche/144397';
    private const NEWS_ITEMS = [
        'New: a wallbox that can no longer be reached now shows the instance status “not reachable” with a message (so far it stayed “active” with the old values). go-e chargers are found again by their serial number (mDNS) after their IP address changed; your entry “IP address” is not changed. Please still give the wallbox a fixed address in your router.',
        'New: “Measure charging speed” (panel “Operation”). ChargerHub runs through the current steps once and measures how fast the connected vehicle can charge, so a planner (the EMS) knows how many quarter hours a charge needs. The result is reported in contract 1.15 (measuredMaxPowerW); it is cleared when the vehicle is unplugged. New: charging windows from outside (CHUB_SetPlanWindows, field planWindows) can be shown in a daily plan.',
        'New: “Group (optional)” (panel “Control authority & safety”). Give charge points a free group name such as “Garage”; the Dashboard energy flow can then show charge points of the same group together under one node, without a MeterHub virtual meter. Only for display: measuring and control stay unchanged. Contract 1.14 (field groupName).',
        'New: reading and writing at the same wallbox no longer collide. Many wallboxes and gateways accept only ONE Modbus TCP connection at a time; so far a control command could be refused while the read timer was connected. Reads and writes are now locked against each other per device, a read cycle uses one connection, and a failed write is tried once more. New variables “Write failures (count)”, “Last write failure at/(reason)” and “Last successful write at” show whether commands arrive; the EMS evaluates them.',
        'New: openWB software2 Primary as a new manufacturer. ChargerHub reads power, energy, plug state, phase values, charging status and the assigned vehicle with its SoC through the Primary’s simpleAPI (HTTP). Read-only by default; commands from the EMS only if you enable them and assign the authority to the EMS. Connect ONLY to the Primary, never directly to a Pro that it controls. Writing is untested on real hardware.',
        'New: ChargerHub, the search and the bridge are now bilingual (German and English). The texts follow the language of your Symcon installation. Existing variables keep their names; new variables are created in the current language. Identifiers (idents) and the contract are unchanged.',
        'New: “Control surplus charging myself” (panel “Control authority & safety”) — ChargerHub can now charge from PV surplus on its own, but ONLY as a fallback without an EMS (the EMS always has priority as soon as it runs). Prerequisite: exactly one active ChargerHub instance and a MeterHub meter at the grid connection point with a real-time value. Off by default.',
        'Symbox gateway changeover: the path through Symcon’s native ModBus gateway now runs through its own bridge instance (“NRG-Stack ChargerHub Bridge (ModBus gateway)”). ChargerHub itself no longer needs a parent instance for this — direct instances are unchanged. If you had set up the gateway mode directly on the hub with earlier beta versions: the instance and its history are kept — connection method “Symbox gateway”, select the gateway, click “Create bridge and connect”, “Apply”.',
    ];

    private const DRIVERS = [
        'openwb'     => 'OpenWBPrimaryDriver',
        'keba'       => 'KebaDriver',
        'alfen'      => 'AlfenDriver',
        'heidelberg' => 'HeidelbergDriver',
        'goe'        => 'GoeChargerDriver',
        'abl'        => 'AblDriver',
        'daheimlader' => 'DaheimLaderDriver',
        'foxess'      => 'FoxEssDriver',
        'peblar'      => 'PeblarDriver',
        'charx'       => 'CharxDriver',
    ];

    // Hersteller, die Modbus ASCII statt binäres Modbus TCP sprechen (siehe
    // CHUB_ModbusAsciiClient) — GetModbusClient() wählt danach den Client.
    private const ASCII_MANUFACTURERS = ['abl'];

    // Hardware-Obergrenze des Ladestroms je Hersteller (A) — der wirksame
    // Clamp ist min(Hardware, Property MaxCurrent). ABL-Wert ungetestet
    // (eMH1 gibt es in mehreren Stromstärke-Varianten) — mit 32 A bewusst
    // konservativ, die tatsächliche Grenze setzt ohnehin die Property
    // MaxCurrent, die der Nutzer an sein reales Gerät anpassen muss.
    private const DRIVER_MAX_CURRENT = [
        'openwb'     => 32,
        'keba'       => 63,
        'alfen'      => 32,
        'heidelberg' => 16,
        'goe'        => 32,
        'abl'        => 32,
        'daheimlader' => 32,
        'foxess'      => 32,
        'peblar'      => 32,
        'charx'       => 80,
    ];
    private const MIN_CURRENT = 6; // A — kleinster IEC-61851-Ladestrom
    // Anzahl aufeinanderfolgender Update()-Polls mit derselben Umschalt-Tendenz, bevor
    // die Phasenzahl während einer laufenden Ladung tatsächlich gewechselt wird.
    private const PHASE_SWITCH_STABLE_POLLS = 3;
    private const PHASE_SWITCH_STABLE_POLLS_MAX = 10;

    // Verbund-Vertrag MeterHub (mit MeterHub-Sitzung abgestimmt, 26.08.2026)
    // — für die optionale Eigenregelung des Überschussladens, siehe
    // FindGridSurplusW().
    private const METERHUB_GUID = '{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}';
    // MeterHub „Virtueller Zähler“ (eigenes Modul, Präfix MHUBV, gleicher Vertrag): damit lässt sich z. B. ein
    // Netzbetreiber-Zähler, dessen Werte per MQTT als Symcon-Variablen vorliegen, als Netzzähler führen
    // (Anfrage Stefan/somm, 21.10.2026, Antwort MeterHub-Sitzung).
    // Steuerprofil je Hersteller fürs Vertragsfeld 'phaseModeValues' (Werte, die in ctl_phase_mode zu schreiben
    // sind) und weitere Steuerangaben (Vertrag 1.8, EMS-Anfrage 21.10.2026). Nur Hersteller mit eindeutiger
    // Zuordnung: Fox ESS (Werte 0/1/2 = „welche Phase“, an eine Zusatz-Box gebunden) bleibt bewusst draußen.
    // 'pauseSec' = Ladepause durch eine Umschaltung (nur belegt: DaheimLader 2 Minuten laut Doku);
    // 'stepA' = kleinste Stromstufe des Sollwerts (Variable ganzzahlig, nur Alfen mit 0,1 A).
    private const CONTROL_PROFILES = [
        'goe'         => ['values' => ['one' => 1, 'three' => 2, 'auto' => 0]],
        'daheimlader' => ['values' => ['one' => 1, 'three' => 3, 'auto' => null], 'pauseSec' => 120],
        'peblar'      => ['values' => ['one' => 1, 'three' => 3, 'auto' => null]],
        'alfen'       => ['values' => ['one' => 1, 'three' => 3, 'auto' => null], 'stepA' => 0.1],
    ];

    private const METERHUBVIRTUAL_GUID = '{ADF18291-2E60-4354-92F5-B96863C127C8}';
    private const EMS_GUID = '{31C61A7B-28C4-4F97-9651-1A64B3469E3C}';
    private const INVERTERHUB_GUID = '{BBE2C593-1A91-426D-A714-29A9C7E87589}';
    private const CHARGERHUB_GUID = '{9256C34E-5CFD-4F37-8BFE-E65390EBB37C}';
    // Live ermittelt (13.09.2026, gegen Dietmars Instanz), für den weichen
    // Dubletten-Marker 'duplicateOf' — nur zum Auflisten von Kandidaten im
    // Formular, KEIN Funktionsaufruf, daher ohne function_exists-Absicherung
    // ausreichend sicher (IPS_GetInstanceListByModuleID liefert bei fehlendem
    // Modul einfach eine leere Liste).
    private const OCPPHUB_LADEPUNKT_GUID = '{27A1625F-A006-4945-8A36-FFBAA38A5FB5}';

    // Regler-Kennzeichnung (Verbund-Vokabular, mit EMS abgestimmt). Wer hat die
    // Hoheit über diesen Ladepunkt? Wird als 'managedBy' im Vertrag gemeldet;
    // bei allem außer 'none'/'ems' steuert das EMS NICHT selbst.
    private const MANAGEDBY_ALL = ['none', 'ems', 'goe-controller', 'tibber', 'p14a', 'marketer', 'other'];
    private const MANAGEDBY_LABELS = [
        'none'           => 'Nobody — free / manual (default)',
        'ems'            => 'Energy management (EMS)',
        'goe-controller' => 'go-e Controller (surplus charging)',
        'tibber'         => 'Tibber (balancing energy / Grid Rewards)',
        'p14a'           => '§14a control (grid operator)',
        'marketer'       => 'Direct marketer',
        'other'          => 'Other external load management',
    ];
    // 'goe-controller' ist nur für den go-eCharger sinnvoll (der go-e Controller
    // regelt nur go-e-Wallboxen). Andere Hersteller bekommen die Auswahl nicht.
    private const MANAGEDBY_ONLY_GOE = ['goe-controller'];

    private $driver = null;
    private string $driverKey = '';

    public function Create()
    {
        parent::Create();
        CHUB_Text::setzen(function (string $text): string {
            return $this->Translate($text);
        });

        $this->RegisterAttributeString('SeenNews', '');
        $this->RegisterAttributeBoolean(self::ATTR_REVIEW_HINT_GONE, false);
        // "Wozu dieses Modul?"-Panel (EMS-Auftrag, 14.09.2026, SUITE.md
        // Formular-Konvention Punkt 0, Referenzimplementierung MeterHub) —
        // ganz oben, noch vor dem News-Panel, einmalig dismissible.
        $this->RegisterAttributeBoolean('PurposeIntroGone', false);
        // Einmal-Marker für die 0.9.14-Migration (control-Variablen ohne
        // Kernel-Standardaktion neu anlegen, siehe RegisterVar()). Ein
        // Attribut statt einer Live-Zustandsprüfung, weil sich Letzteres live
        // als nicht zuverlässig herausstellte — 0.9.14 löschte/erzeugte die
        // Steuervariablen dadurch bei JEDEM Übernehmen neu (IDs wechselten
        // ständig), statt nur einmalig zu migrieren.
        $this->RegisterAttributeBoolean('ControlActionsMigrated', false);
        // Für ReleaseForceLockOnHandoff() — merkt sich den zuletzt angewendeten
        // „Wer regelt?"-Wert, um den ÜBERGANG none→(etwas anderes) zu erkennen.
        $this->RegisterAttributeString('PrevManagedBy', 'none');
        // Einmalige Erkennung „Bestandsinstanz“: hatte die Instanz beim ersten Übernehmen nach dem Update schon Variablen, archiviert sie wie bisher.
        $this->RegisterAttributeBoolean('ArchiveMigrated', false);
        $this->RegisterAttributeBoolean('ArchiveLegacyOn', false);
        // go-e HTTP-Kanal: letzter lpsc-Wert und wann er sich änderte (Eco rechnet), Ergebnis des letzten Sendens, letzte Statusabfrage.
        $this->RegisterAttributeInteger('GoeLpscLast', 0);
        $this->RegisterAttributeInteger('GoeLpscChangedAt', 0);
        $this->RegisterAttributeBoolean('GoeEcoRunning', false);
        $this->RegisterAttributeInteger('GoeFeedState', 0); // 0 unbekannt, 1 ok, 2 Fehler
        $this->RegisterAttributeInteger('GoeReadAt', 0);
        // Regelungsstatus (Vertrag 1.9): wer regelt gerade, seit wann — siehe UpdateControlState().
        $this->RegisterAttributeString('ControlOwnerKey', '');
        $this->RegisterAttributeInteger('ControlSince', 0);
        $this->RegisterAttributeBoolean('SurplusRegulating', false);
        // Plantext von außen (CHUB_SetPlanInfo, z. B. vom EMS): Ablaufzeitpunkt, danach wird er gelöscht.
        $this->RegisterAttributeInteger('PlanValidUntil', 0);
        // Ladefenster von außen (CHUB_SetPlanWindows, z. B. vom EMS) als JSON-Liste und ihr Ablaufzeitpunkt (Vertrag 1.15).
        $this->RegisterAttributeString('PlanWindows', '[]');
        $this->RegisterAttributeInteger('PlanWindowsUntil', 0);
        // Messung der Ladegeschwindigkeit (Vertrag 1.15): läuft sie, Zustand der Messung, letztes Ergebnis, Steckstand.
        $this->RegisterAttributeBoolean('Calibrating', false);
        $this->RegisterAttributeString('CalibState', '');
        $this->RegisterAttributeInteger('MeasuredMaxPowerW', 0);
        $this->RegisterAttributeInteger('MeasuredPhases', 0);
        $this->RegisterAttributeInteger('MeasuredAt', 0);
        $this->RegisterAttributeInteger('CalibPlug', -1);
        // Erreichbarkeit und Wiederfinden nach Adresswechsel (go-e: per DNS-SD nach der gelernten Seriennummer).
        $this->RegisterAttributeInteger('FailCount', 0);
        $this->RegisterAttributeInteger('DownSince', 0);
        $this->RegisterAttributeString('DeviceSerialLearned', '');   // JSON {host: eingetragene Adresse, serial}
        $this->RegisterAttributeString('HostFound', '');             // JSON {entered: eingetragene, current: gefundene Adresse}
        $this->RegisterAttributeInteger('HostSearchAt', 0);
        $this->RegisterAttributeBoolean('WrongDevice', false);       // unter der Adresse meldet sich eine andere Wallbox
        // Zeitpunkt (Unix-Timestamp) des letzten erfolgreichen Lesezyklus —
        // siehe SetVarBool()/GetFunctions() 'lastSeenAt', contractVersion 1.3.
        $this->RegisterAttributeInteger('LastSeenAt', 0);
        // -1 = unbekannt (noch nicht beobachtet), 0 = abgesteckt, 1 = angesteckt (siehe SetVarBool()).
        $this->RegisterAttributeInteger('PlugState', -1);
        // 1.6: vom Gerät gemeldete Phasenangaben, 0 = unbekannt (siehe SetPhaseInfo()).
        $this->RegisterAttributeString('DriverFlags', '{}');
        $this->RegisterAttributeInteger('DevicePhases', 0);
        $this->RegisterAttributeInteger('DevicePhaseSwitch', -1);
        // Beobachtungszähler fürs Phasen-Umschalten beim Überschussladen — ein
        // Wechsel wird erst nach mehreren AUFEINANDERFOLGENDEN Polls mit derselben
        // Tendenz ausgelöst, nicht schon beim ersten (verhindert Pendeln).
        $this->RegisterAttributeInteger('PhaseSwitchStableCount', 0);
        $this->RegisterAttributeInteger('PhaseSwitchStableTarget', 0);
        // Software-Energiezählung für Treiber ohne echtes Zählerregister
        // (aktuell: ABL, siehe AblDriver/IntegrateEnergyWh()) — integriert die
        // (bereits selbst geschätzte) Momentanleistung über die Zeit auf.
        // Bleibt eine Schätzung, keine Gerätemessung.
        $this->RegisterAttributeFloat('EnergyIntegralWh', 0.0);
        $this->RegisterAttributeInteger('EnergyIntegralLastTs', 0);
        // Merker je Ident, welches Profil zuletzt VOM MODUL gesetzt wurde —
        // siehe RegisterVar() (Forum-Wunsch sieckendieck/Mike, 16.09.2026):
        // ein manuell in der Konsole geändertes Profil wird dadurch nicht
        // mehr bei jedem Übernehmen stillschweigend zurücküberschrieben.
        $this->RegisterAttributeString('LastSetProfiles', '{}');
        $this->RegisterAttributeString('LastBridgeError', '');
        $this->RegisterAttributeString('OpenWBLastError', '');
        // Bearer-Token der openWB Primary: Speicherort ist das Attribut (SUITE.md/CLAUDE.md Regel 7), die Property dient nur als Eingabefeld.
        $this->RegisterAttributeString('OpenWBToken', '');

        $this->RegisterPropertyBoolean('Active', true);
        // Archivierung standardmäßig an (Verbund-Konvention wie InverterHub/
        // MeterHub) — auf Wunsch abschaltbar (Forum, sieckendieck/Mike,
        // 16.09.2026), betrifft dann ALLE Variablen dieser Instanz.
        $this->RegisterPropertyBoolean('DisableArchiving', false);
        // Archivieren ist ein bewusster Entschluss des Nutzers (Store-Review-Checkliste 9k): Standard AUS. Bestandsinstanzen,
        // die schon vor dieser Einstellung archivierten, behalten ihr Verhalten (Attribut ArchiveLegacyOn), siehe ArchivingDecision().
        $this->RegisterPropertyBoolean('ArchiveVariables', false);
        // go-e HTTP-Kanal (zusätzlich zu Modbus): Eco-Status lesen und Netz-/PV-/Speicherleistung an die Wallbox senden.
        // Beides Standard AUS, nur beim go-eCharger sichtbar (siehe GoeHttpWanted()).
        $this->RegisterPropertyBoolean('GoeHttpRead', false);
        $this->RegisterPropertyBoolean('GoePvFeed', false);
        // Verbindungsweg (SUITE.md 9j, Verbund-Abstimmung mit InverterHub/
        // MeterHub, 17./18.09.2026): 'direct' = bisheriger eigener
        // Socket-Client (Standard, unverändert), 'gateway' = Symcons
        // natives Modbus-Gateway-Modul für einen eingebauten Symbox-
        // RS485-Port — aktuell nur als Fassade/Stub, siehe
        // CHUB_ModbusGatewayClient.
        $this->RegisterPropertyString('ConnectionType', 'direct');
        // Brücken-Instanz (ChargerHubBridge) für den Symbox-Gateway-Weg, siehe
        // SUITE.md 9j / GetModbusClient().
        $this->RegisterPropertyInteger('BridgeInstanceID', 0);
        // Nur Formular-Hilfsfeld für den Knopf "Brücke anlegen und verbinden"
        // (damit $GatewayPick im onClick ankommt), keine Betriebseinstellung.
        $this->RegisterPropertyInteger('GatewayPick', 0);
        // Vorführmodus (Dashboard-Anfrage, 02.09.2026: öffentliche
        // Modulvorstellung des Verbunds mit eigenem WebFront-Login) —
        // deaktiviert die Steuer-Aktionsbindung in der Konsole/WebFront UND
        // weist jeden Steuerbefehl serverseitig zurück (siehe RequestAction),
        // damit ein Besucher der Demo nicht versehentlich die echte Wallbox
        // schaltet, selbst wenn die Aktionsbindung sich umgehen ließe.
        $this->RegisterPropertyBoolean('DemoMode', false);
        // Weicher Dubletten-Marker (EMS/MeterHub-Abstimmung, 13.09.2026,
        // Ergänzung zum harten CHUB_SetActive()): '' = keine Dublette, sonst
        // "chargerhub:<InstanceID>" oder "ocpphub:<InstanceID>" — zeigt auf die
        // Instanz, die für dasselbe physische Gerät ZÄHLT (Summen/Sitzungen/
        // Leistung). Ausschließlich vom Nutzer im Formular gesetzt, NIE
        // automatisch geraten. WICHTIG (EMS-Korrektur, 13.09.2026, nach
        // OCPPHub-Einwand): betrifft NUR die Zählung, NICHT das Schreibrecht
        // — wer ans Gerät schreibt, entscheidet weiterhin ausschließlich
        // ManagedBy. Eine Instanz kann also gleichzeitig Dublette (fürs
        // Zählen) UND aktiver Regler sein (Beispiel Dietmar: WB1 zählt
        // künftig über OCPPHub, geregelt wird sie aber weiter von uns).
        $this->RegisterPropertyString('DuplicateOfKey', '');
        // Kein Hersteller-Default (Fund der InverterHub-Sitzung, 14.09.2026):
        // ein vorbelegter Wert wie 'keba' wird beim Ausfüllen leicht
        // übersehen und führt dann zu falschen Registeradressen/Werten
        // gegen ein fremdes Fabrikat, obwohl die Verbindung selbst noch
        // erfolgreich erscheint. Leerer Default erzwingt eine bewusste Wahl.
        $this->RegisterPropertyString('Manufacturer', '');
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 502);
        $this->RegisterPropertyInteger('UnitId', 255);
        // openWB software2 Primary simpleAPI. Never connect to the Pro directly.
        // No implicit ID=auto: choosing the wrong chargepoint could start a
        // different vehicle. -1 means "not configured".
        $this->RegisterPropertyInteger('OpenWBChargePointID', -1);
        $this->RegisterPropertyInteger('OpenWBHttpPort', 80);
        $this->RegisterPropertyBoolean('OpenWBHTTPS', false);
        // Wartezeit je HTTP-Anfrage an die openWB-Primary in Sekunden (Standard 8; bis 2.3 reichten 3 s).
        $this->RegisterPropertyInteger('OpenWBTimeoutSec', 8);
        $this->RegisterPropertyString('OpenWBBearerToken', '');
        $this->RegisterPropertyInteger('IntervalFast', 10);
        // Zwei-Regler-Schutz: WER hat die Hoheit über diesen Ladepunkt?
        // (Verbund-Vokabular, siehe MANAGEDBY_ALL). Per Modbus nicht erkennbar
        // (die Lastmanagement-Zustände loe/loa liegen nur in der HTTP/MQTT-API),
        // daher manuelle Auswahl. Wird über CHUB_GetFunctions als 'managedBy'
        // gemeldet; bei allem außer 'none'/'ems' nimmt das EMS den Ladepunkt von
        // der eigenen Steuerung aus, sonst überschreiben sich zwei Regler.
        $this->RegisterPropertyString('ManagedBy', 'none');
        // Alt-Property (bis 0.8.x): boolescher Schalter. Bleibt registriert,
        // damit bestehende Instanzen nach dem Update nicht mit „Eigenschaft
        // nicht gefunden" scheitern; wird als Rückfall gelesen (siehe
        // GetManagedBy) und im Formular nicht mehr angezeigt.
        $this->RegisterPropertyBoolean('ExternallyManaged', false);
        // Maximaler Anschlussstrom (A) der Zuleitung/Absicherung dieses
        // Ladepunkts. Harter Clamp in jedem Treiber-Schreibzugriff — letzte
        // Verteidigungslinie unabhängig vom EMS (EMS-Vertragsabsprache).
        $this->RegisterPropertyInteger('MaxCurrent', 16);
        // Gruppe (optional): ein frei wählbarer Name, mit dem der Nutzer Ladepunkte (und andere Verbraucher) in der
        // Darstellung zusammenfasst, z. B. „Garage“ oder „Ladepark“. Rein organisatorisch, ändert nichts an Messung oder
        // Steuerung; wird als `groupName` über CHUB_GetFunctions gemeldet (Vertrag 1.14). Leer = keine Gruppe.
        $this->RegisterPropertyString('GroupName', '');
        // Fehlersuche: jeden Schreibbefehl (Anfrage/Antwort als Hex) im Meldungen-Log protokollieren.
        $this->RegisterPropertyBoolean('WriteLog', false);
        // Manche Wallboxen vertragen häufiges Verbinden/Trennen schlecht (Fund sieckendieck,
        // DaheimLader Touch PRO, 22.09.2026): Schreibbefehle blieben wirkungslos, solange
        // ChargerHub häufig pollte, und funktionierten sofort bei sehr langem Intervall. Diese
        // Option hält stattdessen eine Verbindung offen statt für jeden Zugriff neu zu verbinden.
        $this->RegisterPropertyBoolean('PersistentConnection', false);
        // Herstellerübergreifend (Wunsch Mstaudi, 05.10.2026): „Angesteckt um“/„Abgesteckt um“, vom
        // Modul beim Lesen aus dem Wechsel von „Fahrzeug verbunden“ abgeleitet (die Wallbox meldet
        // keine Uhrzeiten). Standard aus, damit die Variablenzahl nicht unbemerkt wächst.
        $this->RegisterPropertyBoolean('PlugTimes', false);
        // Nur DaheimLader: Ladefreigabe über Ladebefehl (Register 95, Standard) oder über das
        // Stromlimit (Register 91, wie evcc).
        $this->RegisterPropertyString('DaheimEnableVia', 'cmd');
        // Nur CHARX: Nummer des Ladepunkts in der Gruppe (Startadresse = Nummer * 1000).
        $this->RegisterPropertyInteger('ChargePointNo', 1);
        // Eigenständiges Überschussladen als Fallback, wenn EMS nicht
        // vorhanden/aktiv ist (Dietmars Vorgabe, siehe SurplusChargeControl()).
        // Default false — sicherer Opt-in, kein automatisches Verhalten ohne
        // Zutun.
        $this->RegisterPropertyBoolean('EnableSurplusCharging', false);
        // 0 = automatische Zähler-Auswahl über den MeterHub-Vertrag
        // (FindGridSurplusW()), sonst gezielt diese MeterHub-Instanz
        // erzwingen — Rückfall, falls die Automatik keinen/den falschen
        // Zähler findet (z. B. mehrere realtime-Grid-Zähler gleichzeitig).
        $this->RegisterPropertyInteger('SurplusMeterID', 0);
        // Alternative zum MeterHub (Anregung Dietmar, 21.10.2026): Netzleistung direkt aus einer beliebigen
        // Symcon-Variablen (z. B. per MQTT befüllt). Vorzeichen, Einheit und maximales Alter des Werts sind
        // einstellbar; ein zu alter Wert pausiert das Überschussladen statt mit einem eingefrorenen Wert
        // weiterzuladen.
        $this->RegisterPropertyInteger('SurplusGridVarID', 0);
        $this->RegisterPropertyString('SurplusGridSign', 'import');   // import = + Bezug / - Einspeisung (wie MeterHub), export = umgekehrt
        $this->RegisterPropertyString('SurplusGridUnit', 'W');        // W | kW
        $this->RegisterPropertyInteger('SurplusGridMaxAgeSec', 30);
        // Anteil des Netz-Überschusses, der dem Speicher vorbehalten bleibt (0-100 %) —
        // wird VOR der Ampere-Berechnung vom Überschuss abgezogen.
        $this->RegisterPropertyInteger('StorageSharePercent', 0);
        // Kapazität des Speichers in kWh (0 = unbekannt/kein Speicher) — nur fürs
        // Abschätzen der freien Pufferkapazität (GetStorageHeadroomKWh()), der
        // InverterHub-Contract liefert SOC, aber keine kWh-Kapazität.
        $this->RegisterPropertyFloat('BatteryCapacityKWh', 0.0);
        // go-e-exklusiv: RFID-Kartenzähler (Name + Energie je Karte 0–9)
        // stehen NICHT über Modbus zur Verfügung (offizielle Registertabelle
        // enthält sie nicht), nur über MQTT (Topics go-eCharger/<Seriennummer>/
        // c0n…c9n bzw. c0e…c9e). Eigener roher MQTT-Client (CHUB_MqttMiniClient),
        // daher direkt Host/Port statt einer Symcon-Splitter-Verknüpfung.
        $this->RegisterPropertyBoolean('MqttCardsEnabled', false);
        $this->RegisterPropertyString('MqttHost', '');
        $this->RegisterPropertyInteger('MqttPort', 1883);
        // Live bestätigt (03.08.2026): Symcons MQTT-Server lehnt CONNECT ohne
        // Zugangsdaten ab (CONNACK-Fehlercode statt 0). Optional, da nicht
        // jeder Broker Auth verlangt.
        $this->RegisterPropertyString('MqttUsername', '');
        $this->RegisterPropertyString('MqttPassword', '');
        // go-e erlaubt ein eigenes MQTT-Topic-Präfix statt "go-eCharger/
        // <Seriennummer>" (API-Key "mtp") — live bestätigt (03.08.2026):
        // Dietmar nutzt "WB1"/"WB2" statt der Seriennummer. Leer = Standard.
        $this->RegisterPropertyString('MqttTopicPrefix', '');

        // Treiber-spezifische Gruppen-Properties für ALLE Treiber registrieren
        // (Create() legt Properties einmalig zum Erstellungszeitpunkt an; der
        // gewünschte Manufacturer-Wert wird oft erst danach über die Konfiguration
        // gesetzt, z. B. von der Discovery-Instanz). Ungenutzte Properties anderer
        // Treiber bleiben einfach unbenutzt — unschädlich.
        $allProps = [];
        foreach (self::DRIVERS as $driverClass) {
            $drv = new $driverClass();
            foreach ($drv->getOptionalGroups() as $propName => $group) {
                if (!array_key_exists($propName, $allProps)) {
                    $allProps[$propName] = $group['default'] ?? true;
                }
            }
        }
        foreach ($allProps as $name => $default) {
            $this->RegisterPropertyBoolean($name, $default);
        }

        $this->RegisterTimer('FastTimer', 0, 'CHUB_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('EnableActionsTimer', 0, 'CHUB_EnableActions($_IPS[\'TARGET\']);');
        $this->RegisterTimer('GoeFeedTimer', 0, 'CHUB_GoeFeedTick($_IPS[\'TARGET\']);');
        // Messung der Ladegeschwindigkeit (CHUB_MeasureChargeCurve): Takt nur, solange eine Messung läuft.
        $this->RegisterTimer('CalibTimer', 0, 'CHUB_CalibTick($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        // Eine laufende (oder durch einen Neustart verwaiste) Messung der Ladegeschwindigkeit endet hier, und die Wallbox
        // bekommt ihren vorherigen Zustand zurück - sonst bliebe der Schutz vor Steuerbefehlen dauerhaft aktiv.
        if ($this->ReadAttributeBoolean('Calibrating')) {
            $this->CalibFinish(false, CHUB_Text::t('Aborted: configuration applied.'));
        }
        $this->WriteAttributeInteger('FailCount', 0);
        $this->WriteAttributeInteger('DownSince', 0);
        $this->WriteAttributeBoolean('WrongDevice', false);
        $this->WriteAttributeInteger('HostSearchAt', 0);
        // Treiber-Merker („Register nicht vorhanden") bei jedem Übernehmen zurücksetzen.
        $this->WriteAttributeString('DriverFlags', '{}');
        if (!$this->ReadPropertyBoolean('PlugTimes')) {
            $this->WriteAttributeInteger('PlugState', -1); // beim erneuten Einschalten neu beobachten
        }

        // Bestandsinstanz erkennen, BEVOR Variablen angelegt werden: eine neue Instanz hat noch keine Kinder.
        if (!$this->ReadAttributeBoolean('ArchiveMigrated')) {
            $this->WriteAttributeBoolean('ArchiveLegacyOn', count(@IPS_GetChildrenIDs($this->InstanceID) ?: []) > 0);
            $this->WriteAttributeBoolean('ArchiveMigrated', true);
        }

        $this->CreateProfiles();
        $this->RegisterVariables();

        // Im Symbox-Gateway-Modus ist Host ausgeblendet und damit leer — die
        // Bereitschaftsprüfung darf ihn dort nicht voraussetzen (Fund
        // MeterHub/Forum-Beta-Tester, 19.09.2026: Instanz blieb sonst dauerhaft
        // in Status 104 mit gestoppten Timern, egal ob ein Gateway verbunden war).
        $isOpenWB = $this->ReadPropertyString('Manufacturer') === 'openwb';
        $hostReady = $isOpenWB
            ? ($this->ReadPropertyString('Host') !== '' && $this->ReadPropertyInteger('OpenWBChargePointID') >= 0)
            : (($this->ReadPropertyString('ConnectionType') === 'gateway')
                ? $this->ReadPropertyInteger('BridgeInstanceID') > 0
                : $this->ReadPropertyString('Host') !== '');
        if (!$this->ReadPropertyBoolean('Active') || !$hostReady || $this->ReadPropertyString('Manufacturer') === '') {
            $this->SetTimerInterval('FastTimer', 0);
            $this->SetTimerInterval('EnableActionsTimer', 0);
            $this->SetTimerInterval('GoeFeedTimer', 0);
            $this->SetStatus(104);
            return;
        }

        $this->SetTimerInterval('FastTimer', $this->ReadPropertyInteger('IntervalFast') * 1000);
        // go-e HTTP-Kanal: Takt 5 s (die go-e verlangt das Senden alle 5 s, Werte gelten 10 s).
        $this->SetTimerInterval('GoeFeedTimer', $this->GoeHttpWanted() ? 5000 : 0);
        $this->SetTimerInterval('EnableActionsTimer', 200);
        $this->SetStatus(102);

        $this->ReleaseForceLockOnHandoff();
    }

    // Live-Vorfall (31./01.09.2026, gemeldet von der OCPPHub-Sitzung): Dietmar
    // hatte WB2 gleichzeitig über ChargerHub (Modbus) UND OCPPHub (OCPP)
    // angebunden. OCPP-seitig sah alles korrekt aus (Authorize/RemoteStart
    // akzeptiert), die Wallbox blieb aber stundenlang blockiert — SELBST über
    // die go-e-App ließ sich nichts starten. Ursache gefunden: unser eigenes
    // ctl_enable=false schreibt beim go-e IMMER FORCE_STATE=1 ("Aus,
    // erzwungen") statt 0 ("Neutral, Gerät/App/Backend entscheidet") — siehe
    // GoeChargerDriver::case 'ctl_enable'. FORCE_STATE=1 ist ein
    // GERÄTESEITIGER Hard-Lock, der laut go-e-Firmware Vorrang vor JEDEM
    // anderen Kanal hat (App, OCPP-Backend, alles). Schaltet der Nutzer „Wer
    // regelt diesen Ladepunkt?" von „Niemand" auf einen anderen Wert um (gibt
    // die Kontrolle an OCPPHub/EMS/Controller ab), bliebe ein zuvor von UNS
    // gesetztes FORCE_STATE=1 sonst als stiller Hard-Lock liegen — der neue
    // Regler kann ihn nicht überschreiben, weil er das FORCE_STATE-Register
    // gar nicht kennt/anfasst. Beim Übergang „Niemand" → irgendwas anderes
    // daher aktiv auf Neutral zurücksetzen, falls die Freigabe gerade auf
    // „aus" steht (echtes "wir wollten aktiv blockieren"-Aus geht beim
    // Übergang ohnehin an den neuen Regler über).
    private function ReleaseForceLockOnHandoff(): void
    {
        $prev = $this->ReadAttributeString('PrevManagedBy');
        $now  = $this->GetManagedBy();
        $this->WriteAttributeString('PrevManagedBy', $now);

        if ($prev !== 'none' || $now === 'none') {
            return; // kein Übergang "wir haben abgegeben" -> nichts zu tun
        }
        $enableID = $this->FindVarByIdent('ctl_enable');
        if (!$enableID || @GetValueBoolean($enableID) !== false) {
            return; // nicht blockiert (Neutral/An) -> nichts freizugeben
        }
        $this->ClearForceLock();
    }

    // Öffentlich, für externe Regler (z. B. OCPPHub), die denselben go-e
    // physisch parallel ansteuern: setzt FORCE_STATE aktiv auf 0 (Neutral)
    // zurück, UNABHÄNGIG von ManagedBy/Active — der aufrufende Kanal weiß am
    // besten, wann er selbst wiederholt an einem stillen Hard-Lock scheitert
    // (siehe ReleaseForceLockOnHandoff()-Kommentar für den Hintergrund).
    // Bei jedem anderen Hersteller ein wirkungsloses No-Op (kein
    // FORCE_STATE-Äquivalent bekannt) — bewusst kein Fehler, damit ein
    // Aufrufer nicht erst selbst nach Manufacturer==='goe' fragen muss.
    // Rückgabewert: true nur, wenn tatsächlich geschrieben wurde.
    public function ClearForceLock(): bool
    {
        if ($this->ReadPropertyString('Manufacturer') !== 'goe' || $this->ReadAttributeBoolean('WrongDevice')) {
            return false;
        }
        if ($this->ReadPropertyString('Host') === '') {
            return false;
        }
        if (!$this->IoLockEnter(20000)) {
            return false;
        }
        try {
            return (bool)@$this->GetModbusClient()->writeMultiple(GoeChargerDriver::REG_FORCE_STATE, [0]);
        } finally {
            $this->IoLockLeave();
        }
    }

    // Öffentlich, für Module wie MeterHubVirtual, die eine doppelt angebundene
    // Wallbox (dieselbe Hardware gleichzeitig als ChargerHub-Instanz UND z. B.
    // als OCPPHub-Ladepunkt) erkennen und den Nutzer fragen, welcher Kanal
    // aktiv bleiben soll (Anfrage MeterHub, 13.09.2026). Deaktivieren stoppt
    // Messung UND Steuerung vollständig — `Update()`/`RequestAction()` prüfen
    // beide `Active` bereits als erste Zeile. Eine laufende Ladung wird davon
    // NICHT unterbrochen (das reine Aufhören zu pollen/schreiben ändert am
    // physischen Ladezustand nichts) — nur unsere eigene Beobachtung/Steuerung
    // endet. Beim Deaktivieren zusätzlich: (1) ein zuvor von uns gesetzter
    // go-e-FORCE_STATE-Hardlock wird freigegeben (sonst genau der WB2-Vorfall
    // vom 01.09.2026 — der andere Kanal bliebe sonst stumm blockiert), (2)
    // steht „Wer regelt?" noch auf dem Default „Niemand", wird es auf
    // „Anderer" gestellt, damit EMS/Dashboard sofort korrekt sehen, dass hier
    // jemand anderes zuständig ist, statt dass das vergessen wird (siehe der
    // separat gefundene, zeitweise unbemerkte WB1-Konflikt). Ein bewusst
    // gesetzter anderer Wert (ems/tibber/…) wird NICHT überschrieben.
    // Aktivieren setzt NUR Active zurück — „Wer regelt?" bleibt unangetastet,
    // das Zurückholen der Kontrolle ist eine bewusste Nutzerentscheidung.
    public function SetActive(bool $Active): string
    {
        IPS_SetProperty($this->InstanceID, 'Active', $Active);
        if (!$Active) {
            $this->ClearForceLock();
            if ($this->GetManagedBy() === 'none') {
                IPS_SetProperty($this->InstanceID, 'ManagedBy', 'other');
            }
        }
        IPS_ApplyChanges($this->InstanceID);
        return $Active
            ? CHUB_Text::t('✅ Activated — communication is running again.')
            : CHUB_Text::t('✅ Deactivated — no more measuring/control, any go-e forced-off lock has been released.');
    }

    // Wird 200 ms nach ApplyChanges einmalig aufgerufen (Muster wie
    // InverterHub) — setzt die Custom Action, die Ladefreigabe/Stromlimit
    // etc. in der Konsole bedienbar macht.
    public function EnableActions()
    {
        $this->SetTimerInterval('EnableActionsTimer', 0);
        $this->SetControlActions();
    }

    private function SetControlActions()
    {
        $driver = $this->GetDriver();
        // Zweiter Parameter von IPS_SetVariableCustomAction ist keine
        // Instanz-ID, sondern laut Doku 0 = Standardaktion aktivieren,
        // 1 = deaktivieren, >1 = konkrete Skript-ID. Die zuvor übergebene
        // Instanz-ID wurde als (nicht existente) Skript-ID interpretiert,
        // daher "Skript #<InstanceID> existiert nicht".
        //
        // Vorführmodus: 1 (deaktivieren) statt 0 — die Variable bleibt
        // sichtbar (Ist-Wert lesbar), aber ohne Schalter/Schieberegler in der
        // Konsole/WebFront. Läuft über BEIDE Var-Quellen (Basis- UND
        // optionale Gruppen), da RegisterVar() die Aktion für Basis-Idents
        // nur EINMALIG bei Neuanlage bindet (siehe dort) — ein späteres
        // Umschalten von DemoMode träfe Basis-Idents sonst nie.
        //
        // WICHTIG (EMS-Korrektur, 13.09.2026): `duplicateOf` betrifft NUR die
        // Zählung (Summen/Sitzungen/Leistung), nicht das Schreibrecht — wer
        // ans Gerät schreiben darf, entscheidet weiterhin ausschließlich
        // `managedBy`. Ein Ladepunkt kann also gleichzeitig als Dublette
        // markiert UND der aktive Regler sein (Beispiel Dietmar: WB1 zählt
        // künftig über OCPPHub, geregelt wird sie aber weiter von uns,
        // managedBy hier „none"). `duplicateOf` daher bewusst NICHT in diese
        // Aktionsbindung einbezogen — ursprünglich hier verdrahtet, dann
        // zurückgebaut, als klar wurde, dass das WB1 ihren einzigen Regler
        // genommen hätte.
        $demo = $this->ReadPropertyBoolean('DemoMode');
        $action = ($demo || ($this->ReadPropertyString('Manufacturer') === 'openwb' && !$this->OpenWBWritesAllowed())) ? 1 : 0;
        foreach ($driver->getBaseVars() as $v) {
            if ($v[5] === 'control') {
                $vid = $this->FindVarByIdent($v[0]);
                if ($vid) {
                    IPS_SetVariableCustomAction($vid, $action);
                }
            }
        }
        foreach ($driver->getOptionalGroups() as $group) {
            foreach ($group['vars'] as $v) {
                if ($v[5] === 'control') {
                    $vid = $this->FindVarByIdent($v[0]);
                    if ($vid) {
                        IPS_SetVariableCustomAction($vid, $action);
                    }
                }
            }
        }
    }

    // Sichtbarer Wrapper um Update() für den Formular-Button (SUITE.md
    // "Sichtbare Rückmeldung bei jeder Aktion", verbindlich seit 20.08.2026)
    // — Update() selbst bleibt der reine Timer-Callback ohne UI-Nebenwirkung,
    // damit nicht bei jedem FastTimer-Tick unnötig ein UpdateFormField läuft.
    public function TestConnection()
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            @$this->UpdateFormField('ConnTestResult', 'caption', CHUB_Text::t('⚠️ Communication is deactivated — please activate it above.'));
            return;
        }
        $this->Update();
        $ok = (bool)$this->GetVarValue('connected');
        $ts = date('H:i:s');
        if ($ok) {
            @$this->UpdateFormField('ConnTestResult', 'caption', CHUB_Text::t('✅ Connection successful, data read (%s).', $ts));
        } else {
            $hint = $this->DirectConnectionHint();
            if ($this->ReadPropertyString('Manufacturer') === 'openwb') {
                $hint = CHUB_Text::t('Check openWB Primary hostname, HTTP port, chargepoint ID and simpleAPI availability.');
                $detail = $this->ReadAttributeString('OpenWBLastError');
                if ($detail !== '') {
                    $hint .= ' (' . $detail . ')';
                }
            }
            if ($this->ReadPropertyString('ConnectionType') === 'gateway') {
                $hints = [
                    'no_bridge'       => CHUB_Text::t('No bridge selected — select the gateway, click “Create bridge and connect”, then “Apply”.'),
                    'not_connected'   => CHUB_Text::t('The bridge is not connected to a ModBus gateway (🔌 symbol at the top of the bridge instance).'),
                    'parent_inactive' => CHUB_Text::t('The ModBus gateway is not active — check the gateway instance and the Symbox RS485 port.'),
                    'no_response'     => CHUB_Text::t('No response through the gateway — check the unit ID (“DeviceID”) at the gateway and the cabling.'),
                ];
                $reason = $this->ReadAttributeString('LastBridgeError');
                $hint = $hints[$reason] ?? CHUB_Text::t('Check the bridge/gateway (message log, entries with “Symbox gateway”).');
            }
            @$this->UpdateFormField('ConnTestResult', 'caption', CHUB_Text::t('❌ Connection failed (%s) — %s', $ts, $hint));
        }
    }

    // Meldung für „Verbindung testen“ beim direkten Weg: unterscheidet „Port nicht offen“ von „Port offen, aber keine Antwort“
    // und nennt die häufigsten Ursachen je Hersteller (bei go-e ist Modbus ab Werk ausgeschaltet).
    private function DirectConnectionHint(): string
    {
        $maker = $this->ReadPropertyString('Manufacturer');
        $host = $this->EffHost();
        if (trim($host) === '') {
            return CHUB_Text::t('Enter the IP address or hostname of the wallbox first.');
        }
        if ($this->ReadAttributeBoolean('WrongDevice')) {
            return CHUB_Text::t('Another wallbox answers at this address (different serial number). Check the address.');
        }
        $port = $this->ReadPropertyInteger('Port');
        $error = $this->PortError($host, $port);
        if ($error !== '') {
            $hint = CHUB_Text::t('Nothing answers at %s port %d (%s). Check the address and whether the wallbox is switched on.', $host, $port, $error);
            if ($maker === 'goe') {
                $hint .= ' ' . CHUB_Text::t('go-e: switch on Modbus in the go-e app (Internet → Advanced settings → Modbus). If it is already on, switch it off and on again once.');
            } elseif (in_array($maker, self::ASCII_MANUFACTURERS, true)) {
                $hint .= ' ' . CHUB_Text::t('ABL needs an RS485-to-Ethernet converter: enter its address and port.');
            }
            return $hint;
        }
        $hint = CHUB_Text::t('The port %d at %s is open, but no usable answer arrived. Check the unit ID and whether the manufacturer is chosen correctly.', $port, $host);
        if ($maker === 'keba') {
            $hint .= ' ' . CHUB_Text::t('KEBA: the factory unit ID is 255.');
        } elseif (in_array($maker, ['alfen', 'heidelberg'], true)) {
            $hint .= ' ' . CHUB_Text::t('The factory unit ID is 1.');
        } elseif ($maker === 'goe') {
            $hint .= ' ' . CHUB_Text::t('go-e: switch Modbus off and on again once in the go-e app.');
        }
        return $hint;
    }

    // '' wenn der Port offen ist, sonst der Grund. Eigene Methode, damit der Prüfstand sie ersetzen kann.
    protected function PortError(string $host, int $port): string
    {
        $sock = @fsockopen($host, $port, $errno, $errstr, 3.0);
        if ($sock === false) {
            return $errstr !== '' ? $errstr : (string)$errno;
        }
        fclose($sock);
        return '';
    }

    public function Update()
    {
        // Der FastTimer kann bereits feuern, bevor der Kernel beim Systemstart
        // ALLE Instanzen fertig angebunden hat — jeder ReadPropertyX()-Aufruf
        // wirft dann "InstanceInterface is not available"
        // ("InstanceManager: Kann Schnittstellen-Instanz nicht erstellen").
        // Live gefunden (31.08.2026, OCPPHub-Sitzung beim Systemlog-Review,
        // zeitgleich bei MeterHub/MigrationsHub beobachtet — reines
        // Kernel-Boot-Timing, keine ChargerHub-spezifische Ursache). Der
        // Timer feuert kurz danach erneut, sobald der Kernel bereit ist —
        // einfach abbrechen, bevor irgendeine Property gelesen wird.
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        if (!$this->ReadDeviceOnce()) {
            return;
        }
        if ($this->lastReadOk !== null) {
            $this->TrackReachability($this->lastReadOk);
        }
        if ($this->ReadPropertyString('Manufacturer') === 'goe' && $this->ReadPropertyBoolean('MqttCardsEnabled')) {
            // Die Seriennummer (fürs Topic nötig) ist erst NACH dem ersten
            // erfolgreichen Modbus-Lesevorgang bekannt — daher hier statt in
            // ApplyChanges/direkt am Timer.
            $this->PollMqttCards();
        }
        // Endet die Ladesitzung (Fahrzeug abgesteckt), verliert der zuletzt
        // per SetVehicleName() gesetzte Name seine Gültigkeit — sonst zeigt
        // die Instanz nach einem Fahrzeugwechsel weiter den alten Namen an.
        // Nur aktiv löschen, wenn 'vehicle_plugged' beim jeweiligen Treiber
        // überhaupt existiert und WIRKLICH false ist (nicht bei unbekanntem
        // Zustand, z. B. Alfen/Heidelberg ohne dieses Ident).
        $plugged = $this->GetVarValue('vehicle_plugged');
        if ($plugged === false && $this->GetVarValue('vehicle_name') !== '') {
            $this->SetVarStr('vehicle_name', '');
        }
        $this->SurplusChargeControl();
        $this->CheckDuplicateManagedByConflict();
        $this->UpdateControlState();
    }

    // Ein Lesezyklus: Gerätesperre, eine Verbindung, Treiber lesen. false, wenn die Sperre nicht frei war (der
    // Zyklus fällt dann aus). Gemeinsam für Update() und die Messung der Ladegeschwindigkeit.
    private function ReadDeviceOnce(): bool
    {
        // Lesen und Schreiben am selben Gerät gegeneinander sperren, ein Lesezyklus = eine Verbindung
        // (SUITE.md Stolperstein 31): viele Wallboxen/Gateways nehmen nur EINE Modbus-TCP-Verbindung an. Bekommt
        // dieser Lesezyklus die Sperre nicht (ein Schreibbefehl läuft gerade), fällt er einfach aus.
        if (!$this->IoLockEnter(8000)) {
            return false;
        }
        try {
            $mb = $this->GetModbusClient();
            $batch = $this->UseBatchConnection();
            if ($batch) {
                $mb->beginBatch();
            }
            try {
                $this->lastReadOk = null;
                // Meldet sich unter der Adresse eine ANDERE Wallbox (nach einem Adresstausch), werden ihre Werte nicht gelesen.
                if ($this->CheckDeviceSerial($mb)) {
                    $this->GetDriver()->readValues($mb, $this);
                    $this->LearnDeviceSerial($mb);
                } else {
                    $this->SetVarBool('connected', false);
                }
            } finally {
                if ($batch) {
                    $mb->endBatch();
                }
            }
        } finally {
            $this->IoLockLeave();
        }
        return true;
    }

    // ---- Erreichbarkeit und Adresswechsel (Vorfall 14.12.2026: die FRITZ!Box vergab neue DHCP-Adressen) -----------------
    // Nach DOWN_AFTER erfolglosen Lesezyklen: Instanzstatus 201 und Meldung. go-e meldet sich per mDNS
    // (_go-e_go-eCharger._tcp, TXT „serial“): dann wird höchstens alle SEARCH_EVERY Sekunden nach der gelernten
    // Seriennummer gesucht und die neue Adresse in ein Attribut geschrieben. Die Property „Host“ gehört dem Nutzer und
    // wird nie überschrieben; ändert er sie, gilt wieder seine Adresse.
    private const DOWN_AFTER   = 3;
    private const SEARCH_EVERY = 300;
    private const GOE_SERVICE  = '_go-e_go-eCharger._tcp';
    private const DNSSD_GUID   = '{780B2D48-916C-4D59-AD35-5A429B2355A5}';

    private ?bool $lastReadOk = null;

    // Adresse, unter der die Wallbox angesprochen wird: die wiedergefundene (nur go-e, solange „Host“ unverändert) oder die eingetragene.
    private function EffHost(): string
    {
        $entered = $this->ReadPropertyString('Host');
        if ($this->ReadPropertyString('Manufacturer') !== 'goe') {
            return $entered;
        }
        $f = json_decode($this->ReadAttributeString('HostFound'), true);
        return (is_array($f) && ($f['entered'] ?? null) === $entered && (string)($f['current'] ?? '') !== '') ? (string)$f['current'] : $entered;
    }

    private function SearchPossible(): bool
    {
        return $this->ReadPropertyString('Manufacturer') === 'goe' && $this->ReadPropertyString('ConnectionType') !== 'gateway';
    }

    private function LearnedSerial(): string
    {
        $j = json_decode($this->ReadAttributeString('DeviceSerialLearned'), true);
        return (is_array($j) && ($j['host'] ?? null) === $this->ReadPropertyString('Host')) ? (string)($j['serial'] ?? '') : '';
    }

    private function ReadDeviceSerial($mb): string
    {
        $r = $mb->readInput(GoeChargerDriver::REG_SNR, 6);
        return ($r === null) ? '' : trim((string)$mb->readStr($r, 0, 6), " \0");
    }

    // false, wenn sich unter der Adresse eine andere go-e meldet. Ohne gelernte Seriennummer oder ohne Antwort: true.
    private function CheckDeviceSerial($mb): bool
    {
        if (!$this->SearchPossible()) {
            return true;
        }
        $want = CHUB_Find::serial($this->LearnedSerial());
        if ($want === '') {
            return true;
        }
        $got = CHUB_Find::serial($this->ReadDeviceSerial($mb));
        if ($got === '') {
            return true;
        }
        $wrong = ($got !== $want);
        if ($wrong && !$this->ReadAttributeBoolean('WrongDevice')) {
            $this->LogMessage(CHUB_Text::t('At %s another wallbox answers (serial number %s instead of %s). Its values are not read and nothing is written to it.', $this->EffHost(), $got, $want), KL_WARNING);
            $this->WriteAttributeInteger('HostSearchAt', 0); // sofort suchen
        }
        $this->WriteAttributeBoolean('WrongDevice', $wrong);
        return !$wrong;
    }

    private function LearnDeviceSerial($mb): void
    {
        if (!$this->SearchPossible() || $this->lastReadOk !== true || $this->LearnedSerial() !== '') {
            return;
        }
        $serial = $this->ReadDeviceSerial($mb);
        if (CHUB_Find::serial($serial) !== '') {
            $this->WriteAttributeString('DeviceSerialLearned', (string)json_encode(['host' => $this->ReadPropertyString('Host'), 'serial' => $serial]));
        }
    }

    private function TrackReachability(bool $ok): void
    {
        if ($ok) {
            if ($this->ReadAttributeInteger('DownSince') > 0 && $this->ReadAttributeInteger('FailCount') >= self::DOWN_AFTER) {
                $this->LogMessage(CHUB_Text::t('Wallbox at %s is reachable again.', $this->EffHost()), KL_MESSAGE);
                $this->SetStatus(102);
            }
            $this->WriteAttributeInteger('FailCount', 0);
            $this->WriteAttributeInteger('DownSince', 0);
            return;
        }
        $n = $this->ReadAttributeInteger('FailCount') + 1;
        $this->WriteAttributeInteger('FailCount', $n);
        if ($this->ReadAttributeInteger('DownSince') === 0) {
            $this->WriteAttributeInteger('DownSince', time());
        }
        if ($n < self::DOWN_AFTER) {
            return;
        }
        if ($n === self::DOWN_AFTER) {
            $this->LogMessage($this->UnreachableText(), KL_WARNING);
        }
        $this->SetStatus(201);
        $this->SearchNewAddress();
    }

    private function UnreachableText(): string
    {
        return CHUB_Text::t('Wallbox at %s not reachable (since %s). Has the address changed?', $this->EffHost(), date('d.m.Y H:i', $this->ReadAttributeInteger('DownSince') ?: time()));
    }

    // Nach der gelernten Seriennummer suchen; true, wenn die Wallbox unter einer neuen Adresse gefunden wurde.
    private function SearchNewAddress(): bool
    {
        $serial = $this->LearnedSerial();
        if (!$this->SearchPossible() || $serial === '' || time() - $this->ReadAttributeInteger('HostSearchAt') < self::SEARCH_EVERY) {
            return false;
        }
        $this->WriteAttributeInteger('HostSearchAt', time());
        $new = CHUB_Find::addressForSerial($this->NetworkCandidates(), $serial);
        $old = $this->EffHost();
        if ($new === null || $new === $old) {
            return false;
        }
        $entered = $this->ReadPropertyString('Host');
        $this->WriteAttributeString('HostFound', (string)json_encode(['entered' => $entered, 'current' => $new]));
        $this->WriteAttributeBoolean('WrongDevice', false);
        $this->LogMessage(CHUB_Text::t('Wallbox no longer reachable at %s, found at %s: the module uses the new address. Please enter it, or better give the wallbox a fixed address in your router.', $old, $new), KL_WARNING);
        return true;
    }

    // go-e-Geräte aus Symcons DNS-SD-Instanz; ohne DNS-SD leer.
    protected function NetworkCandidates(): array
    {
        if (!function_exists('ZC_QueryServiceType') || !function_exists('ZC_QueryService')) {
            return [];
        }
        $dnssd = IPS_GetInstanceListByModuleID(self::DNSSD_GUID);
        if ($dnssd === []) {
            return [];
        }
        $out = [];
        $services = @ZC_QueryServiceType($dnssd[0], self::GOE_SERVICE, '');
        foreach (is_array($services) ? $services : [] as $d) {
            $a = @ZC_QueryService($dnssd[0], (string)($d['Name'] ?? ''), (string)($d['Type'] ?? self::GOE_SERVICE), (string)($d['Domain'] ?? 'local'));
            $a = (is_array($a) && isset($a[0])) ? $a[0] : null;
            if ($a === null) {
                continue;
            }
            $out[] = [
                'txt'     => CHUB_Find::txt((array)($a['TXTRecords'] ?? [])),
                'address' => (string)($a['IPv4'][0] ?? rtrim((string)($a['Host'] ?? ''), '.')),
            ];
        }
        return $out;
    }

    // Formularzeile zur Verbindung: nur bei neuer Adresse oder Ausfall, sonst ''.
    private function HostStatusLine(): string
    {
        if ($this->ReadAttributeInteger('FailCount') >= self::DOWN_AFTER) {
            return '⚠️ ' . $this->UnreachableText();
        }
        if ($this->EffHost() !== $this->ReadPropertyString('Host')) {
            return CHUB_Text::t('🔀 The wallbox has a new address: now %s (entered: %s). Please enter it, or better give the wallbox a fixed address in your router.', $this->EffHost(), $this->ReadPropertyString('Host'));
        }
        return '';
    }

    // ---- Gerätesperre (SUITE.md Stolperstein 31, Vorfall Paul 15.11.2026 bei InverterHub) ----------------------
    // Sperre je Gerät (Host:Port, damit auch mehrere Instanzen an derselben IP — z. B. CHARX-Ladepunkte — sich
    // nicht überholen) um jeden Lese-ZYKLUS und jeden Schreibvorgang. Schreiben wartet länger als Lesen; ein
    // Lesezyklus ohne Sperre fällt aus. Verschachtelte Aufrufe zählt $ioDepth. Eine hängengebliebene Sperre
    // (Zeitstempel im Buffer, > 45 s) wird freigegeben. Nur für direkte Verbindungen (TCP und ASCII); über das
    // Symbox-Gateway serialisiert der Splitter, openWB läuft über HTTP.
    private int $ioDepth = 0;

    private function DeviceLockName(): ?string
    {
        $m = $this->ReadPropertyString('Manufacturer');
        if ($m === 'openwb') {
            return null;
        }
        $ascii = in_array($m, self::ASCII_MANUFACTURERS, true);
        if (!$ascii && $this->ReadPropertyString('ConnectionType') === 'gateway') {
            return null;
        }
        return 'CHUB_IO_' . $this->EffHost() . ':' . $this->ReadPropertyInteger('Port');
    }

    // Eine Verbindung für den ganzen Lesezyklus nur beim einfachen Modbus-TCP-Weg: nicht bei ASCII (eigener Socket
    // je Zugriff), nicht über das Gateway, nicht bei openWB und nicht bei „Dauerhafte Verbindung“ (die hat schon eine).
    private function UseBatchConnection(): bool
    {
        $m = $this->ReadPropertyString('Manufacturer');
        return $m !== 'openwb'
            && !in_array($m, self::ASCII_MANUFACTURERS, true)
            && $this->ReadPropertyString('ConnectionType') !== 'gateway'
            && !$this->ReadPropertyBoolean('PersistentConnection');
    }

    private function IoLockEnter(int $waitMs): bool
    {
        $name = $this->DeviceLockName();
        if ($name === null) {
            return true;
        }
        if ($this->ioDepth > 0) {
            $this->ioDepth++;
            return true;
        }
        $got = @IPS_SemaphoreEnter($name, $waitMs);
        if (!$got) {
            $since = (int)@$this->GetBuffer('IoLockSince');
            if ($since > 0 && time() - $since > 45) {
                @IPS_SemaphoreLeave($name);
                $this->LogMessage(CHUB_Text::t('Device lock was stuck for more than 45 s and has been released.'), KL_WARNING);
                $got = @IPS_SemaphoreEnter($name, 1000);
            }
        }
        if ($got) {
            $this->ioDepth = 1;
            @$this->SetBuffer('IoLockSince', (string)time());
        }
        return (bool)$got;
    }

    private function IoLockLeave(): void
    {
        $name = $this->DeviceLockName();
        if ($name === null || $this->ioDepth <= 0) {
            return;
        }
        $this->ioDepth--;
        if ($this->ioDepth === 0) {
            @$this->SetBuffer('IoLockSince', '0');
            @IPS_SemaphoreLeave($name);
        }
    }

    // Schreibstatus als Variablen (SUITE.md Stolperstein 31 e): das EMS wertet die Idents generisch aus
    // („hängt“ heißt fail_time > ok_time).
    private function RecordWriteResult(string $ident, bool $ok, string $text = ''): void
    {
        if ($ok) {
            $this->SetVarInt('ctl_write_ok_time', time());
            return;
        }
        $this->SetVarInt('ctl_write_fail_count', (int)$this->GetVarValue('ctl_write_fail_count') + 1);
        $this->SetVarInt('ctl_write_fail_time', time());
        $this->SetVarStr('ctl_write_fail_text', $ident . ': ' . $text);
    }

    // Sicherheitsnetz zum weichen Dubletten-Marker (EMS-Auftrag, 13.09.2026,
    // Regel 9f): duplicateOf entscheidet bewusst NICHT über das Schreibrecht
    // (siehe RequestAction()/SurplusChargeControl()) — dadurch KANN eine als
    // Dublette markierte Instanz gleichzeitig aktiver Regler sein (Dietmars
    // WB1: zählt über OCPPHub, geregelt von uns). Das kann aber auch
    // schiefgehen: markiert der Nutzer versehentlich eine Instanz als
    // Dublette, deren Ziel GAR NICHT regelt, haben am Ende BEIDE Seiten
    // managedBy none/ems — genau der Zwei-Regler-Fall vom 01.09.2026, nur
    // ohne dass es jemand bemerkt. Diese Prüfung macht das nur SICHTBAR
    // (Statusvariable + Instanzstatus 206), sperrt aber nichts automatisch —
    // die Entscheidung bleibt beim Nutzer ("Wer regelt?" auf "Anderer"
    // stellen).
    private function CheckDuplicateManagedByConflict(): void
    {
        $dupID = $this->FindVarByIdent('dup_warning');
        $dup = $this->GetDuplicateOf();
        if ($dup === null) {
            // Kein Marker gesetzt -> kein Warnstatus möglich, ggf. einen
            // vorherigen wieder aufräumen (Instanz war z. B. mal markiert).
            if ((int)(@IPS_GetInstance($this->InstanceID)['InstanceStatus'] ?? 0) === 206) {
                $this->SetStatus(102);
            }
            return;
        }
        $ownManaged = $this->GetManagedBy();
        $targetManaged = $this->DuplicateTargetManaged($dup);
        $conflict = in_array($ownManaged, ['none', 'ems'], true)
            && in_array($targetManaged, ['none', 'ems'], true);
        if ($conflict) {
            $this->SetStatus(206);
            if ($dupID) {
                $this->SetVarStr('dup_warning', CHUB_Text::t('⚠️ Two controllers on one wallbox — set “Who controls?” to “Other” on one of the connections.'));
            }
        } else {
            if ($this->ReadAttributeInteger('FailCount') < self::DOWN_AFTER) {
                $this->SetStatus(102);
            }
            if ($dupID) {
                $this->SetVarStr('dup_warning', '');
            }
        }
    }

    // Eigenständiges Überschussladen — NUR Fallback, wenn EMS nicht regelt
    // (Dietmars Vorgabe, 26.08.2026, mit EMS/MeterHub abgestimmt): EMS hat
    // immer Vorrang, sobald es läuft. ChargerHub übernimmt selbst nur, wenn
    // alle folgenden Bedingungen gelten — sonst tut diese Methode nichts:
    // - explizit per Property freigeschaltet (sicherer Opt-in, kein
    //   automatisches Verhalten ohne Zutun),
    // - kein anderer Regler hat laut managedBy die Hoheit,
    // - EMS ist nicht installiert oder nicht aktiv (IsEmsActive()),
    // - GENAU EINE aktive ChargerHub-Instanz existiert insgesamt — bei
    //   mehreren Wallboxen würde jede für sich denselben Überschuss zu
    //   nutzen versuchen (Koordination mehrerer Ladepunkte bleibt EMS
    //   vorbehalten, das hier ist bewusst kein Ersatz dafür),
    // - ein MeterHub-Zähler am Netzanschlusspunkt liefert einen
    //   Echtzeit-Überschusswert (FindGridSurplusW()).
    // Setzt die Statusvariable "Überschussladen" NUR, wenn sie existiert
    // (wird ausschließlich bei aktivierter EnableSurplusCharging registriert,
    // siehe RegisterVariables()) — sichtbare Rückmeldung, ob/warum die
    // Eigenregelung gerade (nicht) eingreift, statt stillem Nichtstun.
    private function SetSurplusStatus(string $text, bool $regulating = false): void
    {
        $this->WriteAttributeBoolean('SurplusRegulating', $regulating);
        if ($this->FindVarByIdent('surplus_status')) {
            $this->SetVarStr('surplus_status', $text);
        }
    }

    // Regelungsstatus: WER regelt diesen Ladepunkt gerade und WARUM (Vertrag 1.9, gleiche Begriffe wie
    // EMS_GetCurrentDecision: source/reason/since). owner: none | ems | surplus | goe-controller | tibber |
    // p14a | marketer | other. Reine Auskunft, schaltet nichts. Der Grund ist Klartext für Menschen.
    private function ControlState(): array
    {
        $mb = $this->GetManagedBy();
        if (!in_array($mb, ['none', 'ems'], true)) {
            return ['owner' => $mb, 'source' => 'einstellung',
                'reason' => CHUB_Text::t('Controller authority set to “%s” in the form — ChargerHub and EMS do not write.', $mb)];
        }
        if ($mb === 'ems') {
            return ['owner' => 'ems', 'source' => 'einstellung',
                'reason' => CHUB_Text::t('Controller authority set to “EMS” in the form — the EMS controls the charging enable.')];
        }
        if ($this->ReadAttributeBoolean('GoeEcoRunning')) {
            return ['owner' => 'goe-controller', 'source' => 'wallbox',
                'reason' => CHUB_Text::t('The go-e calculates the PV surplus itself (Eco). The EMS and own surplus charging should then not additionally write the current limit.')];
        }
        if ($this->IsEmsActive()) {
            return ['owner' => 'ems', 'source' => 'ems', 'reason' => CHUB_Text::t('The EMS is active and has priority over the own control.')];
        }
        if ($this->ReadPropertyBoolean('EnableSurplusCharging')) {
            $text = $this->FindVarByIdent('surplus_status') ? (string)$this->GetVarValue('surplus_status') : '';
            if ($this->ReadAttributeBoolean('SurplusRegulating')) {
                return ['owner' => 'surplus', 'source' => 'ueberschuss', 'reason' => $text];
            }
            return ['owner' => 'none', 'source' => 'ueberschuss',
                'reason' => $text !== ''
                    ? CHUB_Text::t('Surplus charging is switched on, not intervening at the moment: %s', $text)
                    : CHUB_Text::t('Surplus charging is switched on, not intervening at the moment.')];
        }
        return ['owner' => 'none', 'source' => 'manuell', 'reason' => CHUB_Text::t('Nobody controls — manual operation.')];
    }

    // Hält Besitzerwechsel-Zeitpunkt (Attribut) und die Anzeigevariable `control_status` aktuell. Wird
    // am Ende jedes Lesezyklus aufgerufen.
    private function UpdateControlState(): void
    {
        // „Lädt“: Ladeleistung über 100 W (unterscheidet „freigegeben“ von „es fließt wirklich Strom“, Vertrag 1.10).
        $pw = $this->GetVarValue('power');
        if ($pw !== null && $this->FindVarByIdent('charging_active')) {
            $this->SetVarBool('charging_active', (float)$pw > 100.0);
        }
        $wUntil = $this->ReadAttributeInteger('PlanWindowsUntil');
        if ($wUntil > 0 && time() > $wUntil) {
            $this->WriteAttributeInteger('PlanWindowsUntil', 0);
            $this->WriteAttributeString('PlanWindows', '[]');
        }
        $until = $this->ReadAttributeInteger('PlanValidUntil');
        if ($until > 0 && time() > $until) {
            $this->WriteAttributeInteger('PlanValidUntil', 0);
            $this->SetVarStr('control_plan', '');
        }
        $st = $this->ControlState();
        if ($this->ReadAttributeString('ControlOwnerKey') !== $st['owner']) {
            $this->WriteAttributeString('ControlOwnerKey', $st['owner']);
            $this->WriteAttributeInteger('ControlSince', time());
        }
        $labels = ['none' => CHUB_Text::t('Nobody'), 'ems' => CHUB_Text::t('EMS'), 'surplus' => CHUB_Text::t('Surplus charging (ChargerHub)'),
            'goe-controller' => CHUB_Text::t('go-e Controller'), 'tibber' => CHUB_Text::t('Tibber'), 'p14a' => CHUB_Text::t('§14a'),
            'marketer' => CHUB_Text::t('Direct marketer'), 'other' => CHUB_Text::t('Other controller')];
        $since = $this->ReadAttributeInteger('ControlSince');
        $owner = $labels[$st['owner']] ?? $st['owner'];
        $text = $since > 0
            ? CHUB_Text::t('🎛️ %s — %s (since %s)', $owner, $st['reason'], date('d.m. H:i', $since))
            : CHUB_Text::t('🎛️ %s — %s', $owner, $st['reason']);
        if ($this->FindVarByIdent('control_status') && $this->GetVarValue('control_status') !== $text) {
            $this->SetVarStr('control_status', $text);
        }
    }

    private function SurplusChargeControl(): void
    {
        if (!$this->ReadPropertyBoolean('EnableSurplusCharging')) {
            return;
        }
        if ($this->ReadAttributeBoolean('Calibrating')) {
            return; // die Messung der Ladegeschwindigkeit hat die Wallbox
        }
        if ($this->GetManagedBy() !== 'none') {
            $this->SetSurplusStatus(CHUB_Text::t('⏸️ Inactive — “Who controls?” is not set to “Nobody”.'));
            return;
        }
        if ($this->IsEmsActive()) {
            $this->SetSurplusStatus(CHUB_Text::t('⏸️ Inactive — the EMS is active and has priority.'));
            return;
        }
        $contendingInstances = 1; // sich selbst mitzählen
        foreach (@IPS_GetInstanceListByModuleID('{9256C34E-5CFD-4F37-8BFE-E65390EBB37C}') ?: [] as $iid) {
            if ($iid === $this->InstanceID) {
                continue;
            }
            if (@IPS_GetProperty($iid, 'Active') !== true) {
                continue;
            }
            // Eine andere aktive Wallbox blockiert nur, wenn dort auch wirklich ein Fahrzeug hängt —
            // sonst gibt es keine Konkurrenz um den Überschuss.
            $vid = $this->FindIdentRecursive($iid, 'vehicle_plugged');
            if ($vid === false || @GetValueBoolean($vid) === true) {
                $contendingInstances++;
            }
        }
        if ($contendingInstances !== 1) {
            $this->SetSurplusStatus(CHUB_Text::t('⏸️ Inactive — %d ChargerHub instances with a plugged-in vehicle found, there must be exactly one (otherwise please use the EMS for coordination).', $contendingInstances));
            return;
        }
        if ($this->GetVarValue('vehicle_plugged') === false) {
            $this->SetSurplusStatus(CHUB_Text::t('⏸️ Inactive — no vehicle plugged in.'));
            return;
        }
        $gridSurplusW = $this->FindGridSurplusW();
        if ($gridSurplusW === null) {
            // Eigene Netzvariable eingetragen, aber veraltet/ungültig: FAIL-SAFE. Ohne aktuellen Netzwert
            // weiß die Regelung nicht, ob die Ladung aus Überschuss oder aus dem Netz gespeist wird: eine
            // laufende Ladung wird gestoppt (sonst würde sie mit dem zuletzt berechneten Strom weiterlaufen,
            // wie bei einem eingefrorenen Messwert). Sie startet wieder, sobald aktuelle Werte kommen.
            $gv = $this->GridVariableSurplus();
            if ($gv['configured']) {
                $stopped = false;
                if ((bool)$this->GetVarValue('ctl_enable')) {
                    $this->RequestAction('ctl_enable', false);
                    $stopped = true;
                }
                $this->SetSurplusStatus($stopped
                    ? CHUB_Text::t('⚠️ Grid power (variable #%d) outdated or invalid — charging stopped, until current values arrive again.', $gv['vid'])
                    : CHUB_Text::t('⚠️ Grid power (variable #%d) outdated or invalid, until current values arrive again.', $gv['vid']));
                return;
            }
            $this->SetSurplusStatus(CHUB_Text::t('⚠️ No suitable MeterHub meter found at the grid connection point (function=grid, latency=realtime) — please select one manually below if one exists.'));
            return;
        }
        // Der Wechselrichter bedient erst die Wallbox (ganz normaler AC-Verbraucher aus
        // seiner Sicht) und lädt DANACH den Speicher mit dem Rest — was die Batterie
        // gerade zieht, würde bei mehr Wallbox-Strom einfach automatisch weniger, nicht
        // zusätzlicher Netzbezug. Das taucht am NAP-Zähler nie auf, muss also dazu.
        $batteryChargeW = $this->GetBatteryChargeW();
        // Was WIR selbst gerade laden, steckt schon im Netzzähler drin (zieht den
        // gemessenen Überschuss künstlich runter) — muss zurückaddiert werden, sonst
        // sieht die Regelung bei jeder Erhöhung sofort "weniger Überschuss" und
        // schwingt sich selbst hoch und runter (live beobachtet, Dietmar 27.08.2026:
        // „vermutlich auch deshalb weil Du bei der Überschussberechnung Dich selbst
        // vergisst"). `power` ist der treiberübergreifende Ist-Ladeleistungs-Ident.
        $ownPowerW = (float)$this->GetVarValue('power');
        $surplusW = $gridSurplusW + $batteryChargeW + $ownPowerW;

        // Erst der Speicher, dann die Wallbox: der eingestellte Anteil bleibt dem
        // Speicher vorbehalten und fließt nicht in die Ampere-Berechnung ein.
        $storageShare = max(0, min(100, $this->ReadPropertyInteger('StorageSharePercent')));
        $storageW = $surplusW * ($storageShare / 100.0);
        $surplusW -= $storageW;
        $sourceParts = [CHUB_Text::t('Grid %d W', round($gridSurplusW))];
        if ($batteryChargeW > 0) {
            $sourceParts[] = CHUB_Text::t('Storage %d W', round($batteryChargeW));
        }
        if ($ownPowerW > 0) {
            $sourceParts[] = CHUB_Text::t('own charging %d W', round($ownPowerW));
        }
        $sourceNote = (count($sourceParts) > 1) ? ' (' . implode(' + ', $sourceParts) . ')' : '';

        $enabled = (bool)$this->GetVarValue('ctl_enable');
        // Phasenumschaltung ist kein go-e-Spezifikum — jede Wallbox mit dieser Fähigkeit
        // bekommt hier dieselbe Logik, solange sie den Ident bereitstellt.
        $canSwitchPhases = (bool)$this->FindVarByIdent('ctl_phase_mode');
        $currentPhases = $canSwitchPhases && $this->GetVarValue('ctl_phase_mode') === 1 ? 1 : 3;
        $amp3 = (int)floor($surplusW / (3 * 230.0));

        if (!$canSwitchPhases) {
            $phases = 3;
        } elseif (!$enabled) {
            // Ladebeginn: erst 3-phasig versuchen, bei zu wenig Überschuss auf 1-phasig
            // umschalten — senkt die Start-Schwelle von 3×230×6=4140 W auf 230×6=1380 W.
            $phases = ($amp3 >= self::MIN_CURRENT) ? 3 : 1;
        } else {
            // Während der laufenden Ladung selbstständig hoch-/runterschalten (Dietmar,
            // 27.08.2026: tagsüber 3-phasig, Richtung Abend automatisch zurück auf
            // 1-phasig, um die letzten Sonnenstrahlen noch zu nutzen — gilt für jede
            // phasenumschaltfähige Wallbox, nicht nur go-e). Hysterese (+2 A Marge fürs
            // Hochschalten) UND ein Beobachtungszähler (self::PHASE_SWITCH_STABLE_POLLS
            // aufeinanderfolgende Polls mit derselben Tendenz) verhindern ein Pendeln
            // direkt an der Schaltschwelle — jeder Wechsel bedeutet einen kurzen
            // Relais-Schaltvorgang, daher nicht schon bei der ersten Schwankung reagieren
            // (Dietmar, live beobachtet: „Wäre es nicht ratsam alles erstmal zu
            // beobachten, bevor man sofort schaltet?").
            if ($currentPhases === 1 && $amp3 >= self::MIN_CURRENT + 2) {
                $wantPhases = 3;
            } elseif ($currentPhases === 3 && $amp3 < self::MIN_CURRENT) {
                $wantPhases = 1;
            } else {
                $wantPhases = $currentPhases;
            }
            if ($wantPhases === $currentPhases) {
                $this->WriteAttributeInteger('PhaseSwitchStableCount', 0);
                $phases = $currentPhases;
            } else {
                $stableCount = $this->ReadAttributeInteger('PhaseSwitchStableTarget') === $wantPhases
                    ? $this->ReadAttributeInteger('PhaseSwitchStableCount') + 1
                    : 1;
                $this->WriteAttributeInteger('PhaseSwitchStableTarget', $wantPhases);
                $this->WriteAttributeInteger('PhaseSwitchStableCount', $stableCount);
                if ($stableCount >= $this->GetPhaseSwitchStablePolls()) {
                    $phases = $wantPhases;
                    $this->WriteAttributeInteger('PhaseSwitchStableCount', 0);
                } else {
                    $phases = $currentPhases; // noch am Beobachten, noch nicht schalten
                }
            }
        }
        if ($canSwitchPhases && $phases !== $currentPhases) {
            $this->RequestAction('ctl_phase_mode', $phases === 1 ? 1 : 2);
        }
        $amp = (int)floor($surplusW / ($phases * 230.0));
        $amp = max(0, min($this->GetMaxCurrentA(), $amp));

        if ($amp < self::MIN_CURRENT) {
            if ($enabled) {
                $this->RequestAction('ctl_enable', false);
            }
            $this->SetSurplusStatus(CHUB_Text::t('🔌 Active (%s) — surplus %d W%s (after %d %% storage share) is not enough for the minimum (%d-phase), charging enable off.', $this->SurplusMeterLabel(), round($surplusW), $sourceNote, $storageShare, $phases), true);
            return;
        }
        if (!$enabled) {
            $this->RequestAction('ctl_enable', true);
        }
        $current = (int)$this->GetVarValue('ctl_curr_limit');
        // Mindestabstand 1 A, um nicht bei jedem Poll wegen Messrauschen neu
        // zu schreiben (unnötiger Modbus-Traffic, Relais-Verschleiß bei
        // ständigem Nachregeln).
        if (abs($current - $amp) >= 1) {
            $this->RequestAction('ctl_curr_limit', $amp);
        }
        $storageNote = $storageShare > 0 ? CHUB_Text::t(' (after %d %% storage share, of which %d W for storage)', $storageShare, round($storageW)) : '';
        $this->SetSurplusStatus(CHUB_Text::t('☀️ Active (%s) — surplus %d W%s%s → %d A (%d-phase).', $this->SurplusMeterLabel(), round($surplusW), $sourceNote, $storageNote, $amp, $phases), true);
    }

    // Plantext von außen: Ein Planer (z. B. das EMS) meldet, was mit dieser Wallbox als Nächstes geschehen soll
    // („Heute 02:15 bis 04:30 laden, Ziel 12 kWh bis 07:00“). Der ChargerHub zeigt ihn nur an und regelt
    // danach NICHT — es ist reine Auskunft, genau wie SetVehicleName(). $validUntil (Unix-Zeit, 0 = ohne
    // Ablauf): danach wird der Text gelöscht, damit nach Ausfall des Planers kein veralteter Plan stehen
    // bleibt. Leerer Text löscht sofort.
    public function SetPlanInfo(string $text, int $validUntil = 0)
    {
        $this->WriteAttributeInteger('PlanValidUntil', trim($text) === '' ? 0 : max(0, $validUntil));
        $this->SetVarStr('control_plan', trim($text));
    }

    // Geplante Ladefenster von außen (z. B. vom EMS), als Liste von ['from' => Unixzeit, 'to' => Unixzeit] (optional
    // 'powerW') oder als JSON-String. Nur Auskunft (Vertrag 1.15, Feld planWindows): ChargerHub regelt danach nicht, ein
    // Dashboard kann die Fenster als Balken im Tagesplan zeigen. Nach $validUntil (Unixzeit, 0 = ohne Ablauf) entfallen sie.
    public function SetPlanWindows($windows, int $validUntil = 0): string
    {
        $list = CHUB_Calib::normalizeWindows($windows, time());
        $this->WriteAttributeString('PlanWindows', json_encode($list));
        $this->WriteAttributeInteger('PlanWindowsUntil', $list === [] ? 0 : max(0, $validUntil));
        return CHUB_Text::t('%d charging windows stored.', count($list));
    }

    // ---- Messung der Ladegeschwindigkeit (Vertrag 1.15) ---------------------------------------------------------------
    // Fährt die Stromstufen von 6 A bis zum erlaubten Maximum ab, liest je Stufe die Leistung des angesteckten Fahrzeugs und
    // merkt sich die höchste Leistung. So weiß ein Planer (EMS), wie viele Viertelstunden ein Ladevorgang braucht. Läuft
    // asynchron über den CalibTimer; währenddessen ignoriert ChargerHub Steuerbefehle von außen (Vertragsfeld 'calibrating').
    private const CALIB_SETTLE_S = 25;
    private const CALIB_DWELL_S  = 50;
    private const CALIB_MAX_S    = 720;
    private const CALIB_MIN_W    = 300;

    public function MeasureChargeCurve(): string
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return CHUB_Text::t('Not started: the instance is inactive.');
        }
        if ($this->ReadPropertyBoolean('DemoMode')) {
            return CHUB_Text::t('Not started: demo mode.');
        }
        if ($this->ReadAttributeBoolean('Calibrating')) {
            return CHUB_Text::t('A measurement is already running.');
        }
        if ($this->ReadPropertyString('Manufacturer') === 'openwb' && !$this->OpenWBWritesAllowed()) {
            return CHUB_Text::t('Not started: this wallbox is read-only.');
        }
        if (!in_array($this->GetManagedBy(), ['none', 'ems'], true)) {
            return CHUB_Text::t('Not started: another controller has authority over this charge point.');
        }
        if (!$this->FindVarByIdent('ctl_enable') || !$this->FindVarByIdent('ctl_curr_limit')) {
            return CHUB_Text::t('Not started: this wallbox has no controllable charging enable and current limit.');
        }
        $plugVid = $this->FindVarByIdent('vehicle_plugged');
        if ($plugVid && $this->GetVarValue('vehicle_plugged') !== true) {
            return CHUB_Text::t('Not started: no vehicle connected.');
        }
        $steps = CHUB_Calib::steps(self::MIN_CURRENT, $this->GetMaxCurrentA());
        if ($steps === []) {
            return CHUB_Text::t('Not started: no valid current range.');
        }
        $now = time();
        $state = [
            'startedAt'  => $now,
            'stepAt'     => $now,
            'i'          => 0,
            'steps'      => $steps,
            'samples'    => [],
            'results'    => [],
            'prevEnable' => (bool)$this->GetVarValue('ctl_enable'),
            'prevLimit'  => $this->GetVarValue('ctl_curr_limit'),
        ];
        $this->WriteAttributeBoolean('Calibrating', true);
        $this->WriteAttributeString('CalibState', json_encode($state));
        // Start immer erst die Freigabe, dann das Limit.
        if (!$this->ApplyControlWrite('ctl_enable', true) || !$this->ApplyControlWrite('ctl_curr_limit', $steps[0])) {
            $this->CalibFinish(false, CHUB_Text::t('Aborted: the wallbox did not accept the start command.'));
            return (string)$this->GetVarValue('calib_status');
        }
        $this->SetVarStr('calib_status', CHUB_Text::t('Measuring: step 1 of %d (%d A) ...', count($steps), $steps[0]));
        $this->SetTimerInterval('CalibTimer', 5000);
        $this->LogMessage(CHUB_Text::t('Charging speed measurement started (%d steps, %d to %d A).', count($steps), $steps[0], end($steps)), KL_MESSAGE);
        return CHUB_Text::t('Measurement started (%d steps, about %d minutes).', count($steps), (int)ceil(count($steps) * self::CALIB_DWELL_S / 60));
    }

    public function CancelChargeCurve(): string
    {
        if (!$this->ReadAttributeBoolean('Calibrating')) {
            return CHUB_Text::t('No measurement is running.');
        }
        $this->CalibFinish(false, CHUB_Text::t('Aborted by user.'));
        return (string)$this->GetVarValue('calib_status');
    }

    public function CalibTick(): void
    {
        if (!$this->ReadAttributeBoolean('Calibrating')) {
            $this->SetTimerInterval('CalibTimer', 0);
            return;
        }
        $st = json_decode($this->ReadAttributeString('CalibState'), true);
        if (!is_array($st)) {
            $this->CalibFinish(false, CHUB_Text::t('Aborted: measurement state lost.'));
            return;
        }
        $now = time();
        if (!$this->ReadPropertyBoolean('Active')) {
            $this->CalibFinish(false, CHUB_Text::t('Aborted: the instance is inactive.'));
            return;
        }
        if ($now - (int)$st['startedAt'] > self::CALIB_MAX_S) {
            $this->CalibFinish(false, CHUB_Text::t('Aborted: the measurement took too long.'));
            return;
        }
        $this->ReadDeviceOnce();
        if ($this->FindVarByIdent('vehicle_plugged') && $this->GetVarValue('vehicle_plugged') === false) {
            $this->CalibFinish(false, CHUB_Text::t('Aborted: vehicle disconnected.'));
            return;
        }
        $steps = (array)$st['steps'];
        $i = (int)$st['i'];
        $elapsed = $now - (int)$st['stepAt'];
        if ($elapsed >= self::CALIB_SETTLE_S) {
            $st['samples'][] = (float)$this->GetVarValue('power');
            $st['samples'] = array_slice($st['samples'], -12);
        }
        if ($elapsed >= self::CALIB_DWELL_S) {
            $amps = (int)$steps[$i];
            $stable = CHUB_Calib::median((array)$st['samples']);
            $st['results'][] = ['a' => $amps, 'w' => (int)round($stable)];
            if ($i === 0 && $stable < self::CALIB_MIN_W) {
                $this->WriteAttributeString('CalibState', json_encode($st));
                $this->CalibFinish(false, CHUB_Text::t('Aborted: the vehicle draws no power (battery full, charging paused or onboard charger off).'));
                return;
            }
            $n = count($st['results']);
            $limited = $n >= 2 && CHUB_Calib::plateau((float)$st['results'][$n - 2]['w'], $stable, (int)$st['results'][$n - 2]['a'], $amps);
            if ($limited || $i >= count($steps) - 1) {
                $this->WriteAttributeString('CalibState', json_encode($st));
                $this->CalibFinish(true, '');
                return;
            }
            $i++;
            $this->WriteAttributeString('CalibState', json_encode($st));
            if (!$this->ApplyControlWrite('ctl_curr_limit', (int)$steps[$i])) {
                $this->CalibFinish(false, CHUB_Text::t('Aborted: the wallbox did not accept the current limit.'));
                return;
            }
            $st['i'] = $i;
            $st['stepAt'] = $now;
            $st['samples'] = [];
        }
        $this->WriteAttributeString('CalibState', json_encode($st));
        $this->SetVarStr('calib_status', CHUB_Text::t('Measuring: step %d of %d (%d A) ...', (int)$st['i'] + 1, count($steps), (int)$steps[(int)$st['i']]));
    }

    // Beendet die Messung (auch bei Abbruch), stellt Limit und Freigabe wie vor der Messung wieder her, wertet aus.
    private function CalibFinish(bool $ok, string $reason): void
    {
        $st = json_decode($this->ReadAttributeString('CalibState'), true);
        $this->SetTimerInterval('CalibTimer', 0);
        $this->WriteAttributeBoolean('Calibrating', false);
        $this->WriteAttributeString('CalibState', '');
        if (is_array($st) && array_key_exists('prevLimit', $st)) {
            // erst das alte Limit, dann die alte Freigabe (war sie aus, bleibt die Wallbox am Ende pausiert)
            $this->ApplyControlWrite('ctl_curr_limit', $st['prevLimit']);
            $this->ApplyControlWrite('ctl_enable', (bool)$st['prevEnable']);
        }
        if (!$ok || !is_array($st) || empty($st['results'])) {
            $this->SetVarStr('calib_status', $reason !== '' ? $reason : CHUB_Text::t('Aborted.'));
            $this->LogMessage(CHUB_Text::t('Charging speed measurement: %s', $reason !== '' ? $reason : CHUB_Text::t('Aborted.')), KL_WARNING);
            return;
        }
        $best = null;
        foreach ($st['results'] as $r) {
            if ($best === null || $r['w'] > $best['w']) {
                $best = $r;
            }
        }
        // kleinste Stufe, die schon fast die Höchstleistung bringt (97 %): daraus die Phasenzahl schätzen
        $ref = $best;
        foreach ($st['results'] as $r) {
            if ($r['w'] >= 0.97 * $best['w']) {
                $ref = $r;
                break;
            }
        }
        $maxW = (int)(round($best['w'] / 10) * 10);
        $phases = CHUB_Calib::estimatePhases((float)$ref['w'], (int)$ref['a']);
        $this->WriteAttributeInteger('MeasuredMaxPowerW', $maxW);
        $this->WriteAttributeInteger('MeasuredPhases', $phases);
        $this->WriteAttributeInteger('MeasuredAt', time());
        $this->SetVarFloat('measured_max_power', (float)$maxW);
        $this->SetVarInt('measured_phases', $phases);
        $this->SetVarInt('measured_at', time());
        $text = CHUB_Text::t('Measured: %d W (at %d A, about %d phase(s)).', $maxW, (int)$ref['a'], $phases);
        $this->SetVarStr('calib_status', $text);
        $this->LogMessage(CHUB_Text::t('Charging speed measurement: %s', $text), KL_MESSAGE);
    }

    private function ClearMeasurement(): void
    {
        $this->WriteAttributeInteger('MeasuredMaxPowerW', 0);
        $this->WriteAttributeInteger('MeasuredPhases', 0);
        $this->WriteAttributeInteger('MeasuredAt', 0);
        $this->SetVarFloat('measured_max_power', 0.0);
        $this->SetVarInt('measured_phases', 0);
        $this->SetVarInt('measured_at', 0);
        $this->SetVarStr('calib_status', '');
    }

    // Generischer, herstellerunabhängiger Ankerpunkt für Fahrzeug-Module
    // (Tessie oder ein beliebiges anderes, bei jedem Nutzer mit beliebigen
    // Fahrzeugen/Wallboxen) — ChargerHub kennt weder Fahrzeugnamen noch
    // -Marken und rät auch nicht per GPS/Zeitfenster, WELCHES Fahrzeug hier
    // hängt (das wäre eine Zuständigkeit, die woanders hingehört, siehe
    // CLAUDE.md „Kein Modul darf ein anderes voraussetzen"). Ein aufrufendes
    // Modul, das Fahrzeug UND Wallbox gleichzeitig sieht (z. B. per
    // Ladestrom-Abgleich zwischen CHUB_GetFunctions()/powerID und der
    // eigenen Fahrzeug-Telemetrie), trägt hier nur das Ergebnis ein.
    public function SetVehicleName(string $name)
    {
        $this->SetVarStr('vehicle_name', $name);
    }

    // Eigener, roher MQTT-Poll — kein Symcon-Splitter/Parent-Instanz nötig,
    // exakt dasselbe Prinzip wie GetModbusClient()/CHUB_ModbusTcpClient.
    private function PollMqttCards(): void
    {
        $host = trim($this->ReadPropertyString('MqttHost'));
        $serial = trim((string)$this->GetVarValue('dev_serial'));
        if ($host === '' || $serial === '') {
            return;
        }
        $client = new CHUB_MqttMiniClient($host, $this->ReadPropertyInteger('MqttPort'));
        $clientId = 'chub_' . $this->InstanceID;
        // go-e erlaubt ein eigenes Topic-Präfix statt "go-eCharger/
        // <Seriennummer>" (API-Key "mtp") — leer = Standard-Präfix.
        $prefix = trim($this->ReadPropertyString('MqttTopicPrefix'));
        $topicBase = ($prefix !== '') ? $prefix : ('go-eCharger/' . $serial);
        // MQTT-Wildcards gelten nur je ganzer Ebene ("+" allein, nicht "c+") —
        // daher hier breiter abonniert und im Loop unten per Regex auf
        // c0..c9 + n/e gefiltert.
        $messages = $client->fetch(
            [$topicBase . '/+'],
            $clientId,
            $this->ReadPropertyString('MqttUsername'),
            $this->ReadPropertyString('MqttPassword')
        );
        if ($messages === [] && $client->getLastError() !== '') {
            $this->LogMessage(CHUB_Text::t('MQTT: %s', $client->getLastError()), KL_WARNING);
            return;
        }
        foreach ($messages as $msg) {
            // Topic: go-eCharger/<Seriennummer>/c<N><n|e> — die Seriennummer
            // steht bereits im Subscribe-Filter fest, hier nur noch Index+Feld.
            if (!preg_match('#/c([0-9])([ne])$#', $msg['topic'], $m)) {
                continue;
            }
            $idx = (int)$m[1];
            $payload = json_decode($msg['payload']);
            if ($m[2] === 'n') {
                $this->SetVarStr("card{$idx}_name", is_string($payload) ? $payload : $msg['payload']);
            } else {
                // c0e…c9e: Energie in Wh (uint64) laut offizieller go-e-API-Doku.
                $wh = is_numeric($payload) ? (float)$payload : 0.0;
                $this->SetVarFloat("card{$idx}_energy", $wh / 1000.0);
            }
        }
    }

    public function RequestAction($Ident, $Value)
    {
        // Formular-Ereignis (kein Gerätebefehl): Felder je Verbindungsweg live umschalten.
        // Symcon wertet 'visible'-Ausdrücke mit $Variable nicht zuverlässig aus (Fund Mstaudi).
        if ($Ident === 'DuplicateOfKeyChanged') {
            // Auswahlfeld: Zeile folgt der Auswahl (SUITE.md 21.09.2026) — zeigt die noch nicht
            // übernommene Auswahl, nicht die gespeicherte Property.
            $this->UpdateFormField('LinkDuplicateStatus', 'caption', $this->DuplicateLine((string)$Value));
            return;
        }
        // Bedienung direkt im Formular (Panel „Bedienung“): wirkt sofort am Gerät, gleicher Weg wie die
        // Steuervariablen im WebFront — keine Eigenschaft, kein „Übernehmen“ nötig.
        $formControls = ['FormCtlEnable' => 'ctl_enable', 'FormCtlCurrent' => 'ctl_curr_limit', 'FormCtlPhase' => 'ctl_phase_mode'];
        if (isset($formControls[$Ident])) {
            $target = $formControls[$Ident];
            $Value = ($target === 'ctl_enable') ? (bool)$Value : (int)$Value;
            if (!$this->ReadPropertyBoolean('Active') || $this->ReadPropertyBoolean('DemoMode')) {
                $this->UpdateFormField('ControlPanelFeedback', 'caption', CHUB_Text::t('⚠️ Not executed: the instance is inactive or in demo mode.'));
                return;
            }
            $this->RequestAction($target, $Value);
            // writeControl setzt die Variable nur bei erfolgreichem Schreiben (siehe unten): Abgleich = Rückmeldung.
            $now = $this->GetVarValue($target);
            $okWrite = ($target === 'ctl_enable') ? ((bool)$now === $Value) : ((int)$now === $Value);
            $names = ['ctl_enable' => CHUB_Text::t('Charging enable'), 'ctl_curr_limit' => CHUB_Text::t('Current limit'), 'ctl_phase_mode' => CHUB_Text::t('Phase switching')];
            $shown = ($target === 'ctl_enable') ? ($Value ? CHUB_Text::t('On') : CHUB_Text::t('Off')) : (string)$Value . ($target === 'ctl_curr_limit' ? ' A' : '');
            $this->UpdateFormField('ControlPanelFeedback', 'caption', $okWrite
                ? CHUB_Text::t('✅ %s: %s set.', $names[$target], $shown)
                : CHUB_Text::t('⚠️ %s could not be set (device does not respond or rejects the value), details in the message log.', $names[$target]));
            $this->UpdateFormField('ControlPanelHint', 'caption', $this->ControlPanelHint());
            return;
        }
        if ($Ident === 'ManufacturerChanged') {
            $this->UpdateFormField('ChargePointNo', 'visible', (string)$Value === 'charx');
            $openWB = (string)$Value === 'openwb';
            foreach (['OpenWBChargePointID', 'OpenWBHttpPort', 'OpenWBHTTPS', 'OpenWBTimeoutSec', 'OpenWBTimeoutSecHint', 'OpenWBBearerToken', 'OpenWBTokenButton', 'OpenWBInfoLabel'] as $f) {
                $this->UpdateFormField($f, 'visible', $openWB);
            }
            $direct = $this->ReadPropertyString('ConnectionType') !== 'gateway';
            $this->UpdateFormField('Host', 'visible', $openWB || $direct);
            $this->UpdateFormField('ConnectionType', 'visible', !$openWB);
            foreach (['Port', 'UnitId', 'DirectHintLabel', 'PersistentConnection'] as $f) {
                $this->UpdateFormField($f, 'visible', !$openWB && $direct);
            }
            foreach (['GatewayPick', 'CreateBridgeButton', 'BridgeInstanceID', 'GatewayHintLabel', 'GatewayWarnLabel', 'LinkBridgeStatus'] as $f) {
                $this->UpdateFormField($f, 'visible', !$openWB && !$direct);
            }
            $this->UpdateFormField('GoeHttpPanel', 'visible', (string)$Value === 'goe');
            $this->UpdateFormField('DaheimEnableVia', 'visible', (string)$Value === 'daheimlader');
            return;
        }
        if ($Ident === 'ConnectionTypeChanged') {
            $direct = ((string)$Value !== 'gateway');
            foreach (['Host', 'Port', 'UnitId', 'DirectHintLabel'] as $f) {
                $this->UpdateFormField($f, 'visible', $direct);
            }
            foreach (['GatewayPick', 'CreateBridgeButton', 'BridgeInstanceID', 'GatewayHintLabel', 'GatewayWarnLabel'] as $f) {
                $this->UpdateFormField($f, 'visible', !$direct);
            }
            return;
        }
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        // Zweite Verteidigungslinie zum Vorführmodus (siehe SetControlActions/
        // DemoMode-Property): die deaktivierte Aktionsbindung verhindert
        // Schalter/Schieberegler in der Konsole/WebFront, aber ein direkter
        // RequestAction()-Aufruf (Skript, fremdes Modul, API) würde das
        // umgehen — hier zusätzlich serverseitig zurückweisen.
        if ($this->ReadPropertyBoolean('DemoMode')) {
            $this->LogMessage(CHUB_Text::t("Demo mode: control command '%s' rejected.", $Ident), KL_WARNING);
            return;
        }
        if ($this->ReadPropertyString('Manufacturer') === 'openwb' && !$this->OpenWBWritesAllowed()) {
            $this->LogMessage(CHUB_Text::t('openWB Primary: command rejected; read-only or EMS authority not granted.'), KL_WARNING);
            return;
        }
        // `duplicateOf` betrifft NUR die Zählung, NICHT das Schreibrecht
        // (EMS-Korrektur, 13.09.2026, nach OCPPHub-Einwand) — wer ans Gerät
        // schreiben darf, entscheidet ausschließlich `managedBy`. Ein
        // ursprünglich hier verdrahteter Reject wurde deshalb zurückgebaut:
        // Dietmars WB1 zählt künftig über OCPPHub (dort als Dublette
        // markiert), wird aber weiterhin von UNS geregelt (managedBy hier
        // „none") — eine Schreibsperre an `duplicateOf` hätte WB1 ihren
        // einzigen Regler genommen.
        // Während der Messung der Ladegeschwindigkeit gehört die Wallbox der Messung: Steuerbefehle von außen
        // (EMS, Skript, Konsole) würden die Teststufen überschreiben und werden deshalb nicht ausgeführt.
        if ($this->ReadAttributeBoolean('Calibrating') && in_array($Ident, ['ctl_enable', 'ctl_curr_limit', 'ctl_phase_mode'], true)) {
            $this->LogMessage(CHUB_Text::t("Charging speed measurement running: control command '%s' ignored.", $Ident), KL_WARNING);
            return;
        }
        $this->ApplyControlWrite($Ident, $Value);
    }

    // Schreibt einen Steuerwert ans Gerät (Gerätesperre, Wiederholversuch, Schreibstatus). Gemeinsamer Weg für
    // RequestAction und die Messung der Ladegeschwindigkeit. Rückgabe: true, wenn das Gerät den Befehl angenommen hat.
    private function ApplyControlWrite(string $Ident, $Value): bool
    {
        // Schreiben unter der Gerätesperre (wartet länger als der Lesezyklus), eine Verbindung je Versuch und ein
        // Wiederholversuch nach 1,5 s bei Verbindungs-/Zeitüberschreitungsfehler (SUITE.md Stolperstein 31). Die
        // Steuerwerte sind idempotent; eine Modbus-Exception (Gerät lehnt ab) wird nicht wiederholt.
        if ($this->ReadAttributeBoolean('WrongDevice')) {
            $reason = CHUB_Text::t('another wallbox answers at this address');
            $this->LogMessage(CHUB_Text::t('Write error %s: %s', $Ident, $reason), KL_ERROR);
            $this->RecordWriteResult($Ident, false, $reason);
            return false;
        }
        if (!$this->IoLockEnter(20000)) {
            $this->LogMessage(CHUB_Text::t('Write error %s: %s', $Ident, CHUB_Text::t('device busy, another access did not finish in time')), KL_ERROR);
            $this->RecordWriteResult($Ident, false, CHUB_Text::t('device busy, another access did not finish in time'));
            return false;
        }
        $trace = [];
        $error = '';
        $sent  = false;
        try {
            $batch = $this->UseBatchConnection();
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $mb = $this->GetModbusClient();
                if ($batch) {
                    $mb->beginBatch();
                }
                try {
                    $this->GetDriver()->writeControl($mb, $this, $Ident, $Value);
                } finally {
                    if ($batch) {
                        $mb->endBatch();
                    }
                }
                $trace = array_merge($trace, $mb->writeTrace);
                $error = (string)$mb->lastWriteError;
                $sent  = !empty($mb->writeTrace);
                if ($error === '' || !$mb->writeRetryable || $attempt === 1) {
                    break;
                }
                $this->LogMessage(CHUB_Text::t('Write error %s: %s - retrying once', $Ident, $error), KL_WARNING);
                usleep(1500000);
            }
        } finally {
            $this->IoLockLeave();
        }
        // writeControl setzt den Variablenwert nur bei erfolgreichem Schreiben (siehe Treiber) — schlägt der
        // Modbus-Zugriff fehl, bleibt der Wert in der Konsole unverändert und blieb bisher ohne jede Fehlermeldung.
        // Jetzt sichtbar im Meldungen-Log (mit Grund) und als Schreibstatus-Variablen.
        if ($error !== '') {
            $this->LogMessage(CHUB_Text::t('Write error %s: %s', $Ident, $error), KL_ERROR);
            $this->RecordWriteResult($Ident, false, $error);
        } elseif ($sent) {
            $this->RecordWriteResult($Ident, true);
        }
        if ($this->ReadPropertyBoolean('WriteLog') && !empty($trace)) {
            foreach ($trace as $line) {
                $this->LogMessage(CHUB_Text::t('Write log %s: %s', $Ident, $line), KL_MESSAGE);
            }
        }
        return $error === '' && $sent;
    }

    // Vertrag für Partnermodule (EMS, Kacheln) — Muster wie MHUB_GetFunctions.
    // Immer hinter function_exists('CHUB_GetFunctions') beim Aufrufer, siehe
    // CLAUDE.md. Der Schreib-Teil (chargeEnableID/currentLimitID) ist ein
    // erster Vorschlag und noch mit der EMS-Sitzung abzustimmen, bevor er als
    // stabiler Vertrag gilt — die Steuer-IDs sind fürs EMS bestimmt, nicht für
    // Anzeigemodule.
    // Aktueller Netz-Überschuss in Watt (positiv = Einspeisung/Überschuss,
    // 0 = kein Überschuss), oder null, wenn kein geeigneter Zähler gefunden
    // wurde. Verbund-Vertrag mit MeterHub abgestimmt (26.08.2026):
    // - NIE über den Instanznamen gehen (frei wählbar, siehe eigene
    //   Namens-Fallen-Erfahrung bei MigrationsHub) — nur über
    //   MHUB_GetFunctions()['assignments'][*]['function'] === 'grid'.
    // - 'latency' ('realtime'/'delayed') und 'authority' ('billing'/
    //   'auxiliary') sind ORTHOGONAL — 'billing' heißt nur eichrechtlich
    //   verbindlich, NICHT aktuell. Für eine Regelschleife zählt
    //   ausschließlich 'realtime'; unter mehreren realtime-Treffern
    //   zusätzlich 'billing' als Tiebreaker.
    // - Vorzeichen bei MeterHub: + = Bezug, − = Einspeisung — daher
    //   max(0, -powerValue), nicht der Rohwert.
    // Alle Zähler-Instanzen, die ChargerHub als Netzzähler-Quelle befragen darf: MeterHub (MHUB_) und MeterHub
    // „Virtueller Zähler“ (MHUBV_), je mit demselben Vertrag; nur wenn die jeweilige Funktion existiert.
    // Rückgabe: Liste von [instanceID, 'mhub'|'mhubv'].
    private function MeterContractInstances(): array
    {
        $forcedID = $this->ReadPropertyInteger('SurplusMeterID');
        $list = [];
        if ($forcedID > 0) {
            $mod = (string)(@IPS_GetInstance($forcedID)['ModuleInfo']['ModuleID'] ?? '');
            if ($mod === self::METERHUBVIRTUAL_GUID && function_exists('MHUBV_GetFunctions')) {
                $list[] = [$forcedID, 'mhubv'];
            } elseif (function_exists('MHUB_GetFunctions')) {
                $list[] = [$forcedID, 'mhub'];
            }
            return $list;
        }
        if (function_exists('MHUB_GetFunctions')) {
            foreach (@IPS_GetInstanceListByModuleID(self::METERHUB_GUID) ?: [] as $iid) {
                $list[] = [$iid, 'mhub'];
            }
        }
        if (function_exists('MHUBV_GetFunctions')) {
            foreach (@IPS_GetInstanceListByModuleID(self::METERHUBVIRTUAL_GUID) ?: [] as $iid) {
                $list[] = [$iid, 'mhubv'];
            }
        }
        return $list;
    }

    // Netzleistung direkt aus der gewählten Variablen. 'configured' = Variable ist eingetragen; 'surplus' = Überschuss
    // in W (>= 0) oder null, wenn der Wert fehlt, nicht numerisch oder älter als das erlaubte Alter ist.
    private function GridVariableSurplus(): array
    {
        $vid = $this->ReadPropertyInteger('SurplusGridVarID');
        $out = ['configured' => $vid > 0, 'surplus' => null, 'importW' => null, 'ageSec' => null, 'stale' => false, 'name' => '', 'vid' => $vid];
        if ($vid <= 0) {
            return $out;
        }
        $v = @IPS_GetVariable($vid);
        if (!is_array($v) || $v === []) {
            return $out; // Variable existiert nicht mehr
        }
        $out['name'] = (string)@IPS_GetName($vid);
        $raw = @GetValue($vid);
        if (!is_numeric($raw)) {
            return $out;
        }
        $age = time() - (int)($v['VariableUpdated'] ?? 0);
        $out['ageSec'] = $age;
        if ($age > max(5, $this->ReadPropertyInteger('SurplusGridMaxAgeSec'))) {
            $out['stale'] = true;
            return $out;
        }
        $w = (float)$raw * ($this->ReadPropertyString('SurplusGridUnit') === 'kW' ? 1000.0 : 1.0);
        // import: + = Bezug, - = Einspeisung (Überschuss = -Wert); export: + = Einspeisung (Überschuss = Wert)
        $out['surplus'] = max(0.0, $this->ReadPropertyString('SurplusGridSign') === 'export' ? $w : -$w);
        $out['importW'] = $this->ReadPropertyString('SurplusGridSign') === 'export' ? -$w : $w; // + = Bezug, − = Einspeisung
        return $out;
    }

    private function FindGridSurplusW(): ?float
    {
        $import = $this->FindGridImportW();
        return $import === null ? null : max(0.0, -$import);
    }

    // Netzleistung MIT Vorzeichen (+ = Bezug, − = Einspeisung), gleiche Quellen und Regeln wie FindGridSurplusW():
    // null = keine aktuelle Netzleistung verfügbar.
    private function FindGridImportW(): ?float
    {
        // Eigene Variable hat Vorrang vor dem MeterHub-Vertrag; ist sie eingetragen, aber veraltet oder
        // ungültig, gibt es KEINEN Rückfall auf andere Quellen (null = Überschussladen pausiert).
        $gv = $this->GridVariableSurplus();
        if ($gv['configured']) {
            $this->lastSurplusMeterName = $gv['name'] !== '' ? CHUB_Text::t('Variable “%s” #%d', $gv['name'], $gv['vid']) : null;
            return $gv['importW'];
        }
        if (!function_exists('MHUB_GetFunctions') && !function_exists('MHUBV_GetFunctions')) {
            return null;
        }
        $best = null; // ['powerID' => int, 'billing' => bool, 'iid' => int]
        foreach ($this->MeterContractInstances() as [$iid, $kind]) {
            // MHUB_/MHUBV_GetFunctions() liefern (anders als unser eigenes CHUB_GetFunctions()) einen
            // JSON-String, keinen nativen Array — mit MeterHub live abgeglichen, 26.08.2026. Struktur:
            // {..., "assignments": [{"function":"grid", "powerID":..., ...}]}.
            if ($kind === 'mhubv' && function_exists('MHUBV_GetFunctions')) {
                $fns = json_decode((string)@MHUBV_GetFunctions($iid), true);
            } elseif ($kind === 'mhub' && function_exists('MHUB_GetFunctions')) {
                $fns = json_decode((string)@MHUB_GetFunctions($iid), true);
            } else {
                continue;
            }
            if (!is_array($fns) || !isset($fns['assignments']) || !is_array($fns['assignments'])) {
                continue;
            }
            foreach ($fns['assignments'] as $assignment) {
                if (!is_array($assignment)) {
                    continue;
                }
                if (($assignment['function'] ?? '') !== 'grid') {
                    continue;
                }
                if (($assignment['latency'] ?? '') !== 'realtime') {
                    continue; // 'delayed' (z. B. Cloud-API) taugt nicht für eine Regelschleife.
                }
                $powerID = (int)($assignment['powerID'] ?? 0);
                if ($powerID <= 0) {
                    continue;
                }
                $billing = ($assignment['authority'] ?? '') === 'billing';
                if ($best === null || ($billing && !$best['billing'])) {
                    $best = ['powerID' => $powerID, 'billing' => $billing, 'iid' => $iid];
                }
            }
        }
        if ($best === null) {
            $this->lastSurplusMeterName = null;
            return null;
        }
        $raw = @GetValue($best['powerID']);
        if (!is_numeric($raw)) {
            $this->lastSurplusMeterName = null;
            return null;
        }
        $this->lastSurplusMeterName = @IPS_GetName($best['iid']) ?: null;
        return (float)$raw;
    }

    private function SurplusMeterLabel(): string
    {
        return $this->lastSurplusMeterName ?? CHUB_Text::t('Meter unknown');
    }

    // Der Wechselrichter bedient erst alle lokalen Verbraucher (inkl. Wallbox) und lädt
    // ERST DANACH den Speicher mit dem, was übrig bleibt (Dietmar, 26.08.2026). Was die
    // Batterie also gerade an Ladeleistung zieht, ist Überschuss, den ich der Wallbox
    // zusätzlich zuteilen könnte, ohne Netzbezug auszulösen — am NAP-Zähler taucht das
    // nie auf, weil der Wechselrichter es vorher abgreift.
    private function GetBatteryChargeW(): float
    {
        if (!function_exists('IHUB_GetFunctions')) {
            return 0.0;
        }
        $totalChargeW = 0.0;
        foreach (@IPS_GetInstanceListByModuleID(self::INVERTERHUB_GUID) ?: [] as $iid) {
            $fns = @IHUB_GetFunctions($iid);
            $vid = (int)($fns['batPowerID'] ?? 0);
            if ($vid <= 0) {
                continue;
            }
            $raw = @GetValue($vid);
            if (!is_numeric($raw)) {
                continue;
            }
            // GoodWe-Konvention (InverterHub-Contract 1.0, live verifiziert 26.08.2026):
            // negativ = Laden, positiv = Entladen.
            $totalChargeW += max(0.0, -(float)$raw);
        }
        return $totalChargeW;
    }

    // Wieviel freie Speicherkapazität (kWh) steht gerade noch zur Verfügung? Nur
    // ermittelbar, wenn der Nutzer die Kapazität manuell hinterlegt hat (der
    // InverterHub-Contract 1.0 liefert SOC, aber keine kWh-Kapazität) UND
    // InverterHub einen SOC liefert. null = unbekannt/kein Speicher.
    private function GetStorageHeadroomKWh(): ?float
    {
        $capacityKWh = $this->ReadPropertyFloat('BatteryCapacityKWh');
        if ($capacityKWh <= 0.0 || !function_exists('IHUB_GetFunctions')) {
            return null;
        }
        foreach (@IPS_GetInstanceListByModuleID(self::INVERTERHUB_GUID) ?: [] as $iid) {
            $fns = @IHUB_GetFunctions($iid);
            $vid = (int)($fns['socID'] ?? 0);
            if ($vid <= 0) {
                continue;
            }
            $soc = @GetValue($vid);
            if (!is_numeric($soc)) {
                continue;
            }
            $socClamped = max(0.0, min(100.0, (float)$soc));
            return $capacityKWh * (100.0 - $socClamped) / 100.0;
        }
        return null;
    }

    // Je mehr freie Speicherkapazität übrig ist, desto geduldiger kann die
    // Phasenumschaltung beobachten, bevor sie schaltet — ein Wechsel kostet dann
    // effektiv nichts, der Überschuss lädt in der Zwischenzeit einfach weiter den
    // Speicher (Dietmar, 27.08.2026). Ohne Speicher bzw. ohne hinterlegte Kapazität
    // bleibt es bei der bisherigen, vorsichtigen Grund-Wartezeit.
    private function GetPhaseSwitchStablePolls(): int
    {
        $headroomKWh = $this->GetStorageHeadroomKWh();
        if ($headroomKWh === null) {
            return self::PHASE_SWITCH_STABLE_POLLS;
        }
        $extraPolls = (int)floor($headroomKWh / 5.0); // je angefangene 5 kWh Puffer +1 Poll
        return min(self::PHASE_SWITCH_STABLE_POLLS + $extraPolls, self::PHASE_SWITCH_STABLE_POLLS_MAX);
    }

    // Ist EMS installiert UND aktuell aktiv? (Mit EMS-Sitzung abgestimmt,
    // 26.08.2026.) Bewusst die ECHTE Aktiv-Prüfung (Statusvariable
    // EMS_Active_State), nicht nur unser eigenes managedBy-Feld — Dietmars
    // Vorgabe war ausdrücklich "EMS nicht vorhanden ODER nicht eingeschaltet",
    // ein rein statisches Feld würde das nicht abbilden, wenn EMS zwar
    // eingetragen, aber gerade deinstalliert/deaktiviert ist.
    private function IsEmsActive(): bool
    {
        $emsIDs = @IPS_GetInstanceListByModuleID(self::EMS_GUID) ?: [];
        if ($emsIDs === []) {
            return false;
        }
        $vid = $this->FindIdentRecursive($emsIDs[0], 'EMS_Active_State');
        return $vid ? (bool)@GetValueBoolean($vid) : false;
    }

    // Steuerangaben fürs GetFunctions() (Vertrag 1.8): phaseModeID/phaseModeValues, phaseSwitchPauseSec,
    // currentStepA, controlLatencySec. phaseModeID > 0 nur, wenn die Umschaltung belegt ist: das Gerät hat
    // Umschaltbarkeit gemeldet (go-e: psm lesbar, Peblar: unabhängiges Relais, DaheimLader: Register 184)
    // bzw. bei Alfen die Phasenzahl (Register 1215) lesbar ist. Sonst 0 (nicht umschaltbar/unbekannt).
    // controlLatencySec ist bei keinem Gerät gemessen: immer 0 = unbekannt.
    private function ControlContractFields(): array
    {
        $mfr  = $this->ReadPropertyString('Manufacturer');
        $prof = self::CONTROL_PROFILES[$mfr] ?? [];
        $out  = [
            'phaseModeID'         => 0,
            'phaseSwitchPauseSec' => (int)($prof['pauseSec'] ?? 0),
            'currentStepA'        => (float)($prof['stepA'] ?? 1.0),
            'controlLatencySec'   => 0,
        ];
        if (isset($prof['values'])) {
            $vid = $this->FindVarByIdent('ctl_phase_mode');
            $switchable = ($mfr === 'alfen')
                ? $this->ReadAttributeInteger('DevicePhases') > 0
                : $this->ReadAttributeInteger('DevicePhaseSwitch') === 1;
            if ($vid && $switchable) {
                $out['phaseModeID']     = $vid;
                $out['phaseModeValues'] = $prof['values'];
            }
        }
        return $out;
    }

    // Vom Treiber gemeldete Phasenangaben fürs GetFunctions() (Vertrag 1.6).
    // $phases: 1/3 nur, wenn das Gerät es selbst meldet, sonst 0 (unbekannt);
    // $switchable: 1/0 nur bei Nachweis durch das Gerät, sonst -1 (unbekannt).
    // Nichts wird aus Verkabelung, Herstellername oder Messwerten geraten.
    public function SetPhaseInfo(int $phases, int $switchable)
    {
        $phases = in_array($phases, [1, 3], true) ? $phases : 0;
        $switchable = in_array($switchable, [0, 1], true) ? $switchable : -1;
        if ($this->ReadAttributeInteger('DevicePhases') !== $phases) {
            $this->WriteAttributeInteger('DevicePhases', $phases);
        }
        if ($this->ReadAttributeInteger('DevicePhaseSwitch') !== $switchable) {
            $this->WriteAttributeInteger('DevicePhaseSwitch', $switchable);
        }
    }

    // Einmalige Hinweismeldung aus einem Treiber (Treiber haben kein $this->LogMessage).
    public function LogNote(string $text)
    {
        $this->LogMessage(CHUB_Text::t($text), KL_MESSAGE);
    }

    // Merker der Treiber (z. B. „Register nicht vorhanden, nicht mehr abfragen“); werden bei
    // jedem „Übernehmen“ zurückgesetzt, damit ein Register danach einmal neu versucht wird.
    public function GetDriverFlag(string $key): bool
    {
        $f = json_decode((string)$this->ReadAttributeString('DriverFlags'), true);
        return is_array($f) && !empty($f[$key]);
    }

    public function SetDriverFlag(string $key, bool $value)
    {
        $f = json_decode((string)$this->ReadAttributeString('DriverFlags'), true);
        $f = is_array($f) ? $f : [];
        if ((bool)($f[$key] ?? false) !== $value) {
            $f[$key] = $value;
            $this->WriteAttributeString('DriverFlags', json_encode($f));
        }
    }

    // Blendet eine Variable aus/ein (für Werte, die das Gerät nicht liefert). Es wird nur
    // umgeschaltet, wenn sich der Zustand ändert.
    public function SetVarHidden(string $ident, bool $hidden)
    {
        $vid = $this->FindVarByIdent($ident);
        if ($vid && (bool)(@IPS_GetObject($vid)['ObjectIsHidden'] ?? false) !== $hidden) {
            IPS_SetHidden($vid, $hidden);
        }
    }

    // Nur DaheimLader: 'cmd' = Ladefreigabe über Ladebefehl (Register 95), 'limit' = über das
    // Stromlimit (Register 91: Freigabe = Limit >= 6 A, Sperre = 0,1 A), wie evcc.
    public function GetDaheimEnableVia(): string
    {
        return $this->ReadPropertyString('DaheimEnableVia') === 'limit' ? 'limit' : 'cmd';
    }

    // Nummer des Ladepunkts (nur CHARX, Startadresse = Nummer * 1000), mindestens 1.
    public function GetChargePointNo(): int
    {
        return max(1, min(48, $this->ReadPropertyInteger('ChargePointNo')));
    }

    // Wirksame Ladestrom-Obergrenze: Hardware-Limit des Herstellers,
    // zusätzlich begrenzt durch die Property „Maximaler Anschlussstrom".
    public function GetMaxCurrentA(): int
    {
        $hw = self::DRIVER_MAX_CURRENT[$this->ReadPropertyString('Manufacturer')] ?? 32;
        $cfg = (int)$this->ReadPropertyInteger('MaxCurrent');
        // Normally the form enforces >= 6 A. If an external config import
        // nevertheless sets a lower value, never treat it as permission to
        // use the hardware maximum on the openWB control path.
        if ($this->ReadPropertyString('Manufacturer') === 'openwb' && $cfg < self::MIN_CURRENT) {
            return max(0, $cfg);
        }
        return ($cfg >= self::MIN_CURRENT) ? min($hw, $cfg) : $hw;
    }

    // Software-Energiezählung für Treiber ohne echtes Zählerregister
    // (aktuell: ABL) — integriert die übergebene Momentanleistung (W) über
    // die seit dem letzten Poll vergangene Zeit auf und gibt den neuen
    // Gesamtwert in Wh zurück. Bleibt eine Schätzung: fußt bereits auf einer
    // geschätzten Leistung (siehe AblDriver), UND jede Integration über
    // diskrete Poll-Intervalle verliert Genauigkeit gegenüber einem echten
    // Zähler. Nach einer Pause (Instanz war aus, Neustart) wird die Lücke
    // NICHT einfach mit der aktuellen Leistung hochgerechnet — das würde bei
    // Wiederaufnahme einen Sprung erzeugen —, sondern auf 1 h gedeckelt.
    public function IntegrateEnergyWh(float $watts): float
    {
        $now    = time();
        $lastTs = $this->ReadAttributeInteger('EnergyIntegralLastTs');
        $wh     = $this->ReadAttributeFloat('EnergyIntegralWh');
        if ($lastTs > 0) {
            $dt = max(0, min($now - $lastTs, 3600));
            $wh += $watts * $dt / 3600.0;
        }
        $this->WriteAttributeFloat('EnergyIntegralWh', $wh);
        $this->WriteAttributeInteger('EnergyIntegralLastTs', $now);
        return $wh;
    }

    // Für diesen Hersteller zulässige managedBy-Werte (Teilmenge des Gesamt-
    // Vokabulars): 'goe-controller' nur beim go-eCharger.
    private function ManagedByAllowed(): array
    {
        if ($this->ReadPropertyString('Manufacturer') === 'openwb') {
            // NRG does not supersede the Primary's built-in policy unless
            // the user explicitly grants EMS authority and enables commands.
            return ['other', 'ems'];
        }
        $all = self::MANAGEDBY_ALL;
        if ($this->ReadPropertyString('Manufacturer') !== 'goe') {
            $all = array_values(array_diff($all, self::MANAGEDBY_ONLY_GOE));
        }
        return $all;
    }

    // ---------------------------------------------------------------- go-e HTTP-Kanal (Eco / PV-Daten)
    // Ergänzung zu Modbus: die go-e kennt die Schlüssel `ids` (PV-Überschuss-Daten) und `fup`/`lmo`/`lpsc` nur über die
    // HTTP-API v2 (in der go-e-App einschalten), nicht über Modbus. Quelle: go-eCharger-API-v2 (apikeys, Schlüssel ids).

    // Der HTTP-Kanal ist gewünscht und möglich: go-e, direkter Weg mit Host, mindestens eine Option an.
    private function GoeHttpWanted(): bool
    {
        return $this->ReadPropertyString('Manufacturer') === 'goe'
            && $this->ReadPropertyString('ConnectionType') !== 'gateway'
            && $this->ReadPropertyString('Host') !== ''
            && ($this->ReadPropertyBoolean('GoeHttpRead') || $this->ReadPropertyBoolean('GoePvFeed'));
    }

    // Ein HTTP-GET gegen die go-e (Port 80), kurzes Zeitlimit, damit ein hängendes Gerät den Takt nicht blockiert.
    // Rückgabe: Antworttext oder null. Eigene Methode, damit der Prüfstand sie ersetzen kann.
    protected function GoeHttpGet(string $path): ?string
    {
        $ctx = stream_context_create(['http' => ['timeout' => 2.0, 'ignore_errors' => true]]);
        $r = @file_get_contents('http://' . $this->EffHost() . $path, false, $ctx);
        return $r === false ? null : (string)$r;
    }

    private function SetGoeFeedStatus(string $text): void
    {
        if ($this->FindVarByIdent('goe_feed_status')) {
            $this->SetVarStr('goe_feed_status', $text);
        }
    }

    // Takt (alle 5 s): Daten senden und, seltener, Status lesen. Ein Fehler hier beeinflusst Modbus nicht.
    public function GoeFeedTick()
    {
        if (!$this->ReadPropertyBoolean('Active') || !$this->GoeHttpWanted() || $this->ReadAttributeBoolean('WrongDevice')) {
            return;
        }
        if ($this->ReadPropertyBoolean('GoePvFeed')) {
            $this->GoeSendPvData();
        }
        if ($this->ReadPropertyBoolean('GoeHttpRead') && time() - $this->ReadAttributeInteger('GoeReadAt') >= 30) {
            $this->WriteAttributeInteger('GoeReadAt', time());
            $this->GoeReadStatus();
        }
    }

    // PV- und Speicherleistung aller InverterHub-Instanzen (W). pPv: Summe der PV-Erzeugung, pAkku: Summe der Batterieleistung
    // (InverterHub-Konvention wie bei der go-e: negativ = Batterie lädt). null = keine aktuelle Quelle.
    private function GoePvAndBattery(): array
    {
        $sum = ['pvPowerID' => null, 'batPowerID' => null];
        if (!function_exists('IHUB_GetFunctions')) {
            return [null, null];
        }
        foreach (@IPS_GetInstanceListByModuleID(self::INVERTERHUB_GUID) ?: [] as $iid) {
            $fns = @IHUB_GetFunctions($iid);
            if (!is_array($fns)) {
                continue;
            }
            foreach (array_keys($sum) as $key) {
                $vid = (int)($fns[$key] ?? 0);
                if ($vid <= 0 || !@IPS_VariableExists($vid)) {
                    continue;
                }
                $raw = @GetValue($vid);
                $upd = (int)(@IPS_GetVariable($vid)['VariableUpdated'] ?? 0);
                if (!is_numeric($raw) || abs((float)$raw) > 1000000.0 || time() - $upd > 120) {
                    continue; // unplausibel oder veraltet: nicht senden
                }
                $sum[$key] = ($sum[$key] ?? 0.0) + (float)$raw;
            }
        }
        return [$sum['pvPowerID'], $sum['batPowerID']];
    }

    private function GoeSendPvData(): void
    {
        // Dubletten-Schutz: ist diese Instanz als Dublette einer anderen markiert (dieselbe Wallbox hängt zusätzlich an einer anderen
        // ChargerHub- oder OCPPHub-Instanz), sendet nur die zählende Instanz — sonst schrieben zwei Schreiber im 5-s-Takt `ids`.
        $dup = $this->GetDuplicateOf();
        if ($dup !== null) {
            $src = $dup['source'] === 'ocpphub' ? 'OCPPHub' : 'ChargerHub';
            $this->SetGoeFeedStatus(CHUB_Text::t('ℹ️ Not sent: this instance is marked as a duplicate of %s instance #%d, the counting instance has to send the power values (otherwise two instances would write `ids`).', $src, $dup['instanceID']));
            return;
        }
        $grid = $this->FindGridImportW();
        if ($grid === null) {
            // Fail-Safe: ohne aktuellen Netzwert NICHTS senden. Die go-e beendet den Überschuss nach 10 s von selbst.
            $this->SetGoeFeedStatus(CHUB_Text::t('⚠️ No current grid power (MeterHub meter or own variable missing or outdated): nothing sent. The wallbox ends the surplus after 10 s.'));
            $this->GoeFeedResult(false, CHUB_Text::t('No current grid power'));
            return;
        }
        [$pv, $bat] = $this->GoePvAndBattery();
        $data = ['pGrid' => round($grid, 1)];
        if ($pv !== null) {
            $data['pPv'] = round($pv, 1);
        }
        if ($bat !== null) {
            $data['pAkku'] = round($bat, 1);
        }
        $json = json_encode($data, JSON_PRESERVE_ZERO_FRACTION); // „800.0“ statt „800“: die go-e erwartet Gleitkommazahlen
        $resp = $this->GoeHttpGet('/api/set?ids=' . rawurlencode((string)$json));
        $dec = $resp === null ? null : json_decode($resp, true);
        $ok = is_array($dec) && ($dec['ids'] ?? null) === true;
        $shown = CHUB_Text::t('Grid %s W', sprintf('%+d', (int)round($grid)))
            . (isset($data['pPv']) ? CHUB_Text::t(', PV %d W', (int)round($data['pPv'])) : CHUB_Text::t(', PV unknown'))
            . (isset($data['pAkku']) ? CHUB_Text::t(', storage %s W', sprintf('%+d', (int)round($data['pAkku']))) : CHUB_Text::t(', storage unknown'));
        if ($ok) {
            $this->SetGoeFeedStatus(CHUB_Text::t('✅ Sent at %s: %s.%s', date('H:i:s'), $shown, $this->GoeFeedConflictNote()));
            $this->GoeFeedResult(true, '');
        } else {
            $why = $resp === null ? CHUB_Text::t('no response (HTTP API switched on in the go-e app? Address reachable?)')
                : (is_array($dec) && isset($dec['ids']) ? CHUB_Text::t('rejected: %s', is_string($dec['ids']) ? $dec['ids'] : json_encode($dec['ids'])) : CHUB_Text::t('unexpected response'));
            $this->SetGoeFeedStatus(CHUB_Text::t('⚠️ Sending failed (%s): %s', date('H:i:s'), $why));
            $this->GoeFeedResult(false, $why);
        }
    }

    // Hinweis, wenn zusätzlich ein anderer Regler am Stromlimit schreibt (zwei Regler an einer Wallbox).
    private function GoeFeedConflictNote(): string
    {
        $mb = $this->GetManagedBy();
        if ($mb === 'ems' || ($mb === 'none' && ($this->IsEmsActive() || $this->ReadPropertyBoolean('EnableSurplusCharging')))) {
            return ($this->IsEmsActive() || $mb === 'ems')
                ? CHUB_Text::t(' ⚠️ At the same time the EMS may write the current limit: with Eco in the wallbox let only one controller work (“Who controls?”).')
                : CHUB_Text::t(' ⚠️ At the same time the own surplus charging may write the current limit: with Eco in the wallbox let only one controller work (“Who controls?”).');
        }
        return '';
    }

    // Ins Meldungsprotokoll nur bei Wechsel zwischen Funktioniert und Fehler (nicht alle 5 s).
    private function GoeFeedResult(bool $ok, string $why): void
    {
        $new = $ok ? 1 : 2;
        if ($this->ReadAttributeInteger('GoeFeedState') === $new) {
            return;
        }
        $this->WriteAttributeInteger('GoeFeedState', $new);
        if ($ok) {
            $this->LogMessage(CHUB_Text::t('go-e HTTP channel: grid, PV and storage power are being sent.'), KL_MESSAGE);
        } else {
            $this->LogMessage(CHUB_Text::t('go-e HTTP channel: sending not possible (%s).', $why), KL_WARNING);
        }
    }

    // Eco-Status der go-e lesen: fup (PV-Überschuss nutzen), lmo (Logikmodus), lpsc (letzte PV-Überschussrechnung).
    // „Wallbox rechnet selbst“ = fup an UND lpsc hat sich in den letzten 90 s geändert.
    private function GoeReadStatus(): void
    {
        $resp = $this->GoeHttpGet('/api/status?filter=fup,lmo,lpsc');
        $dec = $resp === null ? null : json_decode($resp, true);
        if (!is_array($dec)) {
            return; // Fehler zeigt schon das Senden bzw. der Verbindungstest, kein zweiter Hinweis
        }
        if (array_key_exists('fup', $dec)) {
            $this->SetVarBool('goe_use_pv', (bool)$dec['fup']);
        }
        if (array_key_exists('lmo', $dec)) {
            $this->SetVarInt('goe_logic_mode', (int)$dec['lmo']);
        }
        $lpsc = (int)($dec['lpsc'] ?? 0);
        if ($lpsc !== $this->ReadAttributeInteger('GoeLpscLast')) {
            $this->WriteAttributeInteger('GoeLpscLast', $lpsc);
            $this->WriteAttributeInteger('GoeLpscChangedAt', time());
        }
        $running = !empty($dec['fup']) && (time() - $this->ReadAttributeInteger('GoeLpscChangedAt')) <= 90;
        $this->WriteAttributeBoolean('GoeEcoRunning', $running);
        $this->SetVarBool('goe_eco_running', $running);
    }

    // Zulässige Werte für „Wer regelt?“ bei diesem Hersteller, als [{value, label}] (öffentlich als
    // CHUB_GetManagedByOptions, Anfrage Dashboard/Dietmar 25.10.2026): Anzeigen wie das Dashboard sie
    // braucht, ohne die Liste fest zu verdrahten (go-e Controller gibt es nur beim go-e).
    public function GetManagedByOptions(): array
    {
        $out = [];
        foreach ($this->ManagedByAllowed() as $key) {
            $out[] = ['value' => $key, 'label' => CHUB_Text::t(self::MANAGEDBY_LABELS[$key])];
        }
        return $out;
    }

    // Stellt die Regler-Hoheit um (öffentlich als CHUB_SetManagedBy). Nimmt NUR zulässige Werte an, setzt die
    // Einstellung „Wer regelt?“, wendet sie an (dabei läuft die Übergabelogik wie bei der Umstellung im
    // Formular, z. B. Lösen einer Ladesperre) und schreibt Umstellungen mit alt/neu ins Meldungsprotokoll.
    // Rückgabe: ['ok' => bool, 'error' => string, 'previous' => string, 'current' => string]. Ändert sonst
    // nichts an der Instanz. Das alte Kennzeichen „extern geregelt“ wird dabei zurückgesetzt, damit „Niemand“
    // wirklich „Niemand“ bedeutet.
    public function SetManagedBy(string $value): array
    {
        $previous = $this->GetManagedBy();
        if (!in_array($value, $this->ManagedByAllowed(), true)) {
            return ['ok' => false, 'error' => CHUB_Text::t('Value “%s” is not permitted for this manufacturer.', $value),
                'previous' => $previous, 'current' => $previous];
        }
        if ($value === $this->ReadPropertyString('ManagedBy') && !$this->ReadPropertyBoolean('ExternallyManaged')) {
            return ['ok' => true, 'error' => '', 'previous' => $previous, 'current' => $previous];
        }
        IPS_SetProperty($this->InstanceID, 'ManagedBy', $value);
        IPS_SetProperty($this->InstanceID, 'ExternallyManaged', false);
        IPS_ApplyChanges($this->InstanceID);
        $this->LogMessage(CHUB_Text::t('Controller authority changed: “%s” → “%s” (via CHUB_SetManagedBy).', $previous, $value), KL_NOTIFY);
        // openWB: ohne freigegebene Steuergruppe wird 'ems' auf 'other' zurückgestuft, dann den wirksamen Wert melden.
        $current = $this->ReadPropertyString('Manufacturer') === 'openwb' ? $this->GetManagedBy() : $value;
        return ['ok' => true, 'error' => '', 'previous' => $previous, 'current' => $current];
    }

    // Aufgelöste Regler-Kennzeichnung. Rückfall auf die Alt-Property
    // ExternallyManaged (bool) für Instanzen von vor 0.9.0. Ist der gespeicherte
    // Wert für den aktuellen Hersteller nicht zulässig (z. B. 'goe-controller'
    // nach Wechsel goe→keba), wird konservativ auf 'other' abgebildet — dann
    // bleibt das EMS read-only, statt den Ladepunkt fälschlich zu übernehmen.
    public function GetManagedBy(): string
    {
        $v = $this->ReadPropertyString('ManagedBy');
        if ($v === 'none' && $this->ReadPropertyBoolean('ExternallyManaged')) {
            $v = 'other'; // Migration: alter Haken „extern geregelt"
        }
        if (!in_array($v, self::MANAGEDBY_ALL, true)) {
            $v = 'none';
        }
        if (!in_array($v, $this->ManagedByAllowed(), true)) {
            $v = 'other';
        }
        if ($this->ReadPropertyString('Manufacturer') === 'openwb'
            && (!$this->ReadPropertyBoolean('GroupOpenWBControl')
                || !$this->ReadPropertyBoolean('GroupOpenWBStatus'))) {
            $v = 'other';
        }
        return $v;
    }

    /** The only openWB write mode: opt-in AND explicit transfer to NRG EMS. */
    public function OpenWBWritesAllowed(): bool
    {
        return $this->ReadPropertyString('Manufacturer') === 'openwb'
            && $this->ReadPropertyBoolean('GroupOpenWBControl')
            && $this->ReadPropertyBoolean('GroupOpenWBStatus')
            && $this->ReadPropertyString('ManagedBy') === 'ems'
            && $this->ReadPropertyBoolean('Active')
            && !$this->ReadPropertyBoolean('DemoMode');
    }

    /**
     * Legt das Bearer-Token der openWB Primary im Attribut ab (nicht in der Property: dort wäre es im Formular und im Export
     * sichtbar) und leert das Eingabefeld. Ein leeres Feld löscht das gespeicherte Token.
     */
    public function SetOpenWBToken(string $token): string
    {
        $token = trim($token);
        $this->WriteAttributeString('OpenWBToken', $token);
        @$this->UpdateFormField('OpenWBBearerToken', 'value', '');
        return $token === '' ? CHUB_Text::t('Stored token deleted.') : CHUB_Text::t('Token stored. It is used from the next read.');
    }

    /** Last connection failure for the test button, without credentials. */
    public function SetOpenWBError(string $reason): void
    {
        if ($reason !== $this->ReadAttributeString('OpenWBLastError')) {
            $this->WriteAttributeString('OpenWBLastError', $reason);
        }
    }

    // Gibt die aufgelöste Dubletten-Zuordnung zurück, oder null, wenn keine
    // gesetzt/der gespeicherte Schlüssel ungültig ist (z. B. Zielinstanz seither
    // gelöscht). Siehe Property DuplicateOfKey / GetFunctions()-Feld
    // 'duplicateOf'.
    private function GetDuplicateOf(): ?array
    {
        return $this->ResolveDuplicateOf($this->ReadPropertyString('DuplicateOfKey'));
    }

    // Wie GetDuplicateOf(), aber für einen beliebigen Schlüssel statt zwingend der gespeicherten
    // Property — so kann die Statuszeile (siehe DuplicateLine()) live die gerade im offenen
    // Formular gewählte, noch nicht übernommene Auswahl anzeigen (SUITE.md, „Auswahlfelder:
    // Zeile folgt der Auswahl", 21.09.2026).
    private function ResolveDuplicateOf(string $key): ?array
    {
        if ($key === '') {
            return null;
        }
        $parts = explode(':', $key, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$source, $idStr] = $parts;
        $id = (int)$idStr;
        if (!in_array($source, ['chargerhub', 'ocpphub'], true) || $id <= 0 || !@IPS_InstanceExists($id)) {
            return null;
        }
        return ['source' => $source, 'instanceID' => $id];
    }

    // Hinweiszeile im Bedienpanel: wer regelt, damit Handbedienung nicht blind gegen EMS/Tibber arbeitet.
    private function ControlPanelHint(): string
    {
        $st = $this->ControlState();
        $names = ['none' => CHUB_Text::t('Nobody'), 'ems' => CHUB_Text::t('the EMS'), 'surplus' => CHUB_Text::t('the surplus charging'), 'goe-controller' => CHUB_Text::t('the go-e Controller'),
            'tibber' => CHUB_Text::t('Tibber'), 'p14a' => CHUB_Text::t('§14a'), 'marketer' => CHUB_Text::t('the direct marketer'), 'other' => CHUB_Text::t('another controller')];
        $who = $names[$st['owner']] ?? $st['owner'];
        if ($st['owner'] === 'none') {
            return CHUB_Text::t('ℹ️ Nobody is controlling at the moment: changes made here stay in place.');
        }
        return CHUB_Text::t('⚠️ Currently controlled by %s: %s A manual operation here may be overwritten again at the next control step.', $who, $st['reason']);
    }

    // Bedienelemente fürs Formular (Schalter/Schieberegler/Auswahl) mit dem aktuellen Gerätewert; nur,
    // was der Hersteller kann (Variable vorhanden). Wirkung sofort, siehe RequestAction().
    private function ControlPanelItems(): array
    {
        $items = [['type' => 'Label', 'name' => 'ControlPanelHint', 'caption' => $this->ControlPanelHint()],
            ['type' => 'Label', 'name' => 'ControlPanelFeedback', 'caption' => ' ']];
        $plan = (string)$this->GetVarValue('control_plan');
        if ($plan !== '') {
            $items[] = ['type' => 'Label', 'caption' => CHUB_Text::t('🗓️ Plan: %s', $plan)];
        }
        $allowOpenWB = $this->ReadPropertyString('Manufacturer') !== 'openwb' || $this->OpenWBWritesAllowed();
        if ($allowOpenWB && $this->FindVarByIdent('ctl_enable')) {
            $items[] = ['type' => 'CheckBox', 'name' => 'FormCtlEnable', 'caption' => 'Charging enable (takes effect immediately)',
                'value' => (bool)$this->GetVarValue('ctl_enable'),
                'onChange' => 'IPS_RequestAction($id, "FormCtlEnable", $FormCtlEnable);'];
        }
        if ($allowOpenWB && $this->FindVarByIdent('ctl_curr_limit')) {
            $max = max(self::MIN_CURRENT, $this->GetMaxCurrentA());
            $items[] = ['type' => 'Label', 'caption' => CHUB_Text::t('Current limit in amperes (takes effect immediately, %d to %d A)', self::MIN_CURRENT, $max)];
            $items[] = ['type' => 'HorizontalSlider', 'name' => 'FormCtlCurrent', 'minimum' => self::MIN_CURRENT, 'maximum' => $max,
                'value' => min($max, max(self::MIN_CURRENT, (int)$this->GetVarValue('ctl_curr_limit'))),
                'onChange' => 'IPS_RequestAction($id, "FormCtlCurrent", $FormCtlCurrent);'];
        }
        $phaseVid = $this->FindVarByIdent('ctl_phase_mode');
        if ($allowOpenWB && $phaseVid) {
            $profile = (string)(@IPS_GetVariable($phaseVid)['VariableCustomProfile'] ?: @IPS_GetVariable($phaseVid)['VariableProfile']);
            $options = [];
            if ($profile !== '' && @IPS_VariableProfileExists($profile)) {
                foreach (IPS_GetVariableProfile($profile)['Associations'] as $a) {
                    $options[] = ['caption' => (string)$a['Name'], 'value' => (int)$a['Value']];
                }
            }
            if ($options !== []) {
                $items[] = ['type' => 'Select', 'name' => 'FormCtlPhase', 'caption' => 'Phase switching (takes effect immediately)', 'options' => $options,
                    'value' => (int)$this->GetVarValue('ctl_phase_mode'),
                    'onChange' => 'IPS_RequestAction($id, "FormCtlPhase", $FormCtlPhase);'];
            }
        }
        if ($allowOpenWB && $this->FindVarByIdent('ctl_enable') && $this->FindVarByIdent('ctl_curr_limit')) {
            $items[] = ['type' => 'Button', 'name' => 'CalibButton', 'caption' => '🆕 Measure charging speed', 'onClick' => 'echo CHUB_MeasureChargeCurve($id);'];
            $calibStatus = (string)$this->GetVarValue('calib_status');
            $items[] = ['type' => 'Label', 'name' => 'CalibButtonHint', 'caption' => CHUB_Text::t('Runs through the current steps once and measures how fast the connected vehicle can charge (about 5 minutes, only with a vehicle connected). Control commands are ignored meanwhile; the previous state is restored afterwards.') . ($calibStatus !== '' ? ' ' . $calibStatus : '')];
        }
        return $items;
    }

    // managedBy der als Dublette gewählten Zielinstanz, oder null (unbekannt). Das @ fängt keine
    // Ausnahmen: CHUB_/OHUB_GetFunctions() wirft „Instance does not implement this function“, wenn die
    // gespeicherte ID inzwischen eine andere Instanzart ist (Meldung Nutzer 23.10.2026, OCPPHub-ID
    // zeigte auf eine Instanz ohne diese Funktion) — das darf weder das Formular noch den Lesezyklus
    // abbrechen.
    private function DuplicateTargetManaged(array $dup): ?string
    {
        try {
            if ($dup['source'] === 'chargerhub' && function_exists('CHUB_GetFunctions')) {
                $fns = @CHUB_GetFunctions($dup['instanceID']);
            } elseif ($dup['source'] === 'ocpphub' && function_exists('OHUB_GetFunctions')) {
                $fns = @OHUB_GetFunctions($dup['instanceID']);
            } else {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }
        $v = is_array($fns) ? ($fns[0]['managedBy'] ?? null) : null;
        return is_string($v) ? $v : null;
    }

    // Statuszeile zur Dubletten-Zuordnung für einen gegebenen Schlüssel (siehe ResolveDuplicateOf()) —
    // eigene Funktion statt inline in LinkStatusLines(), damit derselbe Text sowohl beim Formular-
    // aufbau (gespeicherte Property) als auch live per onChange (noch nicht übernommene Auswahl)
    // entsteht.
    private function DuplicateLine(string $key): string
    {
        $dup = $this->ResolveDuplicateOf($key);
        if ($key === '') {
            return CHUB_Text::t('ℹ️ No assignment: this instance counts normally (totals, sessions, power).');
        }
        if ($dup === null) {
            return CHUB_Text::t('⚠️ Assignment entered (“%s”), but the target instance no longer exists. It is ignored, this instance counts normally.', $key);
        }
        $targetName = @IPS_GetName($dup['instanceID']);
        $targetManaged = $this->DuplicateTargetManaged($dup);
        $src = $dup['source'] === 'ocpphub' ? 'OCPPHub' : 'ChargerHub';
        $own = $this->GetManagedBy();
        return CHUB_Text::t('✅ Counts as a duplicate of %s instance #%d (“%s”), skipped in totals/sessions. Controller: here “%s”, there %s.', $src, $dup['instanceID'], $targetName, $own, $targetManaged === null ? CHUB_Text::t('unknown') : CHUB_Text::t('“%s”', $targetManaged))
            . ((in_array($own, ['none', 'ems'], true) && in_array($targetManaged, ['none', 'ems'], true)) ? CHUB_Text::t(' ⚠️ Both sides control: set “Who controls?” to “Other” on one of them.') : '');
    }

    // Schmale Auskunftsfunktion für MigrationsHub (Verbund-Konvention
    // 03.08.2026, mit MigrationsHub abgestimmt als Alternative zu einer
    // vollen "AdoptFromLegacyInstance"-Funktion in jedem Hub-Modul — wir
    // liefern nur unser Ident/Typ-Wissen, Reparenting/Pruning/Simulation
    // bleibt zentral bei MigrationsHub). Gibt für ein bekanntes Fremdmodul
    // (per GUID) die Ident- und Typ-Zuordnung zurück, damit ein
    // AC_ChangeVariableID-Aufruf vorher auf Typgleichheit geprüft werden
    // kann, statt per Preflight-Sonde zu raten (Ursache des heutigen
    // AC_ChangeVariableID-Crashs: Typ-Mismatch nicht erkannt).
    // Rückgabeformat je Eintrag: ['oldIdent' => ..., 'newIdent' => ...,
    // 'type' => 'Integer'|'Float'|'Boolean'|'String'].
    // Verbund-Vertrag (03.08.2026, mit MigrationsHub/MeterHub/InverterHub
    // abgestimmt, finale 3-Parameter-Fassung): $foreignIdents sind die an der
    // Alt-Instanz TATSÄCHLICH vorhandenen Idents — reines GUID-Matching würde
    // bei Firmware-abhängig unterschiedlich benannten Feldern ins Leere
    // laufen. Rückgabe nur für tatsächlich erkannte Treffer, keyed nach dem
    // Alt-Ident. $id wird von Symcon bei CHUB_GetIdentMapping($id, ...)
    // automatisch injiziert, taucht daher hier nicht als PHP-Parameter auf
    // (wie bei GetFunctions()/RequestAction() auch).
    public function GetIdentMapping(string $foreignModuleGUID, array $foreignIdents): array
    {
        // Aktuell nur das go-eCharger-Fremdmodul (github.com/IPSCoyote/
        // GO-eCharger) — Mapping am Quellcode verifiziert (siehe README,
        // Abschnitt "Migration vom go-eCharger-Modul"). Karten-Index-Offset
        // (Alt 1-basiert, ChargerHub 0-basiert) hier bereits eingerechnet.
        if ($foreignModuleGUID !== '{B4624A42-F80A-4975-B692-7FB4D06CC805}') {
            return [];
        }
        $map = [
            'status'           => ['state',          VARIABLETYPE_INTEGER],
            'powerToCarLineL1' => ['power_l1',        VARIABLETYPE_FLOAT],
            'powerToCarLineL2' => ['power_l2',        VARIABLETYPE_FLOAT],
            'powerToCarLineL3' => ['power_l3',        VARIABLETYPE_FLOAT],
            'powerToCarTotal'  => ['power',            VARIABLETYPE_FLOAT],
            'ampToCarLineL1'   => ['current_l1',       VARIABLETYPE_FLOAT],
            'ampToCarLineL2'   => ['current_l2',       VARIABLETYPE_FLOAT],
            'ampToCarLineL3'   => ['current_l3',       VARIABLETYPE_FLOAT],
            'energyTotal'      => ['energy_total',     VARIABLETYPE_FLOAT],
            'energyLoadCycle'  => ['energy_session',   VARIABLETYPE_FLOAT],
            'serialID'         => ['dev_serial',       VARIABLETYPE_STRING],
            'error'            => ['dev_error',        VARIABLETYPE_INTEGER],
            'supplyLineN'      => ['voltage_n',        VARIABLETYPE_FLOAT],
            'supplyLineL1'     => ['voltage_l1',       VARIABLETYPE_FLOAT],
            'supplyLineL2'     => ['voltage_l2',       VARIABLETYPE_FLOAT],
            'supplyLineL3'     => ['voltage_l3',       VARIABLETYPE_FLOAT],
            'adapterAttached'  => ['adapter',          VARIABLETYPE_BOOLEAN],
            'unlockedByRFID'   => ['unlocked_by',      VARIABLETYPE_INTEGER],
            'cableUnlockMode'  => ['ctl_cable_lock',   VARIABLETYPE_INTEGER],
            'accessControl'    => ['ctl_access',       VARIABLETYPE_INTEGER],
            'cableCapability'  => ['cable_current',    VARIABLETYPE_INTEGER],
        ];
        for ($n = 1; $n <= 10; $n++) {
            $map['energyChargedCard' . $n] = ['card' . ($n - 1) . '_energy', VARIABLETYPE_FLOAT];
        }

        // Das alte Modul speichert die Leistung zum Fahrzeug in kW, der ChargerHub in W (Profil NRG.Watt). Wer
        // die Archivwerte der Alt-Variable übernimmt, muss sie mit 'archiveFactor' multiplizieren (additives
        // Feld, fehlt = 1.0; Wunsch Dietmar 26.10.2026, Gerätetausch wertet es aus).
        $kwToW = ['powerToCarTotal', 'powerToCarLineL1', 'powerToCarLineL2', 'powerToCarLineL3'];
        $result = [];
        foreach ($foreignIdents as $oldIdent) {
            if (isset($map[$oldIdent])) {
                [$newIdent, $type] = $map[$oldIdent];
                $result[$oldIdent] = ['ident' => $newIdent, 'type' => $type];
                if (in_array($oldIdent, $kwToW, true)) {
                    $result[$oldIdent]['archiveFactor'] = 1000.0;
                }
            }
        }
        return $result;
    }

    public function GetFunctions(): array
    {
        $powerID = $this->FindVarByIdent('power');
        $enableID = $this->FindVarByIdent('ctl_enable');
        $limitID  = $this->FindVarByIdent('ctl_curr_limit');
        if ($this->ReadPropertyString('Manufacturer') === 'openwb' && !$this->OpenWBWritesAllowed()) {
            $enableID = 0;
            $limitID = 0;
        }

        // Energie: kumulierten Gesamtzähler bevorzugen — der Sitzungswert
        // springt je Ladevorgang zurück und taugt nicht als Zählerstand.
        $energyID = $this->FindVarByIdent('energy_total');
        if (!$energyID) {
            $energyID = $this->FindVarByIdent('energy_session');
        }

        // Treiber ohne Leistungs- und Energieregister (ABL): beide Werte aus Phasenströmen geschätzt bzw. aufintegriert.
        $estimated = in_array($this->ReadPropertyString('Manufacturer'), self::ASCII_MANUFACTURERS, true);
        $fn = [
            // Vertragsversion Major.Minor (Verbund-Konvention, siehe SUITE.md
            // im EMS-Repo). Konsumenten prüfen die Major; additive Felder
            // erhöhen nur die Minor. Fehlt das Feld, gilt konservativ '1.0'.
            // 1.1: managedBy ergänzt. 1.3: lastSeenAt ergänzt. 1.4: deviceSerial/
            // deviceHost/manufacturer ergänzt. 1.5: duplicateOf ergänzt. 1.6: phases/
            // phasesSwitchable ergänzt (optional, fehlt = unbekannt). 1.7: pluggedInAtID/
            // pluggedOutAtID/chargeTimeSecID/connectionTimeSecID ergänzt (Referenzfelder, 0 =
            // Variable nicht vorhanden; Dashboard-Anfrage 06.10.2026). 1.8: phaseModeID/
            // phaseModeValues/phaseSwitchPauseSec/currentStepA/controlLatencySec (EMS-Anfrage 21.10.2026).
            // 1.9: controlOwner/controlSource/controlReason/controlSince (Regelungsstatus).
            // 1.10: sessionEnergyID/energyLimitID/chargingStateID (Ladeziel/Frist im EMS).
            // 1.11: stateID/errorCodeID (Ladestatus/Fehlercode, EMS verbindet automatisch).
            // 1.12: planInfoID (Plantext von außen, CHUB_SetPlanInfo).
            // 1.13: contractType ('charger', damit ein Konsument den Eintrag auch ohne Modulkenntnis erkennt) und
            // failsafeSec (Sekunden bis zum Rückfall ohne Sollwert vom Konsumenten; 0 = kein Rückfall).
            // 1.14: groupName (optional, vom Nutzer gesetzter Gruppenname zum Zusammenfassen von Ladepunkten, '' = keine).
            // 1.15: calibrating/measuredMaxPowerW/measuredPhases/measuredAt (Messung der Ladegeschwindigkeit) und planWindows
            // (geplante Ladefenster von außen, CHUB_SetPlanWindows).
            // 1.16: energyMeasured (nur wenn false: Energie ist hochgerechnet) und measured false bei geschätzter Leistung (ABL).
            'contractVersion'    => '1.16',
            'contractType'       => 'charger',
            'function'           => 'charger',
            'label'              => IPS_GetName($this->InstanceID),
            'powerID'            => $powerID ?: 0,
            'energyImportID'     => $energyID ?: 0,
            // ABL: Leistung (Summe der Phasenströme mal 230 V) und Energie (daraus aufintegriert) sind Schätzungen, keine Messwerte.
            'measured'           => !$estimated,
            'chargeEnableID'     => $enableID ?: 0,
            'currentLimitID'     => $limitID ?: 0,
            // Fahrzeug angesteckt (optional, 0 wenn die Wallbox es nicht
            // liefert) — fürs EMS: „kein Fahrzeug" vs. „wartet auf Freigabe".
            'plugStateID'        => $this->FindVarByIdent('vehicle_plugged') ?: 0,
            // Statische Stromgrenzen (Werte, keine IDs): Budget-Verteilung im
            // EMS; unter minCurrent pausiert das EMS über chargeEnableID.
            'minCurrent'         => self::MIN_CURRENT,
            'maxCurrent'         => $this->GetMaxCurrentA(),
            // Wer hat die Hoheit über diesen Ladepunkt (Verbund-Vokabular):
            // none/ems/goe-controller/tibber/p14a/marketer/other. Bei allem
            // außer none/ems steuert das EMS NICHT selbst; 'tibber' ist eine
            // harte Sperre (Regelenergie, Pönale-Risiko).
            'managedBy'          => $this->GetManagedBy(),
            // Kompatibilität (Vertrag 1.0): abgeleitet aus managedBy — true,
            // sobald ein anderer Regler als none/ems die Hoheit hat.
            'externallyManaged'  => !in_array($this->GetManagedBy(), ['none', 'ems'], true),
            // 1.2: Zugeordnetes Fahrzeug (leerer String, wenn kein
            // Fahrzeug-Modul CHUB_SetVehicleName() aufgerufen hat oder
            // kein Fahrzeug angesteckt ist) — Wert-ID, kein eigenes Feld,
            // damit Konsumenten wie gewohnt per GetValue() lesen.
            'vehicleNameID'      => $this->FindVarByIdent('vehicle_name') ?: 0,
            // 1.3: Unix-Timestamp des letzten erfolgreichen Lesezyklus (0 =
            // noch nie), gesetzt in SetVarBool() bei 'connected'=true.
            // EMS-Vorfall 12.09.2026 (Grid Rewards + Hausbatterie-Fehlladung):
            // powerID allein kann nicht zwischen "gerade 0 W" und "seit
            // Langem keine frische Messung mehr" unterscheiden — eine
            // deaktivierte oder hängende Instanz liefert weiter ihren
            // zuletzt bekannten Wert, ohne dass GetValue() das erkennen
            // lässt. Konsumenten: Feld fehlt bei Vertrag < 1.3 -> Verhalten
            // wie bisher; ist es älter als ein selbst gewähltes Zeitfenster
            // (EMS nutzt 10 Minuten), gilt die Leistung als unbekannt statt
            // als 0 W.
            'lastSeenAt'         => $this->ReadAttributeInteger('LastSeenAt'),
            // 1.4: Geräteidentität für Dubletten-Erkennung (MeterHub-Anfrage,
            // 13.09.2026: dieselbe physische Wallbox kann gleichzeitig als
            // ChargerHub-Instanz UND als OCPPHub-Ladepunkt angelegt sein —
            // MeterHubVirtual will das erkennen und den Nutzer fragen, welche
            // aktiv bleibt). `deviceSerial` ist nur bei go-e/KEBA gefüllt
            // (Alfen/Heidelberg liefern keine Seriennummer) — `deviceHost`
            // (IP/Hostname) ist bei JEDEM Treiber vorhanden und daher der
            // zuverlässigere Abgleichspunkt.
            'deviceSerial'       => trim((string)$this->GetVarValue('dev_serial')),
            'deviceHost'         => $this->EffHost(),
            'manufacturer'       => $this->ReadPropertyString('Manufacturer'),
            // 1.5: weicher Dubletten-Marker (EMS/MeterHub-Abstimmung,
            // 13.09.2026, Ergänzung zum harten CHUB_SetActive()): null = zählt
            // normal, sonst zeigt er auf den Eintrag, der für dasselbe
            // physische Gerät zählt. Ausschließlich vom Nutzer im Formular
            // gesetzt, nie automatisch geraten. Betrifft NUR die Zählung
            // (Summen/Sitzungen/Leistung) — wer ans Gerät schreibt,
            // entscheidet weiterhin ausschließlich `managedBy` (EMS-
            // Korrektur 13.09.2026: eine Instanz kann gleichzeitig Dublette
            // fürs Zählen UND der aktive Regler sein). Konsumenten
            // überspringen als Dublette markierte Einträge beim Messen/
            // Summieren/Sitzungen.
            'duplicateOf'        => $this->GetDuplicateOf(),
            // 1.7: Zeit-Variablen für die Ladesitzungs-Übersicht (Referenzfelder wie powerID/
            // plugStateID: Variablen-ID, 0 = nicht vorhanden). plugged_*_at nur mit Property
            // PlugTimes und Hersteller mit „Fahrzeug verbunden“; Wert 0 = noch nie gewechselt
            // (unbekannt), das behandelt der Konsument. chargeTimeSec/connectionTimeSec liefert
            // nur, wer die Zeit selbst meldet (CHARX; DaheimLader nur die Ladezeit).
            'pluggedInAtID'       => $this->FindVarByIdent('plugged_in_at') ?: 0,
            'pluggedOutAtID'      => $this->FindVarByIdent('plugged_out_at') ?: 0,
            'chargeTimeSecID'     => $this->FindVarByIdent('ladezeit_sek') ?: 0,
            'connectionTimeSecID' => $this->FindVarByIdent('connection_time_sek') ?: 0,
        ];
        // 1.8 (EMS-Anfrage 21.10.2026): Steuerangaben für die Modi/Phasenumschaltung des EMS.
        $fn = array_merge($fn, $this->ControlContractFields());
        // 1.9: Regelungsstatus (wer regelt gerade, warum, seit wann) — reine Auskunft.
        $cs = $this->ControlState();
        $fn['controlOwner']  = $cs['owner'];
        $fn['controlSource'] = $cs['source'];
        $fn['controlReason'] = $cs['reason'];
        $fn['controlSince']  = $this->ReadAttributeInteger('ControlSince');
        // 1.10: Referenzfelder für Ladeziel/Frist im EMS (Variablen-ID, 0 = nicht vorhanden).
        // sessionEnergyID: Energie der laufenden Sitzung (kWh, springt je Sitzung zurück — bewusst
        // NICHT als Zählerstand nutzen); fehlt bei Alfen/Heidelberg/ABL. energyLimitID: hartes Energie-
        // Limit der Wallbox (nur go-e). chargingStateID: „Lädt“ = Leistung über 100 W.
        $fn['sessionEnergyID'] = $this->FindVarByIdent('energy_session') ?: 0;
        $fn['energyLimitID']   = $this->FindVarByIdent('ctl_energy_limit') ?: 0;
        $fn['chargingStateID'] = $this->FindVarByIdent('charging_active') ?: 0;
        // 1.11: Ladestatus und Fehlercode als Referenzfelder, damit das EMS sie automatisch verbindet statt
        // über eigene Eingabefelder (Variablen-ID, 0 = nicht vorhanden). stateID: herstellerspezifischer
        // Ladestatus (Wertebedeutung je Hersteller, siehe Variablenprofil `CHB.*State`). errorCodeID: nur
        // DaheimLader, Fox ESS und CHARX melden einen Fehlercode (Bitfeld bzw. Zahl, 0 = kein Fehler).
        $fn['stateID']     = $this->FindVarByIdent('state') ?: 0;
        $fn['errorCodeID'] = $this->FindVarByIdent('error_code') ?: 0;
        // 1.12: Variable „Plan (was als Nächstes passiert)“ — von außen per CHUB_SetPlanInfo() befüllt.
        $fn['planInfoID'] = $this->FindVarByIdent('control_plan') ?: 0;
        // 1.13: failsafeSec bleibt bei ChargerHub überall 0 (kein Rückfall, der an ausbleibende Sollwerte des
        // Konsumenten gekoppelt ist). Beim Alfen erneuert ChargerHub einen eigenen Sollwert selbst vor Ablauf der
        // Gültigkeit (REFRESH_BELOW_S); dadurch würde ein ausgefallenes EMS NICHT zum Rückfall führen, und die an der Box
        // eingestellte Gültigkeitsdauer kennt das Modul nicht. Eine erfundene Zahl wäre falscher als 0. Gilt nur für Fremdmodule
        // als Voraussetzung zum Schreiben; ChargerHub selbst bleibt ein bekanntes Modul des EMS.
        $fn['failsafeSec'] = 0;
        // 1.14: Gruppenname, vom Nutzer gesetzt (leer = keine Gruppe). Nur zum Zusammenfassen in der Darstellung.
        $fn['groupName'] = mb_substr(trim($this->ReadPropertyString('GroupName')), 0, 60);
        // 1.16: false = Energiezähler ist hochgerechnet (SUITE.md energyMeasured). Fehlt das Feld, gilt ein echter Zählerstand.
        if ($estimated) {
            $fn['energyMeasured'] = false;
        }
        // 1.15: Messung der Ladegeschwindigkeit. calibrating = true, solange sie läuft (ein Regler fasst die Wallbox dann nicht
        // an). measuredMaxPowerW/measuredPhases/measuredAt: letztes Ergebnis für das angesteckte Fahrzeug, 0 = unbekannt
        // (gelöscht beim Abstecken). measuredPhases ist eine Schätzung aus der Messung, nicht vom Gerät gemeldet.
        $fn['calibrating']       = $this->ReadAttributeBoolean('Calibrating');
        $fn['measuredMaxPowerW'] = $this->ReadAttributeInteger('MeasuredMaxPowerW');
        $fn['measuredPhases']    = $this->ReadAttributeInteger('MeasuredPhases');
        $fn['measuredAt']        = $this->ReadAttributeInteger('MeasuredAt');
        // 1.15: geplante Ladefenster von außen (CHUB_SetPlanWindows), nur noch nicht beendete und nicht abgelaufene.
        $pwUntil = $this->ReadAttributeInteger('PlanWindowsUntil');
        $pw = ($pwUntil > 0 && time() > $pwUntil) ? [] : (json_decode($this->ReadAttributeString('PlanWindows'), true) ?: []);
        $nowTs = time();
        $fn['planWindows'] = array_values(array_filter((array)$pw, fn ($w) => is_array($w) && (int)($w['to'] ?? 0) > $nowTs));
        // 1.6 (EMS-Anfrage 20.09.2026): Phasenangaben nur, wenn das Gerät sie
        // selbst gemeldet hat. Fehlt ein Feld, ist der Wert UNBEKANNT — nie als
        // 3 oder „nicht umschaltbar" deuten. phases: aktuell genutzte Phasen
        // (1 oder 3); phasesSwitchable: Gerät kann zwischen 1 und 3 umschalten.
        $devPhases = $this->ReadAttributeInteger('DevicePhases');
        if ($devPhases > 0) {
            $fn['phases'] = $devPhases;
        }
        $devSwitch = $this->ReadAttributeInteger('DevicePhaseSwitch');
        if ($devSwitch >= 0) {
            $fn['phasesSwitchable'] = ($devSwitch === 1);
        }
        return [$fn];
    }

    private function GetDriver()
    {
        $key = $this->ReadPropertyString('Manufacturer');
        if ($this->driver !== null && $this->driverKey === $key) {
            return $this->driver;
        }
        $class = self::DRIVERS[$key] ?? self::DRIVERS['keba'];
        $this->driver = new $class();
        $this->driverKey = $key;
        return $this->driver;
    }

    // Halbautomatisch per Knopf im Formular (Dietmar, 19.09.2026, Vorlage
    // MeterHub): legt eine Brücke am gewählten nativen ModBus-Gateway an bzw.
    // verwendet eine vorhandene wieder und trägt sie ins offene Formular ein
    // (Nutzer klickt danach "Übernehmen"). NIE in ApplyChanges()/
    // GetConfigurationForm() anlegen — nur auf ausdrücklichen Klick.
    public function CreateBridge(int $gatewayId): string
    {
        if ($gatewayId <= 0 || !@IPS_InstanceExists($gatewayId)) {
            return CHUB_Text::t('⚠️ Please select the native ModBus gateway above first.');
        }
        if ((@IPS_GetInstance($gatewayId)['ModuleInfo']['ModuleID'] ?? '') !== self::MODBUS_GATEWAY_GUID) {
            return CHUB_Text::t('⚠️ The selected instance is not a native ModBus gateway.');
        }
        $bridgeId = 0;
        foreach (@IPS_GetInstanceListByModuleID(self::BRIDGE_GUID) ?: [] as $iid) {
            if ((int)(@IPS_GetInstance($iid)['ConnectionID'] ?? 0) === $gatewayId) {
                $bridgeId = $iid;
                break;
            }
        }
        $reused = $bridgeId > 0;
        if (!$reused) {
            $bridgeId = IPS_CreateInstance(self::BRIDGE_GUID);
            IPS_SetName($bridgeId, CHUB_Text::t('ChargerHub Bridge (%s)', IPS_GetName($gatewayId)));
            IPS_SetParent($bridgeId, IPS_GetParent($this->InstanceID));
            IPS_ConnectInstance($bridgeId, $gatewayId);
            IPS_ApplyChanges($bridgeId);
        }
        $this->UpdateFormField('BridgeInstanceID', 'value', $bridgeId);
        return $reused
            ? CHUB_Text::t('✅ Existing bridge #%d reused and selected — now click “Apply” below.', $bridgeId)
            : CHUB_Text::t('✅ Bridge #%d created and selected — now click “Apply” below.', $bridgeId);
    }

    // Sendeweg des Symbox-Gateway-Modus über die eigene Brücken-Instanz
    // (ChargerHubBridge, Vertrag verbundweit mit MeterHub/InverterHub): fehlt
    // die Brücke oder ist keine gewählt, still '' liefern — Gateway-Weg nicht
    // verfügbar, Direkt-Weg unberührt. Fehlgrund aus "error" wird einmalig je
    // Wechsel ins Meldungsprotokoll geschrieben.
    private function ForwardViaBridge(string $payload): string
    {
        $bridgeId = $this->ReadPropertyInteger('BridgeInstanceID');
        if ($bridgeId <= 0 || !@IPS_InstanceExists($bridgeId) || !function_exists('CHUBB_Forward')) {
            $this->LogBridgeError('no_bridge');
            return '';
        }
        $reply = json_decode((string)CHUBB_Forward($bridgeId, $payload), true);
        if (!is_array($reply) || empty($reply['ok'])) {
            $this->LogBridgeError((string)($reply['error'] ?? 'unknown_error'));
            return '';
        }
        $this->LogBridgeError('');
        $raw = base64_decode((string)($reply['data'] ?? ''), true);
        return $raw === false ? '' : $raw;
    }

    private function LogBridgeError(string $reason): void
    {
        if ($reason === $this->ReadAttributeString('LastBridgeError')) {
            return;
        }
        $this->WriteAttributeString('LastBridgeError', $reason);
        if ($reason !== '') {
            $this->LogMessage(CHUB_Text::t('Symbox gateway: gateway path not available (%s).', $reason === 'unknown_error' ? CHUB_Text::t('unknown error') : $reason), KL_WARNING);
        }
    }

    private function GetModbusClient(): CHUB_ModbusTcpClient
    {
        if ($this->ReadPropertyString('Manufacturer') === 'openwb') {
            return new CHUB_OpenWBHttpClient(
                $this->EffHost(),
                $this->ReadPropertyInteger('OpenWBHttpPort'),
                $this->ReadPropertyInteger('OpenWBChargePointID'),
                $this->ReadPropertyBoolean('OpenWBHTTPS'),
                $this->ReadAttributeString('OpenWBToken') !== '' ? $this->ReadAttributeString('OpenWBToken') : $this->ReadPropertyString('OpenWBBearerToken'),
                (float)max(2, min(30, $this->ReadPropertyInteger('OpenWBTimeoutSec') ?: 8))
            );
        }
        // ASCII (ABL) geht IMMER über den direkten Socket-Weg — das native
        // Symcon-Gateway kennt laut eigener Doku kein ASCII-Framing (siehe
        // CHUB_ModbusGatewayClient-Klassenkommentar), unabhängig vom
        // gewählten Verbindungsweg.
        if (in_array($this->ReadPropertyString('Manufacturer'), self::ASCII_MANUFACTURERS, true)) {
            return new CHUB_ModbusAsciiClient(
                $this->EffHost(),
                $this->ReadPropertyInteger('Port'),
                $this->ReadPropertyInteger('UnitId')
            );
        }
        if ($this->ReadPropertyString('ConnectionType') === 'gateway') {
            // CHUB_ModbusGatewayClient ist keine IPSModule-Instanz und kann
            // SendDataToParent() daher nicht selbst aufrufen — Callback aus
            // diesem (IPSModule-)Kontext übergeben.
            $gw = new CHUB_ModbusGatewayClient(
                $this->EffHost(),
                $this->ReadPropertyInteger('Port'),
                $this->ReadPropertyInteger('UnitId'),
                fn ($payload) => $this->ForwardViaBridge($payload)
            );
            $gw->logger = fn (string $text) => $this->LogMessage($text, KL_WARNING);
            return $gw;
        }
        $client = new CHUB_ModbusTcpClient(
            $this->EffHost(),
            $this->ReadPropertyInteger('Port'),
            $this->ReadPropertyInteger('UnitId')
        );
        $client->persistent = $this->ReadPropertyBoolean('PersistentConnection');
        return $client;
    }

    public function GroupActive(string $propName): bool
    {
        try {
            return $this->ReadPropertyBoolean($propName);
        } catch (Throwable $e) {
            return false;
        }
    }

    public function GetVarValue(string $ident)
    {
        $vid = $this->FindVarByIdent($ident);
        return $vid ? GetValue($vid) : null;
    }

    // Statuszeile ganz oben. 104 ist in JEDEM Verbindungsweg neutral (Mstaudi-
    // Feedback über MeterHub, 20.09.2026): die Zeile folgt dem GESPEICHERTEN
    // Stand und lässt sich im offenen Formular nicht live umschalten — ein
    // Wechsel Symbox -> Direkt zeigte sonst weiter "Brücke eintragen". 201 nennt
    // nur bei gespeichertem Gateway-Modus die Brücke.
    private function ConfigurationStatus(): array
    {
        $gateway = $this->ReadPropertyString('ConnectionType') === 'gateway';
        return [
            ['code' => 104, 'icon' => 'inactive', 'caption' => 'Please set up the connection.'],
            ['code' => 102, 'icon' => 'active', 'caption' => 'Connection active.'],
            ['code' => 201, 'icon' => 'error', 'caption' => $gateway
                ? 'Connection error – no response through the bridge: check the bridge and the ModBus gateway (unit ID = DeviceID at the gateway).'
                : 'Connection error – wallbox not reachable.'],
        ];
    }

    // Sichtbarer Hinweis im Formular, wenn der go-e-Treiber eine vertauschte Wortreihenfolge erkannt hat
    // und nicht ausgleicht (Merker 'goe_order_mismatch', siehe GoeChargerDriver::detectWordOrder()).
    private function GoeOrderHintItems(): array
    {
        if ($this->ReadPropertyString('Manufacturer') !== 'goe'
            || $this->ReadPropertyBoolean('GoeWordSwap')
            || !$this->GetDriverFlag('goe_order_mismatch')) {
            return [];
        }
        return [[
            'type'    => 'Label',
            'name'    => 'GoeOrderHint',
            'caption' => '⚠️ go-e: The device sends 32-bit values (voltage, current, power, energy) with swapped word order. These values are therefore NOT adopted. Fix on the device: in the go-e app under Settings → API settings switch off “Swap registers” and “Swap bytes” (default; API keys msr and msb). If you cannot change that: set “Force swapped word order” in the “Data points” panel below.',
        ]];
    }

    public function GetConfigurationForm()
    {
        // Abgleich mit Geschwister-Instanzen hier statt in ApplyChanges: beim Neuladen sind die anderen Instanzen dort evtl.
        // noch nicht geladen (Store-Review-Checkliste 27). Das Ausblenden gilt unabhängig vom Verbindungszustand.
        $this->AdoptDismissFromSibling();
        $driver = $this->GetDriver();

        $groupItems = [['type' => 'Label', 'caption' => 'LINKSTATUS', 'name' => 'LinkVehicleStatus']];
        foreach ($driver->getOptionalGroups() as $propName => $group) {
            $groupItems[] = [
                'type'    => 'CheckBox',
                'name'    => $propName,
                'caption' => $group['caption'],
            ];
        }
        foreach ($this->GoeOrderHintItems() as $hintItem) {
            array_unshift($groupItems, $hintItem);
        }
        if ($this->DriverHasPlugState($driver)) {
            $groupItems[] = ['type' => 'CheckBox', 'name' => 'PlugTimes', 'caption' => '🆕 Plugged-in/unplugged time (detected by the module while reading)'];
            $groupItems[] = ['type' => 'Label', 'caption' => 'The wallbox does not report times. ChargerHub derives them from the change of “Vehicle connected” (accuracy = read interval). The state seen first does not set a time; until the first observed change it shows 1970 (empty).'];
        }
        // Zwei-Regler-Schutz (siehe Create): Auswahlfeld „Wer regelt?", wird
        // über CHUB_GetFunctions als 'managedBy' gemeldet. Nur die für den
        // gewählten Hersteller sinnvollen Werte anbieten. Eigenes Panel
        // "Steuerungshoheit & Sicherheit" zusammen mit MaxCurrent (siehe
        // unten) — beides Steuer-/Sicherheitsfelder, gehört weder zu
        // "Verbindung" noch zu "Datenpunkte" (Layout-Konvention Verbund).
        $managedByOptions = [];
        foreach ($this->ManagedByAllowed() as $key) {
            $managedByOptions[] = ['caption' => self::MANAGEDBY_LABELS[$key], 'value' => $key];
        }

        // Kandidaten für den weichen Dubletten-Marker (EMS/MeterHub-
        // Abstimmung, 13.09.2026): andere ChargerHub-Instanzen (nicht sich
        // selbst) plus OCPPHub-Ladepunkte. Reine Anzeige-/Auswahlhilfe im
        // Formular — die eigentliche Zuordnung ist nur der gespeicherte
        // "quelle:InstanceID"-Schlüssel, hier nur menschenlesbar aufbereitet.
        $duplicateOfOptions = [['caption' => '— None (default) —', 'value' => '']];
        foreach (@IPS_GetInstanceListByModuleID(self::CHARGERHUB_GUID) ?: [] as $iid) {
            if ($iid === $this->InstanceID) {
                continue;
            }
            $duplicateOfOptions[] = ['caption' => 'ChargerHub: ' . IPS_GetName($iid) . ' (' . (@IPS_GetProperty($iid, 'Host') ?: '?') . ')', 'value' => "chargerhub:$iid"];
        }
        foreach (@IPS_GetInstanceListByModuleID(self::OCPPHUB_LADEPUNKT_GUID) ?: [] as $iid) {
            $duplicateOfOptions[] = ['caption' => 'OCPPHub: ' . IPS_GetName($iid), 'value' => "ocpphub:$iid"];
        }
        // Ist der gespeicherte Wert (noch) nicht unter den Kandidaten (z. B.
        // Zielinstanz zwischenzeitlich gelöscht), trotzdem als Option
        // anbieten — sonst zeigt das Select-Feld kommentarlos den ersten
        // Eintrag an, obwohl gespeichert etwas anderes steht.
        $currentKey = $this->ReadPropertyString('DuplicateOfKey');
        if ($currentKey !== '' && !in_array($currentKey, array_column($duplicateOfOptions, 'value'), true)) {
            $duplicateOfOptions[] = ['caption' => CHUB_Text::t('⚠️ Saved, but not found any more (%s)', $currentKey), 'value' => $currentKey];
        }

        $openWB = $this->ReadPropertyString('Manufacturer') === 'openwb';
        $form = [
            'elements' => [
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => CHUB_Text::t('📖  Documentation & help (version %s)', self::VERSION),
                    'expanded' => false,
                    'items'    => [
                        ['type' => 'Label', 'caption' => 'ChargerHub reads and controls wallboxes from several manufacturers via Modbus TCP, or via openWB Primary simpleAPI (HTTP). Select the manufacturer, enter the IP address/hostname and activate the data point groups.'],
                        ['type' => 'Label', 'caption' => '• openWB software2: connect ONLY to the Primary, never directly to a Pro that is controlled by the Primary. Select an explicit chargepoint ID (often 0, but verify in the openWB status page). Default is read-only: openWB Primary continues to handle PV, safety and phase switching. Optional NRG EMS control writes instant/stop mode and instant current through the Primary only, after explicit authorization.'],
                        ['type' => 'Label', 'caption' => '⚠️ The register addresses of the drivers come from the manufacturers’ public documentation but have not yet been verified on real hardware. After the initial setup please check the values against the real wallbox before the control (charging enable/current limit) is used productively.'],
                        ['type' => 'Label', 'caption' => '• KEBA KeContact P30/P40: default unit ID 255, port 502.'],
                        ['type' => 'Label', 'caption' => '• Alfen Eve Single/Double Pro-line: default unit ID 1, port 502. Only socket 1 is served.'],
                        ['type' => 'Label', 'caption' => '• Heidelberg Energy Control: default unit ID 1, port 502.'],
                        ['type' => 'Label', 'caption' => '• go-eCharger Gemini/HOME+: default unit ID 1, port 502. Modbus must first be activated via the go-e app/HTTP API; firmware 60.3 swapped the byte order (switch “Byte order swapped”, fixed since 60.4). Attention: if a go-e Controller already controls the wallbox itself (load management/surplus charging), do not additionally control it from here (two-controller conflict) — see the marking under “Control authority & safety”.'],
                        ['type' => 'Label', 'caption' => '• 🆕 ABL eMH1/eMH2/eMH3: no binary Modbus TCP but Modbus ASCII — needs a plain RS485-to-Ethernet converter (not a protocol gateway), default port usually 502 or freely selectable at the converter. No energy meter in this protocol — “Charging power” is an estimate from the three phase currents, “Total energy” a software count integrated from it, not a real measurement (may differ from a real meter). Charging enable/current limit share the same register (duty cycle principle according to IEC 61851-1).'],
                        ['type' => 'Label', 'caption' => '• 🆕 DaheimLader (Smart/Touch/Smart PRO/Touch PRO/Business PRO): default unit ID 255, port 502. Phase switching and RFID card readout according to the manufacturer only on the PRO models — on non-PRO devices the corresponding variables stay empty. According to the evcc template, “Nachladen” must be activated in the device settings of the Smart and “RSDA” on the Touch. If the box does not start via the charging command (register 95), the charging enable via the current limit (register 91, like evcc) in the panel “Control authority & safety” may help.'],
                        ['type' => 'Label', 'caption' => '• 🆕🧪 Phoenix Contact CHARX SEC-3xxx (charging controller): EXPERIMENTAL, not yet confirmed on real hardware. Unit ID 1, port 502. Activate the Modbus server in the controller’s WBM and open port 502. Charging enable and current limit run via register x301 (as with evcc: enable = current 6-80 A, lock = 0). Set “Maximum connection current” in the settings below to the maximum current configured in the controller, otherwise the default value limits it. One charge point per instance: “Charge point number” = x of the start address (1000 = 1, 2000 = 2 …). It is better to assign start addresses permanently in the WBM, “automatic” can change after a restart.'],
                        ['type' => 'Label', 'caption' => '• 🆕🧪 Peblar Home/Home Plus/Business (also ChargeLine): EXPERIMENTAL, not yet confirmed on real hardware. Default unit ID 255, port 502. Firmware 1.6 or newer; activate the Modbus server in the charge point’s web interface and set the smart charging strategies to “Standard”. Charging enable “Off” sets the Modbus current limit to 0 (no separate enable register). Phase switching only on devices with an independent relay.'],
                        ['type' => 'Label', 'caption' => '• 🆕 Fox ESS EV Charger (models A/L/C): default unit ID 1, port 502. Phase switching only takes effect if an external phase switching box is connected.'],
                        ['type' => 'Label', 'caption' => '🛡️ “Control authority & safety” (further down) determines WHO may switch this wallbox and, if needed, marks technical duplicates (the same wallbox through two modules). There are two additional functions for scripts: CHUB_SetActive($id, bool) switches measuring AND control completely off/on (e.g. for a duplicate that should no longer run at all), CHUB_ClearForceLock($id) releases a stuck forced-off lock on the go-eCharger (symptom: the wallbox reacts to NOTHING any more, not even to the manufacturer app).'],
                        ['type' => 'Label', 'caption' => '🔗 Symbox gateway (built-in RS485 port): select the connection method “Symbox gateway”, select the native ModBus gateway, click “Create bridge and connect”, “Apply”. The unit ID is set at the gateway (“DeviceID”), one bridge serves exactly ONE unit ID — several wallboxes with different unit IDs each need their own gateway and their own bridge. Reading works, writing (charging enable/current limit) is still untested. Modbus ASCII (ABL) always runs directly.'],
                        ['type' => 'Label', 'caption' => '🆕 Variable profiles changed manually in the console are no longer reset automatically from now on. ⚠️ For variables with a meaning across the suite (e.g. energy_total) a profile change can affect other modules — MeterHub, for example, looks for meters by the profile suffix, Dashboard/EMS partly rely on the default scaling. Only change them if ChargerHub runs standalone or the effect is known.'],
                    ],
                ],
                ['type' => 'CheckBox', 'name' => 'Active', 'caption' => 'Communication active'],
                [
                    'type'    => 'Select',
                    'name'    => 'Manufacturer',
                    'caption' => 'Wallbox manufacturer',
                    'onChange' => 'IPS_RequestAction($id, "ManufacturerChanged", $Manufacturer);',
                    'options' => [
                        ['label' => '— please select —',                'value' => ''],
                        ['label' => 'openWB Primary (software2, HTTP simpleAPI)', 'value' => 'openwb'],
                        ['label' => 'KEBA (KeContact P30/P40)',        'value' => 'keba'],
                        ['label' => 'Alfen (Eve Single/Double Pro-line)', 'value' => 'alfen'],
                        ['label' => 'Heidelberg Energy Control',       'value' => 'heidelberg'],
                        ['label' => 'go-eCharger (Gemini/HOME+)',      'value' => 'goe'],
                        ['label' => '🆕 ABL (eMH1/eMH2/eMH3, Modbus ASCII)', 'value' => 'abl'],
                        ['label' => '🆕 DaheimLader (Smart/Touch/PRO series)', 'value' => 'daheimlader'],
                        ['label' => '🆕 Fox ESS EV Charger (A/L/C)', 'value' => 'foxess'],
                        ['label' => '🆕🧪 Peblar (Home/Home Plus/Business, experimental)', 'value' => 'peblar'],
                        ['label' => '🆕🧪 Phoenix Contact CHARX SEC-3xxx (experimental)', 'value' => 'charx'],
                    ],
                ],
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '🎛️  Operation',
                    'expanded' => true,
                    'items'    => $this->ControlPanelItems(),
                ],
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '🔌  Connection',
                    'expanded' => true,
                    'items'    => [
                        [
                            'type'    => 'Select',
                            'name'    => 'ConnectionType',
                            'caption' => '🆕 Connection method',
                            'visible' => !$openWB,
                            'options' => [
                                ['caption' => 'Direct (own TCP connection, default)', 'value' => 'direct'],
                                ['caption' => 'Symbox gateway (built-in RS485 port, read only)', 'value' => 'gateway'],
                            ],
                            'onChange' => 'IPS_RequestAction($id, "ConnectionTypeChanged", $ConnectionType);',
                        ],
                        ['type' => 'Label', 'caption' => 'ℹ️ Via the search (module “ChargerHub Search”) host/port/unit ID are filled in automatically when the instance is created — entering them by hand is only necessary if the instance was created manually or the wallbox’s IP address was changed.', 'name' => 'DirectHintLabel', 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') !== 'gateway'],
                        ['type' => 'ValidationTextBox', 'name' => 'Host', 'caption' => 'IP address or hostname', 'validate' => '^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$', 'visible' => $openWB || $this->ReadPropertyString('ConnectionType') !== 'gateway'],
                        ['type' => 'NumberSpinner', 'name' => 'Port', 'caption' => 'TCP port', 'minimum' => 1, 'maximum' => 65535, 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') !== 'gateway'],
                        ['type' => 'NumberSpinner', 'name' => 'UnitId', 'caption' => 'Unit ID', 'minimum' => 1, 'maximum' => 255, 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') !== 'gateway'],
                        ['type' => 'NumberSpinner', 'name' => 'OpenWBChargePointID', 'caption' => 'openWB chargepoint ID (status page; zero-based)', 'minimum' => -1, 'maximum' => 255, 'visible' => $openWB],
                        ['type' => 'NumberSpinner', 'name' => 'OpenWBHttpPort', 'caption' => 'Primary HTTP(S) port (80 or 443)', 'minimum' => 1, 'maximum' => 65535, 'visible' => $openWB],
                        ['type' => 'CheckBox', 'name' => 'OpenWBHTTPS', 'caption' => 'Use HTTPS (verify server certificate)', 'visible' => $openWB],
                        ['type' => 'NumberSpinner', 'name' => 'OpenWBTimeoutSec', 'caption' => '🆕 HTTP timeout (seconds)', 'minimum' => 2, 'maximum' => 30, 'suffix' => 's', 'visible' => $openWB],
                        ['type' => 'Label', 'name' => 'OpenWBTimeoutSecHint', 'caption' => 'How long ChargerHub waits for an answer from the openWB Primary. Default 8 s. After an update (for example to openWB 2.4) the Primary may answer slower; if the status shows “HTTP request timed out”, raise the value.', 'visible' => $openWB],
                        ['type' => 'PasswordTextBox', 'name' => 'OpenWBBearerToken', 'caption' => 'Bearer token (optional; requires HTTPS)', 'visible' => $openWB],
                        ['type' => 'Button', 'name' => 'OpenWBTokenButton', 'caption' => 'Store token (field is cleared afterwards; an empty field deletes the stored token)', 'onClick' => 'echo CHUB_SetOpenWBToken($id, $OpenWBBearerToken);', 'visible' => $openWB],
                        ['type' => 'Label', 'name' => 'OpenWBInfoLabel', 'caption' => 'Only the openWB Primary address belongs here (NOT the Pro). A Bearer token is never sent over plain HTTP. The chargepoint ID must be explicitly selected; automatic selection is deliberately disabled.', 'visible' => $openWB],
                        ['type' => 'Label', 'name' => 'HostStatusLabel', 'caption' => $this->HostStatusLine(), 'visible' => $this->HostStatusLine() !== ''],
                        ['type' => 'NumberSpinner', 'name' => 'ChargePointNo', 'caption' => '🆕 Charge point number (CHARX only; 1000 = no. 1, 2000 = no. 2 …)', 'minimum' => 1, 'maximum' => 48, 'visible' => $this->ReadPropertyString('Manufacturer') === 'charx'],
                        // Feld-Sichtbarkeit statt nur Warntext (Fund/Fix MeterHub, 18.09.2026):
                        // Host/Port/Unit ID sehen sonst wie benutzbar aus, greifen im
                        // Symbox-Modus aber gar nicht — die Unit-ID sitzt stattdessen an der
                        // uebergeordneten Gateway-Splitter-Instanz (Property "DeviceID").
                        ['type' => 'SelectInstance', 'name' => 'GatewayPick', 'caption' => 'ModBus gateway to the device', 'moduleID' => self::MODBUS_GATEWAY_GUID, 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') === 'gateway'],
                        ['type' => 'Button', 'name' => 'CreateBridgeButton', 'caption' => 'Create bridge and connect', 'onClick' => 'echo CHUB_CreateBridge($id, $GatewayPick);', 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') === 'gateway'],
                        ['type' => 'SelectInstance', 'name' => 'BridgeInstanceID', 'caption' => 'NRG-Stack bridge to the ModBus gateway', 'moduleID' => self::BRIDGE_GUID, 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') === 'gateway'],
                        ['type' => 'Label', 'caption' => '🔗 Select the gateway, “Create bridge and connect”, apply. Unit ID = “DeviceID” at the gateway; one bridge = exactly one unit ID.', 'name' => 'GatewayHintLabel', 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') === 'gateway'],
                        ['type' => 'Label', 'caption' => '⚠️ Reading works, writing (charging enable/current limit) is still untested.', 'name' => 'GatewayWarnLabel', 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') === 'gateway'],
                        ['type' => 'Label', 'caption' => 'LINKSTATUS', 'name' => 'LinkBridgeStatus', 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') === 'gateway'],
                    ],
                ],
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '⏱️  Polling',
                    'expanded' => false,
                    'items'    => [
                        ['type' => 'NumberSpinner', 'name' => 'IntervalFast', 'caption' => 'Read interval (seconds)', 'minimum' => 2, 'maximum' => 300, 'suffix' => 's'],
                        ['type' => 'CheckBox', 'name' => 'ArchiveVariables', 'caption' => '🆕 Archive variables (history; needed for charging sessions and costs in the Dashboard)'],
                        ['type' => 'Label', 'caption' => 'Default: off. Only the measured values and counters of this instance are archived. ℹ️ Other NRG-Stack modules need archived values: the Dashboard (history charts, charging sessions, costs) and the MigrationsHub for a later device change. Switching on takes effect at the next apply.'],
                        ['type' => 'CheckBox', 'name' => 'DisableArchiving', 'caption' => 'Disable archiving (this instance archives as before)', 'visible' => $this->ReadAttributeBoolean('ArchiveLegacyOn')],
                        ['type' => 'Label', 'caption' => 'Only visible on instances that already archived before this setting existed. Values that are already actively archived are switched off at the next apply, their previous history stays in the archive. ⚠️ Only switch off if ChargerHub runs standalone: Dashboard history charts, charging sessions and a later device change may need archived history.', 'visible' => $this->ReadAttributeBoolean('ArchiveLegacyOn')],
                    ],
                ],
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '🛡️  Control authority & safety',
                    'expanded' => true,
                    'items'    => [
                        ['type' => 'Select', 'name' => 'ManagedBy', 'caption' => '🆕 Who controls this charge point?', 'options' => $managedByOptions],
                        ['type' => 'Label', 'caption' => 'openWB: “Other” means the Primary controls charging (recommended). NRG EMS commands are possible ONLY if “EMS” is selected here AND “Enable NRG EMS commands” is checked under Data points. These commands switch the Primary into instant/stop mode; they override its PV strategy. Use only after intentionally transferring charging policy to NRG EMS.', 'visible' => $openWB],
                        ['type' => 'Select', 'name' => 'DuplicateOfKey', 'caption' => '🆕 This wallbox is the same device as …', 'options' => $duplicateOfOptions, 'onChange' => 'IPS_RequestAction($id, "DuplicateOfKeyChanged", $DuplicateOfKey);'],
                        ['type' => 'Label', 'caption' => 'LINKSTATUS', 'name' => 'LinkDuplicateStatus'],
                        ['type' => 'Label', 'caption' => 'Only set if the same physical wallbox already runs through another instance (ChargerHub or OCPPHub). Affects ONLY the counting — EMS/Dashboard/MeterHub then skip this instance in totals/sessions/power in favour of the selected one. Who actually CONTROLS the wallbox is still decided solely by “Who controls this charge point?” above — an instance can therefore be marked as a duplicate AND be the active controller at the same time. For a complete stop (measuring AND control) there is also CHUB_SetActive().'],
                        ['type' => 'ValidationTextBox', 'name' => 'GroupName', 'caption' => '🆕 Group (optional)'],
                        ['type' => 'Label', 'name' => 'GroupNameHint', 'caption' => 'A free name such as “Garage” or “Charging park”. Charge points with the same name are shown together under one node in the Dashboard energy flow (a click opens the individual charge points). Only for display: measuring and control stay unchanged. Empty = no group.'],
                        ['type' => 'CheckBox', 'name' => 'DemoMode', 'caption' => '🆕 Demo mode (control disabled, display only)'],
                        ['type' => 'Label', 'caption' => 'For publicly accessible demo instances (e.g. a module presentation with its own login): disables switches/sliders for charging enable, current limit etc. in the console/WebFront AND additionally rejects control commands on the server side — measured values remain visible as usual. Do not activate for real operation.'],
                        ['type' => 'Label', 'caption' => '⚠️ Two-controller warning: if something else already controls this wallbox — go-e Controller, load management, Tibber Grid Rewards, a §14a control OR OCPPHub/another OCPP backend on the SAME physical wallbox —, an energy management system must not write charging enable/current limit in parallel (both controllers would otherwise overwrite each other). Particularly important for the go-eCharger: our charging enable “Off” sets FORCE_STATE=1 (forced off) on the device — this then hard-blocks EVERY other channel (app, OCPP backend) until it is released here again. Enter here who has the authority: for everything except “Nobody” and “Energy management (EMS)” the EMS holds back and only reads along; when switching from “Nobody” to another value ChargerHub automatically releases a previously set forced-off lock.'],
                        ['type' => 'Select', 'name' => 'DaheimEnableVia', 'caption' => '🆕 Charging enable (DaheimLader only)', 'visible' => $this->ReadPropertyString('Manufacturer') === 'daheimlader', 'options' => [
                            ['caption' => 'Via charging command, register 95 (default, according to the manufacturer PDF)', 'value' => 'cmd'],
                            ['caption' => 'Via current limit, register 91 (like evcc; lock = 0.1 A)', 'value' => 'limit'],
                        ]],
                        ['type' => 'CheckBox', 'name' => 'PersistentConnection', 'caption' => '🆕 Persistent connection instead of reconnecting for every access', 'visible' => !$openWB && $this->ReadPropertyString('ConnectionType') !== 'gateway'],
                        ['type' => 'Label', 'caption' => 'By default ChargerHub reconnects for every read/write access and disconnects again immediately afterwards. Some wallboxes (observed with a DaheimLader Touch PRO) do not tolerate this: the device acknowledges write commands but they have no effect. If a very long read interval helps, this option usually helps too — try it if control commands remain ineffective despite confirmation.'],
                        ['type' => 'CheckBox', 'name' => 'WriteLog', 'caption' => '🆕 Log write commands in the message log (troubleshooting)'],
                        ['type' => 'NumberSpinner', 'name' => 'MaxCurrent', 'caption' => 'Maximum connection current (A)', 'minimum' => 6, 'maximum' => 63, 'suffix' => 'A'],
                        ['type' => 'Label', 'caption' => 'Supply line/fuse of this charge point — hard upper limit for every current limit written through this module (in addition to the wallbox’s hardware limit), regardless of what an EMS requests.'],
                        ['type' => 'Label', 'caption' => 'LINKSTATUS', 'name' => 'LinkEmsStatus'],
                        ['type' => 'CheckBox', 'name' => 'EnableSurplusCharging', 'caption' => '🆕 Control surplus charging myself (fallback without an EMS only)', 'visible' => !$openWB],
                        ['type' => 'Label', 'caption' => 'Only effective if “Who controls?” above is set to “Nobody” AND no active EMS is installed AND exactly one ChargerHub instance is active (with several wallboxes please use the EMS for coordination) AND a MeterHub meter at the grid connection point delivers a real-time value. If an EMS is active it always has priority — this option then automatically does not take effect. A visible status (active/why not) appears as its own variable “Surplus charging” as soon as this option is ticked.'],
                        ['type' => 'Label', 'caption' => 'LINKSTATUS', 'name' => 'LinkGridStatus'],
                        // Kommt der Netzzähler automatisch (MeterHub-Vertrag) und ist das Feld leer,
                        // bleibt das Eingabefeld eingeklappt (SUITE.md 21.09.2026): der Wert wird NIE
                        // ins Feld geschrieben, sonst würde „Übernehmen“ ihn als eigene Wahl speichern.
                        ['type' => 'ExpansionPanel', 'name' => 'SurplusMeterOverridePanel', 'caption' => '✏️  Use a different grid meter instead', 'expanded' => !$this->GridMeterIsAutomatic(), 'items' => [
                            ['type' => 'SelectInstance', 'name' => 'SurplusMeterID', 'caption' => 'Grid connection point meter (empty = automatic via the MeterHub contract; MeterHub meter or “Virtual meter”)', 'validModules' => [self::METERHUB_GUID, self::METERHUBVIRTUAL_GUID]],
                            ['type' => 'Label', 'caption' => 'Or without MeterHub: the grid power directly from a variable (e.g. filled via MQTT). It takes priority over the meter above. If the value is older than the permitted age or invalid, surplus charging stops a running charge instead of continuing with a frozen value; it starts again as soon as current values arrive.'],
                            ['type' => 'SelectVariable', 'name' => 'SurplusGridVarID', 'caption' => 'Grid power (variable)'],
                            ['type' => 'Select', 'name' => 'SurplusGridSign', 'caption' => 'Sign of the variable', 'options' => [
                                ['caption' => '+ = grid import, − = feed-in (like MeterHub)', 'value' => 'import'],
                                ['caption' => '+ = feed-in, − = grid import', 'value' => 'export'],
                            ]],
                            ['type' => 'Select', 'name' => 'SurplusGridUnit', 'caption' => 'Unit of the variable', 'options' => [
                                ['caption' => 'Watt (W)', 'value' => 'W'],
                                ['caption' => 'Kilowatt (kW)', 'value' => 'kW'],
                            ]],
                            ['type' => 'NumberSpinner', 'name' => 'SurplusGridMaxAgeSec', 'caption' => 'Maximum age of the value', 'minimum' => 5, 'maximum' => 600, 'suffix' => 's'],
                        ]],
                        ['type' => 'NumberSpinner', 'name' => 'StorageSharePercent', 'caption' => '🆕 Share for storage (%)', 'minimum' => 0, 'maximum' => 100, 'suffix' => '%'],
                        ['type' => 'NumberSpinner', 'name' => 'BatteryCapacityKWh', 'caption' => '🆕 Storage capacity (kWh, 0 = no storage/unknown)', 'minimum' => 0, 'maximum' => 200, 'digits' => 1, 'suffix' => 'kWh'],
                        ['type' => 'Label', 'caption' => 'LINKSTATUS', 'name' => 'LinkBatteryStatus'],
                        ['type' => 'Label', 'caption' => 'Only for the phase switching wait time: the more free storage capacity (capacity × (100 % − SOC), SOC via InverterHub) is currently left, the longer it may be observed before the number of phases changes during a running charge — a change then effectively costs nothing, the surplus simply keeps charging the storage in the meantime. 0 = fixed base wait time as without storage.'],
                        ['type' => 'Label', 'caption' => 'This share of the surplus is reserved for the storage and is deducted from the ampere calculation for charging. 0 % = the entire surplus goes into the wallbox, 100 % = nothing goes into the wallbox.'],
                    ],
                ],
                [
                    'type'     => 'ExpansionPanel',
                    'name'     => 'GoeHttpPanel',
                    'caption'  => '🆕 🌞  go-e: Eco and PV data (HTTP API)',
                    'expanded' => false,
                    'visible'  => $this->ReadPropertyString('Manufacturer') === 'goe',
                    'items'    => [
                        ['type' => 'Label', 'caption' => 'Additional path alongside Modbus (the go-e only offers these functions via HTTP). The “HTTP API (v2)” must be switched on in the go-e app; the wallbox is reached via the address entered above (not in the Symbox gateway method). Both are off by default and take effect at the next apply.'],
                        ['type' => 'CheckBox', 'name' => 'GoeHttpRead', 'caption' => 'Read the wallbox’s Eco status (Eco on? does the wallbox calculate itself?)'],
                        ['type' => 'CheckBox', 'name' => 'GoePvFeed', 'caption' => 'Send grid, PV and storage power to the wallbox (every 5 s, for Eco in the wallbox and the energy origin in the go-e portal)'],
                        ['type' => 'Label', 'caption' => 'Grid power comes from the MeterHub meter or the own variable (panel “Control authority & safety”), PV and storage from the InverterHub, where available. Without current grid power nothing is sent, the wallbox then ends the surplus by itself after 10 seconds. If this wallbox is marked above as a duplicate of another instance, only the counting instance sends.'],
                        ['type' => 'Label', 'caption' => '⚠️ For the wallbox to regulate by surplus itself, “Use PV surplus” and the Eco mode must be switched on in the go-e app; ChargerHub does not switch this on for you. With Eco in the wallbox no second controller (EMS, own surplus charging) should write the current limit.'],
                    ],
                ],
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '📊  Data points',
                    'expanded' => true,
                    'items'    => $groupItems,
                ],
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '🆕 📇  RFID card counters (go-eCharger only, via MQTT)',
                    'expanded' => false,
                    'items'    => [
                        ['type' => 'Label', 'caption' => 'Card name + energy per RFID card (0–9) are not available via Modbus — only via MQTT. For this the go-eCharger must have MQTT activated and point to the same broker that is entered here (app → Internet → Advanced settings → MQTT). The module connects by itself — no additional Symcon instance needed.'],
                        ['type' => 'CheckBox', 'name' => 'MqttCardsEnabled', 'caption' => 'Map RFID card counters via MQTT'],
                        ['type' => 'ValidationTextBox', 'name' => 'MqttHost', 'caption' => 'MQTT broker (IP/hostname)', 'validate' => '^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$'],
                        ['type' => 'NumberSpinner', 'name' => 'MqttPort', 'caption' => 'MQTT port', 'minimum' => 1, 'maximum' => 65535],
                        ['type' => 'ValidationTextBox', 'name' => 'MqttUsername', 'caption' => 'MQTT user name (if required by the broker)'],
                        ['type' => 'PasswordTextBox', 'name' => 'MqttPassword', 'caption' => 'MQTT password'],
                        ['type' => 'ValidationTextBox', 'name' => 'MqttTopicPrefix', 'caption' => 'MQTT topic prefix (empty = default “go-eCharger/serial number”)'],
                    ],
                ],
            ],
            'actions' => [
                ['type' => 'Button', 'caption' => 'Test connection / read data now', 'onClick' => 'CHUB_TestConnection($id);'],
                ['type' => 'Label', 'name' => 'ConnTestResult', 'caption' => ''],
                // Praktisch nach einem Modul-Update, wenn der reguläre Weg
                // (Modulverwaltung → Aktualisieren → Übernehmen) einmal nicht
                // gegriffen hat (EMS-Vorschlag, Muster wie dort).
                ['type' => 'Button', 'caption' => '🔄 Force apply (without a form change)', 'onClick' => "IPS_ApplyChanges(\$id); echo '" . CHUB_Text::t('✅ ApplyChanges() executed.') . "';"],
            ],
            'status' => $this->ConfigurationStatus(),
        ];

        // Symcon-Forum-Hinweis nach den Haupteinstellungen, einmalig
        // ausblendbar (nicht versionsscharf) — Muster wie MeterHub
        // (EMS-Nachprüfung 14.09.2026: unser bisheriges RowLayout mit
        // GitHub-Verweis war noch alter Stil). Eigener Forum-Thread ist noch
        // nicht veröffentlicht (Entwurf in .forum/), daher vorerst weiter
        // Verweis auf GitHub — sobald der Thread steht, hier den echten Link
        // eintragen.
        $forumHint = $this->ForumHint();
        if ($forumHint !== null) {
            $form['elements'][] = $forumHint;
        }

        // "Über dieses Modul" (Lizenz/Spenden) ganz unten, immer sichtbar,
        // bewusst NICHT wegklickbar — eine Lizenz ist kein einmaliger
        // Hinweis (SUITE.md, Dietmars Auftrag 01.09.2026, Wortlaut
        // verbundweit identisch).
        $form['elements'][] = $this->LicenseHint();

        // „Was ist neu"-Banner nach einem Update ganz oben.
        $banner = $this->newsBanner();
        if ($banner !== null) {
            array_unshift($form['elements'], $banner);
        }

        // "Wozu dieses Modul?" ganz vorn, noch vor dem News-Banner (Verbund-
        // Formular-Konvention Punkt 0).
        $intro = $this->PurposeIntro();
        if ($intro !== null) {
            array_unshift($form['elements'], $intro);
        }

        // Verbund-Verbindungen als live berechnete Statuszeilen (SUITE.md, 21.09.2026):
        // rekursiv über alle items ersetzen, nicht nur auf oberster Ebene.
        foreach ($this->LinkStatusLines() as $name => $caption) {
            $this->SetFormLabelCaption($form['elements'], $name, $caption);
        }

        return json_encode($form);
    }

    // Setzt die Beschriftung eines benannten Elements, egal wie tief in
    // ExpansionPanels/RowLayouts verschachtelt (rekursiv über 'items').
    private function SetFormLabelCaption(array &$items, string $name, string $caption): bool
    {
        foreach ($items as &$item) {
            if (($item['name'] ?? '') === $name) {
                $item['caption'] = $caption;
                // 🔗 = automatisch übernommen -> grün (SUITE.md 21.09.2026), sonst Standardfarbe.
                $item['color'] = (strpos($caption, '🔗') === 0) ? 0x2E8B3D : -1;
                return true;
            }
            if (isset($item['items']) && is_array($item['items']) && $this->SetFormLabelCaption($item['items'], $name, $caption)) {
                return true;
            }
        }
        return false;
    }

    // Liefert MeterHub ohne eigene Wahl einen Netzzähler? Dann bleibt das Eingabefeld
    // eingeklappt („🔗 automatisch"), sonst offen (ℹ️/⚠️/✏️).
    private function GridMeterIsAutomatic(): bool
    {
        return $this->ReadPropertyInteger('SurplusMeterID') <= 0
            && $this->ReadPropertyInteger('SurplusGridVarID') <= 0
            && (function_exists('MHUB_GetFunctions') || function_exists('MHUBV_GetFunctions'))
            && $this->FindGridSurplusW() !== null;
    }

    // Eine Statuszeile je automatischer Verbindung zu einem Partnermodul
    // (✅ verbunden mit Werten/Quelle, ⚠️ verbunden ohne Brauchbares, ℹ️ nicht
    // gefunden und was dann gilt, ⛔ Pflichtangabe fehlt). Jeder Fremdzugriff
    // hinter function_exists().
    private function LinkStatusLines(): array
    {
        $lines = [];

        // Brücke (nur Symbox-Gateway-Weg)
        $bridgeId = $this->ReadPropertyInteger('BridgeInstanceID');
        if ($this->ReadPropertyString('ConnectionType') === 'gateway') {
            if ($bridgeId <= 0 || !@IPS_InstanceExists($bridgeId)) {
                $lines['LinkBridgeStatus'] = CHUB_Text::t('⛔ No bridge selected: click “Create bridge and connect” (select the gateway first), then apply.');
            } elseif (!function_exists('CHUBB_GetState')) {
                $lines['LinkBridgeStatus'] = CHUB_Text::t('⚠️ Bridge #%d entered, but the bridge module does not report a state (module not loaded?).', $bridgeId);
            } else {
                $st = json_decode((string)@CHUBB_GetState($bridgeId), true);
                $bn = @IPS_GetName($bridgeId);
                if (!is_array($st) || empty($st['connected'])) {
                    $lines['LinkBridgeStatus'] = CHUB_Text::t('⚠️ Bridge #%d (“%s”): no ModBus gateway linked.', $bridgeId, $bn);
                } elseif (empty($st['parentActive'])) {
                    $lines['LinkBridgeStatus'] = CHUB_Text::t('⚠️ Bridge #%d (“%s”): gateway linked, but not active (status %d).', $bridgeId, $bn, (int)($st['parentStatus'] ?? 0));
                } else {
                    $lines['LinkBridgeStatus'] = CHUB_Text::t('✅ Bridge #%d (“%s”) connected to the active ModBus gateway, unit ID %s (read at the gateway).', $bridgeId, $bn, (($st['unitId'] ?? null) === null ? CHUB_Text::t('not readable') : (int)$st['unitId']));
                }
            }
        }

        // Dubletten-Zuordnung
        $lines['LinkDuplicateStatus'] = $this->DuplicateLine($this->ReadPropertyString('DuplicateOfKey'));

        // EMS
        $emsIDs = @IPS_GetInstanceListByModuleID(self::EMS_GUID) ?: [];
        if ($emsIDs === []) {
            $lines['LinkEmsStatus'] = CHUB_Text::t('ℹ️ No EMS installed: an own control via surplus charging (below) is possible if activated.');
        } elseif ($this->IsEmsActive()) {
            $lines['LinkEmsStatus'] = CHUB_Text::t('✅ EMS #%d (“%s”) is active and has priority: the own control via surplus charging then does not take effect.', $emsIDs[0], @IPS_GetName($emsIDs[0]));
        } else {
            $lines['LinkEmsStatus'] = CHUB_Text::t('ℹ️ EMS #%d installed, but not active (status variable “EMS_Active_State” not on): the own control is possible if activated.', $emsIDs[0]);
        }

        // Netzzähler (eigene Variable oder MeterHub)
        $forced = $this->ReadPropertyInteger('SurplusMeterID');
        $usedBy = $this->ReadPropertyBoolean('EnableSurplusCharging') ? CHUB_Text::t('surplus charging is activated') : CHUB_Text::t('only used when surplus charging is activated');
        $gvar = $this->GridVariableSurplus();
        if ($gvar['configured']) {
            $maxAge = max(5, $this->ReadPropertyInteger('SurplusGridMaxAgeSec'));
            if ($gvar['name'] === '') {
                $lines['LinkGridStatus'] = CHUB_Text::t('⚠️ Grid power: variable #%d no longer exists. Without a grid value surplus charging stops a running charge.', $gvar['vid']);
            } elseif ($gvar['stale']) {
                $lines['LinkGridStatus'] = CHUB_Text::t('⚠️ Grid power: variable “%s” #%d is %d s old (allowed: %d s). A running charge is stopped until current values arrive again.', $gvar['name'], $gvar['vid'], $gvar['ageSec'], $maxAge);
            } elseif ($gvar['surplus'] === null) {
                $lines['LinkGridStatus'] = CHUB_Text::t('⚠️ Grid power: variable “%s” #%d does not deliver a numeric value. A running charge is stopped.', $gvar['name'], $gvar['vid']);
            } else {
                $lines['LinkGridStatus'] = CHUB_Text::t('✏️ Grid power from own variable “%s” #%d (sign %s, %s), currently %d W surplus, value %d s old (%s).', $gvar['name'], $gvar['vid'], ($this->ReadPropertyString('SurplusGridSign') === 'export' ? CHUB_Text::t('+ = feed-in') : CHUB_Text::t('+ = import')), $this->ReadPropertyString('SurplusGridUnit'), round($gvar['surplus']), $gvar['ageSec'], $usedBy);
            }
        } elseif (!function_exists('MHUB_GetFunctions') && !function_exists('MHUBV_GetFunctions')) {
            $lines['LinkGridStatus'] = CHUB_Text::t('ℹ️ MeterHub not installed: without a grid meter the own surplus charging control cannot work.');
        } else {
            $mhubs = $this->MeterContractInstances();
            $w = $this->FindGridSurplusW();
            if ($mhubs === []) {
                $lines['LinkGridStatus'] = CHUB_Text::t('ℹ️ No MeterHub instance (meter or “Virtual meter”) present: without a grid meter the own surplus charging control cannot work.');
            } elseif ($w === null) {
                $lines['LinkGridStatus'] = CHUB_Text::t('⚠️ MeterHub present, but %s does not deliver a grid meter (“grid”) with a real-time value. Without it surplus charging does not regulate.', ($forced > 0 ? CHUB_Text::t('the selected instance #%d', $forced) : CHUB_Text::t('no instance')));
            } elseif ($forced > 0) {
                $lines['LinkGridStatus'] = CHUB_Text::t('✏️ Grid meter: “%s” (own choice, MeterHub, real time), currently %d W surplus (%s).', $this->SurplusMeterLabel(), round($w), $usedBy);
            } else {
                $lines['LinkGridStatus'] = CHUB_Text::t('🔗 Grid meter: “%s” (automatic from MeterHub, real time), currently %d W surplus (%s).', $this->SurplusMeterLabel(), round($w), $usedBy);
            }
        }

        // Speicher (InverterHub)
        $cap = $this->ReadPropertyFloat('BatteryCapacityKWh');
        $capNote = $cap > 0 ? CHUB_Text::t('Capacity %s kWh (own input)', $cap) : CHUB_Text::t('Capacity 0 = unknown (phase wait time uses the base value)');
        if (!function_exists('IHUB_GetFunctions')) {
            $lines['LinkBatteryStatus'] = CHUB_Text::t('ℹ️ InverterHub not installed: storage is not taken into account. %s.', $capNote);
        } else {
            $ihubs = @IPS_GetInstanceListByModuleID(self::INVERTERHUB_GUID) ?: [];
            $parts = [];
            foreach ($ihubs as $iid) {
                $fns = @IHUB_GetFunctions($iid);
                $bp = (int)($fns['batPowerID'] ?? 0);
                $sc = (int)($fns['socID'] ?? 0);
                $one = [];
                if ($bp > 0 && is_numeric(@GetValue($bp))) {
                    $one[] = CHUB_Text::t('Charging power %d W', round(max(0.0, -(float)GetValue($bp))));
                }
                if ($sc > 0 && is_numeric(@GetValue($sc))) {
                    $one[] = CHUB_Text::t('Charge level %d %%', round((float)GetValue($sc)));
                }
                if ($one !== []) {
                    $parts[] = CHUB_Text::t('“%s” (%s)', @IPS_GetName($iid), implode(', ', $one));
                }
            }
            if ($ihubs === []) {
                $lines['LinkBatteryStatus'] = CHUB_Text::t('ℹ️ No InverterHub instance: storage is not taken into account. %s.', $capNote);
            } elseif ($parts === []) {
                $lines['LinkBatteryStatus'] = CHUB_Text::t('⚠️ InverterHub present, but delivers neither storage charging power nor charge level: storage is not taken into account. %s.', $capNote);
            } else {
                $lines['LinkBatteryStatus'] = CHUB_Text::t('✅ Storage read via InverterHub (source: contract): %s. %s.', implode('; ', $parts), $capNote);
            }
        }

        // Fahrzeug (von einem Fahrzeug-Modul eingetragen)
        $veh = trim((string)$this->GetVarValue('vehicle_name'));
        $lines['LinkVehicleStatus'] = $veh !== ''
            ? CHUB_Text::t('✅ Assigned vehicle: “%s” (entered by a vehicle module via CHUB_SetVehicleName).', $veh)
            : CHUB_Text::t('ℹ️ No vehicle assigned: no vehicle module has entered a name at the moment (empty as long as nothing is plugged in or no module is coupling).');

        return $lines;
    }

    // „Was ist neu"-Banner: erscheint nach einem Update (Attribut startet
    // leer), bis der Nutzer „Verstanden" klickt. Neuinstallation sieht es
    // einmalig.
    private function newsBanner()
    {
        if ($this->ReadAttributeString('SeenNews') === self::NEWS_VERSION) {
            return null;
        }
        $items = [['type' => 'Label', 'caption' => '🆕 New in this module — please take a quick look and check the settings if necessary:']];
        foreach (self::NEWS_ITEMS as $line) {
            $items[] = ['type' => 'Label', 'caption' => '• ' . $line];
        }
        $items[] = ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'CHUB_AckNews($id);'];
        return ['type' => 'ExpansionPanel', 'name' => 'NewsPanel', 'caption' => CHUB_Text::t('🆕 New in version %s', self::NEWS_VERSION), 'expanded' => true, 'items' => $items];
    }

    /** Siehe MeterHub::PurposeIntro() für die volle Herleitung — steht ganz vorn, noch vor dem News-Panel. */
    private function PurposeIntro(): ?array
    {
        if ($this->ReadAttributeBoolean('PurposeIntroGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'PurposeIntroPanel', 'expanded' => true,
            'caption' => '👋  What is this module for?',
            'items' => [
                ['type' => 'Label', 'caption' => 'ChargerHub reads and controls wallboxes from several manufacturers (KEBA, Alfen, Heidelberg, go-eCharger) directly via Modbus TCP — as normal Symcon variables and actions, without a detour through a manufacturer cloud.'],
                ['type' => 'Label', 'caption' => 'The benefit: charging status, power and plug status in your own dashboards, setting charging enable/current limit from your own scripts or an energy management system (EMS) instead of depending on the manufacturer’s app.'],
                ['type' => 'Label', 'caption' => 'Do you not know your wallbox’s IP address yet, or do you want to set up several at once? The module “ChargerHub Search” searches the local network for this and creates matching instances automatically.'],
                ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'CHUB_AckPurposeIntro($id);'],
            ],
        ];
    }

    public function AckPurposeIntro()
    {
        $this->WriteAttributeBoolean('PurposeIntroGone', true);
        $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
        $this->PropagateDismiss('PurposeIntro');
    }

    public function AckNews()
    {
        $this->WriteAttributeString('SeenNews', self::NEWS_VERSION);
        $this->UpdateFormField('NewsPanel', 'visible', false);
        $this->PropagateDismiss('News', self::NEWS_VERSION);
    }

    public function DismissReviewHint()
    {
        $this->WriteAttributeBoolean(self::ATTR_REVIEW_HINT_GONE, true);
        $this->UpdateFormField('ReviewHint', 'visible', false);
        $this->PropagateDismiss('ReviewHint');
    }

    /** Symcon-Forum-Hinweis — einmalig dismissible, kein Versionsbezug, siehe MeterHub::ForumHint(). */
    private function ForumHint(): ?array
    {
        if ($this->ReadAttributeBoolean(self::ATTR_REVIEW_HINT_GONE)) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'ReviewHint', 'expanded' => true,
            'caption' => '💬  Feedback in the Symcon forum',
            'items' => [
                ['type' => 'Label', 'caption' => 'ChargerHub is beta — feedback is explicitly welcome, please include the manufacturer, model and the affected register/value.'],
                ['type' => 'Button', 'caption' => 'To the forum thread', 'onClick' => "echo '" . self::FORUM_THREAD_URL . "';", 'link' => true],
                ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'CHUB_DismissReviewHint($id);'],
            ],
        ];
    }

    /**
     * Lizenz-/Unterstützungs-Hinweis — Dietmars Auftrag 01.09.2026, Wortlaut
     * ("Variante A") verbundweit als SUITE.md-Konvention festgehalten, damit
     * alle NRG-Stack-Module denselben Text verwenden. Anders als der
     * Forum-Hinweis bewusst NICHT wegklickbar — eine Lizenz ist kein
     * einmaliger Hinweis, der nach dem ersten Lesen verschwinden sollte.
     */
    private function LicenseHint(): array
    {
        return [
            'type' => 'ExpansionPanel', 'expanded' => false,
            'caption' => '🧡  About this module',
            'items' => [
                ['type' => 'Label', 'caption' => 'Created out of genuine enthusiasm for my own installation — and a few evenings of typing. Still: hobby software or not, this is intellectual property and real work went into it.'],
                ['type' => 'Label', 'caption' => 'License: PolyForm Noncommercial 1.0.0 — free for private and non-commercial use, commercial use requires a separate license from the rights holder.'],
                ['type' => 'Button', 'caption' => 'View license text', 'onClick' => "echo '" . self::LICENSE_URL . "';", 'link' => true],
                ['type' => 'Label', 'caption' => 'Commercial use or questions about the license? Just get in touch: dietmar@gureth.eu'],
                ['type' => 'Label', 'caption' => 'Do you like the module and would still like to leave something? I would be happy about a small donation — completely voluntary, nothing expected in return.'],
                ['type' => 'Button', 'caption' => '☕  Donate via PayPal', 'onClick' => "echo '" . self::PAYPAL_URL . "';", 'link' => true],
            ],
        ];
    }

    /**
     * Ausblenden von "Wozu dieses Modul?"/"Was ist Neu?"/Rückmeldungs-Hinweis
     * über alle Geschwister-Instanzen dieses Moduls teilen (Dietmar über EMS,
     * 14.09.2026, SUITE.md "Ausblenden über mehrere Instanzen desselben
     * Moduls teilen", Referenzimplementierung MeterHub). Ruft bei jeder
     * Geschwister-Instanz NUR den reinen Übernahme-Schritt auf
     * (AdoptDismissState), nicht erneut die volle Ack-Methode — dadurch
     * kein Ping-Pong möglich, ganz ohne Prozessmerker: AdoptDismissState()
     * propagiert selbst nie weiter.
     */
    private function PropagateDismiss(string $what, string $value = ''): void
    {
        foreach (@IPS_GetInstanceListByModuleID(self::CHARGERHUB_GUID) ?: [] as $sib) {
            if ($sib === $this->InstanceID) {
                continue;
            }
            try {
                CHUB_AdoptDismissState($sib, $what, $value);
            } catch (\Throwable $e) {
                // Eine Geschwister-Instanz mitten im Reload/Löschen darf das
                // Ausblenden der aufrufenden Instanz nicht mitreißen.
            }
        }
    }

    /** Reiner Übernahme-Schritt für eine Geschwister-Instanz — siehe PropagateDismiss(). */
    public function AdoptDismissState(string $what, string $value)
    {
        switch ($what) {
            case 'PurposeIntro':
                $this->WriteAttributeBoolean('PurposeIntroGone', true);
                $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
                break;
            case 'ReviewHint':
                $this->WriteAttributeBoolean(self::ATTR_REVIEW_HINT_GONE, true);
                $this->UpdateFormField('ReviewHint', 'visible', false);
                break;
            case 'News':
                $this->WriteAttributeString('SeenNews', $value);
                $this->UpdateFormField('NewsPanel', 'visible', false);
                break;
        }
    }

    /** Für Geschwister-Instanzen, die beim erstmaligen Kontakt den Ausblenden-Stand übernehmen wollen — siehe AdoptDismissFromSibling(). */
    public function GetDismissState(): array
    {
        return [
            'purposeIntroGone' => $this->ReadAttributeBoolean('PurposeIntroGone'),
            'reviewHintGone'   => $this->ReadAttributeBoolean(self::ATTR_REVIEW_HINT_GONE),
            'seenNews'         => $this->ReadAttributeString('SeenNews'),
        ];
    }

    /**
     * Gegenrichtung zu PropagateDismiss(): eine Instanz sieht beim Öffnen des
     * Formulars bei einer beliebigen Geschwister-Instanz nach und
     * übernimmt deren Stand, statt "Wozu dieses Modul?"/"Was ist Neu?"/den
     * Rückmeldungs-Hinweis erneut zu zeigen, obwohl der Nutzer sie an
     * anderer Stelle schon bestätigt hat. Zieht nur vor (false→true, ältere→
     * neuere News-Version), überschreibt nie einen schon weiter
     * fortgeschrittenen eigenen Stand — der frühe Ausstieg macht das für
     * längst abgeglichene Instanzen billig.
     */
    private function AdoptDismissFromSibling(): void
    {
        if ($this->ReadAttributeBoolean('PurposeIntroGone') && $this->ReadAttributeBoolean(self::ATTR_REVIEW_HINT_GONE)
            && $this->ReadAttributeString('SeenNews') === self::NEWS_VERSION) {
            return;
        }
        foreach (@IPS_GetInstanceListByModuleID(self::CHARGERHUB_GUID) ?: [] as $sib) {
            if ($sib === $this->InstanceID) {
                continue;
            }
            try {
                $state = CHUB_GetDismissState($sib);
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_array($state)) {
                continue;
            }
            if (!$this->ReadAttributeBoolean('PurposeIntroGone') && !empty($state['purposeIntroGone'])) {
                $this->WriteAttributeBoolean('PurposeIntroGone', true);
            }
            if (!$this->ReadAttributeBoolean(self::ATTR_REVIEW_HINT_GONE) && !empty($state['reviewHintGone'])) {
                $this->WriteAttributeBoolean(self::ATTR_REVIEW_HINT_GONE, true);
            }
            if ($this->ReadAttributeString('SeenNews') !== self::NEWS_VERSION && ($state['seenNews'] ?? '') === self::NEWS_VERSION) {
                $this->WriteAttributeString('SeenNews', self::NEWS_VERSION);
            }
            break;
        }
    }

    // -----------------------------------------------------------------------
    // Variablen-Registrierung (generisch, treiberunabhängig) — Muster wie
    // InverterHub/MeterHub.
    // -----------------------------------------------------------------------

    // RFID-Kartenzähler je Karte (0–9): Name + Energie. Nur go-eCharger, nur
    // wenn per Property freigeschaltet — kommt ausschließlich über MQTT
    // (siehe ReceiveData()), nicht über Modbus, daher unabhängig von den
    // Treiber-Datenpunktgruppen behandelt statt über ChargerDriverInterface.
    private function RegisterMqttCardVars(): void
    {
        for ($i = 0; $i <= 9; $i++) {
            $this->RegisterVar(["card{$i}_name", CHUB_Text::t('Card %d: name', $i), 'S', '', false, 'cards', ''], 100 + $i * 2);
            $this->RegisterVar(["card{$i}_energy", CHUB_Text::t('Card %d: energy', $i), 'F', '~Electricity', false, 'cards', ''], 100 + $i * 2 + 1);
        }
    }

    // Hat der Treiber „Fahrzeug verbunden“ (alle außer Alfen) UND ist die Option an? Nur dann werden
    // die abgeleiteten Zeitstempel „Angesteckt um“/„Abgesteckt um“ angelegt.
    private function DriverHasPlugState($driver): bool
    {
        foreach ($driver->getBaseVars() as $v) {
            if ($v[0] === 'vehicle_plugged') {
                return true;
            }
        }
        return false;
    }

    private function PlugTimesActive($driver = null): bool
    {
        return $this->ReadPropertyBoolean('PlugTimes') && $this->DriverHasPlugState($driver ?? $this->GetDriver());
    }

    private function RegisterVariables()
    {
        $driver = $this->GetDriver();
        $plugTimesActive = $this->PlugTimesActive($driver);

        $valid = [];
        foreach ($driver->getBaseVars() as $v) {
            $valid[$v[0]] = true;
        }
        foreach ($driver->getOptionalGroups() as $propName => $group) {
            if ($this->GroupActive($propName)) {
                foreach ($group['vars'] as $v) {
                    $valid[$v[0]] = true;
                }
            }
        }
        $mqttCardsActive = $this->ReadPropertyString('Manufacturer') === 'goe'
            && $this->ReadPropertyBoolean('MqttCardsEnabled');
        if ($mqttCardsActive) {
            for ($i = 0; $i <= 9; $i++) {
                $valid["card{$i}_name"]   = true;
                $valid["card{$i}_energy"] = true;
            }
        }
        // Herstellerunabhängig, kommt nie über Modbus/den Treiber, sondern
        // ausschließlich per CHUB_SetVehicleName() von außen (Tessie oder ein
        // beliebiges anderes Fahrzeug-Modul) — siehe SetVehicleName().
        $valid['vehicle_name'] = true;
        $valid['control_status'] = true;
        $valid['charging_active'] = true;
        $valid['control_plan'] = true;
        foreach (['ctl_write_fail_count', 'ctl_write_fail_time', 'ctl_write_fail_text', 'ctl_write_ok_time',
            'calib_status', 'measured_max_power', 'measured_phases', 'measured_at'] as $wi) {
            $valid[$wi] = true;
        }
        $surplusActive = $this->ReadPropertyBoolean('EnableSurplusCharging');
        if ($surplusActive) {
            $valid['surplus_status'] = true;
        }
        $goeHttp = $this->GoeHttpWanted();
        if ($goeHttp) {
            foreach (['goe_use_pv', 'goe_logic_mode', 'goe_eco_running', 'goe_feed_status'] as $gi) {
                $valid[$gi] = true;
            }
        }
        if ($plugTimesActive) {
            $valid['plugged_in_at']  = true;
            $valid['plugged_out_at'] = true;
        }
        $this->PruneForeignObjects($valid);

        $pos = 0;
        foreach ($driver->getBaseVars() as $v) {
            $this->RegisterVar($v, $pos++);
        }
        foreach ($driver->getOptionalGroups() as $propName => $group) {
            if ($this->GroupActive($propName)) {
                foreach ($group['vars'] as $v) {
                    $this->RegisterVar($v, $pos++);
                }
            }
        }
        if ($mqttCardsActive) {
            $this->RegisterMqttCardVars();
        }
        $this->RegisterVar(['vehicle_name', 'Assigned vehicle', 'S', '', true, 'device', ''], $pos++);
        if ($plugTimesActive) {
            $this->RegisterVar(['plugged_in_at',  'Plugged in at',  'I', '~UnixTimestamp', false, 'device', 'derived: change of “Vehicle connected” to Yes'], $pos++);
            $this->RegisterVar(['plugged_out_at', 'Unplugged at', 'I', '~UnixTimestamp', false, 'device', 'derived: change of “Vehicle connected” to No'], $pos++);
        }
        $this->RegisterVar(['charging_active', 'Charging', 'B', '', false, 'errors', 'derived: charging power above 100 W'], $pos++);
        $this->RegisterVar(['control_plan', 'Plan (what happens next)', 'S', '', false, 'control', 'Information from outside (e.g. EMS) about the planned charging windows'], $pos++);
        $this->RegisterVar(['control_status', 'Control (who, why)', 'S', '', false, 'control', 'Information: who currently controls the charge point and why'], $pos++);
        $this->RegisterVar(['ctl_write_fail_count', 'Write failures (count)', 'I', '', false, 'errors', 'derived: counts every control command that did not reach the device'], $pos++);
        $this->RegisterVar(['ctl_write_fail_time', 'Last write failure at', 'I', '~UnixTimestamp', false, 'errors', 'derived: time of the last failed control command'], $pos++);
        $this->RegisterVar(['ctl_write_fail_text', 'Last write failure (reason)', 'S', '', false, 'errors', 'derived: reason of the last failed control command'], $pos++);
        $this->RegisterVar(['ctl_write_ok_time', 'Last successful write at', 'I', '~UnixTimestamp', false, 'errors', 'derived: time of the last control command that reached the device'], $pos++);
        $this->RegisterVar(['calib_status', 'Charging speed measurement', 'S', '', false, 'errors', 'derived: state and result of the charging speed measurement'], $pos++);
        $this->RegisterVar(['measured_max_power', 'Measured charging speed (W)', 'F', 'NRG.Watt', false, 'device', 'derived: highest power measured at the connected vehicle'], $pos++);
        $this->RegisterVar(['measured_phases', 'Measured phases', 'I', '', false, 'device', 'derived: phases estimated from the measurement (0 = unknown)'], $pos++);
        $this->RegisterVar(['measured_at', 'Speed measured at', 'I', '~UnixTimestamp', false, 'device', 'derived: time of the last charging speed measurement'], $pos++);
        if ($goeHttp) {
            $this->RegisterVar(['goe_use_pv', 'PV surplus (Eco) in the wallbox', 'B', '', false, 'device', 'HTTP API fup'], $pos++);
            $this->RegisterVar(['goe_logic_mode', 'Logic mode of the wallbox', 'I', '', false, 'device', 'HTTP API lmo (3 default, 4 Eco/aWATTar, 5 stop automatically)'], $pos++);
            $this->RegisterVar(['goe_eco_running', 'Wallbox calculates PV surplus itself', 'B', '', false, 'device', 'derived: fup on and lpsc changes'], $pos++);
            $this->RegisterVar(['goe_feed_status', 'PV data to the wallbox', 'S', '', false, 'device', ''], $pos++);
        }
        if ($surplusActive) {
            $this->RegisterVar(['surplus_status', 'Surplus charging', 'S', '', false, 'control', ''], $pos++);
        }
        if ($this->ReadPropertyString('DuplicateOfKey') !== '') {
            $this->RegisterVar(['dup_warning', 'Duplicate warning', 'S', '', false, 'errors', ''], $pos++);
        }

        // Migration abgeschlossen — ab hier nie wieder Steuervariablen
        // löschen/neu anlegen (siehe RegisterVar()).
        $this->WriteAttributeBoolean('ControlActionsMigrated', true);
        // Alle Variablen liegen jetzt direkt unter der Instanz: leere frühere Kategorien entfernen.
        $this->RemoveEmptyCategories();
    }

    // Variablen liegen direkt unter der Instanz. Bei Bestandsinstanzen können sie aber noch in den früheren
    // Untergruppen-Kategorien stehen (werden in RegisterVar() verschoben) — daher rekursiv sammeln, sonst
    // würden Variablen eines abgewählten Herstellers/einer deaktivierten Gruppe nie erkannt und blieben stehen.
    private function PruneForeignObjects(array $validIdents)
    {
        // (id, parentIsInstance) je Ident sammeln, um anschließend zwei
        // Aufräumschritte in einem Durchlauf zu erledigen.
        $byIdent = [];
        $collect = function ($pid, $depth) use (&$collect, &$byIdent) {
            foreach (@IPS_GetChildrenIDs($pid) ?: [] as $cid) {
                $obj = IPS_GetObject($cid);
                if ($obj['ObjectType'] === 2 && $obj['ObjectIdent'] !== '') {
                    $byIdent[$obj['ObjectIdent']][] = ['id' => $cid, 'directChild' => ($depth === 0)];
                }
                if ($obj['ObjectType'] === 0) {
                    $collect($cid, $depth + 1);
                }
            }
        };
        $collect($this->InstanceID, 0);

        foreach ($byIdent as $ident => $entries) {
            if (!isset($validIdents[$ident])) {
                // Fremder/nicht mehr gültiger Ident (abgewählte Gruppe,
                // Herstellerwechsel) — alle Fundstellen löschen.
                foreach ($entries as $e) {
                    $this->RemoveOwnVariable($e['id'], (string)$ident);
                }
                continue;
            }
            if (count($entries) > 1) {
                // Karteileiche aus dem 0.9.13-Zwischenfall (ApplyChanges brach
                // mitten im Lauf ab, siehe CHANGELOG): RegisterVariableX legte
                // eine zweite Variable direkt unter der Instanz an, das
                // anschließende IPS_SetParent in die Kategorie schlug wegen
                // der Ident-Kollision fehl und blieb dort stehen — die
                // korrekte, in einer Kategorie verschachtelte Variable blieb
                // daneben unangetastet bestehen. Direkte Instanz-Kinder mit
                // einem Ident, der auch verschachtelt vorkommt, sind immer
                // die Karteileiche.
                foreach ($entries as $e) {
                    if ($e['directChild']) {
                        $this->RemoveOwnVariable($e['id'], (string)$ident);
                    }
                }
            }
        }
    }

    // Entfernt eine eigene Variable über $this->UnregisterVariable($ident) (Store-Review-Checkliste 26) statt über
    // IPS_DeleteVariable. UnregisterVariable findet nur DIREKTE Instanz-Kinder: eine noch in einer früheren Kategorie stehende
    // Variable wird zuerst unter die Instanz gehängt. Hängt noch ein Kind-Objekt (z. B. ein Link aus einer Visualisierung)
    // unter der Variable, scheitert das Entfernen still (live beobachtet) — diese Links werden vorher gelöscht.
    private function RemoveOwnVariable(int $vid, string $ident): void
    {
        foreach (@IPS_GetChildrenIDs($vid) ?: [] as $cid) {
            $obj = IPS_GetObject($cid);
            if ($obj['ObjectType'] === 6) {
                @IPS_DeleteLink($cid);
            }
        }
        if ($ident === '') {
            return;
        }
        // Zwei Versuche: bei einer Doppelung (direkte Variable gleichen Idents neben der verschachtelten) entfernt der erste
        // Aufruf die direkte, der zweite dann die zuvor verschachtelte.
        for ($try = 0; $try < 2; $try++) {
            if (!@IPS_ObjectExists($vid)) {
                return;
            }
            if (IPS_GetParent($vid) !== $this->InstanceID) {
                @IPS_SetParent($vid, $this->InstanceID);
            }
            $this->UnregisterVariable($ident);
        }
    }

    // Erzeugung über RegisterVariableX (nötig für die Kernel-Standardaktion,
    // siehe EnableAction()-Aufruf unten), aber NUR bei echter Neuanlage
    // (!$vid) — ein erneuter Aufruf, nachdem die Variable längst in ihre
    // Kategorie verschoben wurde, kollidiert dort beim IPS_SetParent
    // ("Ident muss für jede Ebene eindeutig sein", siehe CHANGELOG 0.9.13/14).
    // Bereits bestehende Variablen werden über die rekursive FindVarByIdent()
    // gefunden (InverterHub-Muster), nicht erneut registriert.
    private function RegisterVar(array $def, int $pos)
    {
        [$ident, $caption, $type, $profile, $archive, $group, $reg] = $def;
        // Variablenname und Registerhinweis sind Modul-Texte (nicht Formular): hier in der Sprache des Systems anlegen.
        $caption = CHUB_Text::t($caption);
        $reg     = ($reg === '') ? '' : CHUB_Text::t((string)$reg);

        $vtype = [
            'F' => VARIABLETYPE_FLOAT,
            'I' => VARIABLETYPE_INTEGER,
            'B' => VARIABLETYPE_BOOLEAN,
            'S' => VARIABLETYPE_STRING,
        ][$type];

        $vid = $this->FindVarByIdent($ident);
        // Typ-Migration: IPS kann den Typ einer Variable nicht nachträglich
        // ändern — bei Typwechsel neu anlegen.
        if ($vid && IPS_GetVariable($vid)['VariableType'] !== $vtype) {
            $this->RemoveOwnVariable($vid, $ident);
            $vid = 0;
        }
        // Einmalige Migration für "control"-Variablen, die noch VOR dem
        // RegisterVariableX-Fix per rohem IPS_CreateVariable() erzeugt wurden
        // (fehlende Kernel-Standardaktion). Steuerung über ein PERSISTENTES
        // Attribut, NICHT über eine Live-Zustandsprüfung von VariableAction:
        // Live bestätigt (25.07.2026) lieferte IPS_GetVariable()['VariableAction']
        // nach der Migration weiterhin 0 zurück (das Feld spiegelt offenbar
        // etwas anderes als die per RegisterVariableX/IPS_SetVariableCustomAction
        // gesetzte Bindung), wodurch dieser Zweig bei JEDEM Übernehmen erneut
        // feuerte und die IDs bei jedem Aufruf neu vergeben wurden — ein
        // Attribut kann das nicht, es wird exakt einmal auf true gesetzt.
        if ($vid && $group === 'control' && !$this->ReadAttributeBoolean('ControlActionsMigrated')) {
            $this->RemoveOwnVariable($vid, $ident);
            $vid = 0;
        }
        $isNewVar = !$vid;
        // Alle Variablen liegen direkt unter der Instanz: Kategorien unter Instanzen sind nicht vorgesehen und
        // werden z. B. von der Visualisierung nicht unterstützt (Symcon-Store-Review 30.10.2026). Bestandsinstanzen:
        // Variablen aus den früheren Untergruppen-Kategorien werden hierher verschoben (Variablen-ID, Archiv, Links
        // und Verknüpfungen bleiben erhalten), die leeren Kategorien räumt RemoveEmptyCategories() ab. Das Verschieben
        // kommt VOR RegisterVariableX, damit dessen Ident-Prüfung (instanzweit) die Variable nicht doppelt anlegt.
        $moved = ($vid > 0 && IPS_GetParent($vid) !== $this->InstanceID);
        if ($moved) {
            IPS_SetParent($vid, $this->InstanceID);
        }
        // RegisterVariableX legt neu an und aktualisiert bei einer vorhandenen Variable AUSSCHLIESSLICH die
        // Standarddarstellung (das Profil), sofern sie abweicht - Name und Position bleiben unberührt (Symcon-Doku).
        // So folgt das Profil einem Hersteller-/Typwechsel, ohne dass das benutzerdefinierte Profil gesetzt wird:
        // das gehört dem Nutzer (Store-Review Messwertrechner 17430, SUITE.md Prüfliste 28). Die Kernel-Standardaktion
        // für „control"-Variablen wird bei der Neuanlage per EnableAction() gesetzt.
        $registered = 0;
        switch ($type) {
            case 'F':
                $registered = $this->RegisterVariableFloat($ident, $caption, $profile, $pos);
                break;
            case 'I':
                $registered = $this->RegisterVariableInteger($ident, $caption, $profile, $pos);
                break;
            case 'B':
                $registered = $this->RegisterVariableBoolean($ident, $caption, $profile, $pos);
                break;
            case 'S':
                $registered = $this->RegisterVariableString($ident, $caption, $profile, $pos);
                break;
        }
        if ($isNewVar) {
            $vid = (int)$registered;
            // WICHTIG: IPS_SetVariableCustomAction($vid, 0) ist die falsche API für modul-EIGENE Variablen -
            // sie sieht korrekt aus (kein Fehler), bleibt aber wirkungslos (live bestätigt, auch bei InverterHub).
            // Richtig ist die SDK-eigene $this->EnableAction($Ident).
            if ($group === 'control') {
                $this->EnableAction($ident);
            }
        }

        // Position NUR bei Neuanlage (und beim einmaligen Verschieben aus der Kategorie, weil die Positionen der
        // früheren Untergruppen sich sonst überlagern) setzen (Symcon-Review-Fund, Verbund-Konvention SUITE.md 9m,
        // Referenz InverterHub-Fix): bei jedem ApplyChanges erneut gesetzt, würde eine manuelle Umsortierung im
        // Objektbaum bei jedem „Übernehmen" wieder auf die feste Reihenfolge zurückgesetzt — das ist Symcons Vorgabe
        // an Nutzer, das Modul soll die Reihenfolge nur vorschlagen, nicht dauerhaft erzwingen.
        if ($isNewVar || $moved) {
            IPS_SetPosition($vid, $pos);
        }
        // Der Name gehört nach dem Anlegen dem Nutzer (Store-Review: Nutzer-Eigenschaften nur voreinstellen): nur bei Neuanlage
        // setzen, damit eine Umbenennung in der Konsole bei „Übernehmen“ nicht überschrieben wird.
        if ($isNewVar) {
            IPS_SetName($vid, $caption);
        }

        // Die Beschreibung gehört nach dem Anlegen dem Nutzer: nur bei Neuanlage voreinstellen.
        if ($isNewVar && $reg !== '') {
            @IPS_SetInfo($vid, (string)$reg);
        }
        // Kumulative Energiezähler (Gesamtenergie, Energie je RFID-Karte) werden als Zähler archiviert (Aggregationstyp 1),
        // alles andere bleibt beim Standard. energy_session springt je Sitzung zurück und ist KEIN Zähler.
        $isCounter = ($ident === 'energy_total') || (bool)preg_match('/^card\d+_energy$/', $ident);
        $decision = $archive ? $this->ArchivingDecision() : ($this->ReadPropertyBoolean('DisableArchiving') ? 'off' : 'skip');
        if ($decision === 'on') {
            $this->SetArchive($vid, true, $isCounter);
        } elseif ($decision === 'off') {
            $this->SetArchive($vid, false);
        }
    }

    // Räumt die früheren Untergruppen-Kategorien (Ident „CAT_*“) ab, sobald sie leer sind. Eine Kategorie mit fremdem Inhalt
    // (z. B. ein vom Nutzer hineingelegter Link) bleibt unangetastet stehen.
    private function RemoveEmptyCategories(): void
    {
        foreach (@IPS_GetChildrenIDs($this->InstanceID) ?: [] as $cid) {
            $obj = IPS_GetObject($cid);
            if ($obj['ObjectType'] === 0 && strpos((string)$obj['ObjectIdent'], 'CAT_') === 0
                && (@IPS_GetChildrenIDs($cid) ?: []) === []) {
                @IPS_DeleteCategory($cid);
            }
        }
    }

    private function FindVarByIdent($ident)
    {
        return $this->FindIdentRecursive($this->InstanceID, $ident);
    }

    private function FindIdentRecursive(int $parentID, $ident)
    {
        foreach (@IPS_GetChildrenIDs($parentID) ?: [] as $cid) {
            $obj = IPS_GetObject($cid);
            if ($obj['ObjectIdent'] === $ident) {
                return $cid;
            }
            if ($obj['ObjectType'] === 0) { // Kategorie -> rekursiv weitersuchen
                $found = $this->FindIdentRecursive($cid, $ident);
                if ($found) {
                    return $found;
                }
            }
        }
        return 0;
    }

    // $enable=true (Standard): archivieren, wie bisher. $enable=false: aktive
    // Archivierung wieder abschalten (siehe Property „Archivierung deaktivieren",
    // Forum-Wunsch sieckendieck/Mike, 16.09.2026) — nicht nur das Einschalten
    // überspringen, sonst bliebe eine schon aktive Archivierung nach dem
    // nachträglichen Umschalten der Property unverändert aktiv.
    // Archivieren: 'on' = einschalten, 'off' = aktiv abschalten (nur wenn der Nutzer „Archivierung deaktivieren“ gewählt hat),
    // 'skip' = nichts anfassen (Standard bei neuen Instanzen: eine von außen eingeschaltete Archivierung, z. B. durch die
    // Geräte-Übernahme, wird NICHT abgeschaltet). Bestandsinstanzen archivieren wie bisher, solange „deaktivieren“ aus ist.
    private function ArchivingDecision(): string
    {
        if ($this->ReadPropertyBoolean('DisableArchiving')) {
            return 'off';
        }
        if ($this->ReadPropertyBoolean('ArchiveVariables') || $this->ReadAttributeBoolean('ArchiveLegacyOn')) {
            return 'on';
        }
        return 'skip';
    }

    private function SetArchive($vid, bool $enable = true, bool $counter = false)
    {
        // {43192F0B-...} ist die GUID des Kernel-Moduls "Archive Control" — live
        // verifiziert 29.08.2026. Vorher stand hier eine falsche GUID
        // ({018EF6B5-...}), wodurch diese Funktion auf jedem System kommentarlos
        // nichts tat und KEINE einzige Variable je archiviert wurde (von Dietmar
        // im Dashboard bemerkt: "bei den Wallboxen liegen keine Archivdaten vor").
        if (!function_exists('AC_SetLoggingStatus')) {
            return;
        }
        $archiveIDs = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        if ($archiveIDs === []) {
            return;
        }
        $archiveID = $archiveIDs[0];
        // Nur anfassen, wenn der Ist-Zustand vom Soll-Zustand abweicht — spart
        // das teure ApplyChanges am Archiv bei jedem Übernehmen.
        if ((bool)@AC_GetLoggingStatus($archiveID, $vid) !== $enable) {
            AC_SetLoggingStatus($archiveID, $vid, $enable);
            // Nur beim ERSTEN Einschalten: Zähler als Aggregationstyp 1 festlegen. Eine schon archivierte Variable
            // behält ihren Typ (eine nachträgliche Änderung würde „Reaggregation“ im Archiv auslösen). Wichtig
            // für die Geräte-Übernahme: der MigrationsHub zieht den Typ der neuen Variable auf die Alt-Variable nach.
            if ($enable && $counter && function_exists('AC_SetAggregationType')) {
                @AC_SetAggregationType($archiveID, $vid, 1);
            }
            IPS_ApplyChanges($archiveID);
        }
    }

    public function SetVarFloat(string $ident, float $value)
    {
        // NaN/Inf nie in (ggf. archivierte) Variablen schreiben — unbelegte
        // Register liefern bei mancher Firmware 0xFF-Füllwerte statt einer
        // Modbus-Exception, als Float32 dekodiert ergibt das NaN.
        if (!is_finite($value)) {
            return;
        }
        // Eine Wallbox-Leistung über 1 MW gibt es nicht: ein solcher Wert ist ein Lesefehler und würde im
        // Archiv jede spätere Auswertung (Ladesitzungen, Kosten) verfälschen — nicht schreiben.
        if (strpos($ident, 'power') === 0 && abs($value) > 1000000.0) {
            return;
        }
        $vid = $this->FindVarByIdent($ident);
        if ($vid) {
            SetValueFloat($vid, $value);
        }
    }

    public function SetVarInt(string $ident, int $value)
    {
        $vid = $this->FindVarByIdent($ident);
        if ($vid) {
            SetValueInteger($vid, $value);
        }
    }

    public function SetVarBool(string $ident, bool $value)
    {
        $vid = $this->FindVarByIdent($ident);
        if ($vid) {
            SetValueBoolean($vid, $value);
        }
        // „Angesteckt um“/„Abgesteckt um“: Wechsel von „Fahrzeug verbunden“ beobachten. Der erste
        // gesehene Zustand (PlugState = -1) setzt keinen Zeitstempel, sonst stünde nach jedem Neustart
        // oder Einschalten der Option „jetzt“ als Zeit eines längst steckenden Fahrzeugs. Die Zeit ist
        // die des Lesezyklus, der den Wechsel bemerkt (Genauigkeit = Lese-Intervall), nicht von der Box.
        if ($ident === 'vehicle_plugged') {
            // Ein abgestecktes Fahrzeug macht die gemessene Ladegeschwindigkeit ungültig (das nächste Auto kann anders laden),
            // und eine laufende Messung endet.
            $plugNow = $value ? 1 : 0;
            $plugPrev = $this->ReadAttributeInteger('CalibPlug');
            if ($plugPrev !== $plugNow) {
                $this->WriteAttributeInteger('CalibPlug', $plugNow);
                if ($plugNow === 0 && $plugPrev !== -1) {
                    if ($this->ReadAttributeBoolean('Calibrating')) {
                        $this->CalibFinish(false, CHUB_Text::t('Aborted: vehicle disconnected.'));
                    }
                    $this->ClearMeasurement();
                }
            }
        }
        if ($ident === 'vehicle_plugged' && $this->PlugTimesActive()) {
            $now  = $value ? 1 : 0;
            $prev = $this->ReadAttributeInteger('PlugState');
            if ($prev !== $now) {
                if ($prev !== -1) {
                    $tid = $this->FindVarByIdent($value ? 'plugged_in_at' : 'plugged_out_at');
                    if ($tid) {
                        SetValueInteger($tid, time());
                    }
                }
                $this->WriteAttributeInteger('PlugState', $now);
            }
        }
        // Jeder Treiber meldet einen erfolgreichen Lesezyklus über
        // 'connected'=true (siehe readValues() der vier Driver-Klassen) —
        // hier zentral abgreifen, statt in jedem Treiber einzeln zu
        // duplizieren. Grundlage für 'lastSeenAt' im Vertrag (siehe
        // GetFunctions(), contractVersion 1.3): EMS/Grid-Rewards-Vorfall
        // 12.09.2026 — eine Wallbox, die nichts mehr liest, aber ihre
        // zuletzt bekannten Werte unverändert weiterreicht (0 W), sah für
        // den Konsumenten wie eine gültige Momentanmessung aus.
        if ($ident === 'connected') {
            $this->lastReadOk = $value;
        }
        if ($ident === 'connected' && $value === true) {
            $this->WriteAttributeInteger('LastSeenAt', time());
        }
    }

    public function SetVarStr(string $ident, string $value)
    {
        $vid = $this->FindVarByIdent($ident);
        if ($vid) {
            SetValueString($vid, $value);
        }
    }

    private function CreateProfiles()
    {
        $driver = $this->GetDriver();

        foreach ($driver->getProfiles() as $name => $p) {
            // Gemeinsame NRG.*-Profile (Verbund-Konvention, siehe SUITE.md):
            // kein Eigentümer-Modul — nur anlegen, falls es noch fehlt, sonst
            // unangetastet lassen. Wer zuerst startet, erzeugt es; würde jedes
            // Modul seine eigenen Werte bei jedem ApplyChanges neu draufschreiben,
            // überschrieben sich mehrere Module gegenseitig die Definition.
            if (strncmp($name, 'NRG.', 4) === 0 && IPS_VariableProfileExists($name)) {
                continue;
            }
            [$type, $suffix, $min, $max, $step, $digits] = $p;
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, $type);
            }
            IPS_SetVariableProfileText($name, '', CHUB_Text::t($suffix));
            if ($type === VARIABLETYPE_FLOAT) {
                IPS_SetVariableProfileValues($name, $min, $max, $step);
                IPS_SetVariableProfileDigits($name, $digits);
            } elseif ($type === VARIABLETYPE_INTEGER) {
                IPS_SetVariableProfileValues($name, $min, $max, $step);
            }
            // CHB.kWhLimit: -1 als eigene Textassoziation für "Kein Limit"
            // (siehe readValues()-Kommentar zum Sentinel) — Assoziationen
            // funktionieren auch bei Float-Profilen, nicht nur bei Enums.
            if ($name === 'CHB.kWhLimit') {
                IPS_SetVariableProfileAssociation($name, -1, CHUB_Text::t('No limit'), '', -1);
            }
        }

        foreach ($driver->getEnumProfiles() as $name => $values) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
            }
            foreach ($values as $val => [$label, $color]) {
                IPS_SetVariableProfileAssociation($name, $val, CHUB_Text::t($label), '', $color);
            }
        }

        // 'vehicle_plugged' lief bisher ueber '~Switch' (Assoziationen An/Aus) -
        // grammatikalisch unpassend fuer einen Verbindungsstatus, wird u.a. von
        // NRGDashboardTile generisch als "<Variablenname> <formatierter Wert>"
        // gerendert ("Fahrzeug verbunden ... An"). Eigenes Boolean-Profil mit
        // Ja/Nein statt An/Aus - der Ident 'vehicle_plugged' selbst bleibt
        // unveraendert (Vertrag/API, siehe CLAUDE.md Punkt 4), nur das
        // angezeigte Profil aendert sich.
        if (!IPS_VariableProfileExists('CHB.Connected')) {
            IPS_CreateVariableProfile('CHB.Connected', VARIABLETYPE_BOOLEAN);
        }
        // Beschriftung bei jedem Übernehmen in der aktuellen Sprache setzen (modul-eigenes Profil).
        IPS_SetVariableProfileAssociation('CHB.Connected', false, CHUB_Text::t('No'), '', -1);
        IPS_SetVariableProfileAssociation('CHB.Connected', true, CHUB_Text::t('Yes'), '', -1);
    }
}
