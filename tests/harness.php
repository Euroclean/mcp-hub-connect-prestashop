<?php
// MCP Hub Connect – testy aktualizací (bez PrestaShopu): php tests/harness.php
define('_PS_VERSION_', '9.1.1');
$GLOBALS['CFG'] = array();
class Configuration {
    static function getGlobalValue($k) { return $GLOBALS['CFG'][$k] ?? false; }
    static function updateGlobalValue($k, $v) { $GLOBALS['CFG'][$k] = $v; return true; }
    static function deleteByName($k) { unset($GLOBALS['CFG'][$k]); return true; }
}
class Ecconnect { const VERSION = '0.11.0'; }
require __DIR__ . '/../ecconnect/classes/EcconnectUpdate.php';
$fails = 0;
$ok = function ($c, $m) use (&$fails) { echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) { $fails++; } };
$calls = array();
$net = function ($body) use (&$calls) { return function ($url) use ($body, &$calls) { $calls[] = $url; return $body; }; };
$m = function ($v, $min = '9.0.0', $max = '9.99.99') { return json_encode(array('version' => $v, 'prestashop_min' => $min, 'prestashop_max' => $max)); };
$t = 1800000000;

// nabídka nové verze s pevnou adresou
$r = EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($m('0.11.1')), $t);
$ok(count($r) === 1 && $r[0]['name'] === 'ecconnect' && $r[0]['version_available'] === '0.11.1', 'nova verze nabidnuta Spravci modulu');
$ok($r[0]['download_url'] === 'https://github.com/Euroclean/mcp-hub-connect-prestashop/releases/download/v0.11.1/ecconnect.zip', 'adresa jen z pevneho repozitare, soubor ecconnect.zip');
$ok($calls === array('https://raw.githubusercontent.com/Euroclean/mcp-hub-connect-prestashop/main/update.json'), 'update.json z pevne adresy');
// paměť 12 h
EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($m('0.11.2')), $t + 3600);
$ok(count($calls) === 1, 'dalsi dotaz do 12 h z pameti');
$r = EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($m('0.11.2')), $t + 43200);
$ok(count($calls) === 2 && $r[0]['version_available'] === '0.11.2', 'po 12 h znovu zjisteno');
// stejná / starší verze
$GLOBALS['CFG'] = array();
$ok(EcconnectUpdate::moduleList('0.11.2', '9.1.1', $net($m('0.11.2')), $t) === array(), 'stejna verze: nic');
$GLOBALS['CFG'] = array();
$ok(EcconnectUpdate::moduleList('0.12.0', '9.1.1', $net($m('0.11.2')), $t) === array(), 'starsi verze: nic');
// kompatibilita PrestaShopu
$GLOBALS['CFG'] = array();
$ok(EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($m('0.12.0', '9.2.0')), $t) === array(), 'verze pro novejsi PrestaShop se nenabidne');
$GLOBALS['CFG'] = array();
$ok(EcconnectUpdate::moduleList('0.11.0', '10.0.0', $net($m('0.12.0')), $t) === array(), 'PrestaShop mimo rozsah: nic');
// podvržený nebo vadný update.json
foreach (array(
    json_encode(array('version' => '0.11.1', 'prestashop_min' => '9.0.0', 'prestashop_max' => '9.99.99', 'download_url' => 'https://evil.example/ecconnect.zip')),
) as $body) {
    $GLOBALS['CFG'] = array();
    $r = EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($body), $t);
    $ok($r[0]['download_url'] === 'https://github.com/Euroclean/mcp-hub-connect-prestashop/releases/download/v0.11.1/ecconnect.zip', 'adresa z update.json se ignoruje');
}
foreach (array($m('0.11.1/../../x'), $m('0.11'), $m('1.0.0', '9'), '{', '', str_repeat(' ', 5000) . $m('0.11.1'), null, json_encode(array('version' => '0.11.1'))) as $i => $body) {
    $GLOBALS['CFG'] = array();
    $ok(EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($body), $t) === array(), 'odmitnuto vadne update.json #' . $i);
}
// chyba → další pokus za hodinu
$GLOBALS['CFG'] = array(); $calls = array();
EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net(null), $t);
EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($m('0.11.1')), $t + 1800);
$ok(count($calls) === 1, 'po chybe se do hodiny nezkousi znovu');
$r = EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($m('0.11.1')), $t + 3600);
$ok(count($calls) === 2 && $r[0]['version_available'] === '0.11.1', 'po hodine znovu');
// tlačítko „Zkontrolovat aktualizaci“
EcconnectUpdate::forget();
$r = EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($m('0.11.3')), $t + 3700);
$ok(count($calls) === 3 && $r[0]['version_available'] === '0.11.3', 'Zkontrolovat aktualizaci: pamet smazana');
// čas posunutý dozadu = nevěřit paměti
$r = EcconnectUpdate::moduleList('0.11.0', '9.1.1', $net($m('0.11.4')), $t);
$ok(count($calls) === 4, 'cas v pameti z budoucnosti: znovu zjistit');
// verze modulu sedí na všech místech
$php = file_get_contents(__DIR__ . '/../ecconnect/ecconnect.php');
$xml = file_get_contents(__DIR__ . '/../ecconnect/config_cs.xml');
preg_match("/const VERSION = '([\\d.]+)';/", $php, $v);
$ok(strpos($xml, '<version><![CDATA[' . $v[1] . ']]></version>') !== false, 'verze v ecconnect.php a config_cs.xml souhlasi');
$ok(is_file(__DIR__ . '/../ecconnect/upgrade/upgrade-' . $v[1] . '.php'), 'aktualizacni skript pro ' . $v[1] . ' existuje');
$manifest = json_decode(file_get_contents(__DIR__ . '/../update.json'), true);
$ok(EcconnectUpdate::parse(file_get_contents(__DIR__ . '/../update.json')) !== null, 'update.json v repozitari ma platny tvar');
$ok(version_compare($manifest['version'], $v[1], '<='), 'update.json nenabizi verzi, ktera v repozitari jeste neni');
echo $fails ? "FAILED: $fails\n" : "OK\n";
exit($fails ? 1 : 0);
