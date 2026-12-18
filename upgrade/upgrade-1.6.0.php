<?php
/**
 * 2026 Servantes
 *
 * This file is licenced under the Software License Agreement.
 * With the purchase or the installation of the software in your application
 * you accept the licence agreement.
 *
 * You must not modify, adapt or create derivative works of this source code
 *
 *  @author Roman Kříž <roman.kriz@servantes.cz>
 *  @copyright  2022 - 2026 Servantes
 *  @license LICENSE.txt
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Hook the module to actionOrderSlipAdd: a credit slip (partial refund) may take an order or its lines away from the
 * customer, see hookActionOrderSlipAdd.
 *
 * @param Miguel $module
 *
 * @return bool
 */
function upgrade_module_1_6_0($module)
{
    try {
        $module->registerHook('actionOrderSlipAdd');
    } catch (Throwable $e) {
        // Best effort — Miguel's periodic pull still sees the refund.
    }

    return true;
}
