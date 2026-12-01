<?php
/**
 * MCP Hub Connect (technical name ecconnect): the PrestaShop 9 side of MCP Hub, a self-contained module.
 * The folder, class, tables and configuration keys keep the original "ecconnect" identifiers on purpose:
 * PrestaShop identifies a module by its folder name, so renaming them would mean a new module and new pairing.
 * Installs with no Composer, PrestaShop core edits, native Webservice key or OAuth client.
 * Creates its own authentication table; explicit shop permissions gate native catalogue mutations.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/EcconnectSecurity.php';
require_once __DIR__ . '/classes/EcconnectPermissions.php';
require_once __DIR__ . '/classes/EcconnectWebservice.php';
require_once __DIR__ . '/classes/EcconnectUpdate.php';

class Ecconnect extends Module
{
    const VERSION = '0.11.1';
    const TABLE = 'ecconnect_auth';

    public function __construct()
    {
        $this->name = 'ecconnect';
        $this->tab = 'administration';
        $this->version = self::VERSION;
        $this->author = 'EuroClean';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = array('min' => '9.0.0', 'max' => '9.99.99');
        parent::__construct();
        $this->displayName = $this->l('MCP Hub Connect');
        $this->description = $this->l('Connects the shop to MCP Hub with explicit read, write and delete permissions.');
    }

    public function install()
    {
        if (!EcconnectSecurity::compatibleEnvironment(_PS_VERSION_, PHP_VERSION)) {
            return false;
        }
        return parent::install() && $this->createAuthTable() &&
            EcconnectWebservice::provision(self::currentShopId()) &&
            $this->registerHook('actionListModules');
    }

    /**
     * 0.11.0: PrestaShop's Module Manager asks which modules have a newer version (back office only).
     * Answers only for this module; downloading and upgrading is done by PrestaShop itself.
     */
    public function hookActionListModules()
    {
        try {
            return EcconnectUpdate::moduleList(self::VERSION, _PS_VERSION_);
        } catch (\Throwable $e) {
            return array();
        }
    }

    public function uninstall()
    {
        // Revokes all pairings/issued tokens before the module is removed.
        $table = _DB_PREFIX_ . self::TABLE;
        return EcconnectWebservice::revoke(self::currentShopId()) && parent::uninstall() &&
            Configuration::deleteByName(EcconnectPermissions::KEY) &&
            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . bqSQL($table) . '`');
    }

    private function createAuthTable()
    {
        $table = _DB_PREFIX_ . self::TABLE;
        $sql = 'CREATE TABLE IF NOT EXISTS `' . bqSQL($table) . '` (
            `id_shop` INT UNSIGNED NOT NULL,
            `api_secret_hash` CHAR(64) DEFAULT NULL,
            `ticket_hash` CHAR(64) DEFAULT NULL,
            `ticket_expires` DATETIME DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id_shop`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8';
        return Db::getInstance()->execute($sql);
    }

    /** Authenticate a shop by the routed PrestaShop shop context, never by client input. */
    public static function currentShopId()
    {
        if (!isset(Context::getContext()->shop) || !Context::getContext()->shop) {
            return 0;
        }
        return (int) Context::getContext()->shop->id;
    }

    public static function authRow($shopId)
    {
        if ($shopId <= 0) {
            return false;
        }
        $table = _DB_PREFIX_ . self::TABLE;
        return Db::getInstance()->getRow('SELECT `api_secret_hash`, `ticket_hash`, `ticket_expires`
            FROM `' . bqSQL($table) . '` WHERE `id_shop` = ' . (int) $shopId);
    }

    private function ensureShopRow($shopId)
    {
        if ($shopId <= 0) {
            return false;
        }
        $table = _DB_PREFIX_ . self::TABLE;
        return Db::getInstance()->execute('INSERT IGNORE INTO `' . bqSQL($table) . '`
            (`id_shop`, `created_at`, `updated_at`) VALUES (' . (int) $shopId . ', UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    }

    /**
     * PrestaShop 9 authenticates Back Office via Symfony; use a short-lived,
     * employee/shop-bound HMAC for module state-changing forms there.
     * This does not replace the SuperAdmin and POST-only checks below.
     */
    private function csrfToken($shopId)
    {
        if (!defined('_COOKIE_KEY_')) {
            return '';
        }
        return EcconnectSecurity::configurationCsrfToken(
            _COOKIE_KEY_, (int) $this->context->employee->id, (int) $shopId
        );
    }

    private function csrfOk($shopId)
    {
        $given = Tools::getValue('ecconnect_csrf');
        if (!is_string($given)) {
            return false;
        }
        if (!defined('_COOKIE_KEY_')) {
            return false;
        }
        return EcconnectSecurity::isConfigurationCsrfValid(
            $given, _COOKIE_KEY_, (int) $this->context->employee->id, (int) $shopId
        );
    }

    private function h($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    private function pairingCodeForShop($shopId)
    {
        if (!$this->ensureShopRow($shopId)) {
            return false;
        }
        $code = EcconnectSecurity::randomHex(EcconnectSecurity::CODE_BYTES);
        $codeHash = EcconnectSecurity::hashSecret($code);
        $table = _DB_PREFIX_ . self::TABLE;
        // A new pending request does NOT revoke a previously established API token.
        $result = Db::getInstance()->execute('UPDATE `' . bqSQL($table) . '`
            SET `ticket_hash` = \'' . pSQL($codeHash) . '\',
                `ticket_expires` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE),
                `updated_at` = UTC_TIMESTAMP()
            WHERE `id_shop` = ' . (int) $shopId);
        return $result ? $code : false;
    }

    private function revokeShop($shopId)
    {
        if (!EcconnectWebservice::revoke($shopId)) { return false; }
        $table = _DB_PREFIX_ . self::TABLE;
        return Db::getInstance()->execute('UPDATE `' . bqSQL($table) . '`
            SET `api_secret_hash` = NULL, `ticket_hash` = NULL, `ticket_expires` = NULL,
                `updated_at` = UTC_TIMESTAMP()
            WHERE `id_shop` = ' . (int) $shopId);
    }

    public function getContent()
    {
        if (!EcconnectSecurity::compatibleEnvironment(_PS_VERSION_, PHP_VERSION)) {
            return $this->displayError($this->l('MCP Hub Connect requires PrestaShop 9.x and PHP 8.1 or later.'));
        }
        // The module configuration route already enforces Back Office permissions.
        // isLoggedBack() is unreliable in some PS 9 releases; require the
        // authenticated SUPERADMIN employee explicitly for credential actions.
        if (!isset($this->context->employee) || !$this->context->employee ||
            (int) $this->context->employee->id <= 0 ||
            !$this->context->employee->isSuperAdmin()) {
            return $this->displayError($this->l('Back-office super administrator required.'));
        }
        if (!headers_sent()) {
            header('Cache-Control: no-store, max-age=0');
            header('Referrer-Policy: no-referrer');
        }
        $shopId = self::currentShopId();
        if ($shopId <= 0) {
            return $this->displayError($this->l('Select a specific shop before configuration.'));
        }
        $notification = '';
        $revealedCode = null;
        if (Tools::isSubmit('ecconnect_action')) {
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST' || !$this->csrfOk($shopId)) {
                $notification = $this->displayError($this->l('Invalid configuration request.'));
            } elseif (Tools::getValue('ecconnect_action') === 'permissions') {
                $saved=EcconnectPermissions::save($shopId,Tools::getValue('permissions',array()));
                $synced=$saved && EcconnectWebservice::synchronize($shopId);
                $notification=$synced?$this->displayConfirmation($this->l('Permissions saved.')):
                    $this->displayError($this->l('Could not synchronize API permissions. API access is disabled until repaired.'));
            } elseif (Tools::getValue('ecconnect_action') === 'generate') {
                $revealedCode = EcconnectWebservice::provision($shopId) ? $this->pairingCodeForShop($shopId) : false;
                $notification = $revealedCode ? $this->displayConfirmation($this->l('One-time pairing code created.'))
                    : $this->displayError($this->l('Could not create pairing code.'));
            } elseif (Tools::getValue('ecconnect_action') === 'update_check') {
                EcconnectUpdate::forget();
                $found = EcconnectUpdate::moduleList(self::VERSION, _PS_VERSION_);
                $notification = $found
                    ? $this->displayConfirmation(sprintf($this->l('Version %s is available. Update it in Modules > Module Manager.'), $found[0]['version_available']))
                    : $this->displayConfirmation($this->l('No newer version for this shop, or GitHub could not be reached.'));
            } elseif (Tools::getValue('ecconnect_action') === 'revoke') {
                $notification = $this->revokeShop($shopId) ?
                    $this->displayConfirmation($this->l('Access token and pending pairing were revoked.')) :
                    $this->displayError($this->l('Could not revoke access.'));
            } else {
                $notification = $this->displayError($this->l('Unknown action.'));
            }
        }
        $row = self::authRow($shopId);
        $paired = is_array($row) && !empty($row['api_secret_hash']);
        $pending = is_array($row) && !empty($row['ticket_hash']) && !empty($row['ticket_expires']) &&
            strtotime($row['ticket_expires'] . ' UTC') > time();
        $shopUrl = $this->context->link->getModuleLink($this->name, 'api', array('ajax' => 1), true);
        $ssl = Configuration::get('PS_SSL_ENABLED') && strpos($shopUrl, 'https://') === 0;
        $csrf = $this->csrfToken($shopId);
        $formAction = $this->context->link->getAdminLink(
            'AdminModules', true, array(), array('configure' => $this->name)
        );
        $html = '<div class="panel"><h2 style="display:flex;align-items:center;gap:12px">' .
            '<img src="' . $this->h($this->_path . 'logo.png') . '" width="42" height="42" alt="MCP Hub Connect" />' .
            '<span>MCP Hub Connect <small>v' . self::VERSION . '</small></span></h2>' .
            '<p>Konektor MCP Hubu pro čtení katalogu, prodejů, objednávek, dokladů a zákazníků podle povolených oblastí. Podporované změny vyžadují zapnuté oprávnění pro příslušnou oblast.</p>' .
            '<table class="table"><tbody>' .
            '<tr><th>PrestaShop</th><td>' . $this->h(_PS_VERSION_) . '</td></tr>' .
            '<tr><th>PHP</th><td>' . $this->h(PHP_VERSION) . '</td></tr>' .
            '<tr><th>Obchod ID</th><td>' . (int) $shopId . '</td></tr>' .
            '<tr><th>HTTPS</th><td>' . ($ssl ? 'Ano' : '<strong>Vyžaduje nastavení SSL v PrestaShopu.</strong>') . '</td></tr>' .
            '<tr><th>API URL konektoru</th><td><code>' . $this->h($shopUrl) . '</code></td></tr>' .
            '<tr><th>Vydaný přístupový token</th><td>' . ($paired ? '<strong>Ano</strong> (oprávnění připojení nastavíš níže; přístup ChatGPT spravuje MCP Hub)' : 'Ne') . '</td></tr>' .
            '<tr><th>Nevyřízené párování</th><td>' . ($pending ? 'Ano (maximálně 10 minut)' : 'Ne') . '</td></tr>' .
            '</tbody></table>';
        $permissions=EcconnectPermissions::get($shopId);
        $labels=array('products'=>'Produkty, SEO a sklad','categories'=>'Kategorie','features'=>'Vlastnosti','feature_values'=>'Hodnoty vlastností','catalog'=>'Atributy, výrobci, dodavatelé a tagy','sales'=>'Prodeje','orders'=>'Objednávky','documents'=>'Faktury a dobropisy','customers'=>'Zákazníci');
        $html.='<h3>Oprávnění připojení</h3><p>Nastavení pro tento obchod. Změny jsou vypnuté, dokud je zde nepovolíš. V MCP Hubu povolíš přístup k obchodu; oblasti a operace nastavuješ zde.</p><form method="post" action="'.$this->h($formAction).'"><input type="hidden" name="ecconnect_csrf" value="'.$this->h($csrf).'"><table class="table"><thead><tr><th>Oblast</th><th>Čtení</th><th>Zápis</th><th>Mazání</th></tr></thead><tbody>';
        foreach($labels as $area=>$label) {
            $html.='<tr><th>'.$label.'</th>';
            foreach(array('read','write','delete') as $op) {
                $supported=$op==='read'||(!Shop::isFeatureActive()&&in_array($area,array('products','categories','features','feature_values','catalog','orders'),true)&&!($area==='orders'&&$op==='delete'));
                $html.='<td>'.($supported?'<input type="checkbox" name="permissions['.$area.':'.$op.']" value="1" '.($permissions[$area][$op]?'checked="checked"':'').' aria-label="'.$label.' '.$op.'">':'<span title="Zatím nepodporováno">—</span>').'</td>';
            }
            $html.='</tr>';
        }
        $html.='</tbody></table><p>Pomlčka označuje nepodporovanou operaci. PrestaShop 9.x v jednom obchodě. Produkty zahrnují texty a SEO, ceny, sklad, varianty, obrázky, přílohy, soubory virtuálních produktů, balíčky, personalizaci a související produktové vazby. Nový produkt je vždy neaktivní. Kategorie: založení, úpravy, přesuny bez cyklů a mazání prázdných kategorií. Kořen a hlavní kategorii nelze přesunout ani smazat. Vlastnosti a hodnoty: vytvoření, přejmenování a mazání. Obrázky, varianty, specifické ceny a dodavatelské záznamy produktu používají práva produktů. Atributy, výrobci, dodavatelé a tagy používají společný řádek oprávnění. Zápis objednávek dovoluje změnu stavu a výslovně zvolený e-mail; stav může ovlivnit sklad, platbu a doklady. Mazání více než 30 záznamů vyžaduje jednorázové potvrzení konkrétního seznamu v Hubu. Samostatná volání se nesčítají.</p><button class="btn btn-primary" name="ecconnect_action" value="permissions">Uložit oprávnění</button></form>';
        if ($revealedCode) {
            $html .= '<div class="alert alert-warning"><strong>Jednorázový párovací kód – zobrazí se pouze nyní.</strong>' .
                '<p>Je určen výhradně do zabezpečené administrace MCP Hubu. Nikdy jej neposílej do chatu.</p>' .
                '<input readonly="readonly" class="form-control" style="max-width:760px" value="' . $this->h($revealedCode) . '"></div>';
        }
        $html .= '<p><strong>Připojení k MCP Hubu:</strong> Pokud je obchod už spárovaný, nový kód negeneruj. Nový párovací kód platí 10 minut. Zadej jej výhradně do administrace MCP Hubu (Připojit službu → PrestaShop). Kód neposílej do chatu. V MCP Hubu jednou povol přístup k obchodu; oblasti a operace nastavuješ zde. Oprávnění PrestaShopu platí do odebrání.</p>' .
            '<form method="post" action="' . $this->h($formAction) . '" style="display:inline-block;margin-right:1em">' .
            '<input type="hidden" name="ecconnect_csrf" value="' . $this->h($csrf) . '">' .
            '<button type="submit" class="btn btn-primary" name="ecconnect_action" value="generate">Vygenerovat párovací kód</button></form>' .
            '<form method="post" action="' . $this->h($formAction) . '" style="display:inline-block" onsubmit="return confirm(\'Zrušit veškeré přístupy MCP Hub Connect pro tento obchod?\')">' .
            '<input type="hidden" name="ecconnect_csrf" value="' . $this->h($csrf) . '">' .
            '<button type="submit" class="btn btn-default" name="ecconnect_action" value="revoke">Zrušit přístup</button></form>' .
            '<h3>Aktualizace</h3><p>Nové verze nabízí PrestaShop sám v Moduly → Správce modulů (tlačítko Aktualizovat), z veřejného repozitáře ' .
            '<a href="' . $this->h(EcconnectUpdate::REPOSITORY) . '/releases" target="_blank" rel="noopener noreferrer">Euroclean/mcp-hub-connect-prestashop</a>. ' .
            'Kontrola probíhá nejvýš jednou za 12 hodin; tlačítkem ji provedeš hned. Párování i oprávnění aktualizace zachová.</p>' .
            '<form method="post" action="' . $this->h($formAction) . '">' .
            '<input type="hidden" name="ecconnect_csrf" value="' . $this->h($csrf) . '">' .
            '<button type="submit" class="btn btn-default" name="ecconnect_action" value="update_check">Zkontrolovat aktualizaci</button></form>' .
            '</div>';
        return $notification . $html;
    }
}
