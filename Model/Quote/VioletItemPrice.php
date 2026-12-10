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
     * Violet's price is in the store's base currency, like the catalog price it replaces, but
     * Magento reads a custom price in the quote's (display) currency: it gets the base price back
     * by dividing by the base-to-display rate (AbstractItem::getBaseCalculationPriceOriginal()). So
     * the price is converted first, into Store::getCurrentCurrency(): the currency that method
     * converts back from and Quote::beforeSave() writes as the quote's, which falls back to the base
     * currency when the store has no base-to-display rate. On a store whose display currency is its
     * base currency, nothing changes.
     *
     * @param Item $quoteItem
     * @param float|string $price Violet's price, in the store's base currency
     * @return void
     */
    public static function apply(Item $quoteItem, $price)
    {
        $quotePrice = self::toQuoteCurrency($quoteItem, (float) $price);
        $quoteItem->setCustomPrice($quotePrice);
        $quoteItem->setOriginalCustomPrice($quotePrice);
        $quoteItem->getProduct()->setIsSuperMode(true);
    }

    /**
     * @param Item $quoteItem
     * @param float $basePrice
     * @return float
     */
    private static function toQuoteCurrency(Item $quoteItem, $basePrice)
    {
        $quote = $quoteItem->getQuote();
        if (!$quote) {
            return $basePrice;
        }
        $store = $quote->getStore();
        $current = $store->getCurrentCurrency();
        $quoteCurrency = $current ? $current->getCode() : null;
        $baseCurrency = $store->getBaseCurrency();
        if (!$quoteCurrency || !$baseCurrency || $baseCurrency->getCode() === $quoteCurrency) {
            return $basePrice;
        }
        // Magento's own base-to-display rate; getCurrentCurrency() has already fallen back to the
        // base currency (returned above) when there is none
        return (float) $baseCurrency->convert($basePrice, $quoteCurrency);
    }
}
