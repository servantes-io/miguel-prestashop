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

namespace Miguel\Utils;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Whether the customer no longer has an order, so Miguel must remove it (revoking the reader's access): its state is
 * one the merchant set to remove orders, or credit slips refunded every line Miguel would get.
 */
class MiguelOrderRemoval
{
    /**
     * @param int $stateId
     *
     * @return bool
     */
    public static function isRemovingState($stateId)
    {
        return in_array((int) $stateId, MiguelSettings::getRemovingOrderStates(), true);
    }

    /**
     * @param \Order $order
     * @param array $orderDetail OrderDetail::getList() rows
     * @param int $stateId the order's state (the new one, in the status-update hook)
     *
     * @return bool
     */
    public static function isRemoved(\Order $order, array $orderDetail, $stateId)
    {
        if (self::isRemovingState($stateId)) {
            return true;
        }

        return [] === MiguelApiCreateOrderRequest::createProductsArray($order, $orderDetail)
            && [] !== MiguelApiCreateOrderRequest::createProductsArray($order, $orderDetail, true);
    }
}
