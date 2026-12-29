<?php
// Prüfstand für die Symbox-Gateway-Brücke (SUITE.md 9j): Brücken-Vertrag
// (Forward/GetState, Binärwerte, alle Fehlerarten), ChargerHub-Seite
// (ForwardViaBridge/CHUB_ModbusGatewayClient), module.json beider Module.
// Nicht nachbildbar: Kernel-Verhalten beim Funktionsaufruf zwischen Instanzen
// und die Konsole. Aufruf: php .tools/test-bridge.php  (0 = alles grün)

define('VARIABLETYPE_FLOAT', 2); define('VARIABLETYPE_INTEGER', 1);
define('VARIABLETYPE_BOOLEAN', 0); define('VARIABLETYPE_STRING', 3);
define('KR_READY', 10103);
define('KL_MESSAGE', 10201); define('KL_WARNING', 10204); define('KL_ERROR', 10205); define('KL_DEBUG', 10206);

$GLOBALS['inst'] = []; $GLOBALS['props'] = []; $GLOBALS['parentReply'] = ''; $GLOBALS['log'] = [];
function IPS_GetInstance($id) { return $GLOBALS['inst'][$id] ?? []; }
function IPS_GetProperty($id, $n) { return $GLOBALS['props'][$id][$n] ?? false; }
function IPS_InstanceExists($id) { return isset($GLOBALS['inst'][$id]); }
function IPS_LogMessage($a, $b) { $GLOBALS['log'][] = "$a: $b"; }
function IPS_GetInstanceListByModuleID($g) { return $GLOBALS['byGuid'][$g] ?? []; }
$GLOBALS['objs'] = [];
function IPS_GetChildrenIDs($id)
{
    $r = [];
    foreach ($GLOBALS['objs'] as $cid => $o) {
        if (($o['ParentID'] ?? null) === $id) {
            $r[] = $cid;
        }
    }
    return $r;
}
function IPS_GetObject($id) { return $GLOBALS['objs'][$id] ?? ['ObjectIdent' => '', 'ObjectType' => -1]; }
function IPS_GetVariable($id) { return $GLOBALS['objs'][$id] ?? []; }
function IPS_SetPosition($id, $pos) { if (isset($GLOBALS['objs'][$id])) { $GLOBALS['objs'][$id]['ObjectPosition'] = $pos; } }
function IPS_GetParent($id) { return $GLOBALS['objs'][$id]['ParentID'] ?? 0; }
function IPS_DeleteCategory($id) { unset($GLOBALS['objs'][$id]); return true; }
function IPS_SetParent($id, $pid) { if (isset($GLOBALS['objs'][$id])) { $GLOBALS['objs'][$id]['ParentID'] = $pid; } }
function IPS_SetName($id, $n) { if (isset($GLOBALS['objs'][$id])) { $GLOBALS['objs'][$id]['ObjectName'] = $n; } }
function IPS_SetIdent($id, $ident) { if (isset($GLOBALS['objs'][$id])) { $GLOBALS['objs'][$id]['ObjectIdent'] = $ident; } }
function IPS_CreateCategory() { $id = 30000 + count($GLOBALS['objs']); $GLOBALS['objs'][$id] = ['ObjectIdent' => '', 'ObjectType' => 0, 'ParentID' => 0]; return $id; }
function IPS_SetVariableCustomProfile($id, $p) { if (isset($GLOBALS['objs'][$id])) { $GLOBALS['objs'][$id]['VariableCustomProfile'] = $p; } }
function IPS_SetInfo($id, $s) {}
function SetValueBoolean($id, $v) { $GLOBALS['objs'][$id]['Value'] = $v; }
function SetValueString($id, $v) { $GLOBALS['objs'][$id]['Value'] = $v; }
function SetValueFloat($id, $v) { $GLOBALS['objs'][$id]['Value'] = $v; }
function GetValueBoolean($id) { return (bool)($GLOBALS['objs'][$id]['Value'] ?? false); }
function SetValueInteger($id, $v) { $GLOBALS['objs'][$id]['Value'] = $v; }
function IPS_DeleteVariable($id) { unset($GLOBALS['objs'][$id]); }
function IPS_ObjectExists($id) { return isset($GLOBALS['objs'][$id]); }
function IPS_GetName($id) { return 'Name' . $id; }
function IPS_SemaphoreEnter($n, $ms) { $GLOBALS['semaLog'][] = 'enter ' . $n; return !($GLOBALS['semaBusy'] ?? false); }
function IPS_SemaphoreLeave($n) { $GLOBALS['semaLog'][] = 'leave ' . $n; }
function CHUBB_GetState($id) { return $GLOBALS['bridge']->GetState(); }
function CHUBB_Forward($id, $json) { return $GLOBALS['bridge']->Forward($json); }

// Zweisprachigkeit: der Prüfstand läuft mit der deutschen Fassung (wie eine deutsche Symcon-Installation)
$GLOBALS['uebersetzung'] = json_decode(file_get_contents(__DIR__ . '/../libs/locale.json'), true)['translations']['de'];
class IPSModule {
    public $InstanceID = 1; public $attr = []; public $prop = [];
    public function __construct($id = 1) { $this->InstanceID = $id; }
    public function Create() {} public function ApplyChanges() {}
    public function UnregisterVariable($ident) { foreach ($GLOBALS['objs'] as $id => $o) { if (($o['ObjectIdent'] ?? '') === $ident && ($o['ParentID'] ?? 0) === $this->InstanceID && ($o['ObjectType'] ?? 0) === 2) { unset($GLOBALS['objs'][$id]); return true; } } return false; }
    public function Translate($t) { return $GLOBALS['uebersetzung'][$t] ?? $t; }
    public function SetStatus($s) { $this->status = $s; }
    public function SendDataToParent($j) { $r = $GLOBALS['parentReply']; if ($r instanceof Throwable) throw $r; return $r; }
    public function ReadPropertyInteger($n) { return $this->prop[$n] ?? 0; }
    public function ReadPropertyString($n) { return $this->prop[$n] ?? ''; }
    public function ReadPropertyBoolean($n) { return $this->prop[$n] ?? false; }
    public function ReadPropertyFloat($n) { return $this->prop[$n] ?? 0.0; }
    public function ReadAttributeString($n) { return $this->attr[$n] ?? ''; }
    public function WriteAttributeString($n, $v) { $this->attr[$n] = $v; }
    public function RegisterAttributeString($n, $d) { if (!isset($this->attr[$n])) $this->attr[$n] = $d; }
    public $attrb = [];
    public function RegisterAttributeBoolean($n, $d) { if (!isset($this->attrb[$n])) $this->attrb[$n] = $d; }
    public function ReadAttributeBoolean($n) { return $this->attrb[$n] ?? false; }
    public function WriteAttributeBoolean($n, $v) { $this->attrb[$n] = $v; }
    public $attri = [];
    public function RegisterAttributeInteger($n, $d) { if (!isset($this->attri[$n])) $this->attri[$n] = $d; }
    public function ReadAttributeInteger($n) { return $this->attri[$n] ?? 0; }
    public function WriteAttributeInteger($n, $v) { $this->attri[$n] = $v; }
    public $logs = [];
    public function LogMessage($text, $type) { $this->logs[] = [$type, $text]; }
    public function EnableAction($ident) {}
    public function SetTimerInterval($n, $ms) { $this->timers[$n] = $ms; }
    public function GetBuffer($n) { return $this->buf[$n] ?? ''; }
    public function SetBuffer($n, $v) { $this->buf[$n] = $v; }
    public $formFields = [];
    public function UpdateFormField($name, $prop, $value) { $this->formFields[$name][$prop] = $value; }
    public function GetIDForIdent($ident)
    {
        foreach ($GLOBALS['objs'] as $id => $o) {
            if (($o['ParentID'] ?? null) === $this->InstanceID && $o['ObjectIdent'] === $ident) {
                return $id;
            }
        }
        return false;
    }
    private function createVar($ident, $pos, $type)
    {
        $vid = 20000 + count($GLOBALS['objs']);
        $GLOBALS['objs'][$vid] = ['ObjectIdent' => $ident, 'ObjectType' => 2, 'ParentID' => $this->InstanceID, 'ObjectPosition' => $pos, 'VariableType' => $type, 'VariableCustomProfile' => ''];
        return $vid;
    }
    public function RegisterVariableFloat($ident, $name, $profile, $pos) { return $this->createVar($ident, $pos, 2); }
    public function RegisterVariableInteger($ident, $name, $profile, $pos) { return $this->createVar($ident, $pos, 1); }
    public function RegisterVariableBoolean($ident, $name, $profile, $pos) { return $this->createVar($ident, $pos, 0); }
    public function RegisterVariableString($ident, $name, $profile, $pos) { return $this->createVar($ident, $pos, 3); }
}

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? "OK   " : "FEHL ") . $name . "\n"; if (!$ok) $fail++; }

require __DIR__ . '/../libs/CHUB_Text.php';
CHUB_Text::setzen(function (string $t): string { return $GLOBALS['uebersetzung'][$t] ?? $t; });
require __DIR__ . '/../ChargerHubBridge/module.php';
$bridge = new ChargerHubBridge(10); $GLOBALS['bridge'] = $bridge;

// Kein Gateway
$GLOBALS['inst'][10] = ['ConnectionID' => 0];
check('not_connected', json_decode($bridge->Forward('{}'), true)['error'] === 'not_connected');
// Gateway inaktiv
$GLOBALS['inst'][10] = ['ConnectionID' => 20]; $GLOBALS['inst'][20] = ['InstanceStatus' => 104];
check('parent_inactive', json_decode($bridge->Forward('{}'), true)['error'] === 'parent_inactive');
// Aktiv, keine Antwort / Exception
$GLOBALS['inst'][20]['InstanceStatus'] = 102;
$GLOBALS['parentReply'] = '';
check('no_response (leer)', json_decode($bridge->Forward('{}'), true)['error'] === 'no_response');
$GLOBALS['parentReply'] = new RuntimeException('x');
check('no_response (Exception)', json_decode($bridge->Forward('{}'), true)['error'] === 'no_response');
// Binärwerte 0xFFFF / 0x8001 bit-genau über base64
$bin = chr(4) . chr(0) . pack('n', 0xFFFF) . pack('n', 0x8001);
$GLOBALS['parentReply'] = $bin;
$r = json_decode($bridge->Forward('{}'), true);
check('ok + base64 bit-genau', $r['ok'] === true && base64_decode($r['data'], true) === $bin);
// GetState / Unit-ID
$GLOBALS['props'][20]['DeviceID'] = 7;
$st = json_decode($bridge->GetState(), true);
check('GetState', $st['connected'] && $st['parentActive'] && $st['parentStatus'] === 102 && $st['unitId'] === 7);

// ChargerHub-Seite: ForwardViaBridge + Gateway-Client-Parsing
require __DIR__ . '/../ChargerHub/module.php';
$hub = new ChargerHub(1); $hub->prop = ['BridgeInstanceID' => 10, 'ConnectionType' => 'gateway'];
$m = new ReflectionMethod($hub, 'ForwardViaBridge');
check('Hub: Binärantwort unverändert', $m->invoke($hub, '{}') === $bin);
$hub->prop['BridgeInstanceID'] = 0;
check('Hub: ohne Brücke leer + no_bridge', $m->invoke($hub, '{}') === '' && $hub->attr['LastBridgeError'] === 'no_bridge');
$hub->prop['BridgeInstanceID'] = 10; $GLOBALS['inst'][20]['InstanceStatus'] = 104;
check('Hub: parent_inactive', $m->invoke($hub, '{}') === '' && $hub->attr['LastBridgeError'] === 'parent_inactive');
$GLOBALS['inst'][20]['InstanceStatus'] = 102;
$client = new CHUB_ModbusGatewayClient('', 0, 1, fn ($p) => $bin);
$regs = $client->readHolding(0, 2);
check('Gateway-Client: 0xFFFF/0x8001', $regs === [0xFFFF, 0x8001]);

// Verbund-Statuszeilen (SUITE.md 21.09.2026): live berechnet UND im ausgelieferten
// Formular-JSON angekommen (rekursiv, Platzhalter weg), je Zustand.
$form = ['elements' => [
    ['type' => 'ExpansionPanel', 'name' => 'P', 'items' => [
        ['type' => 'RowLayout', 'items' => [['type' => 'Label', 'name' => 'LinkBridgeStatus', 'caption' => 'LINKSTATUS']]],
    ]],
]];
$rep = new ReflectionMethod($hub, 'SetFormLabelCaption');
$ok = $rep->invokeArgs($hub, [&$form['elements'], 'LinkBridgeStatus', 'x']);
check('Statuszeile: rekursiv in verschachteltem Panel ersetzt', $ok && strpos(json_encode($form), 'LINKSTATUS') === false);

$ls = new ReflectionMethod($hub, 'LinkStatusLines');
$GLOBALS['parentReply'] = $bin;
$hub->prop = ['BridgeInstanceID' => 10, 'ConnectionType' => 'gateway'];
$l = $ls->invoke($hub);
check('Zeile Brücke ✅ (Gateway aktiv, Unit-ID)', strpos($l['LinkBridgeStatus'], '✅') === 0 && strpos($l['LinkBridgeStatus'], 'Unit-ID 7') !== false);
$GLOBALS['inst'][20]['InstanceStatus'] = 104;
check('Zeile Brücke ⚠️ (Gateway inaktiv)', strpos($ls->invoke($hub)['LinkBridgeStatus'], '⚠️') === 0);
$GLOBALS['inst'][20]['InstanceStatus'] = 102;
$hub->prop['BridgeInstanceID'] = 0;
check('Zeile Brücke ⛔ (keine Brücke)', strpos($ls->invoke($hub)['LinkBridgeStatus'], '⛔') === 0);
$l = $ls->invoke($hub);
foreach (['LinkDuplicateStatus', 'LinkEmsStatus', 'LinkGridStatus', 'LinkBatteryStatus', 'LinkVehicleStatus'] as $k) {
    check("Zeile $k vorhanden, ℹ️ ohne Partnermodul, kein Platzhalter", isset($l[$k]) && strpos($l[$k], 'ℹ️') === 0 && strpos($l[$k], 'LINKSTATUS') === false);
}
$hub->prop['DuplicateOfKey'] = 'ocpphub:999';
check('Zeile Dublette ⚠️ (Ziel fehlt)', strpos($ls->invoke($hub)['LinkDuplicateStatus'], '⚠️') === 0);

// „Wert kommt automatisch“ (SUITE.md 21.09.2026): MeterHub liefert den Zähler, Feld leer ->
// automatisch (Panel eingeklappt, Zeile 🔗); eigene Wahl -> ✏️, nie automatisch.
if (true) {
    function MHUB_GetFunctions($id) { return json_encode(['assignments' => [['function' => 'grid', 'latency' => 'realtime', 'powerID' => 500]]]); }
    function GetValue($id) { return $GLOBALS['objs'][$id]['Value'] ?? -1234; }
}
$GLOBALS['byGuid']['{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}'] = [77];
$gm = new ReflectionMethod($hub, 'GridMeterIsAutomatic');
$hub->prop = ['SurplusMeterID' => 0];
check('Feld: Zähler kommt automatisch, Feld leer -> automatisch', $gm->invoke($hub) === true);
check('Zeile 🔗 mit Wert und Quelle', strpos($ls->invoke($hub)['LinkGridStatus'], '🔗 Netzzähler:') === 0 && strpos($ls->invoke($hub)['LinkGridStatus'], '1234 W') !== false);
$hub->prop = ['SurplusMeterID' => 77];
check('Feld: eigene Wahl -> nicht automatisch, Zeile ✏️', $gm->invoke($hub) === false && strpos($ls->invoke($hub)['LinkGridStatus'], '✏️') === 0);

