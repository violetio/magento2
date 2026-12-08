<?php
namespace Violet\VioletConnect\Plugin\Quote\Address;

use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Rate;
use Violet\VioletConnect\Model\Quote\VioletShippingRate;

/**
 * Gives the shipping method Violet selected the price Violet sent, every time Magento builds the
 * quote's shipping rates, as if the carrier had quoted that price. Magento then treats it exactly
 * like a carrier's own rate: in the store's shipping-price basis (Tax > Calculation Settings >
 * Shipping Prices), in base currency, taxed with the shipping tax class and the destination's
 * rates, and every total is computed from it.
 *
 * Relies on Magento core (the same in 2.4.6 to 2.4.9 and 2.4-develop):
 * - Quote\Model\Quote\Address::requestShippingRates() is the only caller of addShippingRate(). It
 *   passes each new rate here before reading its price for the address's shipping amount.
 * - Quote\Model\Quote\Address\Total\Shipping::collect() takes shipping_amount from the selected
 *   rate's getPrice(). Stored rates keep this price while collect_shipping_rates is off, and
 *   anything that turns it back on rebuilds the rates through requestShippingRates(), and so
 *   through this plugin. That includes coupon changes, quote saves through the cart repository,
 *   and SalesRule\Helper\CartFixedDiscount for fixed-amount rules applied to shipping.
 *   Shipping estimates are the exception: EstimateWithMagentoPrices suspends this plugin so they
 *   list Magento's own prices.
 * - Tax\Model\Sales\Total\Quote\CommonTaxCollector::getShippingDataObject() and
 *   processShippingTaxInfo() split the amount into shipping excl./incl. tax and shipping tax.
 *
 * @copyright  2026 Violet.io, Inc.
 * @since      1.4.7
 */
class ApplyVioletShippingPrice
{
    /**
     * @param Address $subject
     * @param Rate $rate
     * @return null
     */
    public function beforeAddShippingRate(Address $subject, Rate $rate)
    {
        if ($subject->getAddressType() !== Address::ADDRESS_TYPE_SHIPPING) {
            return null;
        }
        $quote = $subject->getQuote();
        if (!$quote) {
            return null;
        }
        $price = VioletShippingRate::priceFor($quote, $rate->getCode());
        if ($price !== null) {
            $rate->setPrice($price);
        }
        return null;
    }
}
