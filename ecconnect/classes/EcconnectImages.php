<?php
if (!defined('_PS_VERSION_')) { exit; }
/** Fixed native image operations: no URL, filename, path or SQL inputs. */
class EcconnectImages {
 private $shop;
 public function __construct($shop){$this->shop=(int)$shop;}
 private function id($id){if(!is_int($id)||$id<1||$id>2147483647)throw new InvalidArgumentException('invalid_image_request');return $id;}
 private function product($id){$o=new Product($this->id($id),false,null,$this->shop);if(!Validate::isLoadedObject($o)||!$o->isAssociatedToShop($this->shop))throw new InvalidArgumentException('invalid_image_product');return $o;}
 private function image($id,$pid){$o=new Image($this->id($id),null,$this->shop);if(!Validate::isLoadedObject($o)||(int)$o->id_product!==$pid||!$o->isAssociatedToShop($this->shop))throw new InvalidArgumentException('invalid_image');return $o;}
 private function legend($o,$values){
  if(!is_array($values)||!count($values))throw new InvalidArgumentException('invalid_legend');
  $langs=array();foreach(Language::getLanguages(false) as $l)$langs[(int)$l['id_lang']]=true;
  $all=is_array($o->legend)?$o->legend:array();$mask=array();
  foreach($values as $l=>$text){if(!isset($langs[(int)$l])||(string)(int)$l!==(string)$l||!is_string($text)||strlen($text)>400000)throw new InvalidArgumentException('invalid_legend');$all[(int)$l]=$text;$mask[(int)$l]=true;}
  $o->legend=$all;return $mask;
 }
 private function decoded($value){
  if(!is_string($value)||strlen($value)>6990508)throw new InvalidArgumentException('invalid_image_data');
  $raw=base64_decode($value,true);
  if($raw===false||!strlen($raw)||strlen($raw)>5242880||base64_encode($raw)!==$value)throw new InvalidArgumentException('invalid_image_data');
  $size=@getimagesizefromstring($raw);
  if(!$size||!in_array($size[2],array(IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP),true)||$size[0]<1||$size[1]<1||$size[0]*$size[1]>4000000)throw new InvalidArgumentException('invalid_image_format_or_dimensions');
  // 0.10.7: header alone is not enough; a damaged body (e.g. mistyped base64) must fail before any record is created.
  $probe=@imagecreatefromstring($raw);if($probe===false)throw new InvalidArgumentException('image_data_corrupted');unset($probe);
  return $raw;
 }
 public function run($request,$approval,$token,$preview=false){
  $op=$request['operation'];$records=$request['records'];
  if(!in_array($op,array('create','update','delete'),true)||!is_array($records)||!count($records)||count($records)>($op==='create'?1:($op==='delete'?500:100)))throw new InvalidArgumentException('invalid_image_request');
  if((version_compare(_PS_VERSION_,'9.0.0','<')||version_compare(_PS_VERSION_,'10.0.0','>=')))throw new RuntimeException('prestashop_9_required');
  if(Shop::isFeatureActive())throw new RuntimeException('multistore_mutation_not_supported');
  if(!EcconnectPermissions::allows($this->shop,'products',$op==='delete'?'delete':'write')||($preview&&!EcconnectPermissions::allows($this->shop,'products','read')))throw new RuntimeException('permission_denied');
  if($preview&&$op!=='delete')throw new InvalidArgumentException('invalid_preview');
  $prepared=array();$seen=array();
  foreach($records as $r){
   if(!is_array($r)||count($r)!==($op==='create'?1:2)||array_diff(array_keys($r),$op==='create'?array('fields'):($op==='delete'?array('id','product_id'):array('id','fields'))))throw new InvalidArgumentException('invalid_image_record');
   $f=$op==='delete'?array('product_id'=>$r['product_id']??null):($r['fields']??null);
   if(!is_array($f)||array_diff(array_keys($f),$op==='create'?array('product_id','image_base64','cover','legend','combination_ids'):array('product_id','cover','legend','position')))throw new InvalidArgumentException('invalid_image_fields');
   $product=$this->product($f['product_id']??null);$pid=(int)$product->id;
   if($op==='create'){
    $o=new Image();$o->id_product=$pid;$o->position=(int)Image::getHighestPosition($pid)+1;$o->cover=false;
    $raw=$this->decoded($f['image_base64']??null);$variants=array();if(!array_key_exists('cover',$f))$f['cover']=$o->position===1;
    if(isset($f['combination_ids'])){
     if(!is_array($f['combination_ids'])||!count($f['combination_ids'])||count($f['combination_ids'])>100||count(array_unique($f['combination_ids'],SORT_REGULAR))!==count($f['combination_ids']))throw new InvalidArgumentException('invalid_combination');
     foreach($f['combination_ids'] as $id){$c=new Combination($this->id($id),null,$this->shop);if(!Validate::isLoadedObject($c)||(int)$c->id_product!==$pid||!$c->isAssociatedToShop($this->shop))throw new InvalidArgumentException('invalid_combination');$variants[]=$c;}
    }
    $types=ImageType::getImagesTypes('products');
    if(!is_array($types)||count($types)>50)throw new InvalidArgumentException('invalid_image_types');
    foreach($types as $t)if(!isset($t['name'],$t['width'],$t['height'])||!is_string($t['name'])||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$t['name'])||(int)$t['width']<1||(int)$t['height']<1||(int)$t['width']*(int)$t['height']>4000000)throw new InvalidArgumentException('invalid_image_types');
   }else{
    $id=$this->id($r['id']??null);if(isset($seen[$id]))throw new InvalidArgumentException('duplicate_image');$seen[$id]=true;
    $o=$this->image($id,$pid);if($op==='update'&&count($f)<2)throw new InvalidArgumentException('invalid_image_fields');
   }
   $mask=array();if(isset($f['legend']))$mask['legend']=$this->legend($o,$f['legend']);
   if(isset($f['cover'])&&(!is_bool($f['cover'])||($op==='update'&&$f['cover']!==true)))throw new InvalidArgumentException('invalid_cover');
   if(isset($f['position'])&&(!is_int($f['position'])||$f['position']<1||$f['position']>(int)Image::getHighestPosition($pid)||$f['position']>500))throw new InvalidArgumentException('invalid_position');
   if($op!=='delete'&&($o->validateFields(false,true)!==true||$o->validateFieldsLang(false,true)!==true))throw new InvalidArgumentException('invalid_image_fields');
   $prepared[]=array('o'=>$o,'f'=>$f,'mask'=>$mask,'raw'=>$op==='create'?$raw:null,'types'=>$op==='create'?$types:array(),'variants'=>$op==='create'?$variants:array());
  }
  if($preview){$items=array();foreach($prepared as $p)$items[]=array('id'=>(int)$p['o']->id,'label'=>'Obrázek produktu '.(int)$p['o']->id_product);return array('ok'=>true,'preview'=>true,'operation'=>'delete','entity'=>'product_images','count'=>count($items),'items'=>$items);}
  if($op==='delete'&&count($records)>30){$mac=hash_hmac('sha256',json_encode(array('product_images',array_keys($seen))),$token);if(!is_string($approval)||!hash_equals($mac,$approval))throw new RuntimeException('bulk_approval_required');}
  $results=array();
  foreach($prepared as $i=>$p){$o=$p['o'];$f=$p['f'];$tmp=null;
   try{
    if($op==='delete'){if(!$o->delete())throw new RuntimeException(Validate::isLoadedObject(new Image((int)$o->id))?'image_delete_failed':'image_delete_files_failed');}
    else{
     if($op==='create'){
      $tmp=tempnam(_PS_TMP_IMG_DIR_,'ecc');
      if($tmp===false||file_put_contents($tmp,$p['raw'])!==strlen($p['raw'])||!ImageManager::checkImageMemoryLimit($tmp))throw new RuntimeException('image_decode_failed');
      if(!$o->add())throw new RuntimeException('image_create_failed');
      $path=$o->getPathForCreation();
      if(!$path||!ImageManager::resize($tmp,$path.'.jpg',null,null,'jpg',true))throw new RuntimeException('image_conversion_failed');
      foreach($p['types'] as $t)if(!ImageManager::resize($tmp,$path.'-'.$t['name'].'.jpg',(int)$t['width'],(int)$t['height'],'jpg',true))throw new RuntimeException('thumbnail_failed');
      Hook::exec('actionWatermark',array('id_image'=>(int)$o->id,'id_product'=>(int)$o->id_product));
      foreach($p['variants'] as $c){
       $existing=$c->getWsImages();if(!is_array($existing))throw new RuntimeException('variant_image_failed');
       $ids=array();foreach($existing as $row)$ids[]=(int)$row['id'];$ids[]=(int)$o->id;
       if(!$c->setImages(array_values(array_unique($ids))))throw new RuntimeException('variant_image_failed');
      }
     }elseif($p['mask']){$o->setFieldsToUpdate($p['mask']);if(!$o->update())throw new RuntimeException('image_update_failed');}
     if(isset($f['position'])){$fresh=$this->image((int)$o->id,(int)$o->id_product);if(!$fresh->updatePosition($f['position']>(int)$fresh->position,$f['position']))throw new RuntimeException('image_position_failed');}
     if(!empty($f['cover'])){if(!Image::deleteCover((int)$o->id_product))throw new RuntimeException('image_cover_failed');$o->cover=true;$o->setFieldsToUpdate(array('cover'=>true));if(!$o->update())throw new RuntimeException('image_cover_failed');}
    }
    $results[]=array('id'=>(int)$o->id,'ok'=>true);
   }catch(Throwable $e){
    // 0.10.5: safe reason code (own codes only, never a raw message) and no half-created image left behind.
    $msg=$e->getMessage();$reason=is_string($msg)&&preg_match('/^image_[a-z_]{3,40}$|^thumbnail_failed$|^variant_image_failed$/D',$msg)?$msg:'image_native_exception';
    // 0.10.6: full native cause only in the shop's own log (Advanced Parameters > Logs), never in the API response.
    try{PrestaShopLogger::addLog(substr(preg_replace('/[<>{}\r\n]/',' ','MCP Hub Connect obrazek '.$op.': '.get_class($e).': '.$msg.' @ '.basename((string)$e->getFile()).':'.(int)$e->getLine()),0,500),3,null,'Image',(int)$o->id,true);}catch(Throwable $ignored){}
    if($op==='create'&&(int)$o->id>0){try{$o->delete();}catch(Throwable $ignored){}$reason.=Validate::isLoadedObject(new Image((int)$o->id))?'_left':'_removed';}
    $results[]=array('id'=>(int)$o->id,'ok'=>false,'error'=>'native_operation_failed');return array('ok'=>false,'operation'=>$op,'entity'=>'product_images','error'=>'mutation_partial_failure','reason'=>substr($reason,0,48),'results'=>$results,'remaining_count'=>count($prepared)-$i-1);}
   finally{if(is_string($tmp)&&is_file($tmp))@unlink($tmp);}
  }
  return array('ok'=>true,'operation'=>$op,'entity'=>'product_images','results'=>$results,'remaining_count'=>0);
 }
}
