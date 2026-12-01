<?php
/**
 * MCP Hub Connect: small authenticated JSON gateway.
 * No direct script access. Closed catalogue/business reads and explicitly permitted native catalogue mutations.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/EcconnectSecurity.php';
require_once dirname(__FILE__) . '/../../classes/EcconnectCatalog.php';
require_once dirname(__FILE__) . '/../../classes/EcconnectResources.php';
require_once dirname(__FILE__) . '/../../classes/EcconnectBusiness.php';
require_once dirname(__FILE__) . '/../../classes/EcconnectPermissions.php';
require_once dirname(__FILE__) . '/../../classes/EcconnectWebservice.php';
require_once dirname(__FILE__) . '/../../classes/EcconnectMutation.php';

class EcconnectApiModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $guestAllowed = true;
    public $ssl = true;
    public $ajax = true;

    /**
     * 0.10.8: the token-protected API also answers while the shop is in maintenance mode.
     * Visitors still see the maintenance page; this controller never renders shop pages.
     * Authentication, HTTPS and module permissions below still apply to every request.
     */
    protected function displayMaintenancePage()
    {
    }

    private function respond($status, $data, $maxBytes = 16384)
    {
        $json = EcconnectSecurity::json($data);
        if (!is_string($json)) {
            $status = 503;
            $json = '{"ok":false,"error":"invalid_catalog_encoding"}';
        } elseif (strlen($json) > $maxBytes) {
            $status = 413;
            $json = '{"ok":false,"error":"response_too_large"}';
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, max-age=0');
            header('Pragma: no-cache');
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: no-referrer');
            header('X-Frame-Options: DENY');
            // No permissive CORS header: browsers on other origins are refused.
        }
        http_response_code((int) $status);
        echo $json;
        exit;
    }

    public function display()
    {
        $this->ajax = true;
        $this->displayAjax();
    }

    public function displayAjax()
    {
        if (!$this->module || !$this->module->active) {
            $this->respond(404, array('ok' => false, 'error' => 'not_found'));
        }
        // Also protects an already installed module after an unsupported core change.
        // Run before pairing, authentication storage or any catalogue access.
        if (!EcconnectSecurity::compatibleEnvironment(_PS_VERSION_, PHP_VERSION)) {
            $this->respond(503, array('ok' => false, 'error' => 'prestashop_9_required'));
        }
        // Fail closed rather than send bearer tokens on a plaintext connection.
        if (!Configuration::get('PS_SSL_ENABLED') || !Tools::usingSecureMode()) {
            $this->respond(403, array('ok' => false, 'error' => 'https_required'));
        }
        $shopId = Ecconnect::currentShopId();
        if ($shopId <= 0) {
            $this->respond(404, array('ok' => false, 'error' => 'not_found'));
        }

        $action = Tools::getValue('ecconnect_action', '');
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($action === 'pair') {
            if ($method !== 'POST') {
                $this->respond(405, array('ok' => false, 'error' => 'method_not_allowed'));
            }
            $this->pair($shopId);
        }
        if ($method !== 'GET' && !(in_array($action,array('business','mutation'),true) && $method === 'POST')) {
            $this->respond(405, array('ok' => false, 'error' => 'method_not_allowed'));
        }
        if ($action !== 'products' && $action !== 'product' && $action !== 'product_export' && $action !== 'catalog' && $action !== 'business' && $action !== 'capabilities' && $action !== 'mutation' && $action !== 'price_quote') {
            $this->respond(404, array('ok' => false, 'error' => 'not_found'));
        }
        $headers = array();
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = $_SERVER['HTTP_AUTHORIZATION'];
        } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        } elseif (isset($_SERVER['HTTP_X_EC_HUB_TOKEN'])) {
            $headers['authorization'] = 'Bearer ' . $_SERVER['HTTP_X_EC_HUB_TOKEN'];
        }
        $token = EcconnectSecurity::extractBearerToken($headers);
        $row = Ecconnect::authRow($shopId);
        if (!$token || !is_array($row) ||
            !EcconnectSecurity::isAuthorized($row['api_secret_hash'], $token)) {
            $this->respond(401, array('ok' => false, 'error' => 'unauthorized'));
        }
        if ($action === 'capabilities') {
            $currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $shopId));
            if (!Validate::isLoadedObject($currency)) {
                $this->respond(503, array('ok' => false, 'error' => 'shop_context_unavailable'));
            }
            $this->respond(200, array(
                'ok' => true,
                'bridge' => 'ecconnect',
                'version' => Ecconnect::VERSION,
                'prestashop_version' => _PS_VERSION_,
                // This response is available only after validating the paired Hub token.
                // Hub must never return the key from an MCP tool response.
                'webservice_key' => EcconnectWebservice::key($shopId),
                'language_id' => (int) Configuration::get('PS_LANG_DEFAULT', null, null, $shopId),
                'currency_iso' => (string) $currency->iso_code,
                'read_only' => false,
                'permissions' => EcconnectPermissions::get($shopId),
                'features' => array('catalog.mutate', 'products.list', 'products.get', 'products.export', 'catalog.list', 'catalog.get', 'catalog.schema','business.sales.read','business.orders.read','business.documents.read','business.customers.read'),
                'catalog_schema_version' => 3,
                'adapters' => array(
                    'module_native' => 'ready',
                    'legacy_webservice' => 'planned',
                    'admin_api' => 'planned',
                ),
            ));
        }
        if ($action === 'price_quote') {
            if (!EcconnectPermissions::allows($shopId, 'products', 'write') ||
                !EcconnectPermissions::allows($shopId, 'products', 'read')) {
                $this->respond(403, array('ok' => false, 'error' => 'permission_denied'));
            }
            $rawId = Tools::getValue('product_id', '');
            $gross = Tools::getValue('gross', '');
            if (!is_string($rawId) || preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) !== 1 ||
                (float) $rawId > 2147483647 || !is_string($gross) ||
                preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,2})?$/D', $gross) !== 1) {
                $this->respond(400, array('ok' => false, 'error' => 'invalid_price_request'));
            }
            $product = new Product((int) $rawId, false, null, $shopId);
            if (!Validate::isLoadedObject($product)) {
                $this->respond(404, array('ok' => false, 'error' => 'product_not_found'));
            }
            try {
                $calculator = Configuration::get('PS_TAX')
                    ? TaxManagerFactory::getManager(Address::initialize(), (int) $product->id_tax_rules_group)->getTaxCalculator()
                    : null;
                $net = Tools::ps_round($calculator ? $calculator->removeTaxes((float) $gross) : (float) $gross, 6);
                $checked = Tools::ps_round($calculator ? $calculator->addTaxes($net) : $net, 2);
                if (!is_finite($net) || $net < 0 || abs($checked - (float) $gross) > 0.005) {
                    throw new RuntimeException('price_quote_unavailable');
                }
                $this->respond(200, array('ok' => true, 'product_id' => (int) $rawId,
                    'tax_rules_group_id' => (int) $product->id_tax_rules_group,
                    'gross' => number_format((float) $gross, 2, '.', ''),
                    'net' => number_format($net, 6, '.', ''),
                    'rate' => number_format($calculator ? $calculator->getTotalRate() : 0, 6, '.', '')));
            } catch (Throwable $e) {
                $this->respond(503, array('ok' => false, 'error' => 'price_quote_unavailable'));
            }
        }
        if ($action === 'mutation') {
            if($method!=='POST')$this->respond(405,array('ok'=>false,'error'=>'method_not_allowed'));
            if(stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')!==0)$this->respond(415,array('ok'=>false,'error'=>'unsupported_media_type'));
            $raw=file_get_contents('php://input',false,null,0,8388609);
            if(!is_string($raw)||strlen($raw)>8388608)$this->respond(413,array('ok'=>false,'error'=>'request_too_large'));
            $body=json_decode($raw,true);
            if(!is_array($body)||array_diff(array_keys($body),array('request','approval','preview'))||!isset($body['request']))$this->respond(400,array('ok'=>false,'error'=>'invalid_mutation'));
            if(isset($body['approval'])&&(!is_string($body['approval'])||preg_match('/^[a-f0-9]{64}$/D',$body['approval'])!==1))$this->respond(400,array('ok'=>false,'error'=>'invalid_mutation'));
            if(isset($body['preview'])&&($body['preview']!==true||isset($body['approval'])))$this->respond(400,array('ok'=>false,'error'=>'invalid_mutation'));
            try {$this->respond(200,(new EcconnectMutation($shopId))->run($body['request'],$body['approval']??null,$token,$body['preview']??false),524288);}
            catch(InvalidArgumentException $e){$reason=preg_match('/^[a-z][a-z_]{2,47}$/D',(string)$e->getMessage())===1?$e->getMessage():null;$this->respond(400,$reason===null?array('ok'=>false,'error'=>'invalid_mutation'):array('ok'=>false,'error'=>'invalid_mutation','reason'=>$reason));}
            catch(Throwable $e){$code=in_array($e->getMessage(),array('permission_denied','bulk_approval_required','multistore_mutation_not_supported'),true)?$e->getMessage():'mutation_failed';$this->respond(403,array('ok'=>false,'error'=>$code));}
        }
        if(in_array($action,array('products','product','product_export','catalog'),true)) {
            $area=$action==='catalog'?(in_array(Tools::getValue('entity'),array('products','categories','features','feature_values'),true)?Tools::getValue('entity'):(in_array(Tools::getValue('entity'),array('combinations','specific_prices','product_suppliers','attachments','product_downloads','customization_fields','carriers','stock_availables'),true)?'products':'catalog')):'products';
            if(!EcconnectPermissions::allows($shopId,$area,'read'))$this->respond(403,array('ok'=>false,'error'=>'permission_denied'));
        }
        if ($action === 'business') {
            if($method!=='POST')$this->respond(405,array('ok'=>false,'error'=>'method_not_allowed'));
            if(stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')!==0)$this->respond(415,array('ok'=>false,'error'=>'unsupported_media_type'));
            $raw=file_get_contents('php://input',false,null,0,2049);
            if(!is_string($raw)||strlen($raw)>2048)$this->respond(413,array('ok'=>false,'error'=>'request_too_large'));
            $payload=json_decode($raw,true);
            if(!is_array($payload)||count($payload)!==2||!isset($payload['operation'],$payload['params'])||!is_string($payload['operation'])||!is_array($payload['params']))$this->respond(400,array('ok'=>false,'error'=>'invalid_business_request'));
            $areas=array('sales_summary'=>'sales','sales_by_product'=>'sales','orders_list'=>'orders','order_get'=>'orders','order_states'=>'orders','order_documents'=>'documents','customer_lookup'=>'customers');
            if(isset($areas[$payload['operation']])&&!EcconnectPermissions::allows($shopId,$areas[$payload['operation']],'read'))$this->respond(403,array('ok'=>false,'error'=>'permission_denied'));
            try{$data=(new EcconnectBusiness($shopId))->run($payload['operation'],$payload['params']);$this->respond($data===null?404:200,$data===null?array('ok'=>false,'error'=>'business_record_not_found'):$data,2097152);}
            catch(InvalidArgumentException $error){$this->respond(400,array('ok'=>false,'error'=>'invalid_business_request'));}
            catch(Throwable $error){$large=$error->getMessage()==='business_result_too_large';$this->respond($large?413:503,array('ok'=>false,'error'=>$large?'business_result_too_large':'business_unavailable'));}
        }
        if ($action === 'catalog') {
            $entity=Tools::getValue('entity','');$kind=Tools::getValue('kind','');
            if(!is_string($entity)||!in_array($entity,EcconnectResources::entities(),true)||!is_string($kind)||!in_array($kind,array('list','get','schema'),true))$this->respond(400,array('ok'=>false,'error'=>'invalid_catalog_request'));
            $pagination=EcconnectSecurity::pagination(Tools::getValue('offset','0'),Tools::getValue('limit','10'));
            if($pagination===null)$this->respond(400,array('ok'=>false,'error'=>'invalid_pagination'));
            $rawId=Tools::getValue('id','');$id=null;
            if($kind==='get'){
                if(!is_string($rawId)||preg_match('/^[1-9][0-9]{0,9}$/D',$rawId)!==1||(float)$rawId>2147483647)$this->respond(400,array('ok'=>false,'error'=>'invalid_catalog_id'));
                $id=(int)$rawId;
            }
            try{$r=(new EcconnectResources($shopId))->read($entity,$kind,$pagination['offset'],$pagination['limit'],$id);
                if($r!==null&&$kind==='get')$r['item']['native_data']=$this->nativeSnapshot($entity,(int)$id,(int)$shopId);
                if($r!==null&&$kind==='schema'){
                    $r['write_contract']=$this->writeContract($entity);
                    $r['write_contract']['runtime']=array('ecconnect_version'=>Ecconnect::VERSION,'prestashop_version'=>_PS_VERSION_,'php_version'=>PHP_VERSION);
                }
                $this->respond($r===null?404:200,$r===null?array('ok'=>false,'error'=>'catalog_record_not_found'):$r,524288);
            }catch(Throwable $error){$this->respond(503,array('ok'=>false,'error'=>'catalog_unavailable'));}
        }
        if ($action === 'product' || $action === 'product_export') {
            $rawId = Tools::getValue('product_id', '');
            if (!is_string($rawId) || preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) !== 1 || (float) $rawId > 2147483647) {
                $this->respond(400, array('ok' => false, 'error' => 'invalid_product_id'));
            }
            $this->catalogRead($shopId, $action, (int) $rawId);
        }
        $offset = Tools::getValue('offset', '0');
        $limit = Tools::getValue('limit', '10');
        $pagination = EcconnectSecurity::pagination($offset, $limit);
        if ($pagination === null) {
            $this->respond(400, array('ok' => false, 'error' => 'invalid_pagination'));
        }
        $this->catalogRead($shopId, 'products', $pagination['offset'], $pagination['limit']);
    }

    private function pair($shopId)
    {
        $ctype = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (strpos($ctype, 'application/json') !== 0) {
            $this->respond(415, array('ok' => false, 'error' => 'unsupported_media_type'));
        }
        if (isset($_SERVER['CONTENT_LENGTH']) && (int) $_SERVER['CONTENT_LENGTH'] > 512) {
            $this->respond(413, array('ok' => false, 'error' => 'request_too_large'));
        }
        $raw = file_get_contents('php://input', false, null, 0, 513);
        if ($raw === false || strlen($raw) > 512) {
            $this->respond(413, array('ok' => false, 'error' => 'request_too_large'));
        }
        $payload = json_decode($raw, true);
        $code = is_array($payload) && isset($payload['code']) ? $payload['code'] : null;
        if (!EcconnectSecurity::isPairingCode($code)) {
            $this->respond(403, array('ok' => false, 'error' => 'pairing_denied'));
        }
        // Token is returned ONCE only upon atomic redemption of the strong,
        // 10-minute pairing code. Only its SHA-256 hash persists in shop DB.
        $token = EcconnectSecurity::randomHex(EcconnectSecurity::TOKEN_BYTES);
        $tokenHash = EcconnectSecurity::hashSecret($token);
        $ticketHash = EcconnectSecurity::hashSecret($code);
        $table = _DB_PREFIX_ . Ecconnect::TABLE;
        $db = Db::getInstance();
        $updated = $db->execute('UPDATE `' . bqSQL($table) . '`
            SET `api_secret_hash` = \'' . pSQL($tokenHash) . '\',
                `ticket_hash` = NULL, `ticket_expires` = NULL,
                `updated_at` = UTC_TIMESTAMP()
            WHERE `id_shop` = ' . (int) $shopId . '
              AND `ticket_hash` = \'' . pSQL($ticketHash) . '\'
              AND `ticket_expires` > UTC_TIMESTAMP()');
        if (!$updated || $db->Affected_Rows() !== 1) {
            $this->respond(403, array('ok' => false, 'error' => 'pairing_denied'));
        }
        if (!EcconnectWebservice::synchronize($shopId)) {
            // The one-time code is consumed. Do not leave a usable module token
            // when the native Webservice account could not be prepared.
            $db->execute('UPDATE `' . bqSQL($table) . '`
                SET `api_secret_hash` = NULL, `updated_at` = UTC_TIMESTAMP()
                WHERE `id_shop` = ' . (int) $shopId . ' AND `api_secret_hash` = \'' . pSQL($tokenHash) . '\'');
            $this->respond(503, array('ok' => false, 'error' => 'api_provisioning_failed'));
        }
        $this->respond(200, array(
            'ok' => true,
            'bridge' => 'ecconnect',
            'version' => Ecconnect::VERSION,
            'token_type' => 'Bearer',
            'access_token' => $token,
            'expires_in' => null,
        ));
    }

    private function nativeSnapshot($entity,$id,$shop){
        $classes=array('products'=>'Product','categories'=>'Category','features'=>'Feature','feature_values'=>'FeatureValue','manufacturers'=>'Manufacturer','suppliers'=>'Supplier','attribute_groups'=>'AttributeGroup','attributes'=>'ProductAttribute','combinations'=>'Combination','specific_prices'=>'SpecificPrice','product_suppliers'=>'ProductSupplier','tags'=>'Tag','attachments'=>'Attachment','product_downloads'=>'ProductDownload','customization_fields'=>'CustomizationField','carriers'=>'Carrier','stock_availables'=>'StockAvailable');
        $class=$classes[$entity];$o=$entity==='products'?new Product($id,false,null,$shop):new $class($id,null,$shop);$out=array();
        foreach($class::$definition['fields'] as $key=>$definition){if(in_array($key,array('file','filename'),true)||preg_match('/password|passwd|secret|token|api.?key|credential/i',$key))continue;$v=$o->$key;if(is_array($v)||is_scalar($v)||$v===null)$out[$key]=$v;}
        if($entity==='products'){
            foreach(array('accessories'=>'getWsAccessories','attachments'=>'getWsAttachments','tags'=>'getWsTags','bundle'=>'getWsProductBundle','carriers'=>'getCarriers') as $key=>$method){$v=$o->$method();if(!is_array($v)||count($v)>500)throw new RuntimeException('product_too_large');$out[$key]=$v;}
        }
        if($entity==='combinations'){$out['attribute_ids']=$o->getWsProductOptionValues();$out['image_ids']=$o->getWsImages();}
        return $out;
    }
    private function writeContract($entity){
        if($entity==='carriers')return array('read_only'=>true,'product_assignment'=>'carrier_reference_ids');
        $contract=require __DIR__.'/../../classes/EcconnectExtendedContract.php';
        if(isset($contract[$entity]))return $contract[$entity];
        if($entity==='products'){
            $fields=Product::$definition['fields'];foreach(array('id_shop_default','active','id_category_default','id_tax_rules_group','id_manufacturer','id_supplier','is_virtual','product_type','cache_default_attribute','cache_is_pack','cache_has_attachments','indexed','date_add','date_upd','state','advanced_stock_management') as $key)unset($fields[$key]);
            foreach(array_keys($fields) as $key)if(preg_match('/password|passwd|secret|token|api.?key|credential/i',$key))unset($fields[$key]);
            return array('native_fields'=>$fields,'language_values'=>'language-ID maps','associations'=>array('category_ids','feature_values','accessory_ids','attachment_ids','tag_ids','bundle','carrier_reference_ids'),'product_type'=>array('standard','pack','virtual'),'create_required'=>array('name','link_rewrite','id_category_default'),'new_products_inactive'=>true);
        }
        return array('fields'=>$entity==='categories'?array('name','description','meta_title','meta_description','link_rewrite','active','id_parent'):($entity==='features'?array('name'):array('value','id_feature (create only)','custom (create only)')));
    }

    private function catalogRead($shopId, $action, $first, $limit = null)
    {
        try {
            $catalog = new EcconnectCatalog($shopId);
            $result = $action === 'product_export' ? $catalog->exportProduct($first) : ($action === 'product' ? $catalog->product($first) : $catalog->productList($first, $limit));
            if ($result === null) {
                $this->respond(404, array('ok' => false, 'error' => 'product_not_found'));
            }
            if($action!=='products'&&isset($result['product'])){
                $result['product']['native_data']=$this->nativeSnapshot('products',(int)$first,(int)$shopId);
            }
            $this->respond(200, $result, $action !== 'products' ? 524288 : 131072);
        } catch (Throwable $error) {
            $tooLarge = $error->getMessage() === 'product_too_large';
            $this->respond($tooLarge ? 413 : 503, array('ok' => false,
                'error' => $tooLarge ? 'product_too_large' : 'catalog_unavailable'));
        }
    }
}
