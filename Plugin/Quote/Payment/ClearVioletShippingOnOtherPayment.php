<?php
namespace Violet\VioletConnect\Plugin\Quote\Payment;

use Magento\Quote\Model\Quote\Payment;
use Violet\VioletConnect\Model\Quote\VioletShippingRate;

/**
 * A cart paid with any payment method other than Violet's is not a Violet order, so the shipping
 * Violet stored for it no longer applies.
 *
 * Magento's payment routes import the method through Payment::importData(): the
 * selected-payment-method and payment-information routes and GraphQL setPaymentMethodOnCart
 * (PaymentMethodManagement::set()), the place-order routes that carry a payment method
 * (QuoteManagement::placeOrder()), and multishipping (Multishipping::setPaymentMethod()).
 * Not covered: the storefront PayPal Express return, which sets the method directly
 * (Paypal\Model\Express\Checkout::returnFromPaypal()). Reaching it with a Violet cart needs the
 * cart's masked id, which only Violet holds, and a customer taking the cart over. importData() collects the quote's totals before it returns
 * (the same in 2.4.6, 2.4.9 and 2.4-develop). Clearing Violet's shipping and turning rate collection
 * back on first lets that pass rebuild the rates, so the order carries Magento's own rate.
 *
 * Violet's own placement imports only the violet method, and quotes without Violet shipping
 * (the storefront, admin order create) are left alone.
 *
 * @copyright  2026 Violet.io, Inc.
 * @since      1.4.7
 */
class ClearVioletShippingOnOtherPayment
{
    /**
     * @param Payment $subject
     * @param array $data
     * @return null
     */
    public function beforeImportData(Payment $subject, array $data)
    {
        $method = $data[\Magento\Quote\Api\Data\PaymentInterface::KEY_METHOD] ?? null;
        if (!is_string($method) || $method === '' || $method === 'violet') {
            return null;
        }
        $quote = $subject->getQuote();
        if ($quote && VioletShippingRate::clear($quote)) {
            foreach ($quote->getAllShippingAddresses() as $address) {
                $address->setCollectShippingRates(true);
            }
        }
        return null;
    }
}
