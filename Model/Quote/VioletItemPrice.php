<?php
namespace Violet\VioletConnect\Model\Quote;

use Magento\Quote\Model\Quote\Item;

/**
 * Stores the price Violet chose for an item as a Magento custom price.
 *
 * @copyright  2026 Violet.io, Inc.
 * @since      1.4.7
 */
class VioletItemPrice
{
    /**
     * Store Violet's price as a Magento custom price, the way Magento's own admin "Custom Price"
     * does, so it survives later requests that reload the product at its catalog price.
     *
     * Magento reads a custom price in the catalog's price basis (Tax > Calculation Settings >
     * Catalog Prices), as it reads the catalog price it replaces. original_custom_price is the
     * stored input: the tax collector rewrites custom_price and price to the tax-exclusive figure
     * on every totals pass (CommonTaxCollector::updateItemTaxInfo()), so never copy those back.
     *
     * @param Item $quoteItem
     * @param float|string $price
     * @return void
     */
    public static function apply(Item $quoteItem, $price)
    {
        $quoteItem->setCustomPrice($price);
        $quoteItem->setOriginalCustomPrice($price);
        $quoteItem->getProduct()->setIsSuperMode(true);
    }
}
