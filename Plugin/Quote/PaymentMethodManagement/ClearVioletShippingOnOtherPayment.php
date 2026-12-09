<?php
namespace Violet\VioletConnect\Plugin\Quote\PaymentMethodManagement;

use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\PaymentMethodManagement;
use Violet\VioletConnect\Model\Quote\VioletShippingRate;

/**
 * A cart paid with any payment method other than Violet's is not a Violet order, so the shipping
 * price Violet stored for it no longer applies. Every guest and customer payment route sets the
 * method through PaymentMethodManagement::set(), which loads the quote with
 * CartRepositoryInterface::get() (the same instance within a request), turns rate collection on
 * for a non-virtual quote, collects totals and saves (the same in 2.4.6, 2.4.9 and 2.4-develop).
 * Clearing the price first lets that rebuild give the method Magento's own rate.
 *
 * Violet's own placement does not go through set(): VioletGuestCartRepository::placeOrder imports
 * the violet method on the quote's payment directly.
 *
 * @copyright  2026 Violet.io, Inc.
 * @since      1.4.7
 */
class ClearVioletShippingOnOtherPayment
{
    /**
     * @var CartRepositoryInterface
     */
    private $quoteRepository;

    /**
     * @param CartRepositoryInterface $quoteRepository
     */
    public function __construct(CartRepositoryInterface $quoteRepository)
    {
        $this->quoteRepository = $quoteRepository;
    }

    /**
     * @param PaymentMethodManagement $subject
     * @param int $cartId
     * @param PaymentInterface $method
     * @return null
     */
    public function beforeSet(PaymentMethodManagement $subject, $cartId, PaymentInterface $method)
    {
        if ($method->getMethod() === 'violet') {
            return null;
        }
        try {
            VioletShippingRate::clear($this->quoteRepository->get($cartId));
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            // let set() report the missing cart itself
        }
        return null;
    }
}