// 🔗-Zeilen grün, andere Standardfarbe
$f2 = [['type' => 'Label', 'name' => 'A', 'caption' => 'x'], ['type' => 'Label', 'name' => 'B', 'caption' => 'x']];
$rep->invokeArgs($hub, [&$f2, 'A', '🔗 Netzzähler: X (automatisch von MeterHub)']);
$rep->invokeArgs($hub, [&$f2, 'B', '✏️ Netzzähler: eigene Wahl']);
check('Farbe: 🔗 grün 0x2E8B3D, ✏️ Standard -1', $f2[0]['color'] === 0x2E8B3D && $f2[1]['color'] === -1);

// CHARX-Treiber (Handbuch 109999_en_09, Anhang 8.4): Adressen je Ladepunkt (x*1000), MSW zuerst,
// Einheiten (mV/mA/mW/Wh), Statuszeichen, Schreiben nur in x300/x301, Grenzen 6-80 A.
class FakeMb {
    public $r = []; public $w = []; public $reads = [];
    function set($a, $vals) { foreach ($vals as $i => $v) $this->r[$a + $i] = $v; }
    function readInput($a, $n) { return $this->readHolding($a, $n); }
    function u32sw($x, $o) { return (($x[$o + 1] & 0xFFFF) << 16) | ($x[$o] & 0xFFFF); }
    function readHolding($a, $n) { $this->reads[] = $a; $o = []; for ($i = 0; $i < $n; $i++) { if (!isset($this->r[$a + $i])) return null; $o[] = $this->r[$a + $i]; } return $o; }
    function u16($x, $o) { return $x[$o] & 0xFFFF; }
    function u32($x, $o) { return (($x[$o] & 0xFFFF) << 16) | ($x[$o + 1] & 0xFFFF); }
    function readStr($x, $o, $n) { $s = ''; for ($i = 0; $i < $n; $i++) $s .= chr(($x[$o + $i] >> 8) & 255) . chr($x[$o + $i] & 255); return rtrim($s, "\0 "); }
    function writeSingle($a, $v) { $this->w[$a] = $v; return true; }
    function writeMultiple($a, $v) { $this->w[$a] = $v[0]; return true; }
}
class FakeHub {
    public $v = []; public $cp = 2;
    function GetChargePointNo() { return $this->cp; }
    public $groups = [];
    function GroupActive($g) { return $this->groups[$g] ?? true; }
    public $notes = [];
    function LogNote($m) { $this->notes[] = CHUB_Text::t($m); }
    public $phaseInfo = null;
    function SetPhaseInfo($p, $s) { $this->phaseInfo = [$p, $s]; }
    function GetMaxCurrentA() { return 16; }
    function GetVarValue($i) { return $this->v[$i] ?? ''; }
    public $hidden = [];
    public $flags = []; public $via = 'cmd';
    function GetDaheimEnableVia() { return $this->via; }
    function SetVarHidden($i, $h) { $this->hidden[$i] = $h; }
    function GetDriverFlag($k) { return $this->flags[$k] ?? false; }
    function SetDriverFlag($k, $v) { $this->flags[$k] = $v; }
    function SetVarBool($i, $x) { $this->v[$i] = $x; } function SetVarInt($i, $x) { $this->v[$i] = $x; }
    function SetVarFloat($i, $x) { $this->v[$i] = $x; } function SetVarStr($i, $x) { $this->v[$i] = $x; }
}
$mb = new FakeMb(); $ch = new FakeHub(); $drv = new CharxDriver();
$b = 2000;
$mb->set($b + 299, [(ord('C') << 8) | ord('2')]);
$mb->set($b + 244, [0x0000, 0x2B67]);          // 11111 mW
$mb->set($b + 250, [0x0000, 0x0000, 0x0001, 0x86A0]); // 100000 Wh (INT64 über 4 Register)
$mb->set($b + 285, [0, 5430]); $mb->set($b + 287, [0, 3600]);
$mb->set($b + 289, [0, 0, 0x0000, 0x0BB8]);    // 3000 Wh
$mb->set($b + 232, [3, 33392, 3, 34392, 3, 35392]); // 230000/231000/232000 mV (MSW, LSW)
$mb->set($b + 238, [0, 10500, 0, 10600, 0, 10700]);
$mb->set($b + 300, [1]); $mb->set($b + 301, [13]); $mb->set($b + 120, [5]); $mb->set($b + 297, [7]);
$mb->set($b + 113, [0x4142, 0x4344, 0x4546]); $mb->set(110, [0x312E, 0x3900, 0, 0]);
$mb->set($b + 293, [0, 0x0040]);
check('CHARX lesen: Status/Leistung/Energie', $drv->readValues($mb, $ch) === true && $ch->v['state'] === 31 && $ch->v['vehicle_plugged'] === true && abs($ch->v['power'] - 11.111) < 0.001 && $ch->v['energy_total'] === 100.0 && $ch->v['energy_session'] === 3.0);
check('CHARX lesen: Spannung/Strom je Phase, Freigabe, Limit', $ch->v['voltage_l2'] === 231.0 && abs($ch->v['current_l3'] - 10.7) < 1e-9 && $ch->v['ctl_enable'] === true && $ch->v['ctl_curr_limit'] === 13 && $ch->v['release_mode'] === 5);
check('CHARX lesen: angewandtes Limit x297 = 7 A', ($ch->v['actual_curr'] ?? null) === 7.0);
check('CHARX lesen: Energie gesamt als INT64 (Hochwort 0, Tiefwort 100000 Wh)', $ch->v['energy_total'] === 100.0);
check('CHARX lesen: Verbindungszeit x285 / Ladezeit x287', ($ch->v['connection_time_sek'] ?? null) === 5430 && ($ch->v['ladezeit_sek'] ?? null) === 3600);
check('CHARX lesen: UID/Fehlercode', $ch->v['dev_serial'] === 'ABCDEF' && $ch->v['error_code'] === 0x40);
$ch->v['ctl_enable'] = true;
$drv->writeControl($mb, $ch, 'ctl_curr_limit', 4);
check('CHARX schreiben: Limit auf x301, mind. 6 A', $mb->w === [2301 => 6]);
$mb->w = []; $drv->writeControl($mb, $ch, 'ctl_curr_limit', 60); check('CHARX schreiben: Limit gedeckelt (Max 16 A)', $mb->w === [2301 => 16]);
$mb->w = []; $ch->v['ctl_curr_limit'] = 13; $drv->writeControl($mb, $ch, 'ctl_enable', false); check('CHARX schreiben: Sperre = 0 nach x301 (wie evcc), nicht x300', $mb->w === [2301 => 0] && $ch->v['ctl_enable'] === false);
$mb->w = []; $drv->writeControl($mb, $ch, 'ctl_curr_limit', 10);
check('CHARX: Limit bei gesperrter Freigabe nur gemerkt, nicht geschrieben', $mb->w === [] && $ch->v['ctl_curr_limit'] === 10);
$mb->w = []; $drv->writeControl($mb, $ch, 'ctl_enable', true);
check('CHARX schreiben: Freigabe = gemerktes Limit (10 A) nach x301', $mb->w === [2301 => 10] && $ch->v['ctl_enable'] === true);
$rb2 = new FakeMb(); $rh2 = new FakeHub();
$rb2->set(2299, [(ord('B') << 8) | ord('1')]); $rb2->set(2301, [0]);
$drv->readValues($rb2, $rh2);
check('CHARX lesen: x301 = 0 -> Freigabe aus', $rh2->v['ctl_enable'] === false && !isset($rh2->v['ctl_curr_limit']));
$mb2 = new FakeMb();
check('CHARX ohne Antwort: connected false', $drv->readValues($mb2, new FakeHub()) === false);

// DaheimLader: nicht lesbares Register 0x300A -> Schalter ausgeblendet, lesbar -> sichtbar.
$dmb = new FakeMb(); $dh = new FakeHub(); $dd = new DaheimLaderDriver();
for ($i = 0; $i < 114; $i++) { $dmb->r[$i] = 0; }
$dmb->r[0] = 1;
$dmb->reads = []; $dd->readValues($dmb, $dh);
check('DaheimLader: 0x300A nicht lesbar -> Variable ausgeblendet', ($dh->hidden['ctl_auto_phase_switch'] ?? null) === true && !isset($dh->v['ctl_auto_phase_switch']));
$n1 = count(array_filter($dmb->reads, fn ($a) => $a === 0x300A));
$dmb->reads = []; $dd->readValues($dmb, $dh);
$n2 = count(array_filter($dmb->reads, fn ($a) => $a === 0x300A));
check('DaheimLader: 0x300A nach Fehlschlag nicht erneut abgefragt (1x, dann 0x)', $n1 === 1 && $n2 === 0 && $dh->flags['no_auto_phase_switch'] === true);
$dh2 = new FakeHub(); $dmb->r[0x300A] = 1; $dd->readValues($dmb, $dh2);
check('DaheimLader: 0x300A lesbar -> sichtbar, Wert übernommen', ($dh2->hidden['ctl_auto_phase_switch'] ?? null) === false && $dh2->v['ctl_auto_phase_switch'] === true);

// Schreibprotokoll: Roh-Anfrage (FC16, Unit 255, Reg 95, Wert 1) und Antwort bit-genau erfasst.
if (function_exists('pcntl_fork')) {
    $srv = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
    $port = (int)substr(strrchr(stream_socket_get_name($srv, false), ':'), 1);
    $tc = new CHUB_ModbusTcpClient('127.0.0.1', $port, 255);
    $pid = pcntl_fork();
    if ($pid === 0) {
        $c = stream_socket_accept($srv, 5); $req = fread($c, 64);
        fwrite($c, substr($req, 0, 2) . "\x00\x00\x00\x06\xff\x10\x00\x5f\x00\x01"); fclose($c); exit(0);
    }
    $okw = $tc->writeMultiple(95, [1]);
    pcntl_waitpid($pid, $st2);
    $tr = $tc->writeTrace[0] ?? '';
    check('Schreibprotokoll: Anfrage FC16 Reg 95 = 1, Unit 255, bit-genau', $okw === true && preg_match('/^FC16 Reg 95 Werte \\[1\\] \\| Unit 255 \\| Anfrage [0-9a-f]{4}00000009ff10005f0001020001 \\|/', $tr) === 1);
    check('Schreibprotokoll: Antwort erfasst', preg_match('/Antwort [0-9a-f]{4}00000006ff10005f0001$/', $tr) === 1);
} else {
    echo "SKIP Schreibprotokoll (pcntl nicht verfügbar)\n";
}

// DaheimLader: Ladefreigabe über Ladebefehl (95: 1/2, Standard) oder Stromlimit (91, wie evcc: Freigabe >= 6 A, Sperre 0,1 A).
$wm = new FakeMb(); $wh = new FakeHub(); $wh->v['ctl_curr_limit'] = 10;
$dd->writeControl($wm, $wh, 'ctl_enable', true);  $a = $wm->w;
$dd->writeControl($wm, $wh, 'ctl_enable', false); $b = $wm->w;
check('DaheimLader Standard: Freigabe über Register 95 (1/2), Register 91 unberührt', $a === [95 => 1] && $b === [95 => 2]);
$wm = new FakeMb(); $wh = new FakeHub(); $wh->via = 'limit'; $wh->v['ctl_curr_limit'] = 10; $wh->v['ctl_enable'] = false;
$dd->writeControl($wm, $wh, 'ctl_curr_limit', 12);
check('DaheimLader Limit-Modus: Limit bei gesperrter Freigabe nur gemerkt, nicht geschrieben', $wm->w === [] && $wh->v['ctl_curr_limit'] === 12);
$dd->writeControl($wm, $wh, 'ctl_enable', true);
check('DaheimLader Limit-Modus: Freigabe schreibt Limit x10 in Register 91 (12 A = 120)', $wm->w === [91 => 120]);
$dd->writeControl($wm, $wh, 'ctl_enable', false);
check('DaheimLader Limit-Modus: Sperre schreibt 1 (0,1 A) in Register 91, nicht 0', $wm->w === [91 => 1]);
$rb = new FakeMb(); $rh = new FakeHub(); $rh->via = 'limit';
for ($i = 0; $i < 114; $i++) { $rb->r[$i] = 0; } $rb->r[0] = 1; $rb->r[91] = 100;
$dd->readValues($rb, $rh);
check('DaheimLader Limit-Modus: Rücklesen Register 91 = 100 -> Freigabe an, 10 A', $rh->v['ctl_enable'] === true && $rh->v['ctl_curr_limit'] === 10);
$rb->r[91] = 1; $dd->readValues($rb, $rh);
check('DaheimLader Limit-Modus: Rücklesen Register 91 = 1 -> Freigabe aus', $rh->v['ctl_enable'] === false);

// Dauerhafte Verbindung (CHUB_ModbusTcpClient::persistent): zwei Schreibzugriffe laufen über
// dieselbe wiederverwendete TCP-Verbindung statt über zwei getrennte (Fund sieckendieck).
$srv2 = stream_socket_server('tcp://127.0.0.1:0', $en2, $es2);
$port2 = (int)substr(strrchr(stream_socket_get_name($srv2, false), ':'), 1);
$pc = new CHUB_ModbusTcpClient('127.0.0.1', $port2, 1);
$pc->persistent = true;
$pid2 = pcntl_fork();
if ($pid2 === 0) {
    $c = stream_socket_accept($srv2, 5); // genau EINE eingehende Verbindung für beide Schreibzugriffe
    for ($i = 0; $i < 2; $i++) {
        $req = fread($c, 64);
        if ($req === false || $req === '') { exit(1); }
        fwrite($c, substr($req, 0, 2) . "\x00\x00\x00\x06\x01\x10\x00\x5f\x00\x01");
    }
    fclose($c);
    exit(0);
}
$r1 = $pc->writeMultiple(95, [1]);
$r2 = $pc->writeMultiple(95, [1]);
pcntl_waitpid($pid2, $st3);
check('Dauerhafte Verbindung: zwei Schreibzugriffe über dieselbe (geteilte) Verbindung', $r1 === true && $r2 === true && pcntl_wexitstatus($st3) === 0);

// Symcon-Review-Fund (SUITE.md 9m, Referenz InverterHub-Fix, 28.09.2026): Position nur bei
// Neuanlage einer Variable setzen, nicht bei jedem ApplyChanges — sonst wirft ein „Übernehmen"
// eine manuelle Umsortierung im Objektbaum wieder auf die feste Reihenfolge zurück.
$rvHub = new ChargerHub(777);
$rv = new ReflectionMethod($rvHub, 'RegisterVar');
$fvbi = new ReflectionMethod($rvHub, 'FindVarByIdent');
$def = ['connected', 'Verbindung', 'B', '', false, 'errors', ''];
$rv->invoke($rvHub, $def, 5);
$vid = $fvbi->invoke($rvHub, 'connected');
check('RegisterVar: Neuanlage bekommt die übergebene Position', $vid && $GLOBALS['objs'][$vid]['ObjectPosition'] === 5);
// Nutzer sortiert im Objektbaum manuell um ...
$GLOBALS['objs'][$vid]['ObjectPosition'] = 42;
// ... und ein zweites ApplyChanges (andere Positionsnummer, wie bei einer echten Neuberechnung) darf das nicht zurücksetzen.
$rv->invoke($rvHub, $def, 9);
check('RegisterVar: Position bei erneutem ApplyChanges NICHT zurückgesetzt (Symcon-Review-Fund 9m)', $GLOBALS['objs'][$vid]['ObjectPosition'] === 42);

