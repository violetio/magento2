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
     * Violet's price for a rate code, if Violet set one for this quote.
     *
     * @param Quote $quote
     * @param string $rateCode
     * @return float|null
     */
    public static function priceFor(Quote $quote, $rateCode)
    {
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
