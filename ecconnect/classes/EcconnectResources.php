<?php
/** Closed, read-only MCP Hub Connect resource projections. Never a generic SQL endpoint. */
class EcconnectResources
{
    private $shop;
    private $lang;
    private $db;
    public function __construct($shop) {
        $this->shop=(int)$shop;
        $this->lang=(int)Configuration::get('PS_LANG_DEFAULT',null,null,$this->shop);
        if($this->shop<1||$this->lang<1)throw new RuntimeException('catalog_unavailable');
        $this->db=Db::getInstance(_PS_USE_SQL_SLAVE_);
    }
    public static function entities() { return array('products','categories','manufacturers','suppliers','features','feature_values','attribute_groups','attributes','combinations','specific_prices','product_suppliers','tags','attachments','product_downloads','customization_fields','carriers','stock_availables'); }
    private function t($name) { return '`'.bqSQL(_DB_PREFIX_.$name).'`'; }
    private function definition($entity) {
        $s=$this->shop;$l=$this->lang;
        switch($entity) {
        case 'categories':return array('fields'=>array('id'=>'integer','parent_id'=>'integer','active'=>'boolean','name'=>'string','description_html'=>'string','seo_title'=>'string','seo_description'=>'string','slug'=>'string'),
            'sql'=>'SELECT c.id_category AS id,c.id_parent AS parent_id,c.active,cl.name,cl.description AS description_html,cl.meta_title AS seo_title,cl.meta_description AS seo_description,cl.link_rewrite AS slug FROM '.$this->t('category').' c INNER JOIN '.$this->t('category_shop').' cs ON cs.id_category=c.id_category AND cs.id_shop='.$s.' LEFT JOIN '.$this->t('category_lang').' cl ON cl.id_category=c.id_category AND cl.id_shop='.$s.' AND cl.id_lang='.$l);
        case 'manufacturers':case 'suppliers':
            $table=$entity==='manufacturers'?'manufacturer':'supplier';$key='id_'.$table;
            return array('fields'=>array('id'=>'integer','name'=>'string','active'=>'boolean'), 'sql'=>'SELECT a.'.$key.' AS id,a.name,a.active FROM '.$this->t($table).' a INNER JOIN '.$this->t($table.'_shop').' sh ON sh.'.$key.'=a.'.$key.' AND sh.id_shop='.$s);
        case 'features':return array('fields'=>array('id'=>'integer','name'=>'string','position'=>'integer'),'sql'=>'SELECT f.id_feature AS id,fl.name,f.position FROM '.$this->t('feature').' f INNER JOIN '.$this->t('feature_shop').' fs ON fs.id_feature=f.id_feature AND fs.id_shop='.$s.' LEFT JOIN '.$this->t('feature_lang').' fl ON fl.id_feature=f.id_feature AND fl.id_lang='.$l);
        case 'feature_values':return array('fields'=>array('id'=>'integer','feature_id'=>'integer','value'=>'string','custom'=>'boolean'),'sql'=>'SELECT fv.id_feature_value AS id,fv.id_feature AS feature_id,fvl.value,fv.custom FROM '.$this->t('feature_value').' fv INNER JOIN '.$this->t('feature_shop').' fs ON fs.id_feature=fv.id_feature AND fs.id_shop='.$s.' LEFT JOIN '.$this->t('feature_value_lang').' fvl ON fvl.id_feature_value=fv.id_feature_value AND fvl.id_lang='.$l);
        case 'attribute_groups':return array('fields'=>array('id'=>'integer','name'=>'string','public_name'=>'string','group_type'=>'string','position'=>'integer'),'sql'=>'SELECT a.id_attribute_group AS id,al.name,al.public_name,a.group_type,a.position FROM '.$this->t('attribute_group').' a INNER JOIN '.$this->t('attribute_group_shop').' sh ON sh.id_attribute_group=a.id_attribute_group AND sh.id_shop='.$s.' LEFT JOIN '.$this->t('attribute_group_lang').' al ON al.id_attribute_group=a.id_attribute_group AND al.id_lang='.$l);
        case 'attributes':return array('fields'=>array('id'=>'integer','group_id'=>'integer','name'=>'string','color'=>'string','position'=>'integer'),'sql'=>'SELECT a.id_attribute AS id,a.id_attribute_group AS group_id,al.name,a.color,a.position FROM '.$this->t('attribute').' a INNER JOIN '.$this->t('attribute_shop').' sh ON sh.id_attribute=a.id_attribute AND sh.id_shop='.$s.' LEFT JOIN '.$this->t('attribute_lang').' al ON al.id_attribute=a.id_attribute AND al.id_lang='.$l);
        case 'combinations':return array('fields'=>array('id'=>'integer','product_id'=>'integer','reference'=>'string','ean13'=>'string','price_impact_tax_excl'=>'decimal','weight_impact'=>'decimal','default'=>'boolean','minimal_quantity'=>'integer'),
            'sql'=>'SELECT pa.id_product_attribute AS id,pa.id_product AS product_id,pa.reference,pa.ean13,pas.price AS price_impact_tax_excl,pas.weight AS weight_impact,pas.default_on AS `default`,pas.minimal_quantity FROM '.$this->t('product_attribute').' pa INNER JOIN '.$this->t('product_attribute_shop').' pas ON pas.id_product_attribute=pa.id_product_attribute AND pas.id_shop='.$s.' INNER JOIN '.$this->t('product_shop').' ps ON ps.id_product=pa.id_product AND ps.id_shop='.$s);
        case 'specific_prices':return array('fields'=>array('id'=>'integer','product_id'=>'integer','combination_id'=>'integer','currency_id'=>'integer','country_id'=>'integer','group_id'=>'integer','price_tax_excl'=>'decimal','from_quantity'=>'integer','reduction'=>'decimal','reduction_tax'=>'boolean','reduction_type'=>'string','from'=>'string','to'=>'string'),
            'sql'=>'SELECT sp.id_specific_price AS id,sp.id_product AS product_id,sp.id_product_attribute AS combination_id,sp.id_currency AS currency_id,sp.id_country AS country_id,sp.id_group AS group_id,sp.price AS price_tax_excl,sp.from_quantity,sp.reduction,sp.reduction_tax,sp.reduction_type,sp.`from`,sp.`to` FROM '.$this->t('specific_price').' sp INNER JOIN '.$this->t('product_shop').' ps ON ps.id_product=sp.id_product AND ps.id_shop='.$s.' WHERE sp.id_shop='.$s.' AND sp.id_shop_group=0 AND sp.id_customer=0 AND sp.id_cart=0 AND sp.id_specific_price_rule=0 AND (sp.id_product_attribute=0 OR EXISTS(SELECT 1 FROM '.$this->t('product_attribute').' pa INNER JOIN '.$this->t('product_attribute_shop').' pas ON pas.id_product_attribute=pa.id_product_attribute AND pas.id_shop='.$s.' WHERE pa.id_product_attribute=sp.id_product_attribute AND pa.id_product=sp.id_product))');
        case 'product_suppliers':return array('fields'=>array('id'=>'integer','product_id'=>'integer','combination_id'=>'integer','supplier_id'=>'integer','currency_id'=>'integer','reference'=>'string','price_tax_excl'=>'decimal'),
            'sql'=>'SELECT a.id_product_supplier AS id,a.id_product AS product_id,a.id_product_attribute AS combination_id,a.id_supplier AS supplier_id,a.id_currency AS currency_id,a.product_supplier_reference AS reference,a.product_supplier_price_te AS price_tax_excl FROM '.$this->t('product_supplier').' a INNER JOIN '.$this->t('product_shop').' ps ON ps.id_product=a.id_product AND ps.id_shop='.$s.' INNER JOIN '.$this->t('supplier_shop').' ss ON ss.id_supplier=a.id_supplier AND ss.id_shop='.$s.' WHERE (a.id_product_attribute=0 OR EXISTS(SELECT 1 FROM '.$this->t('product_attribute').' pa INNER JOIN '.$this->t('product_attribute_shop').' pas ON pas.id_product_attribute=pa.id_product_attribute AND pas.id_shop='.$s.' WHERE pa.id_product_attribute=a.id_product_attribute AND pa.id_product=a.id_product))');
        case 'carriers':return array('fields'=>array('id'=>'integer','reference_id'=>'integer','name'=>'string','active'=>'boolean'),'sql'=>'SELECT c.id_carrier AS id,c.id_reference AS reference_id,c.name,c.active FROM '.$this->t('carrier').' c INNER JOIN '.$this->t('carrier_shop').' cs ON cs.id_carrier=c.id_carrier AND cs.id_shop='.$s.' WHERE c.deleted=0');
        case 'stock_availables':return array('fields'=>array('id'=>'integer','product_id'=>'integer','combination_id'=>'integer','quantity'=>'integer','out_of_stock'=>'integer','location'=>'string'),'sql'=>'SELECT a.id_stock_available AS id,a.id_product AS product_id,a.id_product_attribute AS combination_id,a.quantity,a.out_of_stock,a.location FROM '.$this->t('stock_available').' a INNER JOIN '.$this->t('product_shop').' ps ON ps.id_product=a.id_product AND ps.id_shop='.$s.' WHERE a.id_shop='.$s);
        case 'tags':return array('fields'=>array('id'=>'integer','language_id'=>'integer','name'=>'string'),'sql'=>'SELECT id_tag AS id,id_lang AS language_id,name FROM '.$this->t('tag'));
        case 'customization_fields':return array('fields'=>array('id'=>'integer','product_id'=>'integer','type'=>'integer','required'=>'boolean','name'=>'string'),'sql'=>'SELECT a.id_customization_field AS id,a.id_product AS product_id,a.type,a.required,al.name FROM '.$this->t('customization_field').' a INNER JOIN '.$this->t('product_shop').' ps ON ps.id_product=a.id_product AND ps.id_shop='.$s.' LEFT JOIN '.$this->t('customization_field_lang').' al ON al.id_customization_field=a.id_customization_field AND al.id_shop='.$s.' AND al.id_lang='.$l.' WHERE a.is_deleted=0');
        case 'product_downloads':return array('fields'=>array('id'=>'integer','product_id'=>'integer','display_filename'=>'string','active'=>'boolean','is_shareable'=>'boolean','date_expiration'=>'string','nb_days_accessible'=>'integer','nb_downloadable'=>'integer'),'sql'=>'SELECT d.id_product_download AS id,d.id_product AS product_id,d.display_filename,d.active,d.is_shareable,d.date_expiration,d.nb_days_accessible,d.nb_downloadable FROM '.$this->t('product_download').' d INNER JOIN '.$this->t('product_shop').' ps ON ps.id_product=d.id_product AND ps.id_shop='.$s);
        case 'attachments':return array('fields'=>array('id'=>'integer','file_name'=>'string','file_size'=>'integer','mime'=>'string','name'=>'string','description'=>'string'),'sql'=>'SELECT a.id_attachment AS id,a.file_name,a.file_size,a.mime,al.name,al.description FROM '.$this->t('attachment').' a LEFT JOIN '.$this->t('attachment_lang').' al ON al.id_attachment=a.id_attachment AND al.id_lang='.$l.' WHERE NOT EXISTS(SELECT 1 FROM '.$this->t('product_attachment').' pa WHERE pa.id_attachment=a.id_attachment) OR EXISTS(SELECT 1 FROM '.$this->t('product_attachment').' pa INNER JOIN '.$this->t('product_shop').' ps ON ps.id_product=pa.id_product AND ps.id_shop='.$s.' WHERE pa.id_attachment=a.id_attachment)');
        default:throw new InvalidArgumentException('unsupported_catalog_entity');
        }
    }
    private function result($entity) { $meta=array();if($entity==='combinations'){$currencyId=(int)Configuration::get('PS_CURRENCY_DEFAULT',null,null,$this->shop);$iso=$this->db->getValue('SELECT iso_code FROM '.$this->t('currency').' WHERE id_currency='.$currencyId);if(!is_string($iso)||preg_match('/^[A-Z]{3}$/D',$iso)!==1)throw new RuntimeException('catalog_unavailable');$meta=array('currency_iso'=>$iso,'price_basis'=>'base_tax_excl_without_discounts');}return array_merge($meta,array('ok'=>true,'bridge'=>'ecconnect','read_only'=>true,'entity'=>$entity,'language_id'=>$this->lang,'contract'=>'ecconnect_catalog_v1')); }
    private function rows($sql) { $r=$this->db->executeS($sql);if(!is_array($r))throw new RuntimeException('catalog_unavailable');return $r; }
    private function project($row,$fields) { $out=array();foreach($fields as $key=>$type){$v=isset($row[$key])?$row[$key]:null;$out[$key]=$type==='integer'?(int)$v:($type==='boolean'?(bool)(int)$v:(string)$v);}return $out; }
    public function read($entity,$kind,$offset=0,$limit=10,$id=null) {
        if(!in_array($entity,self::entities(),true)||!in_array($kind,array('list','get','schema'),true))throw new InvalidArgumentException('invalid_catalog_request');
        if($kind==='schema')return $this->schema($entity);
        if($kind==='get'&&(!is_int($id)||$id<1||$id>2147483647))throw new InvalidArgumentException('invalid_catalog_id');
        if($offset<0||$offset>10000||$limit<1||$limit>25)throw new InvalidArgumentException('invalid_pagination');
        if($entity==='products'){
            $c=new EcconnectCatalog($this->shop);
            if($kind==='list'){$r=$c->productList($offset,$limit);return array_merge($r,$this->result($entity));}
            $r=$c->product($id);return $r===null?null:array_merge($this->result($entity),array('item'=>$r['product'],'currency_iso'=>$r['currency_iso'],'price_basis'=>$r['price_basis']));
        }
        $d=$this->definition($entity);$query='SELECT * FROM ('.$d['sql'].') ec';
        if($kind==='get'){$rows=$this->rows($query.' WHERE ec.id='.$id.' LIMIT 1');return $rows?array_merge($this->result($entity),array('item'=>$this->project($rows[0],$d['fields']))):null;}
        $total=$this->db->getValue('SELECT COUNT(*) FROM ('.$d['sql'].') ec');if($total===false)throw new RuntimeException('catalog_unavailable');
        $rows=$this->rows($query.' ORDER BY ec.id ASC LIMIT '.(int)$offset.','.(int)$limit);$items=array();foreach($rows as $row)$items[]=$this->project($row,$d['fields']);
        return array_merge($this->result($entity),array('offset'=>(int)$offset,'limit'=>(int)$limit,'total'=>(int)$total,'has_more'=>$offset+count($items)<$total,'items'=>$items));
    }
    private function schema($entity) {
        if($entity==='products')$fields=array('id'=>'integer','reference'=>'string','base_price_tax_excl'=>'decimal','active'=>'boolean','name'=>'string','quantity'=>'integer','default_category'=>'object','short_description_preview'=>'string','short_description_truncated'=>'boolean','ean13'=>'string','upc'=>'string','description_html'=>'string','short_description_html'=>'string','seo'=>'object','manufacturer'=>'object','supplier'=>'object','minimal_quantity'=>'integer','dimensions'=>'object','categories'=>'array','images'=>'array','features'=>'array','combinations'=>'array');
        else {$d=$this->definition($entity);$fields=$d['fields'];}
        $xml='<?xml version="1.0" encoding="UTF-8"?><ecconnect_catalog_schema contract="ecconnect_catalog_v1" entity="'.$entity.'" read_only="true" native_webservice_schema="false">';
        foreach($fields as $name=>$type)$xml.='<field name="'.$name.'" type="'.$type.'" read_only="true" />';
        $xml.='</ecconnect_catalog_schema>';
        return array_merge($this->result($entity),array('format'=>'xml','native_webservice_schema'=>false,'xml'=>$xml));
    }
}
