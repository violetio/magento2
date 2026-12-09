<?php

namespace Violet\VioletConnect\Model\Security;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\InputException;
use Magento\Store\Model\ScopeInterface;

/**
 * Bounds-checks caller-supplied prices before they are applied to a quote or order.
 *
 * The Violet integration legitimately needs to set item prices, shipping amounts
 * and tax amounts from the marketplace side of the flow — so we cannot require
 * those numbers to match the Magento catalog exactly. What we can do is reject
 * values that are clearly outside any plausible business range (negative,
 * non-finite, or wildly divergent from catalog), so that a compromised
 * integration token cannot be used to place orders at arbitrary totals.
 *
 * Bounds are admin-configurable under violet/security/*. Defaults are permissive
 * enough to preserve existing behavior for merchants that use Violet to apply
 * promotions, while always blocking negative and non-finite amounts. The shipping
 * and tax caps are off unless configured, because an absolute amount means
 * something different in every store currency. When a product has no catalog
 * price, the ratio checks are skipped; the item price must still be non-negative
 * and finite, and a zero price still needs Allow Zero-Price Items.
 */
class PriceGuard
{
    private const CONFIG_MIN_PRICE_RATIO = 'violet/security/min_price_ratio';
    private const CONFIG_MAX_PRICE_RATIO = 'violet/security/max_price_ratio';
    private const CONFIG_ALLOW_ZERO_PRICES = 'violet/security/allow_zero_prices';
    private const CONFIG_MAX_SHIPPING_AMOUNT = 'violet/security/max_shipping_amount';
    private const CONFIG_MAX_TAX_AMOUNT = 'violet/security/max_tax_amount';

    private const DEFAULT_MIN_PRICE_RATIO = 0.0;
    private const DEFAULT_MAX_PRICE_RATIO = 1000.0;
    private const DEFAULT_ALLOW_ZERO_PRICES = true;
    private const DEFAULT_MAX_SHIPPING_AMOUNT = 0.0;
    private const DEFAULT_MAX_TAX_AMOUNT = 0.0;

    /**
     * Largest amount accepted anywhere, whatever the configuration. The price, row-total and
     * totals columns Violet's orders use (quote_item, quote_address, sales_order, sales_order_item)
     * are decimal(20,4), up to 9,999,999,999,999,999.9999, and MySQL silently clamps anything
     * larger, which leaves nonsense totals on the cart. This cap leaves room below that for a
     * price times a quantity and for the totals, and is far above any real price in any currency.
     */
    private const MAX_STORABLE_AMOUNT = 999999999999.9999;

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * @param mixed $price
     * @throws InputException
     */
    public function assertItemPrice($price, ProductInterface $product): void
    {
        $value = $this->toFinite($price, 'price');

        if ($value < 0) {
            throw new InputException(__('Item price must not be negative.'));
        }

        // Free items ($0) are a distinct policy dimension from the catalog-ratio floor:
        // a merchant may legitimately want "free gift" / promotional $0 items AND still
        // enforce a minimum-ratio floor on priced items. They are governed by separate toggles.
        // prices that round to zero are zero prices (the row total is rounded to cents)
        if (round($value, 2) == 0.0) {
            if (!$this->getBoolConfig(self::CONFIG_ALLOW_ZERO_PRICES, self::DEFAULT_ALLOW_ZERO_PRICES)) {
                throw new InputException(__('Zero-price items are not allowed.'));
            }
            return;
        }

        $catalogPrice = (float) $product->getPrice();
        if ($catalogPrice <= 0) {
            // no catalog anchor to compare against — accept any non-negative finite price
            return;
        }

        $minRatio = $this->getFloatConfig(self::CONFIG_MIN_PRICE_RATIO, self::DEFAULT_MIN_PRICE_RATIO);
        $maxRatio = $this->getFloatConfig(self::CONFIG_MAX_PRICE_RATIO, self::DEFAULT_MAX_PRICE_RATIO);

        $ratio = $value / $catalogPrice;

        if ($minRatio > 0 && $ratio < $minRatio) {
            throw new InputException(
                __('Item price is below the configured minimum (%1% of catalog).', $minRatio * 100)
            );
        }

        if ($maxRatio > 0 && $ratio > $maxRatio) {
            throw new InputException(
                __('Item price exceeds the configured maximum (%1% of catalog).', $maxRatio * 100)
            );
        }
    }

    /**
     * @param mixed $amount
     * @throws InputException
     */
    public function assertShippingAmount($amount): void
    {
        $this->assertNonNegativeBounded(
            $amount,
            'shipping_price',
            $this->getFloatConfig(self::CONFIG_MAX_SHIPPING_AMOUNT, self::DEFAULT_MAX_SHIPPING_AMOUNT)
        );
    }

    /**
     * @param mixed $amount
     * @throws InputException
     */
    public function assertTaxAmount($amount): void
    {
        $this->assertNonNegativeBounded(
            $amount,
            'tax_amount',
            $this->getFloatConfig(self::CONFIG_MAX_TAX_AMOUNT, self::DEFAULT_MAX_TAX_AMOUNT)
        );
    }

    /**
     * @param mixed $amount
     * @throws InputException
     */
    private function assertNonNegativeBounded($amount, string $fieldName, float $max): void
    {
        $value = $this->toFinite($amount, $fieldName);

        if ($value < 0) {
            throw new InputException(__('%1 must not be negative.', $fieldName));
        }

        if ($max > 0 && $value > $max) {
            throw new InputException(__('%1 exceeds the configured maximum (%2).', $fieldName, $max));
        }
    }

    /**
     * @param mixed $value
     * @throws InputException
     */
    private function toFinite($value, string $fieldName): float
    {
        if (!is_numeric($value)) {
            throw new InputException(__('%1 must be a number.', $fieldName));
        }
        $floatValue = (float) $value;
        if (!is_finite($floatValue)) {
            throw new InputException(__('%1 must be a finite number.', $fieldName));
        }
        if ($floatValue > self::MAX_STORABLE_AMOUNT) {
            throw new InputException(
                __('%1 exceeds the maximum accepted amount (%2).', $fieldName, '999,999,999,999.9999')
            );
        }
        return $floatValue;
    }

    private function getFloatConfig(string $path, float $default): float
    {
        $configured = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
        if ($configured === null || $configured === '') {
            return $default;
        }
        if (!is_numeric($configured)) {
            return $default;
        }
        return (float) $configured;
    }

    private function getBoolConfig(string $path, bool $default): bool
    {
        $configured = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
        if ($configured === null || $configured === '') {
            return $default;
        }
        // the admin saves '0' or '1'; a value set by hand may be 'false', 'no' or 'off', which a
        // plain (bool) cast would read as true. Anything that is not a yes/no value is the default.
        $parsed = filter_var($configured, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed === null ? $default : $parsed;
    }
}
