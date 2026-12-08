<?php
namespace Violet\VioletConnect\Model\ResourceModel;

use Violet\VioletConnect\Api\VioletGuestShippingInformationRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteRepository;
use Magento\Framework\Exception\InputException;
use Psr\Log\LoggerInterface;
use Violet\VioletConnect\Model\Quote\VioletShippingRate;


/**
 * Violet VioletGuestShippingInformationRepository
 *
 * @author     Rhen Zabel <rhen@violet.io>
 * @copyright  2024 Violet.io, Inc.
 * @since      1.2.0
 */
class VioletGuestShippingInformationRepository implements VioletGuestShippingInformationRepositoryInterface
{
    /**
     * @var CartRepositoryInterface
     */
    private $quoteRepository;

    /**
     * @var QuoteIdMaskFactory
     */
    private $quoteIdMaskFactory;

    /**
     * @var \Violet\VioletConnect\Model\Security\PriceGuard
     */
    private $priceGuard;

    /**
     * @var LoggerInterface
     */
    private $logger;


    /**
     * @param CartRepositoryInterface $quoteRepository
     * @param QuoteIdMaskFactory $quoteIdMaskFactory
     * @param \Violet\VioletConnect\Model\Security\PriceGuard $priceGuard
     * @param LoggerInterface $logger
     */
    public function __construct(
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Magento\Quote\Model\QuoteIdMaskFactory $quoteIdMaskFactory,
        \Violet\VioletConnect\Model\Security\PriceGuard $priceGuard,
        LoggerInterface $logger
    ) {
        $this->quoteRepository = $quoteRepository;
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->priceGuard = $priceGuard;
        $this->logger = $logger;
    }

    /**
     * @api
     * @return \Magento\Quote\Api\Data\CartInterface
     */
    public function saveAddressInformation(
        $cartId, 
        \Violet\VioletConnect\Model\Data\VioletShippingInformation $addressInformation
    ) {
        if (!$cartId) {
            throw new InputException(
                __('"%fieldName" is required. Enter and try again.', ['fieldName' => 'quoteId'])
            );
        }

        $quoteIdMask = $this->quoteIdMaskFactory->create()->load($cartId, 'masked_id');

        // load the quote using the unmasked ID
        $quote = $this->quoteRepository->get($quoteIdMask->getQuoteId());

        // validate the shipping price before anything is saved
        $shippingPrice = null;
        if ($this->addressHasShippingPrice($addressInformation)) {
            $shippingPrice = $addressInformation->getShippingMethodPrice();
            $this->priceGuard->assertShippingAmount($shippingPrice);
        }

        $address = $addressInformation->getShippingAddress();

        $quote->setShippingAddress($address);

        $quote->save();

        // Item prices are left to Magento: see VioletGuestBillingAddressRepository::assign().

        $carrierCode = $addressInformation->getShippingCarrierCode();
        $address->setLimitCarrier($carrierCode);
        $methodCode = $addressInformation->getShippingMethodCode();
        $quote->setIsMultiShipping(false);

        $shippingMethod = $carrierCode . '_' . $methodCode;

        // Keep Violet's price for the selected method before rates are collected: the
        // ApplyVioletShippingPrice plugin gives it to that method's rate whenever Magento builds
        // the rates, here and on any later rebuild, and Magento computes every total from it.
        $quote->setExtShippingInfo(VioletShippingRate::compose(
            $shippingMethod,
            $shippingPrice,
            $this->addressHasShippingDescription($addressInformation)
                ? $addressInformation->getShippingMethodDescription()
                : null
        ));

        $shippingAddress=$quote->getShippingAddress();
        $shippingAddress->setCollectShippingRates(true)
                        ->collectShippingRates()
                        ->setShippingMethod($shippingMethod); //shipping method

        if ($shippingPrice !== null && !$this->hasLiveRate($shippingAddress, $shippingMethod)) {
            // Magento refuses to place the order ("The shipping method is missing"), as before.
            $this->logger->warning(
                'Violet shipping-information: no shipping rate for the selected method, shipping price not applied (quoteId='
                . $quote->getId() . ', method=' . $shippingMethod . ')'
            );
        }

        $quote->setPaymentMethod('violet'); //payment method

        $quote->save();

        // // Collect Totals & Save Quote
        $quote->collectTotals()->save();

         return $quote;
    }

    /**
     * Whether the address has a current (not deleted) rate for the method.
     *
     * @param \Magento\Quote\Model\Quote\Address $shippingAddress
     * @param string $shippingMethod
     * @return bool
     */
    private function hasLiveRate($shippingAddress, $shippingMethod)
    {
        foreach ($shippingAddress->getAllShippingRates() as $rate) {
            if ($rate->getCode() === $shippingMethod) {
                return true;
            }
        }
        return false;
    }

     /**
     * @return boolean
     */
    private function addressHasShippingPrice(\Violet\VioletConnect\Model\Data\VioletShippingInformation $addressInformation) {
        return ($addressInformation->getShippingMethodPrice() !== null && is_numeric($addressInformation->getShippingMethodPrice()));
    }

      /**
     * @return boolean
     */
    private function addressHasShippingDescription(\Violet\VioletConnect\Model\Data\VioletShippingInformation $addressInformation) {
        return ($addressInformation->getShippingMethodDescription() !== null && (strlen(trim($addressInformation->getShippingMethodDescription())) > 0));
    }
}
