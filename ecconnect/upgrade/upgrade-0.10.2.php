<?php
if (!defined('_PS_VERSION_')) { exit; }

function upgrade_module_0_10_2($module)
{
    require_once dirname(__DIR__) . '/classes/EcconnectPermissions.php';
    require_once dirname(__DIR__) . '/classes/EcconnectWebservice.php';
    $shopId = $module::currentShopId();
    return $shopId > 0 && EcconnectWebservice::provision($shopId);
}
