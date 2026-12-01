<?php
if (!defined('_PS_VERSION_')) { exit; }

/** One shop-owned native Webservice account, with permissions derived from MCP Hub Connect. */
class EcconnectWebservice
{
    const KEY_ID = 'EC_CONNECT_WEBSERVICE_KEY_ID';

    private static function account($shopId)
    {
        $id = (int) Configuration::get(self::KEY_ID, null, null, (int) $shopId);
        if ($id < 1) { return null; }
        $account = new WebserviceKey($id);
        return Validate::isLoadedObject($account) ? $account : null;
    }

    private static function grants($shopId)
    {
        $p = EcconnectPermissions::get($shopId);
        $areas = array(
            'products' => array('products', 'combinations', 'stock_availables', 'images',
                'specific_prices', 'product_suppliers', 'attachments', 'product_customization_fields'),
            'categories' => array('categories'),
            'features' => array('product_features'),
            'feature_values' => array('product_feature_values'),
            'catalog' => array('manufacturers', 'suppliers', 'product_options',
                'product_option_values', 'tags', 'carriers'),
            'sales' => array('orders', 'order_details', 'order_states', 'currencies'),
            'orders' => array('orders', 'order_details', 'order_states', 'order_histories'),
            'documents' => array('orders', 'order_invoices', 'order_slip'),
            'customers' => array('customers'),
        );
        $grants = array();
        foreach ($areas as $area => $resources) {
            foreach ($resources as $resource) {
                if (!isset($grants[$resource])) { $grants[$resource] = array(); }
                if ($p[$area]['read']) { $grants[$resource]['GET'] = true; }
                if ($p[$area]['write']) {
                    if ($resource === 'stock_availables') {
                        $grants[$resource]['PUT'] = true;
                        $grants[$resource]['PATCH'] = true;
                    } elseif ($resource === 'order_histories') {
                        $grants[$resource]['POST'] = true;
                    } elseif (!in_array($resource, array('orders', 'order_details', 'order_states',
                        'carriers', 'currencies', 'order_invoices', 'order_slip', 'customers'), true)) {
                        foreach (array('POST', 'PUT', 'PATCH') as $method) { $grants[$resource][$method] = true; }
                    }
                }
                if ($p[$area]['delete'] && $resource !== 'stock_availables' &&
                    $resource !== 'orders' && $resource !== 'order_details' &&
                    $resource !== 'order_states' && $resource !== 'carriers') {
                    $grants[$resource]['DELETE'] = true;
                }
            }
        }
        return $grants;
    }

    public static function provision($shopId)
    {
        if ((int) $shopId < 1 || Shop::isFeatureActive() ||
            version_compare(_PS_VERSION_, '9.0.0', '<') || version_compare(_PS_VERSION_, '10.0.0', '>=')) {
            return false;
        }
        if (self::account($shopId)) { return self::synchronize($shopId); }
        $account = new WebserviceKey();
        $account->key = strtoupper(bin2hex(random_bytes(16)));
        $account->description = 'MCP Hub Connect shop ' . (int) $shopId;
        $account->active = false;
        if (!$account->add()) { return false; }
        if (!$account->associateTo((int) $shopId) ||
            !Configuration::updateValue(self::KEY_ID, (int) $account->id, false, null, (int) $shopId)) {
            $account->delete();
            return false;
        }
        return self::synchronize($shopId);
    }

    public static function synchronize($shopId)
    {
        $account = self::account($shopId);
        if (!$account) { return false; }
        // Invalidate the key before replacing its permissions. Any failure leaves it unusable.
        if ($account->active) {
            $account->active = false;
            if (!$account->update()) { return false; }
        }
        if (!WebserviceKey::setPermissionForAccount((int) $account->id, self::grants($shopId))) {
            return false;
        }
        $auth = Ecconnect::authRow($shopId);
        if (!is_array($auth) || empty($auth['api_secret_hash'])) { return true; }
        // The paired module enables the native API automatically; otherwise a new
        // shop with PrestaShop's default disabled Webservice would never connect.
        if (!Configuration::get('PS_WEBSERVICE') &&
            !Configuration::updateValue('PS_WEBSERVICE', 1)) { return false; }
        $account->active = true;
        return (bool) $account->update();
    }

    public static function revoke($shopId)
    {
        $account = self::account($shopId);
        if (!$account) { return true; }
        if ($account->active) {
            $account->active = false;
            if (!$account->update()) { return false; }
        }
        if (!$account->delete()) { return false; }
        return Configuration::deleteByName(self::KEY_ID);
    }

    public static function key($shopId)
    {
        $account = self::account($shopId);
        return $account && $account->active ? (string) $account->key : null;
    }
}
