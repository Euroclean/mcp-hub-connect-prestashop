<?php
if (!defined('_PS_VERSION_')) { exit; }

// 0.10.8 changes code only: the API controller also answers in maintenance mode.
function upgrade_module_0_10_8($module)
{
    return true;
}
