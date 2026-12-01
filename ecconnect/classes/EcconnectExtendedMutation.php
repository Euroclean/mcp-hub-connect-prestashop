<?php
require_once __DIR__.'/EcconnectFileStorage.php';
/** Native ObjectModel operations for the closed product catalogue. No caller-selected classes or SQL. */
class EcconnectExtendedMutation
{
    private $shop;
    private $contract;
    private $combinations=array();
    public function __construct($shop) {$this->shop=(int)$shop;$this->contract=require __DIR__.'/EcconnectExtendedContract.php';}
    public static function entities(){return array('manufacturers','suppliers','attribute_groups','attributes','combinations','specific_prices','product_suppliers','tags','customization_fields','attachments','product_downloads','stock_availables');}
    private function id($v,$zero=false){return is_int($v)&&$v>=($zero?0:1)&&$v<=2147483647;}
    private function loaded($class,$id,$associated=true){
        $o=new $class($id,null,$this->shop);
        if(!Validate::isLoadedObject($o)||($associated&&!$o->isAssociatedToShop($this->shop)))throw new InvalidArgumentException('record_not_in_shop');
        return $o;
    }
    private function value($type,$v){
        if($type==='languages'){
            if(!is_array($v)||!count($v))return false;
            $languages=array();foreach(Language::getLanguages(false) as $l)$languages[(int)$l['id_lang']]=true;
            foreach($v as $lang=>$text)if(!isset($languages[(int)$lang])||(string)(int)$lang!==(string)$lang||!is_string($text)||strlen($text)>400000)return false;
            return true;
        }
        if($type==='stockpolicy')return $v===0||$v===1||$v===2;
        if($type==='binaryint')return $v===0||$v===1;
        if($type==='base64')return is_string($v)&&strlen($v)>=4&&strlen($v)<=6990508&&base64_decode($v,true)!==false&&base64_encode(base64_decode($v,true))===$v;
        if($type==='text')return is_string($v)&&mb_strlen($v,'UTF-8')<=255;
        if($type==='boolean'||$type==='true')return is_bool($v)&&($type!=='true'||$v===true);
        if(in_array($type,array('id','zero','integer','quantity'),true))return is_int($v)&&$v>=($type==='quantity'?-2147483647:($type==='id'?1:0))&&$v<=2147483647;
        if($type==='decimal'||$type==='signed')return is_string($v)&&preg_match($type==='signed'?'/^-?(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,6})?$/D':'/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,6})?$/D',$v)===1;
        if($type==='ids'||$type==='ids0'){
            if(!is_array($v)||count($v)<($type==='ids'?1:0)||count($v)>100||count(array_unique($v,SORT_REGULAR))!==count($v))return false;
            foreach($v as $id)if(!$this->id($id))return false;return true;
        }
        return is_string($v)&&in_array($v,explode(',',$type),true);
    }
    private function owned($entity,$o){
        if(in_array($entity,array('combinations','specific_prices','product_suppliers','customization_fields','product_downloads','stock_availables'),true))$this->loaded('Product',(int)$o->id_product);
        elseif($entity==='attributes')$this->loaded('AttributeGroup',(int)$o->id_attribute_group);
        else if(!in_array($entity,array('tags','attachments'),true)&&!$o->isAssociatedToShop($this->shop))throw new InvalidArgumentException('record_not_in_shop');
        if($entity==='stock_availables'&&(int)$o->id_shop!==$this->shop)throw new InvalidArgumentException('record_not_in_shop');
        if($entity==='customization_fields'&&(!empty($o->is_module)||!empty($o->is_deleted)))throw new InvalidArgumentException('protected_customization');
        if($entity==='product_suppliers')$this->loaded('Supplier',(int)$o->id_supplier);
        if($entity==='specific_prices'&&((int)$o->id_shop!==$this->shop||(int)$o->id_shop_group!==0||(int)$o->id_cart!==0||(int)$o->id_customer!==0||(int)$o->id_specific_price_rule!==0))throw new InvalidArgumentException('specific_price_scope_not_supported');
    }
    private function relations($entity,$o,$extra){
        if(in_array($entity,array('combinations','specific_prices','product_suppliers'),true)){
            $product=$this->loaded('Product',(int)$o->id_product);
            if($entity==='combinations'){
                if(Pack::isPack((int)$o->id_product)||!empty($product->is_virtual))throw new InvalidArgumentException('invalid_combination_product');
                if(isset($extra['attribute_ids'])){
                    $groups=array();foreach($extra['attribute_ids'] as $id){$a=$this->loaded('ProductAttribute',$id);$this->loaded('AttributeGroup',(int)$a->id_attribute_group);if(isset($groups[$a->id_attribute_group]))throw new InvalidArgumentException('duplicate_attribute_group');$groups[$a->id_attribute_group]=true;}
                    // Prevent duplicate native combinations, including inactive products.
                    $candidate=$extra['attribute_ids'];sort($candidate);
                    $pid=(int)$o->id_product;
                    if(!isset($this->combinations[$pid])){
                        $rows=Db::getInstance()->executeS('SELECT pa.id_product_attribute,pac.id_attribute FROM `'.bqSQL(_DB_PREFIX_.'product_attribute').'` pa INNER JOIN `'.bqSQL(_DB_PREFIX_.'product_attribute_shop').'` pas ON pas.id_product_attribute=pa.id_product_attribute AND pas.id_shop='.$this->shop.' LEFT JOIN `'.bqSQL(_DB_PREFIX_.'product_attribute_combination').'` pac ON pac.id_product_attribute=pa.id_product_attribute WHERE pa.id_product='.$pid.' ORDER BY pa.id_product_attribute,pac.id_attribute');
                        if(!is_array($rows))throw new RuntimeException('catalog_unavailable');
                        $sets=array();foreach($rows as $row){$cid=(int)$row['id_product_attribute'];if(!isset($sets[$cid]))$sets[$cid]=array();if($row['id_attribute']!==null)$sets[$cid][]=(int)$row['id_attribute'];}
                        foreach($sets as &$set)sort($set);unset($set);$this->combinations[$pid]=$sets;
                    }
                    foreach($this->combinations[$pid] as $cid=>$values)if($cid!==(int)$o->id&&$values===$candidate)throw new InvalidArgumentException('combination_already_exists');
                }
                if(isset($extra['image_ids']))foreach($extra['image_ids'] as $id){$image=$this->loaded('Image',$id);if((int)$image->id_product!==(int)$o->id_product)throw new InvalidArgumentException('image_not_in_product');}
                if(isset($extra['quantity'])){
                    $stockId=StockAvailable::getStockAvailableIdByProductId((int)$o->id_product,(int)$o->id,$this->shop);
                    if($stockId&&!empty((new StockAvailable($stockId))->depends_on_stock))throw new InvalidArgumentException('advanced_stock_not_supported');
                }
            }else{
                if((int)$o->id_product_attribute){$c=$this->loaded('Combination',(int)$o->id_product_attribute);if((int)$c->id_product!==(int)$o->id_product)throw new InvalidArgumentException('invalid_combination');}
                if($entity==='product_suppliers'){$this->loaded('Supplier',(int)$o->id_supplier);$this->loaded('Currency',(int)$o->id_currency,false);}
                if($entity==='specific_prices'){
                    foreach(array('id_currency'=>'Currency','id_country'=>'Country','id_group'=>'Group') as $k=>$class)if((int)$o->$k)$this->loaded($class,(int)$o->$k,false);
                    if((float)$o->price< -1||((float)$o->price<0&&abs((float)$o->price+1)>0.0000001)||($o->reduction_type==='percentage'&&(float)$o->reduction>1))throw new InvalidArgumentException('invalid_specific_price');
                    $start=(string)$o->from;$end=(string)$o->to;if($start!=='0000-00-00 00:00:00'&&$end!=='0000-00-00 00:00:00'&&strcmp($start,$end)>0)throw new InvalidArgumentException('invalid_price_dates');
                }
            }
        }
        if($entity==='stock_availables'){
            $product=$this->loaded('Product',(int)$o->id_product);$cid=(int)$o->id_product_attribute;if($cid){$c=$this->loaded('Combination',$cid);if((int)$c->id_product!==(int)$o->id_product)throw new InvalidArgumentException('invalid_combination');}elseif($product->hasAttributes()&&isset($extra['quantity']))throw new InvalidArgumentException('combination_required');
            if(!empty($o->depends_on_stock))throw new InvalidArgumentException('advanced_stock_not_supported');
        }
        if($entity==='tags'){$found=false;foreach(Language::getLanguages(false) as $l)if((int)$l['id_lang']===(int)$o->id_lang)$found=true;if(!$found)throw new InvalidArgumentException('invalid_language');}
        if(in_array($entity,array('customization_fields','product_downloads'),true)){$product=$this->loaded('Product',(int)$o->id_product);if($entity==='product_downloads'&&empty($product->is_virtual))throw new InvalidArgumentException('virtual_product_required');}
        if($entity==='attributes')$this->loaded('AttributeGroup',(int)$o->id_attribute_group);
    }
    public function run($request,$approval,$token,$preview=false){
        if((version_compare(_PS_VERSION_,'9.0.0','<')||version_compare(_PS_VERSION_,'10.0.0','>=')))throw new RuntimeException('prestashop_9_required');
        if(Shop::isFeatureActive())throw new RuntimeException('multistore_mutation_not_supported');
        $entity=$request['entity'];$op=$request['operation'];$records=$request['records'];$spec=$this->contract[$entity];
        if(!in_array($op,array('create','update','delete'),true)||!is_array($records)||!count($records)||count($records)>($op==='delete'?500:100))throw new InvalidArgumentException('invalid_mutation');
        if($entity==='stock_availables'&&$op!=='update')throw new InvalidArgumentException('invalid_mutation');
        if(!EcconnectPermissions::allows($this->shop,$spec['area'],$op==='delete'?'delete':'write')||($preview&&!EcconnectPermissions::allows($this->shop,$spec['area'],'read')))throw new RuntimeException('permission_denied');
        $objects=array();$extras=array();$masks=array();$ids=array();$batchCombinations=array();$naturalKeys=array();
        foreach($records as $r){
            if(!is_array($r)||count($r)!==($op==='update'?2:1)||array_diff(array_keys($r),$op==='create'?array('fields'):($op==='delete'?array('id'):array('id','fields'))))throw new InvalidArgumentException('invalid_record');
            $id=$op==='create'?0:($r['id']??null);if(($op!=='create'&&!$this->id($id))||isset($ids[$id]))throw new InvalidArgumentException('invalid_id');if($id)$ids[$id]=true;
            $class=$spec['class'];$o=new $class($id,null,$this->shop);$extra=array();$mask=array();
            if($id){if(!Validate::isLoadedObject($o))throw new InvalidArgumentException('record_not_found');$this->owned($entity,$o);}
            if($entity==='customization_fields'&&$op==='create'){$o->is_module=0;$o->is_deleted=0;}
            if($entity==='product_downloads'&&$op==='create'){$o->active=0;$o->is_shareable=0;$o->nb_days_accessible=0;$o->nb_downloadable=0;$o->date_expiration='0000-00-00 00:00:00';}
            if($entity==='specific_prices'&&$op==='create'){foreach(array('id_shop'=>$this->shop,'id_shop_group'=>0,'id_cart'=>0,'id_customer'=>0,'id_specific_price_rule'=>0,'id_product_attribute'=>0,'id_currency'=>0,'id_country'=>0,'id_group'=>0) as $k=>$v)$o->$k=$v;}
            if($entity==='product_suppliers'&&$op==='create')$o->id_product_attribute=0;
            if($entity==='combinations'&&$op==='create'){foreach(array('price'=>'0','weight'=>'0','wholesale_price'=>'0','ecotax'=>'0','unit_price_impact'=>'0','minimal_quantity'=>1,'default_on'=>null) as $k=>$v)$o->$k=$v;}
            if($op!=='delete'){
                $f=$r['fields']??null;if(!is_array($f)||!count($f)||array_diff(array_keys($f),array_keys($spec['fields'])))throw new InvalidArgumentException('invalid_fields');
                if($op==='create'&&array_diff($spec['required'],array_keys($f)))throw new InvalidArgumentException('invalid_fields');
                if($op==='update'&&!empty($spec['immutable'])&&array_intersect($spec['immutable'],array_keys($f)))throw new InvalidArgumentException('immutable_relation');
                foreach($f as $k=>$v){
                    $type=$spec['fields'][$k];if(!$this->value($type,$v))throw new InvalidArgumentException('invalid_fields');
                    if($k==='data_base64'){$extra[$k]=$v;continue;}
                    if(in_array($k,array('attribute_ids','image_ids','quantity','default_on'),true)){$extra[$k]=$v;continue;}
                    if($type==='languages'){$old=is_array($o->$k)?$o->$k:array();foreach($v as $l=>$text){$old[(int)$l]=$text;$mask[$k][(int)$l]=true;}$o->$k=$old;}
                    else{$o->$k=is_bool($v)?(int)$v:$v;$mask[$k]=true;}
                }
                if($entity==='attribute_groups'){$o->is_color_group=$o->group_type==='color';$mask['is_color_group']=true;}
                $this->relations($entity,$o,$extra);
                if($op==='create'&&$entity==='product_downloads'){
                    $key=$entity.':'.(int)$o->id_product.':'.(int)($o->id_product_attribute??0);if(isset($naturalKeys[$key]))throw new InvalidArgumentException('duplicate_record');$naturalKeys[$key]=true;
                    $existing=Db::getInstance()->getValue('SELECT id_product_download FROM `'.bqSQL(_DB_PREFIX_.'product_download').'` WHERE id_product='.(int)$o->id_product.' LIMIT 1');
                    if($existing)throw new InvalidArgumentException('record_exists_use_update');
                }
                if($entity==='combinations'&&isset($extra['attribute_ids'])){$attrs=$extra['attribute_ids'];sort($attrs);$fingerprint=$o->id_product.':'.implode(',',$attrs);if(isset($batchCombinations[$fingerprint]))throw new InvalidArgumentException('duplicate_combination');$batchCombinations[$fingerprint]=true;}
                if(in_array($entity,array('attachments','product_downloads'),true))EcconnectFileStorage::preflight($entity,$o,$extra,$mask,$op);
                if($o->validateFields(false,true)!==true||$o->validateFieldsLang(false,true)!==true)throw new InvalidArgumentException('native_validation_failed');
                if($op==='update')$o->setFieldsToUpdate($mask);
            }
            $objects[]=$o;$extras[]=$extra;$masks[]=$mask;
        }
        if($preview){if($op!=='delete')throw new InvalidArgumentException('invalid_preview');$items=array();foreach($objects as $o)$items[]=array('id'=>(int)$o->id,'label'=>$entity.' #'.$o->id);return array('ok'=>true,'preview'=>true,'operation'=>'delete','entity'=>$entity,'items'=>$items,'count'=>count($items));}
        if($op==='delete'&&count($records)>30){$expected=hash_hmac('sha256',json_encode(array($entity,array_keys($ids))),$token);if(!is_string($approval)||!hash_equals($expected,$approval))throw new RuntimeException('bulk_approval_required');}
        $results=array();foreach($objects as $i=>$o){$fileWritten=false;try{
            $extra=$extras[$i];
            if($entity==='combinations'&&$op==='create'&&!Configuration::get('PS_COMBINATION_FEATURE_ACTIVE'))Configuration::updateGlobalValue('PS_COMBINATION_FEATURE_ACTIVE','1');
            if(in_array($entity,array('attachments','product_downloads'),true)&&$op!=='delete')$fileWritten=EcconnectFileStorage::write($entity,$o,$extra);
            if($op==='delete'&&$entity==='customization_fields'){$o->is_deleted=1;$o->setFieldsToUpdate(array('is_deleted'=>true));$ok=$o->update();}
            elseif($op==='delete'&&$entity==='product_downloads'){$path=EcconnectFileStorage::path($o->filename);$ok=$o->delete();if($ok)EcconnectFileStorage::cleanup($o->filename);}
            elseif($op==='delete')$ok=$o->delete();elseif($op==='create')$ok=$o->add();else $ok=!$masks[$i]||$o->update();
            if(!$ok)throw new RuntimeException('native_operation_failed');
            if($entity==='stock_availables'&&$op!=='delete'&&isset($extra['quantity'])){StockAvailable::setQuantity((int)$o->id_product,(int)$o->id_product_attribute,$extra['quantity'],$this->shop);if((int)StockAvailable::getQuantityAvailableByProduct((int)$o->id_product,(int)$o->id_product_attribute,$this->shop)!==$extra['quantity'])throw new RuntimeException('native_operation_failed');}
            if($entity==='customization_fields'){$product=$this->loaded('Product',(int)$o->id_product);$product->text_fields=$product->countCustomizationFields(1);$product->uploadable_files=$product->countCustomizationFields(0);$product->customizable=($product->text_fields+$product->uploadable_files)>0?1:0;if($product->customizable)Configuration::updateGlobalValue('PS_CUSTOMIZATION_FEATURE_ACTIVE','1');$product->setFieldsToUpdate(array('text_fields'=>true,'uploadable_files'=>true,'customizable'=>true));if(!$product->update())throw new RuntimeException('native_operation_failed');}
            if($entity==='combinations'&&$op!=='delete'){
                if(isset($extra['attribute_ids'])&&!$o->setAttributes($extra['attribute_ids']))throw new RuntimeException('native_operation_failed');
                if(isset($extra['image_ids'])&&!$o->setImages($extra['image_ids']))throw new RuntimeException('native_operation_failed');
                if(!empty($extra['default_on'])){$product=$this->loaded('Product',(int)$o->id_product);if(!$product->deleteDefaultAttributes()||!$product->setDefaultAttribute((int)$o->id))throw new RuntimeException('native_operation_failed');}
                if(isset($extra['quantity'])){StockAvailable::setQuantity((int)$o->id_product,(int)$o->id,$extra['quantity'],$this->shop);if((int)StockAvailable::getQuantityAvailableByProduct((int)$o->id_product,(int)$o->id,$this->shop)!==$extra['quantity'])throw new RuntimeException('native_operation_failed');}
            }
            if(in_array($entity,array('attachments','product_downloads'),true)&&!empty($extra['old_file']))EcconnectFileStorage::cleanup($extra['old_file']);
            $results[]=array('id'=>(int)$o->id,'ok'=>true);
        }catch(Throwable $e){if($fileWritten&&!empty($extra['new_file'])){try{EcconnectFileStorage::cleanup($extra['new_file']);}catch(Throwable $ignored){/* Preserve potentially referenced files when storage state is unknown. */}}$results[]=array('id'=>(int)$o->id,'ok'=>false,'error'=>'native_operation_failed');return array('ok'=>false,'error'=>'mutation_partial_failure','operation'=>$op,'entity'=>$entity,'results'=>$results,'remaining_count'=>count($objects)-$i-1);}}
        return array('ok'=>true,'operation'=>$op,'entity'=>$entity,'results'=>$results,'remaining_count'=>0);
    }
}