// „Auswahlfelder: Zeile folgt der Auswahl“ (SUITE.md 21.09.2026, EMS-Fund 28.09.2026): die
// Dubletten-Statuszeile muss der noch nicht übernommenen Formularauswahl folgen, nicht der
// gespeicherten Property.
$dcHub = new ChargerHub(778);
$dcHub->prop = ['Active' => true, 'DuplicateOfKey' => '']; // gespeichert: keine Zuordnung
$dcHub->RequestAction('DuplicateOfKeyChanged', 'ocpphub:999'); // Auswahl im Formular: Ziel #999 (existiert nicht)
check('DuplicateOfKeyChanged: Zeile folgt der Auswahl (⚠️ fehlendes Ziel), nicht der gespeicherten Property (ℹ️)', ($dcHub->formFields['LinkDuplicateStatus']['caption'] ?? '') !== '' && strpos($dcHub->formFields['LinkDuplicateStatus']['caption'], '⚠️') === 0);
$dcHub->RequestAction('DuplicateOfKeyChanged', '');
check('DuplicateOfKeyChanged: Auswahl zurück auf leer -> ℹ️-Zeile', strpos($dcHub->formFields['LinkDuplicateStatus']['caption'], 'ℹ️') === 0);

// Angesteckt-/Abgesteckt-Zeit (Wunsch Mstaudi): aus dem Wechsel von „Fahrzeug verbunden“ abgeleitet.
$GLOBALS['objs'][40001] = ['ObjectIdent' => 'vehicle_plugged', 'ObjectType' => 2, 'ParentID' => 779];
$GLOBALS['objs'][40002] = ['ObjectIdent' => 'plugged_in_at',  'ObjectType' => 2, 'ParentID' => 779, 'Value' => 0];
$GLOBALS['objs'][40003] = ['ObjectIdent' => 'plugged_out_at', 'ObjectType' => 2, 'ParentID' => 779, 'Value' => 0];
$pt = new ChargerHub(779);
$pt->prop = ['Manufacturer' => 'peblar', 'PlugTimes' => true];
$pt->RegisterAttributeInteger('PlugState', -1);
$pt->SetVarBool('vehicle_plugged', false);
check('Zeiten: erster gesehener Zustand setzt KEINEN Zeitstempel', $GLOBALS['objs'][40002]['Value'] === 0 && $GLOBALS['objs'][40003]['Value'] === 0);
$pt->SetVarBool('vehicle_plugged', true);
$inAt = $GLOBALS['objs'][40002]['Value'];
check('Zeiten: Wechsel auf angesteckt setzt „Angesteckt um“ (jetzt)', abs($inAt - time()) <= 5 && $GLOBALS['objs'][40003]['Value'] === 0);
$GLOBALS['objs'][40002]['Value'] = 123;
$pt->SetVarBool('vehicle_plugged', true);
check('Zeiten: gleicher Zustand beim nächsten Poll ändert nichts', $GLOBALS['objs'][40002]['Value'] === 123);
$pt->SetVarBool('vehicle_plugged', false);
check('Zeiten: Wechsel auf abgesteckt setzt „Abgesteckt um“, „Angesteckt um“ bleibt', abs($GLOBALS['objs'][40003]['Value'] - time()) <= 5 && $GLOBALS['objs'][40002]['Value'] === 123);
$pt2 = new ChargerHub(779);
$pt2->prop = ['Manufacturer' => 'peblar', 'PlugTimes' => true];
$pt2->RegisterAttributeInteger('PlugState', -1);
$GLOBALS['objs'][40002]['Value'] = 0; $GLOBALS['objs'][40003]['Value'] = 0;
$pt2->SetVarBool('vehicle_plugged', true);
check('Zeiten: nach Neustart/Einschalten (Zustand unbekannt) steckendes Fahrzeug bekommt keine Zeit', $GLOBALS['objs'][40002]['Value'] === 0);
$pt3 = new ChargerHub(779);
$pt3->prop = ['Manufacturer' => 'peblar', 'PlugTimes' => false];
$pt3->RegisterAttributeInteger('PlugState', 0);
$pt3->SetVarBool('vehicle_plugged', true);
check('Zeiten: Option aus -> nie Zeitstempel', $GLOBALS['objs'][40002]['Value'] === 0);
$pt4 = new ChargerHub(779);
$pt4->prop = ['Manufacturer' => 'alfen', 'PlugTimes' => true];
check('Zeiten: Alfen hat kein „Fahrzeug verbunden“ -> Funktion nicht aktiv', (new ReflectionMethod($pt4, 'PlugTimesActive'))->invoke($pt4) === false);


// Stolperstein 31 (Vorfall Paul 15.11.2026): Lesen und Schreiben am selben Gerät gegeneinander sperren,
// Schreibfehler sichtbar machen, ein Wiederholversuch bei Verbindungsfehler.
$closed = stream_socket_server('tcp://127.0.0.1:0', $e1, $e2); $closedPort = (int)substr(strrchr(stream_socket_get_name($closed, false), ':'), 1); fclose($closed);
$cc = new CHUB_ModbusTcpClient('127.0.0.1', $closedPort, 1);
$cc->writeSingle(5, 1);
check('Schreibfehler: Verbindungsgrund (errstr/errno) im Fehlertext', strpos($cc->lastWriteError, 'Verbindung fehlgeschlagen:') === 0 && $cc->connectError !== '');
check('Schreibfehler: Verbindungsfehler ist wiederholbar', $cc->writeRetryable === true);
$GLOBALS['objs'][50001] = ['ObjectIdent' => 'ctl_write_fail_count', 'ObjectType' => 2, 'ParentID' => 790, 'Value' => 0];
$GLOBALS['objs'][50002] = ['ObjectIdent' => 'ctl_write_fail_time',  'ObjectType' => 2, 'ParentID' => 790, 'Value' => 0];
$GLOBALS['objs'][50003] = ['ObjectIdent' => 'ctl_write_fail_text',  'ObjectType' => 2, 'ParentID' => 790, 'Value' => ''];
$GLOBALS['objs'][50004] = ['ObjectIdent' => 'ctl_write_ok_time',    'ObjectType' => 2, 'ParentID' => 790, 'Value' => 0];
$sh = new ChargerHub(790);
$sh->prop = ['Active' => true, 'Manufacturer' => 'goe', 'ConnectionType' => 'direct', 'Host' => '127.0.0.1', 'Port' => $closedPort, 'UnitId' => 1];
$GLOBALS['semaLog'] = []; $GLOBALS['semaBusy'] = false;
$t0 = microtime(true);
$sh->RequestAction('ctl_enable', true);
$dt = microtime(true) - $t0;
check('Schreiben: Sperre je Host:Port wird geholt und wieder freigegeben', ($GLOBALS['semaLog'][0] ?? '') === 'enter CHUB_IO_127.0.0.1:' . $closedPort && end($GLOBALS['semaLog']) === 'leave CHUB_IO_127.0.0.1:' . $closedPort);
check('Schreiben: Verbindungsfehler -> ein Wiederholversuch nach ca. 1,5 s', $dt >= 1.4 && $dt < 6);
check('Schreiben: Fehler zählt in ctl_write_fail_count, fail_time und fail_text gesetzt', $GLOBALS['objs'][50001]['Value'] === 1 && abs($GLOBALS['objs'][50002]['Value'] - time()) <= 5 && strpos($GLOBALS['objs'][50003]['Value'], 'ctl_enable: ') === 0);
check('Schreiben: Fehlerlog enthält den Grund, Wiederholung als Warnung', count(array_filter($sh->logs, fn ($l) => $l[0] === KL_ERROR && strpos($l[1], 'Schreibfehler ctl_enable:') === 0)) === 1 && count(array_filter($sh->logs, fn ($l) => $l[0] === KL_WARNING && strpos($l[1], 'Wiederholversuch') !== false)) === 1);
// Sperre belegt: Schreiben fällt mit Grund aus, ohne das Gerät anzufassen; der Lesezyklus fällt still aus.
$GLOBALS['semaBusy'] = true; $GLOBALS['semaLog'] = [];
$sh->RequestAction('ctl_enable', true);
check('Schreiben: Sperre belegt -> Fehler „Gerät belegt“ gezählt', $GLOBALS['objs'][50001]['Value'] === 2 && strpos($GLOBALS['objs'][50003]['Value'], 'Gerät belegt') !== false);
check('Schreiben: Sperre belegt -> keine Freigabe einer fremden Sperre', !in_array('leave CHUB_IO_127.0.0.1:' . $closedPort, $GLOBALS['semaLog'], true));
$GLOBALS['semaBusy'] = false;
// Gateway/openWB: keine Gerätesperre (Splitter serialisiert / HTTP).
$gw = new ChargerHub(791); $gw->prop = ['Manufacturer' => 'keba', 'ConnectionType' => 'gateway', 'Host' => 'x', 'Port' => 502];
$ow = new ChargerHub(792); $ow->prop = ['Manufacturer' => 'openwb', 'Host' => 'x', 'Port' => 80];
$dln = new ReflectionMethod($gw, 'DeviceLockName');
check('Gerätesperre: Gateway und openWB ohne Sperre, direkter Weg mit', $dln->invoke($gw) === null && $dln->invoke($ow) === null && $dln->invoke($sh) === 'CHUB_IO_127.0.0.1:' . $closedPort);

// Vertrag 1.7: Zeit-Referenzfelder (0 = Variable nicht vorhanden).
$GLOBALS['objs'][40010] = ['ObjectIdent' => 'plugged_in_at',        'ObjectType' => 2, 'ParentID' => 780];
$GLOBALS['objs'][40011] = ['ObjectIdent' => 'ladezeit_sek',         'ObjectType' => 2, 'ParentID' => 780];
$gf = new ChargerHub(780);
$gf->prop = ['Manufacturer' => 'charx'];
$gf->RegisterAttributeInteger('LastSeenAt', 0);
$fn7 = $gf->GetFunctions()[0];
check('Vertrag 1.7-Felder bleiben im aktuellen Vertrag (contractVersion >= 1.7)', version_compare($fn7['contractVersion'], '1.7', '>='));
check('Vertrag 1.7: vorhandene Zeit-Variablen als ID, fehlende als 0', $fn7['pluggedInAtID'] === 40010 && $fn7['chargeTimeSecID'] === 40011 && $fn7['pluggedOutAtID'] === 0 && $fn7['connectionTimeSecID'] === 0);

// Store-Review-Konvention (12.10.2026): Logging nur über $this->LogMessage(), nie über die globale
// Log-Funktion. Strukturtest über alle Moduldateien + Funktionstest für den Callback der Bibliotheksklasse.
$logFree = true;
foreach (['ChargerHub/module.php', 'ChargerHubBridge/module.php', 'ChargerHubDiscovery/module.php'] as $f) {
    if (strpos(file_get_contents(__DIR__ . '/../' . $f), 'IPS_LogMessage' . '(') !== false) {
        $logFree = false;
        echo "  Fundstelle: $f\n";
    }
}
check('Logging: kein IPS_LogMessage( in den Moduldateien (nur $this->LogMessage)', $logFree);
$lg = new CHUB_ModbusGatewayClient('', 0, 1, fn ($p) => '');
$captured = [];
$lg->logger = function (string $m) use (&$captured) { $captured[] = $m; };
$lg->writeMultiple(95, [1]);
$lg->writeMultiple(95, [1]);
check('Logging: Gateway-Client meldet den Schreib-Hinweis über den Callback (einmal)', count($captured) === 1 && strpos($captured[0], 'Symbox-Gateway') === 0);
$lh = new ChargerHub(781);
$lh->prop = ['Active' => true, 'DemoMode' => true];
$lh->RequestAction('ctl_enable', true);
check('Logging: Vorführmodus loggt per LogMessage (KL_WARNING)', ($lh->logs[0][0] ?? null) === KL_WARNING && strpos($lh->logs[0][1], 'Vorführmodus') === 0);

// Gerätetausch (vormals MigrationsHub): neuer Präfix GTAUSCH_ wird von der Suche genutzt (13.10.2026).
function GTAUSCH_FindLegacyCandidates($id, $host, $port = 0, $unitId = 0, $excl = 0)
{
    $GLOBALS['gtauschCall'] = [$id, $host, $port, $unitId, $excl];
    return [['InstanceID' => 51234, 'Name' => 'Alte Wallbox']];
}
$GLOBALS['byGuid']['{330717BB-E309-41A2-90A8-FDA3179ED948}'] = [900];
$GLOBALS['inst'][51234] = ['ModuleInfo' => ['ModuleID' => '{OTHER}']];
require __DIR__ . '/../ChargerHubDiscovery/module.php';
$disc = new ChargerHubDiscovery(782);
$disc->prop = ['Port' => 502];
$lc = new ReflectionMethod($disc, 'LegacyCandidateFor');
$res = $lc->invoke($disc, '192.168.1.50', 255, 777);
check('Gerätetausch: GTAUSCH_FindLegacyCandidates wird mit unveränderten Parametern genutzt', ($GLOBALS['gtauschCall'] ?? null) === [900, '192.168.1.50', 502, 255, 777] && $res['id'] === 51234 && $res['ambiguous'] === false);
$srcDisc = file_get_contents(__DIR__ . '/../ChargerHubDiscovery/module.php');
check('Gerätetausch: neuer Präfix zuerst, alter MIGHUB_ als Rückfall (Suche und Vorbereiten)',
    strpos($srcDisc, "function_exists('GTAUSCH_FindLegacyCandidates')") < strpos($srcDisc, "elseif (function_exists('MIGHUB_FindLegacyCandidates')")
    && strpos($srcDisc, "function_exists('GTAUSCH_PrefillMigration')") < strpos($srcDisc, "elseif (function_exists('MIGHUB_PrefillMigration')"));

// Store-Review-Funde (EMS, 18.10.2026): (1) Presentation-OPTIONS-Farbschlüssel hängen von der Darstellung ab
// (Wertanzeige kennt nur ColorActive/ColorValue, ein 'Color' bricht in Symcon 9.1 das Anlegen ab). ChargerHub
// nutzt klassische Variablenprofile statt Presentation-OPTIONS; der Test hält das fest, bis das jemand ändert.
// (2) Variablen-Pflege in ApplyChanges darf nicht von Fremdmodul-Abfragen abhängen (löscht sonst beim
// Symcon-Start, wenn die Fremdinstanz noch nicht instanziiert ist).
$noPresentation = true;
foreach (['ChargerHub/module.php', 'ChargerHubBridge/module.php', 'ChargerHubDiscovery/module.php'] as $f) {
    $src = file_get_contents(__DIR__ . '/../' . $f);
    if (preg_match("/'(ColorValue|ColorActive|VALUE_PRESENTATION|PRESENTATION_)/", $src) || stripos($src, 'SetVariableCustomPresentation') !== false) {
        $noPresentation = false;
        echo "  Fundstelle Presentation: $f\n";
    }
}
check('Presentation: keine Presentation-OPTIONS/Farbschlüssel in den Moduldateien (klassische Profile)', $noPresentation);
$noCustomProfile = true;
foreach (['ChargerHub/module.php', 'ChargerHubDiscovery/module.php', 'ChargerHubBridge/module.php'] as $f) {
    if (preg_match('/IPS_SetVariableCustom(Profile|Presentation)\\(/', file_get_contents(__DIR__ . '/../' . $f))) { $noCustomProfile = false; echo "  Fundstelle: $f\n"; }
}
check('Prüfliste 28: kein benutzerdefiniertes Profil/Darstellung gesetzt (nur Standarddarstellung über RegisterVariable*)', $noCustomProfile);
$rvm = new ReflectionMethod('ChargerHub', 'RegisterVariables');
$rvLines = array_slice(file($rvm->getFileName()), $rvm->getStartLine() - 1, $rvm->getEndLine() - $rvm->getStartLine() + 1);
$rvBody = implode('', $rvLines);
check('ApplyChanges-Variablenpflege: RegisterVariables() fragt keine Fremdmodule ab (function_exists/GetFunctions/Instanzliste)',
    strpos($rvBody, 'function_exists(') === false && strpos($rvBody, '_GetFunctions(') === false && strpos($rvBody, 'IPS_GetInstanceListByModuleID') === false);

