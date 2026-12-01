<?php
if (!defined('_PS_VERSION_')) { exit; }
/** Shop-local application ceiling. Hub resource grants still identify the authorized caller. */
class EcconnectPermissions
{
    const KEY = 'EC_CONNECT_PERMISSIONS_V1';
    public static function areas() { return array('products','categories','features','feature_values','catalog','sales','orders','documents','customers'); }
    public static function defaults() {
        $out=array(); foreach(self::areas() as $area) $out[$area]=array('read'=>true,'write'=>false,'delete'=>false);
        return $out;
    }
    public static function get($shopId) {
        $raw=Configuration::get(self::KEY,null,null,(int)$shopId);
        if ($raw===false || $raw===null || $raw==='') return self::defaults();
        $value=json_decode($raw,true);$out=self::defaults();
        foreach($out as $area=>$_) foreach(array('read','write','delete') as $operation)
            $out[$area][$operation]=is_array($value)&&isset($value[$area][$operation])&&$value[$area][$operation]===true;
        // Categories were previously included in catalogue reads. Preserve read only.
        if(is_array($value)&&!array_key_exists('categories',$value))$out['categories']['read']=isset($value['catalog']['read'])&&$value['catalog']['read']===true;
        return $out;
    }
    public static function allows($shopId,$area,$operation) {
        if(version_compare(_PS_VERSION_,'9.0.0','<')||version_compare(_PS_VERSION_,'10.0.0','>='))return false;
        if(!in_array($area,self::areas(),true)||!in_array($operation,array('read','write','delete'),true))return false;
        if($operation!=='read'&&(!in_array($area,array('products','categories','features','feature_values','catalog','orders'),true)))return false;
        if($area==='orders'&&$operation==='delete')return false;
        $p=self::get($shopId);return $p[$area][$operation];
    }
    public static function save($shopId,$values) {
        if(version_compare(_PS_VERSION_,'9.0.0','<')||version_compare(_PS_VERSION_,'10.0.0','>='))return false;
        if(!is_array($values))return false;
        $out=self::defaults();
        foreach($values as $key=>$value) {
            $parts=explode(':',$key);
            if($key==='orders:delete')return false;
            if(count($parts)===2&&$parts[1]!=='read'&&(!in_array($parts[0],array('products','categories','features','feature_values','catalog','orders'),true)))return false;
            if(count($parts)!==2||!isset($out[$parts[0]])||!in_array($parts[1],array('read','write','delete'),true)||$value!=='1')return false;
        }
        foreach($out as $area=>$_) foreach(array('read','write','delete') as $operation)
            $out[$area][$operation]=isset($values[$area.':'.$operation]);
        return Configuration::updateValue(self::KEY,json_encode($out),false,null,(int)$shopId);
    }
}
