<?php
namespace Violet\VioletConnect\Model\Quote;

use Magento\Quote\Model\Quote;

/**
 * Reads and writes the shipping price Violet chose for a quote's shipping method.
 *
 * It is kept in the quote's ext_shipping_info JSON (a core quote column) under its own keys, so
 * that BeforeSalesOrderPlaced and the totals route, which act on "shipping_price", leave it alone.
 *
 * @copyright  2026 Violet.io, Inc.
 * @since      1.4.7
 */
class VioletShippingRate
{
    const KEY_CODE = 'violet_rate_code';
    const KEY_PRICE = 'violet_rate_price';
    const KEY_DESCRIPTION = 'shipping_description';

    /**
     * @var int depth of calls running with Magento's own rate prices
     */
    private static $suspended = 0;

    /**
     * Run $callback with Violet's prices suspended, so rates built meanwhile keep Magento's own
     * prices. Used for shipping estimates, which list Magento's quote for each method.
     *
     * @param callable $callback
     * @return mixed what $callback returns
     */
    public static function withMagentoPrices(callable $callback)
    {
        self::$suspended++;
        try {
            return $callback();
        } finally {
            self::$suspended--;
        }
    }

    /**
     * @param string $rateCode carrier_method code of the selected shipping method
     * @param float|string|null $price Violet's price, or null when none was sent
     * @param string|null $description Violet's shipping description, or null
     * @return string|null JSON for ext_shipping_info, or null when there is nothing to keep
     */
    public static function compose($rateCode, $price, $description)
    {
        $info = [];
        if ($price !== null) {
            $info[self::KEY_CODE] = $rateCode;
            $info[self::KEY_PRICE] = (float) $price;
        }
        if ($description !== null) {
            $info[self::KEY_DESCRIPTION] = $description;
        }
        return $info ? json_encode($info) : null;
    }

    /**
     * Forget the shipping choice Violet stored (price, method and description), when the cart moves
     * to Magento's own shipping or payment routes. Other keys are kept.
     *
     * @param Quote $quote
     * @return bool whether anything was removed
     */
    public static function clear(Quote $quote)
    {
        $json = $quote->getExtShippingInfo();
        if (!is_string($json) || $json === '') {
            return false;
        }
        $info = json_decode($json, true);
        if (!is_array($info) || (!isset($info[self::KEY_CODE]) && !isset($info[self::KEY_DESCRIPTION]))) {
            return false;
        }
        unset($info[self::KEY_CODE], $info[self::KEY_PRICE], $info[self::KEY_DESCRIPTION]);
        $quote->setExtShippingInfo($info ? json_encode($info) : null);
        return true;
    }

    /**
     * Violet's price for a rate code, if Violet set one for this quote.
     *
     * @param Quote $quote
     * @param string $rateCode
     * @return float|null
     */
    public static function priceFor(Quote $quote, $rateCode)
    {
        if (self::$suspended > 0) {
            return null;
        }
        $json = $quote->getExtShippingInfo();
        if (!is_string($json) || $json === '') {
            return null;
        }
        $info = json_decode($json, true);
        if (!is_array($info) || !isset($info[self::KEY_CODE], $info[self::KEY_PRICE])
            || $info[self::KEY_CODE] !== $rateCode || !is_numeric($info[self::KEY_PRICE])
        ) {
            return null;
        }
        return (float) $info[self::KEY_PRICE];
    }
}