// go-e: vertauschte Wortreihenfolge der 32-Bit-Werte wird an der Netzspannung ERKANNT und gemeldet, aber nicht
// ausgeglichen (Entscheidung Dietmar, 20.10.2026; Fund baraka/Adam): keine falschen Werte in Variablen/Archiv.
$goe = new GoeChargerDriver();
function goeRegs(FakeMb $m, array $volts, bool $swapped) {
    $m->set(100, [2]);
    foreach ($volts as $i => $v) { $m->set(108 + $i * 2, $swapped ? [$v, 0] : [0, $v]); }
    foreach ([0, 1, 2] as $i) { $m->set(114 + $i * 2, $swapped ? [62, 0] : [0, 62]); }  // 6,2 A (0,1 A)
    $m->set(128, $swapped ? [0x73B5, 0x0001] : [0x0001, 0x73B5]);                         // 95157 = 9515,7 kWh
}
$gm = new FakeMb(); goeRegs($gm, [224, 223, 225], true);
$gh = new FakeHub(); $gh->groups['GoeWordSwap'] = false;
$goe->readValues($gm, $gh);
check('go-e: vertauschte Wortreihenfolge (Spannung [V, 0]) erkannt, Merker gesetzt, Hinweis einmal im Log', ($gh->flags['goe_order_mismatch'] ?? false) === true && count($gh->notes) === 1 && strpos($gh->notes[0], 'Register tauschen') !== false);
check('go-e: bei Vertauschung KEINE 32-Bit-Werte in Variablen (keine 14 Mio. V, kein Archiv-Müll), Status weiter gelesen', !isset($gh->v['voltage_l1']) && !isset($gh->v['current_l1']) && !isset($gh->v['energy_total']) && ($gh->v['state'] ?? null) === 2);
$gh->notes = []; $goe->readValues($gm, $gh);
check('go-e: kein erneuter Hinweis bei folgenden Polls', count($gh->notes) === 0);
$gm2 = new FakeMb(); goeRegs($gm2, [224, 223, 225], false);
$gh2 = new FakeHub(); $gh2->groups['GoeWordSwap'] = false;
$goe->readValues($gm2, $gh2);
check('go-e: Standardreihenfolge ([0, V]) liest normal (224 V, 6,2 A, 9515,7 kWh), kein Hinweis', empty($gh2->flags['goe_order_mismatch']) && count($gh2->notes) === 0 && ($gh2->v['voltage_l1'] ?? null) === 224.0 && abs(($gh2->v['current_l1'] ?? 0) - 6.2) < 1e-9 && abs(($gh2->v['energy_total'] ?? 0) - 9515.7) < 1e-6);
$gm3 = new FakeMb(); goeRegs($gm3, [0, 0, 0], false);
$gh3 = new FakeHub(); $gh3->groups['GoeWordSwap'] = false;
$goe->readValues($gm3, $gh3);
check('go-e: ohne Spannung (0 V) keine Entscheidung und kein Hinweis', empty($gh3->flags['goe_order_mismatch']) && count($gh3->notes) === 0);
$gm4 = new FakeMb(); goeRegs($gm4, [224, 223, 225], true);
$gh4 = new FakeHub(); $gh4->groups['GoeWordSwap'] = true; // Nutzer erzwingt „getauscht“
$goe->readValues($gm4, $gh4);
check('go-e: erzwungene Option liest vertauschte Werte richtig (224 V, 9515,7 kWh), keine Erkennung/kein Hinweis', empty($gh4->flags['goe_order_mismatch']) && count($gh4->notes) === 0 && ($gh4->v['voltage_l1'] ?? null) === 224.0 && abs(($gh4->v['energy_total'] ?? 0) - 9515.7) < 1e-6);
$gm5 = new FakeMb(); goeRegs($gm5, [224, 223, 225], true);
$gh5 = new FakeHub(); $gh5->groups['GoeWordSwap'] = false;
$goe->readValues($gm5, $gh5);
$gm6 = new FakeMb(); goeRegs($gm6, [224, 223, 225], false);
$gh5->notes = []; $goe->readValues($gm6, $gh5);
check('go-e: nach Korrektur am Gerät folgt die Erkennung ohne Übernehmen (Merker zurück, Werte wieder da, ein Hinweis)', ($gh5->flags['goe_order_mismatch'] ?? true) === false && count($gh5->notes) === 1 && ($gh5->v['voltage_l1'] ?? null) === 224.0 && abs(($gh5->v['energy_total'] ?? 0) - 9515.7) < 1e-6);
// Firmware-Version als 4-Byte-Zeichenkette hängt an derselben Wortreihenfolge (Adam: FW 56.2 kam als „.256“).
$fm = new FakeMb(); $fm->set(100, [2]); $fm->set(105, [0x2E32, 0x3536]); // „.2“ „56“ = vertauscht
$fh = new FakeHub(); $fh->groups['GoeWordSwap'] = true;
$goe->readValues($fm, $fh);
check('go-e Firmware-String: bei erzwungener Option Wörter getauscht -> „56.2“ statt „.256“', ($fh->v['dev_firmware'] ?? null) === '56.2');
$fm2 = new FakeMb(); $fm2->set(100, [2]); $fm2->set(105, [0x3536, 0x2E32]);
$fh2 = new FakeHub(); $fh2->groups['GoeWordSwap'] = false;
$goe->readValues($fm2, $fh2);
check('go-e Firmware-String: Standardreihenfolge -> „56.2“', ($fh2->v['dev_firmware'] ?? null) === '56.2');
$fh3 = new FakeHub(); $fh3->groups['GoeWordSwap'] = false; $fh3->flags['goe_order_mismatch'] = true;
$fm3 = new FakeMb(); $fm3->set(100, [2]); $fm3->set(105, [0x2E32, 0x3536]);
$goe->readValues($fm3, $fh3);
check('go-e Firmware-String: bei erkannter, nicht ausgeglichener Vertauschung nicht übernommen', !isset($fh3->v['dev_firmware']));

// Leistung je Phase: Einheit 0,1 W (Rohwert 40000 = 4000 W), vorher 1000-fach zu groß (4 000 000 W).
$pm = new FakeMb(); $pm->set(100, [2]);
$pm->set(146, [0, 40000]); $pm->set(148, [0, 40000]); $pm->set(150, [0, 39000]);
$pm->set(120, [0x0006, 0x4190 + 0]);                 // Gesamtleistung 0,01 W: 0x00064190 = 410000 = 4100 W
$ph = new FakeHub(); $ph->groups['GoeWordSwap'] = false;
$goe->readValues($pm, $ph);
check('go-e Leistung je Phase: Rohwert 40000 = 4000 W (0,1 W), nicht 4 000 000 W', ($ph->v['power_l1'] ?? null) === 4000.0 && ($ph->v['power_l2'] ?? null) === 4000.0 && ($ph->v['power_l3'] ?? null) === 3900.0);

// Kleine NEGATIVE Leistung im Leerlauf (Messoffset, Rohwert −10 = 0xFFFFFFF6) darf nicht als 42 949 672,86 W im Archiv landen
// (Fund Paul 24.10.2026: Ladesitzung mit 288 kWh).
$nm = new FakeMb(); $nm->set(100, [2]);
$nm->set(120, [0xFFFF, 0xFFF6]);                      // Gesamtleistung −10 (0,01 W)
$nm->set(146, [0xFFFF, 0xFFFB]);                      // Leistung L1 −5 (0,1 W)
$nh = new FakeHub(); $nh->groups['GoeWordSwap'] = false;
$goe->readValues($nm, $nh);
check('go-e: negative Gesamtleistung (−10) wird 0 W, nicht 42 949 672,86 W', ($nh->v['power'] ?? null) === 0.0);
check('go-e: negative Phasenleistung (−5) wird 0 W', ($nh->v['power_l1'] ?? null) === 0.0);
// Schutz im Hub: Leistung über 1 MW wird nie geschrieben
$GLOBALS['objs'][53050] = ['ObjectIdent' => 'power', 'ObjectType' => 2, 'ParentID' => 7860, 'Value' => 123.0];
$ph2 = new ChargerHub(7860);
$ph2->SetVarFloat('power', 42949672.86);
check('Hub: Leistung über 1 MW wird verworfen (alter Wert bleibt)', $GLOBALS['objs'][53050]['Value'] === 123.0);
$ph2->SetVarFloat('power', 3200.0);
check('Hub: plausible Leistung wird geschrieben', $GLOBALS['objs'][53050]['Value'] === 3200.0);

// Sichtbarer Hinweis im Formular
$hf = new ChargerHub(783);
$hf->prop = ['Manufacturer' => 'goe'];
$hi = new ReflectionMethod($hf, 'GoeOrderHintItems');
check('go-e Formularhinweis: ohne Merker kein Hinweis', $hi->invoke($hf) === []);
$hf->RegisterAttributeString('DriverFlags', '{}');
$hf->SetDriverFlag('goe_order_mismatch', true);
$items = $hi->invoke($hf);
check('go-e Formularhinweis: bei Vertauschung ⚠️-Zeile mit App-Anleitung (Register tauschen) und „NICHT übernommen“', count($items) === 1 && strpos($items[0]['caption'], '⚠️') === 0 && strpos($items[0]['caption'], 'Swap registers') !== false && strpos($items[0]['caption'], 'API settings') !== false && strpos($items[0]['caption'], 'NOT adopted') !== false);
$hf->prop['GoeWordSwap'] = true;
check('go-e Formularhinweis: bei erzwungener Option kein Hinweis', $hi->invoke($hf) === []);

// MeterHub „Virtueller Zähler“ (MHUBV_) als Netzzähler-Quelle (Stefan/somm: Netzbetreiber-Zähler per MQTT-Variable).
function MHUBV_GetFunctions($id) { return json_encode(['assignments' => [['function' => 'grid', 'latency' => 'realtime', 'authority' => 'auxiliary', 'powerID' => 600]]]); }
$GLOBALS['byGuid']['{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}'] = [];            // kein normaler MeterHub vorhanden
$GLOBALS['byGuid']['{ADF18291-2E60-4354-92F5-B96863C127C8}'] = [88];          // nur ein Virtueller Zähler
$GLOBALS['inst'][88] = ['ModuleInfo' => ['ModuleID' => '{ADF18291-2E60-4354-92F5-B96863C127C8}']];
$vm = new ChargerHub(784);
$vm->prop = ['SurplusMeterID' => 0];
$gmv = new ReflectionMethod($vm, 'GridMeterIsAutomatic');
check('Virtueller Zähler: ohne MeterHub-Instanz als Netzzähler automatisch gefunden', $gmv->invoke($vm) === true);
$vls = new ReflectionMethod($vm, 'LinkStatusLines');
$vline = $vls->invoke($vm)['LinkGridStatus'];
check('Virtueller Zähler: Statuszeile 🔗 mit Wert (+ = Bezug, -1234 = 1234 W Überschuss)', strpos($vline, '🔗 Netzzähler:') === 0 && strpos($vline, '1234 W') !== false);
$vm->prop = ['SurplusMeterID' => 88];
check('Virtueller Zähler: von Hand gewählt (✏️), Instanz wird über ihre Modul-GUID erkannt', $gmv->invoke($vm) === false && strpos($vls->invoke($vm)['LinkGridStatus'], '✏️') === 0 && strpos($vls->invoke($vm)['LinkGridStatus'], '1234 W') !== false);
$GLOBALS['byGuid']['{ADF18291-2E60-4354-92F5-B96863C127C8}'] = [];
$vm->prop = ['SurplusMeterID' => 0];
check('Virtueller Zähler: ohne jede Zähler-Instanz keine Quelle', $gmv->invoke($vm) === false && strpos($vls->invoke($vm)['LinkGridStatus'], 'ℹ️') === 0);

