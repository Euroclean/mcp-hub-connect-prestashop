<?php
if (!defined('_PS_VERSION_')) { exit; }
/** Native status transition. Intentionally never retried after changeIdOrderState. */
class EcconnectOrderMutation
{
    /** 0.10.4: one state change per order at a time. The expected-state check and the change run under a MySQL named lock. */
    private static function lockName($id)
    {
        return substr('ecc_ord_'.md5(_DB_NAME_.'|'._DB_PREFIX_).'_'.(int)$id, 0, 64);
    }

    public static function run($shop, $request)
    {
        if(!is_array($request)||!isset($request['id'])||!is_int($request['id'])||$request['id']<1||$request['id']>2147483647)throw new InvalidArgumentException('invalid_order_update');
        if(!EcconnectPermissions::allows($shop,'orders','write'))throw new RuntimeException('permission_denied');
        $db=Db::getInstance();
        $name=pSQL(self::lockName($request['id']));
        if((int)$db->getValue("SELECT GET_LOCK('".$name."', 5)",false)!==1)return array('ok'=>false,'error'=>'order_state_changed','id'=>$request['id'],'state_id'=>0);
        try {
            return self::locked($shop,$request);
        } finally {
            $db->getValue("SELECT RELEASE_LOCK('".$name."')",false);
        }
    }

    private static function locked($shop, $request)
    {
        if((version_compare(_PS_VERSION_,'9.0.0','<')||version_compare(_PS_VERSION_,'10.0.0','>='))||Shop::isFeatureActive())throw new RuntimeException('unsupported_environment');
        if(!EcconnectPermissions::allows($shop,'orders','write'))throw new RuntimeException('permission_denied');
        if(!is_array($request)||count($request)!==4||!isset($request['id'],$request['state_id'],$request['expected_state_id'],$request['send_email']))throw new InvalidArgumentException('invalid_order_update');
        foreach(array('id','state_id','expected_state_id') as $key)if(!is_int($request[$key])||$request[$key]<1||$request[$key]>2147483647)throw new InvalidArgumentException('invalid_order_update');
        if(!is_bool($request['send_email']))throw new InvalidArgumentException('invalid_order_update');
        $order=new Order($request['id']);
        $state=new OrderState($request['state_id']);
        if(!Validate::isLoadedObject($order)||(int)$order->id_shop!==(int)$shop||!Validate::isLoadedObject($state)||!empty($state->deleted))throw new InvalidArgumentException('invalid_order_or_state');
        $current=(int)$order->getCurrentState();
        if($current!==$request['expected_state_id'])return array('ok'=>false,'error'=>'order_state_changed','id'=>(int)$order->id,'state_id'=>$current);
        if($current===$request['state_id'])return array('ok'=>true,'id'=>(int)$order->id,'state_id'=>$current,'changed'=>false,'email_requested'=>false);
        // Native state changes can affect stock, payment and invoices. No SQL substitutes.
        try {
            $history=new OrderHistory();
            $history->id_order=(int)$order->id;
            $history->changeIdOrderState($request['state_id'],$order,true);
            $saved=$request['send_email']?$history->addWithemail(true):$history->add(true);
            if(!$saved)throw new RuntimeException('native_operation_failed');
            Order::cleanHistoryCache();
            $fresh=new Order((int)$order->id);
            if((int)$fresh->getCurrentState()!==$request['state_id'])throw new RuntimeException('native_operation_failed');
            return array('ok'=>true,'id'=>(int)$order->id,'state_id'=>$request['state_id'],'changed'=>true,'email_requested'=>$request['send_email']);
        } catch(Throwable $e) {
            // A transition or mail can already have happened; do not imply rollback.
            return array('ok'=>false,'error'=>'order_update_result_unknown_do_not_retry','id'=>(int)$order->id);
        }
    }
}
