<?php
namespace Violet\VioletConnect\Plugin\Checkout;

use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Model\ShippingInformationManagement;
use Magento\Quote\Api\CartRepositoryInterface;
use Violet\VioletConnect\Model\Quote\VioletShippingRate;

/**
 * When a cart's shipping is set through Magento's own shipping-information route (guest or
 * customer), the shipping price Violet stored earlier for that cart no longer applies: Violet uses
 * this route when it wants Magento's own rate. Without this, a later rate rebuild would give the
 * method Violet's old price again.
 *
 * ShippingInformationManagement::saveAddressInformation() loads the quote with
 * CartRepositoryInterface::getActive() and saves it; the repository returns the same instance
 * within a request, so the cleared value is what it collects rates and totals with, and saves
 * (the same in 2.4.6, 2.4.9 and 2.4-develop).
 *
 * @copyright  2026 Violet.io, Inc.
 * @since      1.4.7
 */
class ClearVioletShippingOnStandardShipping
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
     * @param ShippingInformationManagement $subject
     * @param int $cartId
     * @param ShippingInformationInterface $addressInformation
     * @return null
     */
    public function beforeSaveAddressInformation(
        ShippingInformationManagement $subject,
        $cartId,
        ShippingInformationInterface $addressInformation
    ) {
        try {
            VioletShippingRate::clear($this->quoteRepository->getActive($cartId));
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            // let saveAddressInformation report the missing cart itself
        }
        return null;
    }
}