// Vertrag 1.8 (EMS-Anfrage 21.10.2026): phaseModeID/phaseModeValues/phaseSwitchPauseSec/currentStepA/controlLatencySec.
function contract18(string $mfr, array $attrs, array $vars): array {
    static $n = 50000;
    $inst = 790 + ($n++ % 200);
    foreach ($vars as $ident => $vid) { $GLOBALS['objs'][$vid] = ['ObjectIdent' => $ident, 'ObjectType' => 2, 'ParentID' => $inst]; }
    $h = new ChargerHub($inst);
    $h->prop = ['Manufacturer' => $mfr];
    $h->RegisterAttributeInteger('LastSeenAt', 0);
    foreach ($attrs as $k => $v) { $h->WriteAttributeInteger($k, $v); }
    return $h->GetFunctions()[0];
}
$c1 = contract18('goe', ['DevicePhaseSwitch' => 1, 'DevicePhases' => 3], ['ctl_phase_mode' => 41001]);
check('Vertrag 1.16: contractVersion 1.16', $c1['contractVersion'] === '1.16');
check('Vertrag 1.16: gemessener Hersteller (go-e) bleibt measured true und ohne energyMeasured', $c1['measured'] === true && !array_key_exists('energyMeasured', $c1));
$ablC = contract18('abl', [], []);
check('Vertrag 1.16: ABL meldet geschätzte Leistung und hochgerechnete Energie (measured und energyMeasured false)', $ablC['measured'] === false && ($ablC['energyMeasured'] ?? null) === false);
check('Vertrag 1.15: keine Messung, kein Plan als Grundzustand', $c1['calibrating'] === false && $c1['measuredMaxPowerW'] === 0 && $c1['measuredPhases'] === 0 && $c1['measuredAt'] === 0 && $c1['planWindows'] === []);
// Messung der Ladegeschwindigkeit: reine Hilfsfunktionen
check('Messung: Stromstufen 6..16 A', CHUB_Calib::steps(6, 16) === [6, 8, 10, 13, 16]);
check('Messung: Stromstufen enden genau am erlaubten Maximum', CHUB_Calib::steps(6, 14) === [6, 8, 10, 13, 14]);
check('Messung: Stromstufen ohne gültigen Bereich leer', CHUB_Calib::steps(6, 5) === []);
check('Messung: Median', CHUB_Calib::median([5000, 4900, 5100]) === 5000.0 && CHUB_Calib::median([]) === 0.0);
check('Messung: Plateau erkannt (Strom +60 %, Leistung +1 %)', CHUB_Calib::plateau(3680.0, 3720.0, 16, 25) === true);
check('Messung: kein Plateau bei wachsender Leistung', CHUB_Calib::plateau(1840.0, 2900.0, 8, 13) === false);
check('Messung: kein Plateau bei kleinem Stromsprung', CHUB_Calib::plateau(3000.0, 3000.0, 16, 17) === false);
check('Messung: Phasen aus Leistung (3,7 kW bei 16 A = 1, 11 kW bei 16 A = 3)', CHUB_Calib::estimatePhases(3680.0, 16) === 1 && CHUB_Calib::estimatePhases(11040.0, 16) === 3 && CHUB_Calib::estimatePhases(0.0, 16) === 0);
$nowW = time();
$w = CHUB_Calib::normalizeWindows([['from' => $nowW + 3600, 'to' => $nowW + 7200, 'powerW' => 5000.4], ['from' => $nowW - 7200, 'to' => $nowW - 3600], ['from' => 5, 'to' => 3], 'x', ['from' => $nowW + 100, 'to' => $nowW + 200]], $nowW);
check('Ladefenster: Vergangenes und Ungültiges entfällt, sortiert, powerW gerundet', count($w) === 2 && $w[0]['from'] === $nowW + 100 && $w[1]['powerW'] === 5000);
check('Ladefenster: JSON-String und Müll', count(CHUB_Calib::normalizeWindows(json_encode([['from' => $nowW + 10, 'to' => $nowW + 20]]), $nowW)) === 1 && CHUB_Calib::normalizeWindows('kein json', $nowW) === []);
// Modul: Ladefenster speichern, Messung ohne steuerbare Wallbox ablehnen
$pwHub = new ChargerHub(802); $pwHub->prop = ['Manufacturer' => 'goe', 'Active' => true]; $pwHub->RegisterAttributeInteger('LastSeenAt', 0);
$msgW = $pwHub->SetPlanWindows([['from' => $nowW + 60, 'to' => $nowW + 900]], $nowW + 3600);
$cw = $pwHub->GetFunctions()[0];
check('Ladefenster: gespeichert und im Vertrag als planWindows', strpos($msgW, '1 Ladefenster') === 0 && count($cw['planWindows']) === 1 && $cw['planWindows'][0]['from'] === $nowW + 60);
$pwHub->SetPlanWindows([], 0);
check('Ladefenster: leere Liste löscht', $pwHub->GetFunctions()[0]['planWindows'] === []);
$mHub = new ChargerHub(803); $mHub->prop = ['Manufacturer' => 'goe', 'Active' => true, 'ManagedBy' => 'none'];
check('Messung: ohne Ladefreigabe-Variable nicht gestartet', strpos($mHub->MeasureChargeCurve(), 'Nicht gestartet') === 0 && $mHub->ReadAttributeBoolean('Calibrating') === false);
$mHub2 = new ChargerHub(804); $mHub2->prop = ['Manufacturer' => 'goe', 'Active' => false];
$fHub = new ChargerHub(806); $fHub->prop = ['Manufacturer' => 'goe', 'Active' => true]; $fHub->RegisterAttributeInteger('LastSeenAt', 0);
$fHub->WriteAttributeBoolean('Calibrating', true);
$fHub->WriteAttributeString('CalibState', json_encode(['results' => [['a' => 6, 'w' => 1380], ['a' => 10, 'w' => 2300], ['a' => 16, 'w' => 3650], ['a' => 25, 'w' => 3700]]]));
(new ReflectionMethod($fHub, 'CalibFinish'))->invoke($fHub, true, '');
$cf = $fHub->GetFunctions()[0];
check('Messung: Ergebnis = höchste Leistung (auf 10 W gerundet), Phasen aus der kleinsten Stufe mit 97 %', $cf['measuredMaxPowerW'] === 3700 && $cf['measuredPhases'] === 1 && $cf['measuredAt'] > 0 && $cf['calibrating'] === false);
$aHub = new ChargerHub(807); $aHub->prop = ['Manufacturer' => 'goe', 'Active' => true]; $aHub->RegisterAttributeInteger('LastSeenAt', 0);
$aHub->WriteAttributeBoolean('Calibrating', true); $aHub->WriteAttributeString('CalibState', json_encode(['results' => []]));
(new ReflectionMethod($aHub, 'CalibFinish'))->invoke($aHub, false, 'Abgebrochen: Test');
check('Messung: Abbruch lässt kein Ergebnis zurück und beendet den Zustand', $aHub->GetFunctions()[0]['measuredMaxPowerW'] === 0 && $aHub->ReadAttributeBoolean('Calibrating') === false);
$bHub = new ChargerHub(808); $bHub->prop = ['Manufacturer' => 'goe', 'Active' => true]; $bHub->RegisterAttributeInteger('LastSeenAt', 0);
$bHub->WriteAttributeInteger('MeasuredMaxPowerW', 5000); $bHub->WriteAttributeInteger('CalibPlug', 1);
$bHub->SetVarBool('vehicle_plugged', false);
check('Messung: Abstecken löscht das gemessene Ergebnis', $bHub->GetFunctions()[0]['measuredMaxPowerW'] === 0);
$cHub = new ChargerHub(809); $cHub->prop = ['Manufacturer' => 'goe', 'Active' => true]; $cHub->RegisterAttributeInteger('LastSeenAt', 0);
$cHub->WriteAttributeBoolean('Calibrating', true);
$cHub->RequestAction('ctl_curr_limit', 10);
check('Messung: Steuerbefehl von außen wird während der Messung ignoriert und geloggt', count(array_filter($cHub->logs, fn ($l) => $l[0] === KL_WARNING && strpos($l[1], 'ignoriert') !== false)) === 1);
check('openWB: HTTP-Wartezeit einstellbar (Standard 8 s, Begrenzung 1 bis 60 s)', (new CHUB_OpenWBHttpClient('h', 80, 0))->getTimeout() === 8.0 && (new CHUB_OpenWBHttpClient('h', 80, 0, false, '', 12.0))->getTimeout() === 12.0 && (new CHUB_OpenWBHttpClient('h', 80, 0, false, '', 0.1))->getTimeout() === 1.0 && (new CHUB_OpenWBHttpClient('h', 80, 0, false, '', 999.0))->getTimeout() === 60.0);
$slow = stream_socket_server('tcp://127.0.0.1:0', $se1, $se2);
$slowPort = (int)substr(strrchr(stream_socket_get_name($slow, false), ':'), 1);
$slowClient = new CHUB_OpenWBHttpClient('127.0.0.1', $slowPort, 1, false, '', 1.0);
$t0 = microtime(true);
$slowRes = $slowClient->getChargePoint();
$slowDt = microtime(true) - $t0;
check('openWB: antwortet die Primary nicht, endet die Anfrage nach der Wartezeit mit klarem Hinweis', $slowRes === null && $slowDt >= 0.9 && $slowDt < 5 && strpos($slowClient->getLastError(), 'ohne Antwort') !== false);
fclose($slow);
// Erreichbarkeit und Adresswechsel
check('Wiederfinden: Adresse zur Seriennummer (führende Nullen egal), sonst null', CHUB_Find::addressForSerial([['txt' => CHUB_Find::txt(['serial=050306', 'x=1']), 'address' => '192.168.1.5']], '50306') === '192.168.1.5' && CHUB_Find::addressForSerial([['txt' => ['serial' => '1'], 'address' => 'a']], '2') === null && CHUB_Find::addressForSerial([['txt' => ['serial' => ''], 'address' => 'a']], '') === null);
class NetHub extends ChargerHub { public array $net = []; protected function NetworkCandidates(): array { return $this->net; } }
function ZC_QueryServiceType($a, $b, $c) { return []; }
$nh = new NetHub(820); $nh->prop = ['Manufacturer' => 'goe', 'Active' => true, 'Host' => '10.0.0.1', 'ConnectionType' => 'direct'];
$nh->WriteAttributeString('DeviceSerialLearned', json_encode(['host' => '10.0.0.1', 'serial' => '050306']));
$nh->net = [['txt' => ['serial' => '050306'], 'address' => '10.0.0.9']];
$tr = new ReflectionMethod($nh, 'TrackReachability'); $eff = new ReflectionMethod($nh, 'EffHost');
$tr->invoke($nh, false); $tr->invoke($nh, false);
check('Erreichbarkeit: nach zwei Fehlern noch kein Status 201 und keine Suche', ($nh->status ?? 0) !== 201 && $eff->invoke($nh) === '10.0.0.1');
$tr->invoke($nh, false);
check('Erreichbarkeit: dritter Fehler -> Status 201, go-e wird unter neuer Adresse gefunden', $nh->status === 201 && $eff->invoke($nh) === '10.0.0.9' && $nh->ReadPropertyString('Host') === '10.0.0.1');
$tr->invoke($nh, true);
check('Erreichbarkeit: wieder erreichbar -> Status 102', $nh->status === 102 && $nh->ReadAttributeInteger('FailCount') === 0);
$nh->prop['Host'] = '10.0.0.2';
check('Adresse: ändert der Nutzer den Eintrag, gilt wieder sein Eintrag', $eff->invoke($nh) === '10.0.0.2');
$kh = new NetHub(821); $kh->prop = ['Manufacturer' => 'keba', 'Active' => true, 'Host' => '10.0.0.3'];
$kt = new ReflectionMethod($kh, 'TrackReachability'); $kt->invoke($kh, false); $kt->invoke($kh, false); $kt->invoke($kh, false);
check('Erreichbarkeit: auch ohne mDNS (KEBA) Status 201, Adresse unverändert', $kh->status === 201 && (new ReflectionMethod($kh, 'EffHost'))->invoke($kh) === '10.0.0.3');
$wd = new NetHub(822); $wd->prop = ['Manufacturer' => 'goe', 'Active' => true, 'Host' => '10.0.0.1'];
$wd->WriteAttributeBoolean('WrongDevice', true);
$res = (new ReflectionMethod($wd, 'ApplyControlWrite'))->invoke($wd, 'ctl_enable', true);
check('Falsche Wallbox unter der Adresse: nichts wird geschrieben', $res === false && count(array_filter($wd->logs, fn ($l) => $l[0] === KL_ERROR && strpos($l[1], 'andere Wallbox') !== false)) === 1);
// „Verbindung testen“: verständliche Ursache
class PortHub extends ChargerHub { public string $portErr = ''; protected function PortError(string $host, int $port): string { return $this->portErr; } }
$ph = new PortHub(840); $ph->prop = ['Manufacturer' => 'goe', 'Host' => '10.0.0.5', 'Port' => 502];
$pm = new ReflectionMethod($ph, 'DirectConnectionHint');
$ph->portErr = 'Connection refused';
$h = $pm->invoke($ph);
check('Verbindungstest: Port zu bei go-e nennt Adresse, Grund und das Einschalten von Modbus', strpos($h, '10.0.0.5') !== false && strpos($h, 'Connection refused') !== false && strpos($h, 'go-e-App') !== false);
$ph->portErr = '';
check('Verbindungstest: Port offen, aber keine Antwort -> Unit-ID/Hersteller prüfen', strpos($pm->invoke($ph), 'ist offen') !== false);
$ph->prop['Manufacturer'] = 'keba';
check('Verbindungstest: KEBA nennt Unit-ID 255', strpos($pm->invoke($ph), '255') !== false);
$ph->prop['Host'] = '';
check('Verbindungstest: ohne Adresse zuerst Adresse eintragen', strpos($pm->invoke($ph), 'zuerst die IP-Adresse') !== false);
check('Messung: bei inaktiver Instanz nicht gestartet', strpos($mHub2->MeasureChargeCurve(), 'inaktiv') !== false);
$mHub3 = new ChargerHub(805); $mHub3->prop = ['Manufacturer' => 'goe', 'Active' => true, 'ManagedBy' => 'tibber'];
check('Messung: bei fremdem Regler nicht gestartet', strpos($mHub3->MeasureChargeCurve(), 'anderer Regler') !== false);
check('Vertrag 1.14: groupName leer, wenn keine Gruppe gesetzt', array_key_exists('groupName', $c1) && $c1['groupName'] === '');
$gh = new ChargerHub(799); $gh->prop = ['Manufacturer' => 'goe', 'GroupName' => '  Garage  ']; $gh->RegisterAttributeInteger('LastSeenAt', 0);
check('Vertrag 1.14: groupName getrimmt gemeldet', $gh->GetFunctions()[0]['groupName'] === 'Garage');
$gh2 = new ChargerHub(799); $gh2->prop = ['Manufacturer' => 'goe', 'GroupName' => str_repeat('ä', 100)]; $gh2->RegisterAttributeInteger('LastSeenAt', 0);
check('Vertrag 1.14: groupName auf 60 Zeichen begrenzt (mehrbytig)', mb_strlen($gh2->GetFunctions()[0]['groupName']) === 60);
check('Vertrag 1.13: contractType charger, function charger unverändert', ($c1['contractType'] ?? '') === 'charger' && $c1['function'] === 'charger');
check('Vertrag 1.13: failsafeSec ist 0 (kein erfundener Rückfall)', array_key_exists('failsafeSec', $c1) && $c1['failsafeSec'] === 0);
check('Vertrag 1.12: planInfoID vorhanden (int)', isset($c1['planInfoID']) && is_int($c1['planInfoID']));
check('Vertrag 1.11: stateID/errorCodeID vorhanden (int)', isset($c1['stateID'], $c1['errorCodeID']) && is_int($c1['stateID']) && is_int($c1['errorCodeID']));
check('Vertrag 1.10: sessionEnergyID/energyLimitID/chargingStateID vorhanden (int)', isset($c1['sessionEnergyID'], $c1['energyLimitID'], $c1['chargingStateID']) && is_int($c1['sessionEnergyID']) && is_int($c1['energyLimitID']) && is_int($c1['chargingStateID']));
check('Vertrag 1.9: controlOwner/Source/Reason/Since vorhanden', isset($c1['controlOwner'], $c1['controlSource'], $c1['controlReason'], $c1['controlSince']));
check('Vertrag 1.8 go-e: phaseModeID + Werte {one 1, three 2, auto 0}, Schritt 1 A, Latenz unbekannt', $c1['phaseModeID'] === 41001 && $c1['phaseModeValues'] === ['one' => 1, 'three' => 2, 'auto' => 0] && $c1['currentStepA'] === 1.0 && $c1['controlLatencySec'] === 0 && $c1['phaseSwitchPauseSec'] === 0);
$c2 = contract18('daheimlader', ['DevicePhaseSwitch' => 1, 'DevicePhases' => 1], ['ctl_phase_mode' => 41002]);
check('Vertrag 1.8 DaheimLader: Werte 1/3, auto null, Umschaltpause 120 s', $c2['phaseModeID'] === 41002 && $c2['phaseModeValues'] === ['one' => 1, 'three' => 3, 'auto' => null] && $c2['phaseSwitchPauseSec'] === 120);
$c3 = contract18('daheimlader', [], ['ctl_phase_mode' => 41003]);
check('Vertrag 1.8 DaheimLader ohne Nachweis (keine PRO): phaseModeID 0, keine Werte, Pause bleibt 120', $c3['phaseModeID'] === 0 && !isset($c3['phaseModeValues']));
$c4 = contract18('peblar', ['DevicePhaseSwitch' => 0, 'DevicePhases' => 3], ['ctl_phase_mode' => 41004]);
check('Vertrag 1.8 Peblar ohne unabhängiges Relais: nicht umschaltbar (phaseModeID 0)', $c4['phaseModeID'] === 0 && !isset($c4['phaseModeValues']));
$c5 = contract18('peblar', ['DevicePhaseSwitch' => 1, 'DevicePhases' => 3], ['ctl_phase_mode' => 41005]);
check('Vertrag 1.8 Peblar mit unabhängigem Relais: umschaltbar, Werte 1/3', $c5['phaseModeID'] === 41005 && $c5['phaseModeValues']['three'] === 3);
$c6 = contract18('alfen', ['DevicePhases' => 3, 'DevicePhaseSwitch' => -1], ['ctl_phase_mode' => 41006]);
check('Vertrag 1.8 Alfen: Phasenzahl lesbar -> umschaltbar, Stromstufe 0,1 A', $c6['phaseModeID'] === 41006 && $c6['currentStepA'] === 0.1);
$c7 = contract18('foxess', ['DevicePhaseSwitch' => 1], ['ctl_phase_mode' => 41007]);
$c8 = contract18('keba', [], []);
check('Vertrag 1.8 Fox ESS/KEBA: keine eindeutige Phasen-Kodierung bzw. keine Umschaltung -> phaseModeID 0, keine Werte', $c7['phaseModeID'] === 0 && $c8['phaseModeID'] === 0 && !isset($c7['phaseModeValues']) && !isset($c8['phaseModeValues']));

