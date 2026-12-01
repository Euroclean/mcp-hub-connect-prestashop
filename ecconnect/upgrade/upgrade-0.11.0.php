<?php
if (!defined('_PS_VERSION_')) { exit; }

// 0.11.0: new versions are offered in PrestaShop's Module Manager (hook actionListModules).
function upgrade_module_0_11_0($module)
{
    return $module->registerHook('actionListModules');
}
