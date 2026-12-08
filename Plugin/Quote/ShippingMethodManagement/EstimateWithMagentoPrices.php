<?php
namespace Violet\VioletConnect\Plugin\Quote\ShippingMethodManagement;

use Magento\Quote\Model\ShippingMethodManagement;
use Violet\VioletConnect\Model\Quote\VioletShippingRate;

/**
 * Shipping estimates list Magento's own price for every method, also on a cart where Violet set
 * its own price for the selected method. Otherwise the estimate would report Violet's price,
 * converted through the store's shipping-price basis, as if it were Magento's quote.
 *
 * The estimate routes (guest and customer) all end in these three methods, and they rebuild the
 * shipping address's rates in memory without saving the quote (the same in 2.4.6, 2.4.9 and
 * 2.4-develop), so Violet's stored price is untouched for the cart itself.
 *
 * @copyright  2026 Violet.io, Inc.
 * @since      1.4.7
 */
class EstimateWithMagentoPrices
{
    /**
     * @param ShippingMethodManagement $subject
     * @param callable $proceed
     * @param mixed ...$args
     * @return \Magento\Quote\Api\Data\ShippingMethodInterface[]
     */
    public function aroundEstimateByAddress(ShippingMethodManagement $subject, callable $proceed, ...$args)
    {
        return VioletShippingRate::withMagentoPrices(function () use ($proceed, $args) {
            return $proceed(...$args);
        });
    }

    /**
     * @param ShippingMethodManagement $subject
     * @param callable $proceed
     * @param mixed ...$args
     * @return \Magento\Quote\Api\Data\ShippingMethodInterface[]
     */
    public function aroundEstimateByExtendedAddress(ShippingMethodManagement $subject, callable $proceed, ...$args)
    {
        return VioletShippingRate::withMagentoPrices(function () use ($proceed, $args) {
            return $proceed(...$args);
        });
    }

    /**
     * @param ShippingMethodManagement $subject
     * @param callable $proceed
     * @param mixed ...$args
     * @return \Magento\Quote\Api\Data\ShippingMethodInterface[]
     */
    public function aroundEstimateByAddressId(ShippingMethodManagement $subject, callable $proceed, ...$args)
    {
        return VioletShippingRate::withMagentoPrices(function () use ($proceed, $args) {
            return $proceed(...$args);
        });
    }
}