// go-e: 'phases' = tatsächlich ladende Phasen aus der Phasenmaske nach dem Schütz (Register 205), sonst erzwungener Modus.
$gp = new FakeMb(); $gp->set(100, [2]); $gp->set(332, [0]); $gp->set(205, [0b001]);   // psm 0 (Auto), nur L1 aktiv
$gph = new FakeHub(); $gph->groups['GoeWordSwap'] = false;
$goe->readValues($gp, $gph);
check('go-e phases: Automatikmodus, Maske 001 -> 1 Phase tatsächlich (Umschaltbarkeit belegt)', $gph->phaseInfo === [1, 1]);
$gp2 = new FakeMb(); $gp2->set(100, [2]); $gp2->set(332, [2]); $gp2->set(205, [0]);   // psm 2 (3-phasig erzwungen), Maske 0 (kein Ladevorgang)
$gph2 = new FakeHub(); $gph2->groups['GoeWordSwap'] = false;
$goe->readValues($gp2, $gph2);
check('go-e phases: Maske 0 -> Rückfall auf erzwungenen Modus (3 Phasen)', $gph2->phaseInfo === [3, 1]);

// DaheimLader: Register 184 (Phasenstatus) belegt Phasenzahl und Umschaltbarkeit (nur PRO).
$dp = new FakeMb(); for ($i = 0; $i < 114; $i++) { $dp->r[$i] = 0; } $dp->r[0] = 1; $dp->r[184] = 3;
$dph = new FakeHub();
$dd->readValues($dp, $dph);
check('DaheimLader PRO: Phasenstatus 3 -> phases 3, umschaltbar', $dph->phaseInfo === [3, 1]);
$dp2 = new FakeMb(); for ($i = 0; $i < 114; $i++) { $dp2->r[$i] = 0; } $dp2->r[0] = 1;   // 184 nicht lesbar (kein PRO)
$dph2 = new FakeHub();
$dd->readValues($dp2, $dph2);
check('DaheimLader ohne PRO: Register 184 nicht lesbar -> keine Phasenangabe', $dph2->phaseInfo === null);

// Netzleistung direkt aus einer Variablen (Anregung Dietmar, 21.10.2026): Vorzeichen, Einheit, maximales Alter.
$GLOBALS['byGuid']['{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}'] = [77];   // ein normaler MeterHub wäre da, hat aber Nachrang
$gvh = new ChargerHub(785);
$fgs = new ReflectionMethod($gvh, 'FindGridSurplusW');
$GLOBALS['objs'][52000] = ['ObjectIdent' => '', 'ObjectType' => 2, 'ParentID' => 0, 'Value' => -2500, 'VariableUpdated' => time() - 3];
$gvh->prop = ['SurplusGridVarID' => 52000, 'SurplusGridSign' => 'import', 'SurplusGridUnit' => 'W', 'SurplusGridMaxAgeSec' => 30];
check('Netzvariable: + = Bezug, -2500 W = 2500 W Überschuss (Vorrang vor MeterHub)', $fgs->invoke($gvh) === 2500.0);
$GLOBALS['objs'][52000]['Value'] = 800;
check('Netzvariable: Bezug 800 W -> kein Überschuss (0 W)', $fgs->invoke($gvh) === 0.0);
$gvh->prop['SurplusGridSign'] = 'export'; $GLOBALS['objs'][52000]['Value'] = 3000;
check('Netzvariable: + = Einspeisung, 3000 W -> 3000 W Überschuss', $fgs->invoke($gvh) === 3000.0);
$gvh->prop['SurplusGridUnit'] = 'kW'; $GLOBALS['objs'][52000]['Value'] = 3.2;
check('Netzvariable: Einheit kW, 3,2 kW -> 3200 W', abs($fgs->invoke($gvh) - 3200.0) < 1e-9);
$GLOBALS['objs'][52000]['VariableUpdated'] = time() - 120;
check('Netzvariable: Wert 120 s alt (erlaubt 30 s) -> null, KEIN Rückfall auf den MeterHub', $fgs->invoke($gvh) === null);
$gvh->prop['SurplusGridMaxAgeSec'] = 300;
check('Netzvariable: erlaubtes Alter 300 s -> Wert gilt wieder', abs($fgs->invoke($gvh) - 3200.0) < 1e-9);
$gvh->prop['SurplusGridVarID'] = 59999;
check('Netzvariable: Variable existiert nicht mehr -> null (kein Rückfall)', $fgs->invoke($gvh) === null);
$gvh->prop['SurplusGridVarID'] = 0; $gvh->prop['SurplusMeterID'] = 0;
check('Ohne Netzvariable gilt wieder der MeterHub-Vertrag (1234 W)', $fgs->invoke($gvh) === 1234.0);
$gvl = new ReflectionMethod($gvh, 'LinkStatusLines');
$gvh->prop = ['SurplusGridVarID' => 52000, 'SurplusGridSign' => 'import', 'SurplusGridUnit' => 'W', 'SurplusGridMaxAgeSec' => 30];
$GLOBALS['objs'][52000]['Value'] = -1800; $GLOBALS['objs'][52000]['VariableUpdated'] = time() - 2;
$gl = $gvl->invoke($gvh)['LinkGridStatus'];
check('Netzvariable Statuszeile ✏️ mit Variable, Vorzeichen, Einheit, Wert und Alter', strpos($gl, '✏️ Netzleistung aus eigener Variable') === 0 && strpos($gl, '1800 W') !== false && strpos($gl, 's alt') !== false);
$GLOBALS['objs'][52000]['VariableUpdated'] = time() - 400;
check('Netzvariable Statuszeile ⚠️ bei veraltetem Wert', strpos($gvl->invoke($gvh)['LinkGridStatus'], '⚠️') === 0 && strpos($gvl->invoke($gvh)['LinkGridStatus'], 'gestoppt') !== false);

// FAIL-SAFE: veraltete Netzvariable stoppt eine laufende Ladung der Überschussregelung (kein Weiterladen mit eingefrorenem Wert).
class FailSafeHub extends ChargerHub { public $actions = []; public function RequestAction($i, $v) { $this->actions[] = [$i, $v]; } }
$GLOBALS['objs'][53001] = ['ObjectIdent' => 'vehicle_plugged', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => true];
$GLOBALS['objs'][53002] = ['ObjectIdent' => 'ctl_enable', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => true];
$GLOBALS['objs'][52100] = ['ObjectIdent' => '', 'ObjectType' => 2, 'ParentID' => 0, 'Value' => -2000, 'VariableUpdated' => time() - 500];
$GLOBALS['byGuid']['{9256C34E-5CFD-4F37-8BFE-E65390EBB37C}'] = [];
$fs = new FailSafeHub(786);
$fs->prop = ['EnableSurplusCharging' => true, 'ManagedBy' => 'none', 'SurplusGridVarID' => 52100, 'SurplusGridMaxAgeSec' => 30, 'SurplusGridSign' => 'import', 'SurplusGridUnit' => 'W'];
(new ReflectionMethod($fs, 'SurplusChargeControl'))->invoke($fs);
check('Fail-Safe: veralteter Netzwert -> laufende Ladung wird gestoppt (ctl_enable=false)', $fs->actions === [['ctl_enable', false]]);
$GLOBALS['objs'][52100]['VariableUpdated'] = time() - 1; $GLOBALS['objs'][52100]['Value'] = -6000;
$fs->actions = [];
// Aktueller Wert mit 6000 W Überschuss (8 A dreiphasig, über dem Minimum) -> die Regelung rechnet normal weiter, kein Stopp.
(new ReflectionMethod($fs, 'SurplusChargeControl'))->invoke($fs);
check('Fail-Safe: aktueller Netzwert (6000 W Überschuss) -> kein Stopp, Regelung setzt den Strom (ctl_curr_limit)', !in_array(['ctl_enable', false], $fs->actions, true) && in_array('ctl_curr_limit', array_column($fs->actions, 0), true));

// Regelungsstatus (Vertrag 1.9): wer regelt, warum.
$cs = new FailSafeHub(786);
$csm = new ReflectionMethod($cs, 'ControlState');
$cs->prop = ['EnableSurplusCharging' => false, 'ManagedBy' => 'none'];
$r = $csm->invoke($cs);
check('Regelung: nichts aktiv -> Niemand, manuell', $r['owner'] === 'none' && $r['source'] === 'manuell');
$cs->prop = ['EnableSurplusCharging' => false, 'ManagedBy' => 'tibber'];
$r = $csm->invoke($cs);
check('Regelung: managedBy tibber -> Besitzer tibber, Quelle Einstellung, Grund nennt Wert', $r['owner'] === 'tibber' && $r['source'] === 'einstellung' && strpos($r['reason'], 'tibber') !== false);
$cs->prop = ['EnableSurplusCharging' => false, 'ManagedBy' => 'ems'];
check('Regelung: managedBy ems -> Besitzer ems', $csm->invoke($cs)['owner'] === 'ems');
$cs->prop = ['EnableSurplusCharging' => true, 'ManagedBy' => 'none'];
$cs->WriteAttributeBoolean('SurplusRegulating', true);
check('Regelung: Überschussladen regelt -> Besitzer surplus', $csm->invoke($cs)['owner'] === 'surplus');
$cs->WriteAttributeBoolean('SurplusRegulating', false);
$r = $csm->invoke($cs);
check('Regelung: Überschussladen an, greift nicht ein -> Niemand mit Grund', $r['owner'] === 'none' && strpos($r['reason'], 'greift gerade nicht ein') !== false);
$GLOBALS['objs'][53010] = ['ObjectIdent' => 'control_status', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => ''];
$cs->prop = ['EnableSurplusCharging' => false, 'ManagedBy' => 'tibber'];
(new ReflectionMethod($cs, 'UpdateControlState'))->invoke($cs);
$t1 = $cs->ReadAttributeInteger('ControlSince');
check('Regelung: Anzeigevariable gefüllt mit Besitzer und Grund', strpos($GLOBALS['objs'][53010]['Value'], 'Tibber') !== false && $t1 > 0);
(new ReflectionMethod($cs, 'UpdateControlState'))->invoke($cs);
check('Regelung: Zeitpunkt bleibt ohne Besitzerwechsel unverändert', $cs->ReadAttributeInteger('ControlSince') === $t1);

// Dubletten-Ziel ohne passende Funktion: OHUB_GetFunctions wirft „Instance does not implement this function“
// (Nutzermeldung 23.10.2026) — weder Statuszeile noch Lesezyklus dürfen abbrechen.
if (!function_exists('OHUB_GetFunctions')) {
    function OHUB_GetFunctions($id) { throw new Exception('Instance does not implement this function'); }
}
$GLOBALS['inst'][36981] = true;
$dt = new FailSafeHub(786);
$dt->prop = ['DuplicateOfKey' => 'ocpphub:36981', 'ManagedBy' => 'none'];
$line = (new ReflectionMethod($dt, 'DuplicateLine'))->invoke($dt, 'ocpphub:36981');
check('Dublette: Zielinstanz ohne GetFunctions wirft nicht, Regler dort „unbekannt“', strpos($line, 'unbekannt') !== false);
$threw = false;
try { (new ReflectionMethod($dt, 'CheckDuplicateManagedByConflict'))->invoke($dt); } catch (\Throwable $e) { $threw = true; }
check('Dublette: Lesezyklus-Prüfung wirft bei Zielinstanz ohne GetFunctions nicht', !$threw);

// „Lädt“ (charging_active) folgt der Ladeleistung (> 100 W).
$GLOBALS['objs'][53020] = ['ObjectIdent' => 'power', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => 3200.0];
$GLOBALS['objs'][53021] = ['ObjectIdent' => 'charging_active', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => false];
(new ReflectionMethod($cs, 'UpdateControlState'))->invoke($cs);
check('Lädt: 3200 W -> true', $GLOBALS['objs'][53021]['Value'] === true);
$GLOBALS['objs'][53020]['Value'] = 20.0;
(new ReflectionMethod($cs, 'UpdateControlState'))->invoke($cs);
check('Lädt: 20 W (Standby) -> false', $GLOBALS['objs'][53021]['Value'] === false);

// Plantext von außen (CHUB_SetPlanInfo): setzen, ablaufen lassen, sofort löschen.
$GLOBALS['objs'][53030] = ['ObjectIdent' => 'control_plan', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => ''];
$cs->SetPlanInfo('Heute 02:15 bis 04:30 laden', time() + 600);
check('Plan: Text gesetzt', $GLOBALS['objs'][53030]['Value'] === 'Heute 02:15 bis 04:30 laden');
(new ReflectionMethod($cs, 'UpdateControlState'))->invoke($cs);
check('Plan: vor Ablauf bleibt der Text stehen', $GLOBALS['objs'][53030]['Value'] === 'Heute 02:15 bis 04:30 laden');
$cs->SetPlanInfo('Alter Plan', time() - 5);
(new ReflectionMethod($cs, 'UpdateControlState'))->invoke($cs);
check('Plan: nach Ablauf wird der Text gelöscht', $GLOBALS['objs'][53030]['Value'] === '');
$cs->SetPlanInfo('Plan ohne Ablauf');
(new ReflectionMethod($cs, 'UpdateControlState'))->invoke($cs);
check('Plan: ohne Ablaufzeit bleibt der Text', $GLOBALS['objs'][53030]['Value'] === 'Plan ohne Ablauf');
$cs->SetPlanInfo('');
check('Plan: leerer Text löscht sofort', $GLOBALS['objs'][53030]['Value'] === '');

// EMS-GUID muss die Modul-GUID des EMS sein (module.json im EMS-Repo); eine falsche GUID ließ IsEmsActive() immer false liefern.
check('EMS-GUID entspricht der Modul-GUID des EMS', (new ReflectionClassConstant('ChargerHub', 'EMS_GUID'))->getValue() === '{31C61A7B-28C4-4F97-9651-1A64B3469E3C}');
$GLOBALS['byGuid']['{31C61A7B-28C4-4F97-9651-1A64B3469E3C}'] = [9001];
$GLOBALS['objs'][9002] = ['ObjectIdent' => 'EMS_Active_State', 'ObjectType' => 2, 'ParentID' => 9001, 'Value' => true];
$ea = new FailSafeHub(786);
$ea->prop = ['EnableSurplusCharging' => false, 'ManagedBy' => 'none'];
check('Regelung: aktives EMS bei ManagedBy none -> Besitzer ems', (new ReflectionMethod($ea, 'ControlState'))->invoke($ea)['owner'] === 'ems');
unset($GLOBALS['byGuid']['{31C61A7B-28C4-4F97-9651-1A64B3469E3C}']);

