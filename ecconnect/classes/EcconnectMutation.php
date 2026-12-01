<?php
if (!defined('_PS_VERSION_')) { exit; }
require_once __DIR__.'/EcconnectPermissions.php';
require_once __DIR__.'/EcconnectOrderMutation.php';
require_once __DIR__.'/EcconnectImages.php';
require_once __DIR__.'/EcconnectExtendedMutation.php';
/** Uses native PrestaShop models and their validation/hooks; no arbitrary SQL or XML. */
class EcconnectMutation
{
    private $shop;
    public function __construct($shop) { $this->shop=(int)$shop; }
    private function objectFor($entity,$id) {
        if($entity==='products')$o=new Product($id,false,null,$this->shop);
        elseif($entity==='categories')$o=new Category($id,null,$this->shop);
        elseif($entity==='features')$o=new Feature($id,null,$this->shop);
        else $o=new FeatureValue($id);
        if($id && !Validate::isLoadedObject($o))throw new InvalidArgumentException('record_not_found');
        if($id) {
            $parent=$entity==='feature_values'?new Feature((int)$o->id_feature,null,$this->shop):$o;
            if(!Validate::isLoadedObject($parent)||!$parent->isAssociatedToShop($this->shop))throw new InvalidArgumentException('record_not_in_shop');
        }
        return $o;
    }
    private function positiveId($id) {return is_int($id)&&$id>0&&$id<=2147483647;}
    private function category($id) {
        if(!$this->positiveId($id))throw new InvalidArgumentException('invalid_category');
        $o=new Category($id,null,$this->shop);
        if(!Validate::isLoadedObject($o)||!$o->isAssociatedToShop($this->shop))throw new InvalidArgumentException('invalid_category');
        return $o;
    }
    private function emptyCategory($o) {
        if((int)$o->id_parent===0||!empty($o->is_root_category)||(int)$o->id===(int)Configuration::get('PS_ROOT_CATEGORY',null,null,$this->shop)||(int)$o->id===(int)Configuration::get('PS_HOME_CATEGORY',null,null,$this->shop))throw new InvalidArgumentException('protected_category');
        // Unlike getChildrenWs(), getAllChildren() includes inactive descendants.
        if(count($o->getAllChildren())>0)throw new InvalidArgumentException('category_not_empty');
        $products=$o->getProductsWs();
        if(!is_array($products)||count($products)>0)throw new InvalidArgumentException('category_not_empty');
    }
    private function productExtras($o,&$extra,$op) {
        if(isset($extra['category_ids'])||$op==='create'||isset($extra['check_default_category'])){
        if(isset($extra['category_ids'])){
            $ids=$extra['category_ids'];
            if(!is_array($ids)||!count($ids)||count($ids)>100||count(array_unique($ids,SORT_REGULAR))!==count($ids))throw new InvalidArgumentException('invalid_categories');
            foreach($ids as $id)$this->category($id);
        } elseif($op==='create')$extra['category_ids']=array((int)$o->id_category_default);
        else $ids=$o->getCategories();
        $ids=$extra['category_ids']??$ids;
        if(!is_array($ids)||!in_array((int)$o->id_category_default,array_map('intval',$ids),true))throw new InvalidArgumentException('default_category_not_assigned');
        }
        if(isset($extra['feature_values'])){
            if(!Feature::isFeatureActive())throw new InvalidArgumentException('features_disabled');
            $pairs=$extra['feature_values'];$seen=array();
            if(!is_array($pairs)||count($pairs)>100)throw new InvalidArgumentException('invalid_features');
            foreach($pairs as $p){
                if(!is_array($p)||count($p)!==2||!isset($p['id_feature'],$p['id_feature_value'])||!$this->positiveId($p['id_feature'])||!$this->positiveId($p['id_feature_value'])||isset($seen[$p['id_feature']]))throw new InvalidArgumentException('invalid_features');
                $f=new Feature($p['id_feature'],null,$this->shop);$v=new FeatureValue($p['id_feature_value']);
                if(!Validate::isLoadedObject($f)||!$f->isAssociatedToShop($this->shop)||!Validate::isLoadedObject($v)||(int)$v->id_feature!==$p['id_feature'])throw new InvalidArgumentException('invalid_features');
                $seen[$p['id_feature']]=true;
            }
            // Native deleteFeatures removes custom values as well. Do not silently delete them.

        }
        if(isset($extra['product_type'])){
            $type=$extra['product_type'];if(!in_array($type,array('standard','pack','virtual'),true))throw new InvalidArgumentException('invalid_product_type');
            if($op!=='create'&&$o->hasAttributes())throw new InvalidArgumentException('remove_combinations_before_type_change');
            if($op!=='create'&&Pack::isPack((int)$o->id)&&$type!=='pack'&&(!isset($extra['bundle'])||count($extra['bundle'])))throw new InvalidArgumentException('clear_bundle_explicitly');
            $o->is_virtual=$type==='virtual'?1:0;$o->cache_is_pack=$type==='pack'?1:0;$o->product_type=$type;
        }
        if(isset($extra['bundle'])){
            if(!is_array($extra['bundle'])||count($extra['bundle'])>100||!empty($extra['bundle'])&&!empty($o->is_virtual)||empty($extra['bundle'])&&$o->product_type==='pack'||!empty($extra['bundle'])&&$o->product_type!=='pack')throw new InvalidArgumentException('invalid_bundle');
            $seen=array();foreach($extra['bundle'] as $item){
                if(!is_array($item)||array_diff(array_keys($item),array('product_id','combination_id','quantity'))||!isset($item['product_id'],$item['quantity'])||!$this->positiveId($item['product_id'])||!$this->positiveId($item['quantity']))throw new InvalidArgumentException('invalid_bundle');
                $pid=$item['product_id'];$cid=$item['combination_id']??0;if(!is_int($cid)||$cid<0||$cid>2147483647||$pid===(int)$o->id||isset($seen[$pid.':'.$cid]))throw new InvalidArgumentException('invalid_bundle');$seen[$pid.':'.$cid]=true;
                $child=new Product($pid,false,null,$this->shop);if(!Validate::isLoadedObject($child)||!$child->isAssociatedToShop($this->shop)||Pack::isPack($pid)||!empty($child->is_virtual))throw new InvalidArgumentException('invalid_bundle');
                if($cid){$c=new Combination($cid,null,$this->shop);if(!Validate::isLoadedObject($c)||!$c->isAssociatedToShop($this->shop)||(int)$c->id_product!==$pid)throw new InvalidArgumentException('invalid_combination');}elseif($child->hasAttributes())throw new InvalidArgumentException('combination_required');
            }
        }
        if(isset($extra['carrier_reference_ids'])){
            $ids=$extra['carrier_reference_ids'];if(!is_array($ids)||count($ids)>100||count(array_unique($ids,SORT_REGULAR))!==count($ids))throw new InvalidArgumentException('invalid_carriers');
            $available=array();foreach(Carrier::getCarriers((int)Configuration::get('PS_LANG_DEFAULT',null,null,$this->shop),false,false,false,null,Carrier::ALL_CARRIERS) as $c)if(empty($c['deleted']))$available[(int)$c['id_reference']]=true;
            foreach($ids as $id)if(!$this->positiveId($id)||!isset($available[$id]))throw new InvalidArgumentException('invalid_carriers');
        }
        foreach(array('accessory_ids'=>'Product','attachment_ids'=>'Attachment','tag_ids'=>'Tag') as $key=>$class)if(isset($extra[$key])){
            $ids=$extra[$key];if(!is_array($ids)||count($ids)>100||count(array_unique($ids,SORT_REGULAR))!==count($ids))throw new InvalidArgumentException('invalid_relation');
            foreach($ids as $id){
                if(!$this->positiveId($id))throw new InvalidArgumentException('invalid_relation');
                $item=$class==='Product'?new Product($id,false,null,$this->shop):new $class($id);
                if(!Validate::isLoadedObject($item))throw new InvalidArgumentException('invalid_relation');
                if($class==='Product'&&(!$item->isAssociatedToShop($this->shop)||$id===(int)$o->id))throw new InvalidArgumentException('invalid_relation');
                if($class==='Tag'){$found=false;foreach(Language::getLanguages(false) as $l)if((int)$l['id_lang']===(int)$item->id_lang)$found=true;if(!$found)throw new InvalidArgumentException('invalid_relation');}
            }
        }
        if(isset($extra['stock'])){
            $stock=$extra['stock'];
            if(!is_array($stock)||array_diff(array_keys($stock),array('quantity','combination_id'))||!isset($stock['quantity'])||!is_int($stock['quantity'])||$stock['quantity']<-2147483647||$stock['quantity']>2147483647)throw new InvalidArgumentException('invalid_stock');
            $comb=$stock['combination_id']??0;
            if(!is_int($comb)||$comb<0||$comb>2147483647)throw new InvalidArgumentException('invalid_stock');
            if($op==='create'&&$comb!==0)throw new InvalidArgumentException('invalid_combination');
            if($op!=='create'){
                $stockId=StockAvailable::getStockAvailableIdByProductId((int)$o->id,$comb,$this->shop);
                if($stockId&&!empty((new StockAvailable((int)$stockId))->depends_on_stock))throw new InvalidArgumentException('advanced_stock_not_supported');

                if($comb){$c=new Combination($comb,null,$this->shop);if(!Validate::isLoadedObject($c)||(int)$c->id_product!==(int)$o->id||!$c->isAssociatedToShop($this->shop))throw new InvalidArgumentException('invalid_combination');}
                elseif($o->hasAttributes())throw new InvalidArgumentException('combination_required');
            }
        }
    }
    private function applyExtras($entity,$o,$extra) {
        if($entity==='categories'&&isset($extra['groups'])){
            $actual=$o->getGroups();
            if(!is_array($actual)||array_diff($extra['groups'],$actual)||array_diff($actual,$extra['groups']))throw new RuntimeException('native_operation_failed');
        }
        if($entity!=='products')return;
        if(isset($extra['category_ids'])&&!$o->updateCategories($extra['category_ids']))throw new RuntimeException('native_operation_failed');
        if(isset($extra['feature_values'])){
            $native=array_map(function($p){return array('id'=>$p['id_feature'],'id_feature_value'=>$p['id_feature_value']);},$extra['feature_values']);if(!$o->setWsProductFeatures($native))throw new RuntimeException('native_operation_failed');
        }
        if(isset($extra['bundle'])){$items=array_map(function($item){return array('id'=>$item['product_id'],'product_attribute_id'=>$item['combination_id']??0,'quantity'=>$item['quantity']);},$extra['bundle']);if(!($items?$o->setWsProductBundle($items):Pack::deleteItems((int)$o->id)))throw new RuntimeException('native_operation_failed');}
        if(isset($extra['carrier_reference_ids'])){$o->setCarriers($extra['carrier_reference_ids']);$actual=array();foreach($o->getCarriers() as $c)$actual[]=(int)$c['id_reference'];$want=$extra['carrier_reference_ids'];sort($actual);sort($want);if(array_values(array_unique($actual))!==$want)throw new RuntimeException('native_operation_failed');}
        foreach(array('accessory_ids'=>'setWsAccessories','attachment_ids'=>'setWsAttachments','tag_ids'=>'setWsTags') as $key=>$method)if(isset($extra[$key])){
            $values=array_map(function($id){return array('id'=>$id);},$extra[$key]);
            if(!$o->$method($values))throw new RuntimeException('native_operation_failed');
        }
        if(isset($extra['stock'])){
            $s=$extra['stock'];$comb=$s['combination_id']??0;
            StockAvailable::setQuantity((int)$o->id,$comb,$s['quantity'],$this->shop);
            if((int)StockAvailable::getQuantityAvailableByProduct((int)$o->id,$comb,$this->shop)!==$s['quantity'])throw new RuntimeException('native_operation_failed');
        }
    }
    public function run($request,$approval,$token,$preview=false) {
        if(!is_array($request)||count($request)!==3||!isset($request['operation'],$request['entity'],$request['records']))throw new InvalidArgumentException('invalid_mutation');
        $op=$request['operation'];$entity=$request['entity'];$records=$request['records'];
        if(in_array($entity,EcconnectExtendedMutation::entities(),true))return (new EcconnectExtendedMutation($this->shop))->run($request,$approval,$token,$preview);
        if($entity==='product_images')return (new EcconnectImages($this->shop))->run($request,$approval,$token,$preview);
        if($entity==='orders'){
            if($op!=='update'||$preview||count($records)!==1||!isset($records[0]['id'],$records[0]['fields'])||count($records[0])!==2||!is_array($records[0]['fields']))throw new InvalidArgumentException('invalid_mutation');
            $f=$records[0]['fields'];$f['id']=$records[0]['id'];$r=EcconnectOrderMutation::run($this->shop,$f);
            return array('ok'=>$r['ok'],'operation'=>'update','entity'=>'orders','results'=>array(array('id'=>$records[0]['id'],'ok'=>$r['ok'])+($r['ok']?array('changed'=>$r['changed'],'email_requested'=>$r['email_requested'],'state_id'=>$r['state_id']):array())),'remaining_count'=>0)+(!$r['ok']?array('error'=>$r['error']==='order_state_changed'?'order_state_changed':'mutation_partial_failure'):array());
        }
        if(!in_array($op,array('create','update','delete'),true)||!in_array($entity,array('products','categories','features','feature_values'),true)||!is_array($records)||!count($records)||count($records)>($op==='delete'?500:100))throw new InvalidArgumentException('invalid_mutation');
        if((version_compare(_PS_VERSION_,'9.0.0','<')||version_compare(_PS_VERSION_,'10.0.0','>=')))throw new RuntimeException('prestashop_9_required');
        if(!EcconnectPermissions::allows($this->shop,$entity,$op==='delete'?'delete':'write'))throw new RuntimeException('permission_denied');
        if($preview&&!EcconnectPermissions::allows($this->shop,$entity,'read'))throw new RuntimeException('permission_denied');
        // Native model mutations may affect shared shop associations. Until individually implemented, refuse multistore.
        if(Shop::isFeatureActive())throw new RuntimeException('multistore_mutation_not_supported');
        $ids=array();$objects=array();$extras=array();$masks=array();$allowed=$entity==='products'?array('name','description','description_short','meta_title','meta_description','link_rewrite','price','weight','reference','active','id_tax_rules_group','id_category_default','category_ids','feature_values','stock','carrier_reference_ids','product_type','bundle','native_fields','accessory_ids','attachment_ids','tag_ids','id_manufacturer','id_supplier','width','height','depth','wholesale_price','ecotax','unit_price','additional_shipping_cost','on_sale','online_only','available_for_order','show_price','show_condition','low_stock_alert','minimal_quantity','low_stock_threshold','additional_delivery_times','ean13','isbn','upc','mpn','supplier_reference','location','unity','available_date','available_now','available_later','delivery_in_stock','delivery_out_stock','condition','visibility'):($entity==='categories'?array('name','description','meta_title','meta_description','link_rewrite','active','id_parent'):($entity==='features'?array('name'):array('value','id_feature',...($op==='create'?array('custom'):array()))));
        $languages=array();foreach(Language::getLanguages(false) as $l)$languages[(int)$l['id_lang']]=true;
        foreach($records as $r) {
            if(!is_array($r)||array_diff(array_keys($r),$op==='delete'?array('id'):($op==='create'?array('fields'):array('id','fields'))))throw new InvalidArgumentException('invalid_record');
            $id=$op==='create'?0:($r['id']??0);
            if(!is_int($id)||($op!=='create'&&($id<1||$id>2147483647))||($id&&isset($ids[$id])))throw new InvalidArgumentException('invalid_id');
            if($id)$ids[$id]=true;
            $o=$this->objectFor($entity,$id);
            $extra=array();$updateFields=array();
            if($entity==='categories'&&$op==='update'){$o->groupBox=$o->getGroups();if(!is_array($o->groupBox))throw new InvalidArgumentException('invalid_category_groups');if(!count($o->groupBox))$o->groupBox=null;}
            if($op==='create'&&$entity==='products'){$o->active=0;$o->price='0';$o->id_shop_default=$this->shop;$o->id_tax_rules_group=0;$o->minimal_quantity=1;$o->available_for_order=1;$o->show_price=1;$o->visibility='both';}
            if($op==='create'&&$entity==='categories'){$o->active=0;$o->id_shop_default=$this->shop;$o->is_root_category=0;}
            if($op==='delete'&&$entity==='categories')$this->emptyCategory($o);
            if($op!=='delete') {
                $fields=$r['fields']??null;
                if(!is_array($fields)||!count($fields)||array_diff(array_keys($fields),$allowed))throw new InvalidArgumentException('invalid_fields');
                if($entity==='feature_values'&&$op==='create'&&!isset($fields['id_feature']))throw new InvalidArgumentException('feature_required');
                if($entity==='feature_values'&&!isset($fields['value']))throw new InvalidArgumentException('invalid_fields');
                if($op==='create'&&in_array($entity,array('products','categories'),true)&&(!isset($fields['name'],$fields['link_rewrite'])||!isset($fields[$entity==='products'?'id_category_default':'id_parent'])))throw new InvalidArgumentException('invalid_fields');
                foreach($fields as $field=>$translations) {
                    if($entity==='products'&&in_array($field,array('category_ids','feature_values','stock','carrier_reference_ids','product_type','bundle','accessory_ids','attachment_ids','tag_ids'),true)){$extra[$field]=$translations;continue;}
                    if($field==='native_fields'){
                        if(!is_array($translations)||!count($translations)||count($translations)>100)throw new InvalidArgumentException('invalid_native_fields');
                        $native=Product::$definition['fields'];
                        foreach($translations as $key=>$value){
                            if(!is_string($key)||preg_match('/password|passwd|secret|token|api.?key|credential/i',$key)||!isset($native[$key])||in_array($key,array('id_shop_default','active','id_category_default','id_tax_rules_group','id_manufacturer','id_supplier','is_virtual','product_type','cache_default_attribute','cache_is_pack','cache_has_attachments','indexed','date_add','date_upd','state','advanced_stock_management'),true)||isset($fields[$key]))throw new InvalidArgumentException('invalid_native_fields');
                            if(!empty($native[$key]['lang'])){
                                if(!is_array($value)||!count($value))throw new InvalidArgumentException('invalid_native_fields');
                                $old=is_array($o->$key)?$o->$key:array();foreach($value as $l=>$text){if(!isset($languages[(int)$l])||(string)(int)$l!==(string)$l||!is_string($text)||strlen($text)>400000)throw new InvalidArgumentException('invalid_native_fields');$old[(int)$l]=$text;$updateFields[$key][(int)$l]=true;}$o->$key=$old;
                            }else{
                                if(!is_scalar($value)&&$value!==null)throw new InvalidArgumentException('invalid_native_fields');
                                if($value===null&&empty($native[$key]['allow_null']))throw new InvalidArgumentException('invalid_native_fields');
                                if(is_string($value)&&strlen($value)>400000||is_float($value)&&!is_finite($value))throw new InvalidArgumentException('invalid_native_fields');
                                $o->$key=$value;$updateFields[$key]=true;
                            }
                        }
                        continue;
                    }
                    if(in_array($field,array('id_manufacturer','id_supplier'),true)){
                        if(!is_int($translations)||$translations<0||$translations>2147483647)throw new InvalidArgumentException('invalid_fields');
                        if($translations){$class=$field==='id_manufacturer'?'Manufacturer':'Supplier';$related=new $class($translations,null,$this->shop);if(!Validate::isLoadedObject($related)||!$related->isAssociatedToShop($this->shop))throw new InvalidArgumentException('record_not_in_shop');}
                        $o->$field=$translations;$updateFields[$field]=true;continue;
                    }
                    if($field==='id_tax_rules_group'){
                        if(!is_int($translations)||$translations<0||$translations>2147483647)throw new InvalidArgumentException('invalid_tax_group');
                        if($translations){$tax=new TaxRulesGroup($translations);if(!Validate::isLoadedObject($tax)||!$tax->active||!empty($tax->deleted))throw new InvalidArgumentException('invalid_tax_group');}
                        $o->id_tax_rules_group=$translations;$updateFields[$field]=true;continue;
                    }
                    if($field==='id_category_default'||$field==='id_parent'){
                        if($field==='id_parent'&&$op==='update'){
                            if($translations===(int)$o->id||!empty($o->is_root_category)||(int)$o->id===(int)Configuration::get('PS_ROOT_CATEGORY',null,null,$this->shop)||(int)$o->id===(int)Configuration::get('PS_HOME_CATEGORY',null,null,$this->shop))throw new InvalidArgumentException('protected_category');
                            foreach($o->getAllChildren() as $child)if((int)$child->id===$translations)throw new InvalidArgumentException('category_cycle');
                        }
                        $parent=$this->category($translations);
                        if($field==='id_parent'&&$op==='create'){$extra['groups']=$parent->getGroups();$o->groupBox=$extra['groups'];if(!is_array($extra['groups'])||!count($extra['groups']))throw new InvalidArgumentException('invalid_parent_groups');}
                        $o->$field=$translations;$updateFields[$field]=true;if($field==='id_category_default')$extra['check_default_category']=true;continue;
                    }
                    if(($entity==='products'&&in_array($field,array('price','weight','reference','active'),true))||($entity==='categories'&&$field==='active')){
                        if($field==='active') { if(!is_bool($translations)||($entity==='products'&&$op==='create'&&$translations))throw new InvalidArgumentException('invalid_fields'); }
                        elseif($field==='reference'){if(!is_string($translations)||strlen($translations)>64)throw new InvalidArgumentException('invalid_fields');}
                        elseif(!is_string($translations)||preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,6})?$/D',$translations)!==1)throw new InvalidArgumentException('invalid_fields');
                        $o->$field=$field==='active'?(int)$translations:$translations;$updateFields[$field]=true;continue;
                    }
                    if($entity==='products'&&in_array($field,array('width','height','depth','wholesale_price','ecotax','unit_price','additional_shipping_cost','on_sale','online_only','available_for_order','show_price','show_condition','low_stock_alert','minimal_quantity','low_stock_threshold','additional_delivery_times','ean13','isbn','upc','mpn','supplier_reference','location','unity','available_date','condition','visibility'),true)){
                        if(in_array($field,array('width','height','depth','wholesale_price','ecotax','unit_price','additional_shipping_cost'),true)){
                            if(!is_string($translations)||preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,6})?$/D',$translations)!==1)throw new InvalidArgumentException('invalid_fields');
                        }elseif(in_array($field,array('on_sale','online_only','available_for_order','show_price','show_condition','low_stock_alert'),true)){
                            if(!is_bool($translations))throw new InvalidArgumentException('invalid_fields');
                            $translations=(int)$translations;
                        }elseif(in_array($field,array('minimal_quantity','low_stock_threshold','additional_delivery_times'),true)){
                            if(!is_int($translations)||$translations<($field==='minimal_quantity'?1:0)||$translations>2147483647)throw new InvalidArgumentException('invalid_fields');
                        }else{
                            if(!is_string($translations)||strlen($translations)>255)throw new InvalidArgumentException('invalid_fields');
                            if($field==='condition'&&!in_array($translations,array('new','used','refurbished'),true))throw new InvalidArgumentException('invalid_fields');
                            if($field==='visibility'&&!in_array($translations,array('both','catalog','search','none'),true))throw new InvalidArgumentException('invalid_fields');
                        }
                        $o->$field=$translations;$updateFields[$field]=true;continue;
                    }
                    if($entity==='feature_values'&&$field==='custom'){if($op!=='create'||!is_bool($translations))throw new InvalidArgumentException('invalid_fields');$o->custom=(int)$translations;continue;}
                    if($field==='id_feature') {
                        if($op!=='create'||!is_int($translations)||$translations<1||!Validate::isLoadedObject(new Feature($translations)))throw new InvalidArgumentException('invalid_feature');
                        $parent=new Feature($translations,null,$this->shop);if(!$parent->isAssociatedToShop($this->shop))throw new InvalidArgumentException('feature_not_in_shop');
                        $o->id_feature=$translations;continue;
                    }
                    if(!is_array($translations)||!count($translations))throw new InvalidArgumentException('invalid_translations');
                    $values=is_array($o->$field)?$o->$field:array();
                    foreach($translations as $lang=>$text) {
                        if(!isset($languages[(int)$lang])||(string)(int)$lang!==(string)$lang||!is_string($text)||strlen($text)>400000)throw new InvalidArgumentException('invalid_translation');
                        $values[(int)$lang]=$text;
                        $updateFields[$field][(int)$lang]=true;
                    }
                    $o->$field=$values;
                }
                if($op==='create'&&$entity==='feature_values'&&empty($o->id_feature))throw new InvalidArgumentException('feature_required');
                if($entity==='products'){$this->productExtras($o,$extra,$op);if(isset($extra['product_type']))foreach(array('product_type','is_virtual','cache_is_pack') as $key)$updateFields[$key]=true;}
                // Validate the entire batch before any mutation, including required default-language fields.
                if($o->validateFields(false,true)!==true||$o->validateFieldsLang(false,true)!==true)throw new InvalidArgumentException('native_validation_failed');
                if($op==='update')$o->setFieldsToUpdate($updateFields);
            }
            $objects[]=$o;$extras[]=$extra;$masks[]=$updateFields;
        }
        if($preview) {
            if($op!=='delete')throw new InvalidArgumentException('invalid_preview');
            $items=array();foreach($objects as $o){$label=$entity==='feature_values'?$o->value:$o->name;if(is_array($label))$label=reset($label);$items[]=array('id'=>(int)$o->id,'label'=>(string)$label);}
            return array('ok'=>true,'preview'=>true,'operation'=>'delete','entity'=>$entity,'items'=>$items,'count'=>count($items));
        }
        if($op==='delete'&&count($records)>30) {
            $expected=hash_hmac('sha256',json_encode(array($entity,array_keys($ids))),$token);
            if(!is_string($approval)||!hash_equals($expected,$approval))throw new RuntimeException('bulk_approval_required');
        }
        $results=array();
        foreach($objects as $i=>$o) {
            try {
                if($op==='delete'&&$entity==='categories')$this->emptyCategory($o);
                $ok=$op==='delete'?$o->delete():($op==='create'?$o->add():(!$masks[$i]||$o->update()));
                if(!$ok)throw new RuntimeException('native_operation_failed');
                if($op!=='delete')$this->applyExtras($entity,$o,$extras[$i]);
                $results[]=array('id'=>(int)$o->id,'ok'=>true);
            } catch(Throwable $e) {
                $results[]=array('id'=>(int)$o->id,'ok'=>false,'error'=>'native_operation_failed');
                return array('ok'=>false,'error'=>'mutation_partial_failure','operation'=>$op,'entity'=>$entity,'results'=>$results,'remaining_count'=>count($objects)-$i-1);
            }
        }
        return array('ok'=>true,'operation'=>$op,'entity'=>$entity,'results'=>$results,'remaining_count'=>0);
    }
}
