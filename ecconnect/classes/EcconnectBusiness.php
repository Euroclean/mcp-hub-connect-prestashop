<?php
/** Authenticated fixed read operations. No writes, arbitrary SQL, URLs or file paths. */
class EcconnectBusiness
{
    private $shop;private $lang;private $db;
    public function __construct($shop){$this->shop=(int)$shop;$this->lang=(int)Configuration::get('PS_LANG_DEFAULT',null,null,$this->shop);$this->db=Db::getInstance(_PS_USE_SQL_SLAVE_);if($this->shop<1||$this->lang<1)throw new RuntimeException('business_unavailable');}
    private function t($n){return '`'.bqSQL(_DB_PREFIX_.$n).'`';}
    private function rows($sql,$max=500){$r=$this->db->executeS($sql);if(!is_array($r))throw new RuntimeException('business_unavailable');if(count($r)>$max)throw new RuntimeException('business_result_too_large');return $r;}
    private function id($value){if(!is_int($value)||$value<1||$value>2147483647)throw new InvalidArgumentException('invalid_business_id');return $value;}
    private function dates($from,$to){
        foreach(array($from,$to) as $v){if(!is_string($v)||preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$v)!==1)throw new InvalidArgumentException('invalid_business_dates');$d=DateTimeImmutable::createFromFormat('!Y-m-d',$v);if(!$d||$d->format('Y-m-d')!==$v)throw new InvalidArgumentException('invalid_business_dates');}
        $a=new DateTimeImmutable($from);$b=new DateTimeImmutable($to);if($b<$a||$a->diff($b)->days>365)throw new InvalidArgumentException('invalid_business_dates');
        return array($from.' 00:00:00',$b->modify('+1 day')->format('Y-m-d').' 00:00:00');
    }
    private function dateWhere($from,$to,$exclude=true){$d=$this->dates($from,$to);$sql='o.id_shop='.$this->shop." AND o.date_add>='".pSQL($d[0])."' AND o.date_add<'".pSQL($d[1])."'";
        if($exclude){$cancel=(int)Configuration::get('PS_OS_CANCELED');$error=(int)Configuration::get('PS_OS_ERROR');if($cancel<1||$error<1)throw new RuntimeException('order_states_not_configured');$sql.=' AND o.current_state NOT IN ('.$cancel.','.$error.')';}return $sql;}
    private function page($offset,$limit){if(!is_int($offset)||$offset<0||$offset>10000||!is_int($limit)||$limit<1||$limit>25)throw new InvalidArgumentException('invalid_pagination');}
    private function project($rows,$fields){$out=array();foreach($rows as $r){$item=array();foreach($fields as $k=>$type){$v=isset($r[$k])?$r[$k]:null;$item[$k]=$type==='i'?(int)$v:($type==='b'?(bool)(int)$v:(string)$v);}$out[]=$item;}return $out;}
    private function context($operation){$tz=Configuration::get('PS_TIMEZONE');if(!is_string($tz)||!in_array($tz,DateTimeZone::listIdentifiers(),true))throw new RuntimeException('shop_timezone_not_configured');return array('ok'=>true,'bridge'=>'ecconnect','read_only'=>true,'contract'=>'ecconnect_business_v1','operation'=>$operation,'shop_timezone'=>$tz);}
    private function order($id){$this->id($id);$rows=$this->rows('SELECT o.id_order AS id,o.reference,o.id_customer AS customer_id,o.current_state AS state_id,COALESCE(os.paid,0) AS paid_by_state,COALESCE(osl.name,\'\') AS state_name,o.payment,o.total_paid_tax_incl,o.total_paid_tax_excl,o.total_shipping_tax_incl,o.total_shipping_tax_excl,o.date_add AS created_at,c.iso_code AS currency_iso FROM '.$this->t('orders').' o INNER JOIN '.$this->t('currency').' c ON c.id_currency=o.id_currency LEFT JOIN '.$this->t('order_state').' os ON os.id_order_state=o.current_state LEFT JOIN '.$this->t('order_state_lang').' osl ON osl.id_order_state=o.current_state AND osl.id_lang='.$this->lang.' WHERE o.id_order='.$id.' AND o.id_shop='.$this->shop.' LIMIT 1');
        if(!$rows)return null;return $this->project($rows,array('id'=>'i','reference'=>'s','customer_id'=>'i','state_id'=>'i','paid_by_state'=>'b','state_name'=>'s','payment'=>'s','total_paid_tax_incl'=>'s','total_paid_tax_excl'=>'s','total_shipping_tax_incl'=>'s','total_shipping_tax_excl'=>'s','created_at'=>'s','currency_iso'=>'s'))[0];}
    public function run($operation,$p){
        if(!is_array($p))throw new InvalidArgumentException('invalid_business_request');
        $keys=$operation==='sales_summary'?array('from','to'):(in_array($operation,array('sales_by_product','orders_list'),true)?array('from','to','offset','limit'):($operation==='order_get'?array('id'):($operation==='customer_lookup'?array('field','value','offset','limit'):null)));
        if($operation==='order_documents'){
            if(!isset($p['mode'])||!in_array($p['mode'],array('list','pdf'),true))throw new InvalidArgumentException('invalid_business_request');
            $keys=$p['mode']==='list'?array('order_id','mode'):array('order_id','mode','type','document_id');
            if($p['mode']==='pdf'&&(!isset($p['type'])||!in_array($p['type'],array('invoice','credit_note'),true)))throw new InvalidArgumentException('invalid_business_request');
        }
        if($operation==='order_states')$keys=array();
        $actual=array_keys($p);if($keys===null)throw new InvalidArgumentException('invalid_business_request');sort($actual);sort($keys);if($actual!==$keys)throw new InvalidArgumentException('invalid_business_request');
        foreach($p as $v)if(!is_string($v)&&!is_int($v))throw new InvalidArgumentException('invalid_business_request');
        $result=$this->context($operation);
        if($operation==='order_states'){
            $rows=OrderState::getOrderStates($this->lang);
            if(!is_array($rows)||count($rows)>500)throw new RuntimeException('business_unavailable');
            $items=array();foreach($rows as $row)if(empty($row['deleted']))$items[]=array('id'=>(int)$row['id_order_state'],'name'=>(string)$row['name'],'paid'=>!empty($row['paid']),'invoice'=>!empty($row['invoice']),'shipped'=>!empty($row['shipped']),'delivery'=>!empty($row['delivery']),'send_email'=>!empty($row['send_email']));
            return array_merge($result,array('items'=>$items));
        }
        if($operation==='sales_summary'){
            $where=$this->dateWhere($p['from'],$p['to']);
            $rows=$this->rows('SELECT c.iso_code AS currency_iso,COUNT(*) AS order_count,SUM(o.total_paid_tax_incl) AS ordered_total_tax_incl,SUM(o.total_paid_tax_excl) AS ordered_total_tax_excl,AVG(o.total_paid_tax_incl) AS average_order_tax_incl,AVG(o.total_paid_tax_excl) AS average_order_tax_excl,SUM(CASE WHEN os.paid=1 THEN 1 ELSE 0 END) AS paid_by_state_count,SUM(CASE WHEN os.paid=0 THEN 1 ELSE 0 END) AS unpaid_by_state_count,SUM(CASE WHEN os.id_order_state IS NULL THEN 1 ELSE 0 END) AS unknown_payment_state_count FROM '.$this->t('orders').' o INNER JOIN '.$this->t('currency').' c ON c.id_currency=o.id_currency LEFT JOIN '.$this->t('order_state').' os ON os.id_order_state=o.current_state WHERE '.$where.' GROUP BY c.iso_code ORDER BY c.iso_code LIMIT 101',100);
            return array_merge($result,array('from'=>$p['from'],'to'=>$p['to'],'basis'=>'orders_created_gross_excluding_cancelled_and_error_not_net_refunds','payment_basis'=>'current_order_state_paid_flag_not_bank_reconciliation','items'=>$this->project($rows,array('currency_iso'=>'s','order_count'=>'i','ordered_total_tax_incl'=>'s','ordered_total_tax_excl'=>'s','average_order_tax_incl'=>'s','average_order_tax_excl'=>'s','paid_by_state_count'=>'i','unpaid_by_state_count'=>'i','unknown_payment_state_count'=>'i'))));
        }
        if($operation==='sales_by_product'){
            $this->page($p['offset'],$p['limit']);$where=$this->dateWhere($p['from'],$p['to']);
            $base=' FROM '.$this->t('order_detail').' od INNER JOIN '.$this->t('orders').' o ON o.id_order=od.id_order INNER JOIN '.$this->t('currency').' c ON c.id_currency=o.id_currency WHERE '.$where;
            $groups=' GROUP BY od.product_id,od.product_attribute_id,c.iso_code';
            $total=$this->db->getValue('SELECT COUNT(*) FROM (SELECT od.product_id'.$base.$groups.') e');if($total===false)throw new RuntimeException('business_unavailable');
            $rows=$this->rows('SELECT od.product_id,od.product_attribute_id AS combination_id,c.iso_code AS currency_iso,SUM(od.product_quantity) AS ordered_quantity,SUM(od.product_quantity_refunded) AS refunded_quantity,SUM(od.total_price_tax_incl) AS ordered_total_tax_incl,SUM(od.total_price_tax_excl) AS ordered_total_tax_excl'.$base.$groups.' ORDER BY od.product_id,od.product_attribute_id,c.iso_code LIMIT '.$p['offset'].','.$p['limit']);
            return array_merge($result,array('from'=>$p['from'],'to'=>$p['to'],'basis'=>'gross_order_lines_before_order_level_discounts_shipping_and_refunds','offset'=>$p['offset'],'limit'=>$p['limit'],'total'=>(int)$total,'has_more'=>$p['offset']+count($rows)<$total,'items'=>$this->project($rows,array('product_id'=>'i','combination_id'=>'i','currency_iso'=>'s','ordered_quantity'=>'i','refunded_quantity'=>'i','ordered_total_tax_incl'=>'s','ordered_total_tax_excl'=>'s'))));
        }
        if($operation==='orders_list'){
            $this->page($p['offset'],$p['limit']);$where=$this->dateWhere($p['from'],$p['to'],false);
            $total=$this->db->getValue('SELECT COUNT(*) FROM '.$this->t('orders').' o WHERE '.$where);if($total===false)throw new RuntimeException('business_unavailable');
            $ids=$this->rows('SELECT o.id_order FROM '.$this->t('orders').' o WHERE '.$where.' ORDER BY o.id_order LIMIT '.$p['offset'].','.$p['limit']);$out=array();foreach($ids as $r){$order=$this->order((int)$r['id_order']);if($order===null)throw new RuntimeException('orders_changed_retry');$out[]=$order;}
            return array_merge($result,array('from'=>$p['from'],'to'=>$p['to'],'offset'=>$p['offset'],'limit'=>$p['limit'],'total'=>(int)$total,'has_more'=>$p['offset']+count($out)<$total,'items'=>$out));
        }
        if($operation==='order_get'){
            $order=$this->order($p['id']);if($order===null)return null;
            $lines=$this->rows('SELECT id_order_detail AS id,product_id,product_attribute_id AS combination_id,product_name,product_reference,product_quantity AS quantity,product_quantity_refunded AS refunded_quantity,total_price_tax_incl,total_price_tax_excl FROM '.$this->t('order_detail').' WHERE id_order='.(int)$p['id'].' ORDER BY id_order_detail LIMIT 501');
            $order['lines']=$this->project($lines,array('id'=>'i','product_id'=>'i','combination_id'=>'i','product_name'=>'s','product_reference'=>'s','quantity'=>'i','refunded_quantity'=>'i','total_price_tax_incl'=>'s','total_price_tax_excl'=>'s'));return array_merge($result,array('order'=>$order));
        }
        if($operation==='order_documents'){
            $order=$this->order($p['order_id']);if($order===null)return null;
            if($p['mode']==='list'){
                $invoices=$this->rows('SELECT id_order_invoice AS id,number,date_add AS created_at,total_paid_tax_incl,total_paid_tax_excl FROM '.$this->t('order_invoice').' WHERE id_order='.(int)$p['order_id'].' ORDER BY id_order_invoice LIMIT 501');
                $credits=$this->rows('SELECT id_order_slip AS id,date_add AS created_at,total_products_tax_incl,total_products_tax_excl,total_shipping_tax_incl,total_shipping_tax_excl FROM '.$this->t('order_slip').' WHERE id_order='.(int)$p['order_id'].' ORDER BY id_order_slip LIMIT 501');
                return array_merge($result,array('order_id'=>$p['order_id'],'currency_iso'=>$order['currency_iso'],'invoices'=>$this->project($invoices,array('id'=>'i','number'=>'i','created_at'=>'s','total_paid_tax_incl'=>'s','total_paid_tax_excl'=>'s')),'credit_notes'=>$this->project($credits,array('id'=>'i','created_at'=>'s','total_products_tax_incl'=>'s','total_products_tax_excl'=>'s','total_shipping_tax_incl'=>'s','total_shipping_tax_excl'=>'s'))));
            }
            $this->id($p['document_id']);$invoice=$p['type']==='invoice';$table=$invoice?'order_invoice':'order_slip';$key='id_'.$table;
            $exists=$this->db->getValue('SELECT '.$key.' FROM '.$this->t($table).' WHERE '.$key.'='.(int)$p['document_id'].' AND id_order='.(int)$p['order_id'].' LIMIT 1');if(!$exists)return null;
            $object=$invoice?new OrderInvoice($p['document_id']):new OrderSlip($p['document_id']);if(!Validate::isLoadedObject($object)||(int)$object->id_order!==(int)$p['order_id'])return null;$pdf=new PDF($object,$invoice?PDF::TEMPLATE_INVOICE:PDF::TEMPLATE_ORDER_SLIP,Context::getContext()->smarty);$bytes=$pdf->render(false);
            if(!is_string($bytes)||substr($bytes,0,5)!=='%PDF-')throw new RuntimeException('pdf_unavailable');if(strlen($bytes)>1048576)throw new RuntimeException('business_result_too_large');
            return array_merge($result,array('order_id'=>$p['order_id'],'document_id'=>$p['document_id'],'document_type'=>$p['type'],'mime_type'=>'application/pdf','encoding'=>'base64','size_bytes'=>strlen($bytes),'data_base64'=>base64_encode($bytes)));
        }
        if($operation==='customer_lookup'){
            $this->page($p['offset'],$p['limit']);$field=$p['field'];$value=$p['value'];if(!is_string($value)||strlen($value)>512||preg_match_all('/./us',$value)>128||preg_match('/[\x00-\x1f\x7f]/u',$value)===1)throw new InvalidArgumentException('invalid_customer_query');
            $where='c.id_shop='.$this->shop.' AND c.deleted=0';
            if($field==='id'){if(preg_match('/^[1-9][0-9]{0,9}$/D',$value)!==1||(float)$value>2147483647)throw new InvalidArgumentException('invalid_customer_query');$where.=' AND c.id_customer='.(int)$value;}
            elseif($field==='email'){if(!filter_var($value,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('invalid_customer_query');$where.=" AND c.email='".pSQL($value)."'";}
            elseif($field==='firstname'||$field==='lastname'){if(preg_match_all('/./us',$value)<3||strpbrk($value,"%_\\")!==false)throw new InvalidArgumentException('invalid_customer_query');$where.=' AND c.'.$field." LIKE '%".pSQL($value)."%'";}
            else throw new InvalidArgumentException('invalid_customer_query');
            $total=$this->db->getValue('SELECT COUNT(*) FROM '.$this->t('customer').' c WHERE '.$where);if($total===false)throw new RuntimeException('business_unavailable');
            $rows=$this->rows('SELECT c.id_customer AS id,c.firstname,c.lastname,c.email,c.active,c.is_guest,c.date_add AS created_at FROM '.$this->t('customer').' c WHERE '.$where.' ORDER BY c.id_customer LIMIT '.$p['offset'].','.$p['limit']);
            return array_merge($result,array('offset'=>$p['offset'],'limit'=>$p['limit'],'total'=>(int)$total,'has_more'=>$p['offset']+count($rows)<$total,'items'=>$this->project($rows,array('id'=>'i','firstname'=>'s','lastname'=>'s','email'=>'s','active'=>'b','is_guest'=>'b','created_at'=>'s'))));
        }
        throw new InvalidArgumentException('unsupported_business_operation');
    }
}