// Bedienpanel im Formular: Elemente je nach vorhandenen Steuervariablen, mit aktuellem Wert.
if (!function_exists('IPS_VariableProfileExists')) { function IPS_VariableProfileExists($n) { return $n === 'CHB.TestPhase'; } }
if (!function_exists('IPS_GetVariableProfile')) { function IPS_GetVariableProfile($n) { return ['Associations' => [['Value' => 1, 'Name' => 'Einphasig'], ['Value' => 2, 'Name' => 'Dreiphasig']]]; } }
$GLOBALS['objs'][53040] = ['ObjectIdent' => 'ctl_enable', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => true];
$GLOBALS['objs'][53041] = ['ObjectIdent' => 'ctl_curr_limit', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => 10];
$GLOBALS['objs'][53042] = ['ObjectIdent' => 'ctl_phase_mode', 'ObjectType' => 2, 'ParentID' => 786, 'Value' => 2, 'VariableProfile' => 'CHB.TestPhase', 'VariableCustomProfile' => ''];
$cp = new FailSafeHub(786);
$cp->prop = ['EnableSurplusCharging' => false, 'ManagedBy' => 'none', 'Manufacturer' => 'goe', 'MaxCurrent' => 0];
$items = (new ReflectionMethod($cp, 'ControlPanelItems'))->invoke($cp);
$byName = []; foreach ($items as $it) { if (isset($it['name'])) { $byName[$it['name']] = $it; } }
check('Bedienpanel: Schalter Ladefreigabe mit aktuellem Wert', ($byName['FormCtlEnable']['type'] ?? '') === 'CheckBox' && $byName['FormCtlEnable']['value'] === true);
check('Bedienpanel: Schieberegler Stromlimit mit Wert 10 und Grenzen 6 bis 32', ($byName['FormCtlCurrent']['type'] ?? '') === 'HorizontalSlider' && $byName['FormCtlCurrent']['value'] === 10 && $byName['FormCtlCurrent']['minimum'] === 6 && $byName['FormCtlCurrent']['maximum'] === 32);
check('Bedienpanel: Phasen-Auswahl mit Optionen aus dem Profil und aktuellem Wert', ($byName['FormCtlPhase']['type'] ?? '') === 'Select' && count($byName['FormCtlPhase']['options']) === 2 && $byName['FormCtlPhase']['value'] === 2);
check('Bedienpanel: Hinweis „niemand regelt“', strpos($byName['ControlPanelHint']['caption'], 'regelt niemand') !== false);
$cp->prop['ManagedBy'] = 'tibber';
$h = (new ReflectionMethod($cp, 'ControlPanelHint'))->invoke($cp);
check('Bedienpanel: Warnhinweis nennt den aktuellen Regler', strpos($h, '⚠️') === 0 && strpos($h, 'Tibber') !== false);
unset($GLOBALS['objs'][53040], $GLOBALS['objs'][53041], $GLOBALS['objs'][53042]);

// Regler-Hoheit per Funktion (CHUB_GetManagedByOptions / CHUB_SetManagedBy), Anfrage Dashboard 25.10.2026.
if (!defined('KL_NOTIFY')) { define('KL_NOTIFY', 1); }
$GLOBALS['setProps'] = []; $GLOBALS['applied'] = 0;
if (!function_exists('IPS_SetProperty')) { function IPS_SetProperty($id, $n, $v) { $GLOBALS['setProps'][$n] = $v; return true; } }
if (!function_exists('IPS_ApplyChanges')) { function IPS_ApplyChanges($id) { $GLOBALS['applied']++; return true; } }
$mg = new FailSafeHub(786);
$mg->prop = ['Manufacturer' => 'keba', 'ManagedBy' => 'none', 'ExternallyManaged' => false];
$opt = $mg->GetManagedByOptions();
check('Hoheit: Optionen enthalten Niemand/EMS/Tibber mit Beschriftung, go-e Controller nicht bei KEBA', count(array_filter($opt, fn($o) => $o['value'] === 'tibber' && $o['label'] !== '')) === 1 && count(array_filter($opt, fn($o) => $o['value'] === 'goe-controller')) === 0 && isset($opt[0]['value'], $opt[0]['label']));
$mg->prop['Manufacturer'] = 'goe';
check('Hoheit: go-e Controller beim go-e wählbar', count(array_filter($mg->GetManagedByOptions(), fn($o) => $o['value'] === 'goe-controller')) === 1);
$r = $mg->SetManagedBy('unsinn');
check('Hoheit: ungültiger Wert wird abgelehnt, nichts gesetzt', $r['ok'] === false && $r['error'] !== '' && $GLOBALS['setProps'] === [] && $GLOBALS['applied'] === 0);
$mg->prop['Manufacturer'] = 'keba';
$r = $mg->SetManagedBy('goe-controller');
check('Hoheit: go-e Controller bei KEBA abgelehnt', $r['ok'] === false && $GLOBALS['applied'] === 0);
$r = $mg->SetManagedBy('tibber');
check('Hoheit: gültiger Wert setzt Einstellung, übernimmt und meldet alt/neu', $r['ok'] === true && $r['previous'] === 'none' && $r['current'] === 'tibber' && ($GLOBALS['setProps']['ManagedBy'] ?? '') === 'tibber' && ($GLOBALS['setProps']['ExternallyManaged'] ?? null) === false && $GLOBALS['applied'] === 1);
check('Hoheit: Umstellung steht im Protokoll', count(array_filter($mg->logs, fn($l) => strpos($l[1], '„none“ → „tibber“') !== false)) === 1);
$mg->prop['ManagedBy'] = 'ems'; $GLOBALS['applied'] = 0; $GLOBALS['setProps'] = [];
$r = $mg->SetManagedBy('ems');
check('Hoheit: gleicher Wert ohne Änderung -> ok, keine Übernahme', $r['ok'] === true && $GLOBALS['applied'] === 0 && $GLOBALS['setProps'] === []);

// Archivierung: Zähler (energy_total) bekommt beim ERSTEN Einschalten Aggregationstyp 1, andere nicht, bereits Archiviertes bleibt unangetastet.
$GLOBALS['logged'] = []; $GLOBALS['aggSet'] = [];
if (!function_exists('AC_SetLoggingStatus')) {
    function AC_GetLoggingStatus($a, $v) { return $GLOBALS['logged'][$v] ?? false; }
    function AC_SetLoggingStatus($a, $v, $e) { $GLOBALS['logged'][$v] = $e; return true; }
    function AC_SetAggregationType($a, $v, $t) { $GLOBALS['aggSet'][$v] = $t; return true; }
}
$GLOBALS['byGuid']['{43192F0B-135B-4CE7-A0A7-1475603F3060}'] = [999];
$ah = new ChargerHub(7862);
$sa = new ReflectionMethod($ah, 'SetArchive');
$sa->invoke($ah, 61001, true, true);
check('Archiv: energy_total beim ersten Einschalten -> Zähler (Typ 1)', ($GLOBALS['aggSet'][61001] ?? null) === 1 && ($GLOBALS['logged'][61001] ?? false) === true);
$sa->invoke($ah, 61002, true, false);
check('Archiv: normale Variable -> Typ bleibt Standard (nicht gesetzt)', !isset($GLOBALS['aggSet'][61002]) && ($GLOBALS['logged'][61002] ?? false) === true);
$GLOBALS['aggSet'] = []; $sa->invoke($ah, 61001, true, true);
check('Archiv: schon archivierte Variable -> Typ wird NICHT erneut gesetzt (keine Reaggregation)', $GLOBALS['aggSet'] === []);
unset($GLOBALS['byGuid']['{43192F0B-135B-4CE7-A0A7-1475603F3060}']);

// Geräte-Übernahme: Leistung des alten Moduls in kW -> archiveFactor 1000 (nur Leistungs-Idents), sonst kein Faktor.
$im = (new ChargerHub(7863))->GetIdentMapping('{B4624A42-F80A-4975-B692-7FB4D06CC805}', ['powerToCarTotal', 'powerToCarLineL1', 'powerToCarLineL2', 'powerToCarLineL3', 'energyTotal', 'ampToCarLineL1']);
check('Mapping: vier Leistungs-Idents tragen archiveFactor 1000', count(array_filter($im, fn($e) => ($e['archiveFactor'] ?? null) === 1000.0)) === 4);
check('Mapping: energyTotal/ampToCarLineL1 ohne archiveFactor (Fehlen = 1.0)', !isset($im['energyTotal']['archiveFactor']) && !isset($im['ampToCarLineL1']['archiveFactor']));
check('Mapping: Neu-Ident und Typ bleiben unverändert (power_l2/Float)', ($im['powerToCarLineL2']['ident'] ?? '') === 'power_l2' && ($im['powerToCarLineL2']['type'] ?? null) === VARIABLETYPE_FLOAT);

// Archivieren: Standard aus, Bestandsinstanz archiviert wie bisher, „deaktivieren“ schaltet aktiv ab (Checkliste 9k).
$ar = new ChargerHub(7864);
$ard = new ReflectionMethod($ar, 'ArchivingDecision');
$ar->prop = ['ArchiveVariables' => false, 'DisableArchiving' => false];
check('Archiv: neue Instanz (Standard) -> nichts anfassen (skip)', $ard->invoke($ar) === 'skip');
$ar->prop['ArchiveVariables'] = true;
check('Archiv: Nutzer schaltet „Variablen archivieren“ ein -> on', $ard->invoke($ar) === 'on');
$ar->prop = ['ArchiveVariables' => false, 'DisableArchiving' => false];
$ar->WriteAttributeBoolean('ArchiveLegacyOn', true);
check('Archiv: Bestandsinstanz archiviert wie bisher -> on', $ard->invoke($ar) === 'on');
$ar->prop['DisableArchiving'] = true;
check('Archiv: Bestandsinstanz mit „deaktivieren“ -> off (aktiv abschalten)', $ard->invoke($ar) === 'off');
// Bestandsinstanz erkennen: Kinder vorhanden -> legacy, keine Kinder -> neu
$GLOBALS['objs'][62000] = ['ObjectIdent' => 'x', 'ObjectType' => 2, 'ParentID' => 7865];
$old = new ChargerHub(7865); $old->prop = ['Manufacturer' => 'keba'];
$new = new ChargerHub(7866); $new->prop = ['Manufacturer' => 'keba'];
check('Archiv: Instanz mit vorhandenen Variablen gilt als Bestandsinstanz', count(IPS_GetChildrenIDs(7865)) > 0 && count(IPS_GetChildrenIDs(7866)) === 0);
// Echter ApplyChanges-Lauf (inaktive Instanz, endet früh nach der Variablenpflege): Bestandsinstanz -> ArchiveLegacyOn, neue -> aus, einmalig.
foreach ([[$old, true], [$new, false]] as [$h, $expectLegacy]) {
    $h->prop = ['Manufacturer' => 'keba', 'Active' => false, 'Host' => '', 'ConnectionType' => 'direct', 'DisableArchiving' => false, 'ArchiveVariables' => false];
    try { $h->ApplyChanges(); } catch (\Throwable $e) { /* Prüfstand-Lücken (Profile/Variablen) sind hier unerheblich, es zählt die Erkennung davor */ }
    check('Archiv: ApplyChanges erkennt ' . ($expectLegacy ? 'Bestandsinstanz' : 'neue Instanz') . ' einmalig', $h->ReadAttributeBoolean('ArchiveMigrated') === true && $h->ReadAttributeBoolean('ArchiveLegacyOn') === $expectLegacy);
}

// Store-Review 30.10.2026: keine Kategorien unter Instanzen. Variablen einer Bestandsinstanz wandern aus der alten Kategorie
// direkt unter die Instanz (ID bleibt), leere Kategorien werden entfernt, Kategorien mit fremdem Inhalt bleiben stehen.
$GLOBALS['objs'][62100] = ['ObjectIdent' => 'CAT_errors', 'ObjectType' => 0, 'ParentID' => 7901];
$GLOBALS['objs'][62101] = ['ObjectIdent' => 'connected', 'ObjectType' => 2, 'ParentID' => 62100, 'VariableType' => 0, 'ObjectPosition' => 3];
$GLOBALS['objs'][62110] = ['ObjectIdent' => 'CAT_device', 'ObjectType' => 0, 'ParentID' => 7901];
$GLOBALS['objs'][62111] = ['ObjectIdent' => '', 'ObjectType' => 6, 'ParentID' => 62110]; // fremder Inhalt (Link des Nutzers)
$GLOBALS['objs'][62120] = ['ObjectIdent' => 'CAT_phases', 'ObjectType' => 0, 'ParentID' => 7901]; // leer
$fh = new ChargerHub(7901);
(new ReflectionMethod($fh, 'RegisterVar'))->invoke($fh, ['connected', 'Verbindung', 'B', '', false, 'errors', ''], 5);
check('Flach: Variable wandert aus der Kategorie direkt unter die Instanz, ID bleibt', ($GLOBALS['objs'][62101]['ParentID'] ?? null) === 7901);
check('Flach: beim Verschieben wird die Position gesetzt (Untergruppen überlagern sich sonst)', ($GLOBALS['objs'][62101]['ObjectPosition'] ?? null) === 5);
(new ReflectionMethod($fh, 'RemoveEmptyCategories'))->invoke($fh);
check('Flach: leere Kategorie wird entfernt', !isset($GLOBALS['objs'][62100]) && !isset($GLOBALS['objs'][62120]));
check('Flach: Kategorie mit fremdem Inhalt bleibt stehen', isset($GLOBALS['objs'][62110]) && isset($GLOBALS['objs'][62111]));
$GLOBALS['objs'][62101]['ObjectPosition'] = 42;
(new ReflectionMethod($fh, 'RegisterVar'))->invoke($fh, ['connected', 'Verbindung', 'B', '', false, 'errors', ''], 9);
check('Flach: bereits flache Variable behält ihre (manuell geänderte) Position', ($GLOBALS['objs'][62101]['ObjectPosition'] ?? null) === 42);
$nh = new ChargerHub(7902);
(new ReflectionMethod($nh, 'RegisterVar'))->invoke($nh, ['power', 'Ladeleistung', 'F', 'NRG.Watt', false, 'device', ''], 7);
$npv = (new ReflectionMethod($nh, 'FindVarByIdent'))->invoke($nh, 'power');
check('Flach: neue Variable entsteht direkt unter der Instanz, keine Kategorie angelegt', $npv && $GLOBALS['objs'][$npv]['ParentID'] === 7902 && count(array_filter($GLOBALS['objs'], fn($o) => ($o['ObjectIdent'] ?? '') === 'CAT_device' && ($o['ParentID'] ?? 0) === 7902)) === 0);

// go-e HTTP-Kanal (0.11.0): ids senden (pGrid/pPv/pAkku), Fail-Safe ohne Netzwert, Eco-Status lesen, Regler-Anzeige.
if (!function_exists('IPS_VariableExists')) { function IPS_VariableExists($id) { return (($GLOBALS['objs'][$id]['ObjectType'] ?? 0) === 2); } }
class GoeHttpHub extends ChargerHub {
    public $requests = []; public $replies = [];
    protected function GoeHttpGet(string $path): ?string { $this->requests[] = $path; return array_shift($this->replies); }
}
$GLOBALS['objs'][52300] = ['ObjectIdent' => '', 'ObjectType' => 2, 'ParentID' => 0, 'Value' => 800, 'VariableUpdated' => time()];
foreach (['goe_feed_status' => '', 'goe_use_pv' => false, 'goe_logic_mode' => 0, 'goe_eco_running' => false] as $gi => $gv) {
    $GLOBALS['objs'][62500 + crc32($gi) % 100] = ['ObjectIdent' => $gi, 'ObjectType' => 2, 'ParentID' => 7910, 'Value' => $gv];
}
$gvid = function($ident) { foreach ($GLOBALS['objs'] as $id => $o) { if (($o['ObjectIdent'] ?? '') === $ident && ($o['ParentID'] ?? 0) === 7910) { return $id; } } return 0; };
$gh = new GoeHttpHub(7910);
$gh->prop = ['Manufacturer' => 'goe', 'Host' => '192.168.2.31', 'ConnectionType' => 'direct', 'Active' => true, 'GoePvFeed' => true, 'GoeHttpRead' => false,
    'SurplusGridVarID' => 52300, 'SurplusGridSign' => 'import', 'SurplusGridUnit' => 'W', 'SurplusGridMaxAgeSec' => 30, 'ManagedBy' => 'none', 'EnableSurplusCharging' => false, 'ExternallyManaged' => false];
$wanted = new ReflectionMethod($gh, 'GoeHttpWanted');
check('go-e HTTP: gewünscht beim go-e mit Host und Option', $wanted->invoke($gh) === true);
$gh->prop['ConnectionType'] = 'gateway';
check('go-e HTTP: im Gateway-Weg nicht möglich', $wanted->invoke($gh) === false);
$gh->prop['ConnectionType'] = 'direct'; $gh->prop['Manufacturer'] = 'keba';
check('go-e HTTP: bei anderem Hersteller nicht gewünscht', $wanted->invoke($gh) === false);
$gh->prop['Manufacturer'] = 'goe';

$gh->replies = ['{"ids":true}'];
$gh->GoeFeedTick();
$req = $gh->requests[0] ?? '';
$sent = json_decode(rawurldecode(substr($req, strlen('/api/set?ids='))), true);
check('go-e HTTP: sendet /api/set?ids= mit pGrid (Bezug +800 W), ohne PV/Speicher ohne InverterHub', strpos($req, '/api/set?ids=') === 0 && ($sent['pGrid'] ?? null) === 800.0 && !isset($sent['pPv']) && !isset($sent['pAkku']));
check('go-e HTTP: Statuszeile ✅ nach Erfolg', strpos((string)$GLOBALS['objs'][$gvid('goe_feed_status')]['Value'], '✅ Gesendet') === 0);

// Mit InverterHub: pPv = PV-Erzeugung, pAkku negativ = Batterie lädt
if (!function_exists('IHUB_GetFunctions')) { function IHUB_GetFunctions($iid) { return ['pvPowerID' => 52310, 'batPowerID' => 52311]; } }
$GLOBALS['byGuid']['{BBE2C593-1A91-426D-A714-29A9C7E87589}'] = [8001];
$GLOBALS['objs'][52310] = ['ObjectIdent' => '', 'ObjectType' => 2, 'ParentID' => 0, 'Value' => 3400, 'VariableUpdated' => time()];
$GLOBALS['objs'][52311] = ['ObjectIdent' => '', 'ObjectType' => 2, 'ParentID' => 0, 'Value' => -800, 'VariableUpdated' => time()];
$gh->requests = []; $gh->replies = ['{"ids":true}'];
$gh->GoeFeedTick();
$sent2 = json_decode(rawurldecode(substr($gh->requests[0], strlen('/api/set?ids='))), true);
check('go-e HTTP: mit InverterHub pPv 3400 und pAkku −800 (lädt)', ($sent2['pPv'] ?? null) === 3400.0 && ($sent2['pAkku'] ?? null) === -800.0 && ($sent2['pGrid'] ?? null) === 800.0);
$GLOBALS['objs'][52311]['VariableUpdated'] = time() - 600; // veralteter Speicherwert wird weggelassen
$gh->requests = []; $gh->replies = ['{"ids":true}'];
$gh->GoeFeedTick();
$sent3 = json_decode(rawurldecode(substr($gh->requests[0], strlen('/api/set?ids='))), true);
check('go-e HTTP: veralteter Speicherwert wird nicht gesendet', !isset($sent3['pAkku']) && isset($sent3['pPv']));

// Fail-Safe: Netzwert veraltet -> es wird NICHTS gesendet
$GLOBALS['objs'][52300]['VariableUpdated'] = time() - 500;
$gh->requests = []; $gh->replies = ['{"ids":true}'];
$gh->GoeFeedTick();
check('go-e HTTP Fail-Safe: veralteter Netzwert -> keine Anfrage, Hinweis „nichts gesendet“', $gh->requests === [] && strpos((string)$GLOBALS['objs'][$gvid('goe_feed_status')]['Value'], 'nichts gesendet') !== false);
$GLOBALS['objs'][52300]['VariableUpdated'] = time();
// Keine Antwort / Ablehnung
$gh->requests = []; $gh->replies = [null];
$gh->GoeFeedTick();
check('go-e HTTP: keine Antwort -> ⚠️ mit Hinweis auf die HTTP-API in der App', strpos((string)$GLOBALS['objs'][$gvid('goe_feed_status')]['Value'], 'keine Antwort') !== false);
// Eco-Status lesen
$gh->prop['GoePvFeed'] = false; $gh->prop['GoeHttpRead'] = true;
$gh->requests = []; $gh->replies = ['{"fup":true,"lmo":4,"lpsc":1000}'];
$gh->GoeFeedTick();
check('go-e HTTP: Status wird gelesen (fup, lmo)', strpos($gh->requests[0] ?? '', '/api/status?filter=fup,lmo,lpsc') === 0 && $GLOBALS['objs'][$gvid('goe_use_pv')]['Value'] === true && $GLOBALS['objs'][$gvid('goe_logic_mode')]['Value'] === 4);
check('go-e HTTP: fup an und lpsc ändert sich -> „Wallbox rechnet selbst“', $GLOBALS['objs'][$gvid('goe_eco_running')]['Value'] === true && $gh->ReadAttributeBoolean('GoeEcoRunning') === true);
$cs2 = (new ReflectionMethod($gh, 'ControlState'))->invoke($gh);
check('go-e HTTP: Regelung zeigt „go-e Controller“, wenn die Wallbox selbst rechnet', $cs2['owner'] === 'goe-controller' && $cs2['source'] === 'wallbox');
$gh->WriteAttributeInteger('GoeReadAt', 0); $gh->WriteAttributeInteger('GoeLpscChangedAt', time() - 300);
$gh->requests = []; $gh->replies = ['{"fup":true,"lmo":4,"lpsc":1000}'];
$gh->GoeFeedTick();
check('go-e HTTP: lpsc unverändert seit über 90 s -> rechnet nicht mehr', $gh->ReadAttributeBoolean('GoeEcoRunning') === false && $GLOBALS['objs'][$gvid('goe_eco_running')]['Value'] === false);
// Netz mit Vorzeichen: export-Konvention
$gh->prop['SurplusGridSign'] = 'export'; $GLOBALS['objs'][52300]['Value'] = 1200; // + = Einspeisung -> Import −1200
check('Netz mit Vorzeichen: Einstellung „+ = Einspeisung“ ergibt −1200 W Bezug', abs((new ReflectionMethod($gh, 'FindGridImportW'))->invoke($gh) + 1200.0) < 0.01);
unset($GLOBALS['byGuid']['{BBE2C593-1A91-426D-A714-29A9C7E87589}']);

// 0.11.1 (Store-Review-Checkliste 26/27, Nutzer-Eigenschaften): Variablen über UnregisterVariable entfernen, Name nur bei Neuanlage,
// Geschwister-Abgleich nicht in ApplyChanges.
$GLOBALS['objs'][63000] = ['ObjectIdent' => 'CAT_old', 'ObjectType' => 0, 'ParentID' => 7920];
$GLOBALS['objs'][63001] = ['ObjectIdent' => 'obsolete_var', 'ObjectType' => 2, 'ParentID' => 63000]; // alte Variable noch in der Kategorie
$GLOBALS['objs'][63002] = ['ObjectIdent' => '', 'ObjectType' => 6, 'ParentID' => 63001];              // Link darunter (Visualisierung)
$GLOBALS['objs'][63003] = ['ObjectIdent' => 'direct_var', 'ObjectType' => 2, 'ParentID' => 7920];
function IPS_DeleteLink($id) { unset($GLOBALS['objs'][$id]); }
$rh = new ChargerHub(7920);
$rov = new ReflectionMethod($rh, 'RemoveOwnVariable');
$rov->invoke($rh, 63001, 'obsolete_var');
check('Entfernen: Variable in alter Kategorie wird über UnregisterVariable entfernt, Link darunter vorher gelöscht', !isset($GLOBALS['objs'][63001]) && !isset($GLOBALS['objs'][63002]));
$rov->invoke($rh, 63003, 'direct_var');
check('Entfernen: direkte Variable wird über UnregisterVariable entfernt', !isset($GLOBALS['objs'][63003]));
check('Entfernen: ChargerHub ruft IPS_DeleteVariable nicht mehr auf', strpos(file_get_contents(__DIR__ . '/../ChargerHub/module.php'), 'IPS_DeleteVariable(') === false || preg_match('/@?IPS_DeleteVariable\(/', preg_replace('#//[^\n]*#', '', file_get_contents(__DIR__ . '/../ChargerHub/module.php'))) === 0);
// Name nur bei Neuanlage
$nh = new ChargerHub(7921);
$rvn = new ReflectionMethod($nh, 'RegisterVar');
$rvn->invoke($nh, ['connected', 'Verbindung', 'B', '', false, 'errors', ''], 1);
$nvid = (new ReflectionMethod($nh, 'FindVarByIdent'))->invoke($nh, 'connected');
check('Name: bei Neuanlage gesetzt', ($GLOBALS['objs'][$nvid]['ObjectName'] ?? '') === 'Verbindung');
$GLOBALS['objs'][$nvid]['ObjectName'] = 'Meine Umbenennung';
$rvn->invoke($nh, ['connected', 'Verbindung (neu formuliert)', 'B', '', false, 'errors', ''], 1);
check('Name: Umbenennung des Nutzers bleibt bei erneutem Übernehmen erhalten', ($GLOBALS['objs'][$nvid]['ObjectName'] ?? '') === 'Meine Umbenennung');
// Abgleich mit Geschwistern: nicht in ApplyChanges
$src = file_get_contents(__DIR__ . '/../ChargerHub/module.php');
preg_match('/public function ApplyChanges\(\)\s*\{(.*?)\n    \}\n/s', $src, $mApply);
check('Geschwister-Abgleich steht nicht mehr in ApplyChanges()', isset($mApply[1]) && strpos($mApply[1], 'AdoptDismissFromSibling') === false);
check('Geschwister-Abgleich läuft beim Öffnen des Formulars (GetConfigurationForm)', (bool)preg_match('/function GetConfigurationForm\(\)\s*\{[^}]*AdoptDismissFromSibling/s', $src));

// go-e HTTP: Dubletten-Schutz (nur die zählende Instanz sendet ids).
$GLOBALS['objs'][52300]['Value'] = 800; $GLOBALS['objs'][52300]['VariableUpdated'] = time();
$GLOBALS['inst'][9990] = true;
$gh->prop['SurplusGridSign'] = 'import'; $gh->prop['GoePvFeed'] = true; $gh->prop['GoeHttpRead'] = false;
$gh->prop['DuplicateOfKey'] = 'ocpphub:9990';
$gh->requests = []; $gh->replies = ['{"ids":true}'];
$gh->GoeFeedTick();
check('Dubletten-Schutz: als Dublette markierte Instanz sendet nichts', $gh->requests === []);
check('Dubletten-Schutz: Statuszeile nennt die zählende Instanz', strpos((string)$GLOBALS['objs'][$gvid('goe_feed_status')]['Value'], 'Dublette von OCPPHub-Instanz #9990') !== false);
$gh->prop['DuplicateOfKey'] = 'ocpphub:123456'; // Zielinstanz existiert nicht mehr -> Zuordnung ungültig -> sendet normal
$gh->requests = []; $gh->replies = ['{"ids":true}'];
$gh->GoeFeedTick();
check('Dubletten-Schutz: ungültige Zuordnung (Ziel gelöscht) -> sendet normal', count($gh->requests) === 1);
$gh->prop['DuplicateOfKey'] = '';
$gh->requests = []; $gh->replies = ['{"ids":true}'];
$gh->GoeFeedTick();
check('Dubletten-Schutz: ohne Markierung sendet die Instanz wie bisher', count($gh->requests) === 1);

// Zweisprachigkeit (Store-Pruefliste 25-29)
check('Sprache: Platzhalter-Satz wird deutsch und mit Werten gefuellt',
    CHUB_Text::t('Done: %s wallboxes found (of %s open ports).', 3, 5) === 'Fertig: 3 Wallboxen gefunden (von 5 offenen Ports).');
$vor = CHUB_Text::$anfragen;
for ($i = 0; $i < 50; $i++) { CHUB_Text::t('Ready'); }
check('Sprache: ein Text fragt Symcon hoechstens einmal je Prozess (Stolperstein 24)', CHUB_Text::$anfragen - $vor <= 1);
check('Sprache: unbekannter Text bleibt unveraendert (Englisch)', CHUB_Text::t('Text without entry %s', 7) === 'Text without entry 7');
CHUB_Text::setzen(function (string $t): string { return $t; });   // englische Installation: Uebersetzer gibt den Quelltext zurueck
check('Sprache: englische Installation zeigt den Quelltext', CHUB_Text::t('Done: %s wallboxes found (of %s open ports).', 3, 5) === 'Done: 3 wallboxes found (of 5 open ports).');
CHUB_Text::setzen(function (string $t): string { return $GLOBALS['uebersetzung'][$t] ?? $t; });
$bz = (new ReflectionClass('ChargerHubDiscovery'))->newInstance(900);
$bz->prop = ['RangeStart' => '', 'RangeEnd' => ''];
$bf = json_decode($bz->GetConfigurationForm(), true);
check('Sprache: Discovery-Formular ist englischer Quelltext (die Konsole uebersetzt)', strpos(json_encode($bf), 'Scan network') !== false && strpos(json_encode($bf), 'durchsuchen') === false);
exec('php ' . escapeshellarg(__DIR__ . '/locale-pruefen.php') . ' 2>&1', $lp, $lpRc);
check('Sprache: locale-pruefen.php meldet keine Luecke' . ($lpRc ? ' (' . implode(' | ', array_slice($lp, 0, 3)) . ')' : ''), $lpRc === 0);

// openWB: Bearer-Token liegt im Attribut, nicht in der Property; leeres Feld löscht es
$ow = new ChargerHub(901);
$ow->RegisterAttributeString('OpenWBToken', '');
$ow->prop = ['Manufacturer' => 'openwb'];
$owMsg = $ow->SetOpenWBToken('  geheim  ');
check('openWB: Token wird im Attribut gespeichert (getrimmt), Property bleibt leer', $ow->ReadAttributeString('OpenWBToken') === 'geheim' && ($ow->prop['OpenWBBearerToken'] ?? '') === '' && $owMsg !== '');
$ow->SetOpenWBToken('');
check('openWB: leeres Feld löscht das gespeicherte Token', $ow->ReadAttributeString('OpenWBToken') === '');

// module.json beider Module
$main = json_decode(file_get_contents(__DIR__ . '/../ChargerHub/module.json'), true);
$br = json_decode(file_get_contents(__DIR__ . '/../ChargerHubBridge/module.json'), true);
check('module.json Hub leer', $main['parentRequirements'] === [] && $main['implemented'] === []);
check('module.json Brücke', $br['type'] === 3 && $br['parentRequirements'] === ['{E310B701-4AE7-458E-B618-EC13A1A6F6A8}'] && $br['implemented'] === ['{77B31ABB-18FA-4B91-BB63-E5B2AB5588F4}'] && $br['prefix'] === 'CHUBB');

echo $fail === 0 ? "\nAlles grün.\n" : "\n$fail Fehler.\n";
exit($fail === 0 ? 0 : 1);
