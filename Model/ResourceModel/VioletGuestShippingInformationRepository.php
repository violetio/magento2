<?php
namespace Violet\VioletConnect\Model\ResourceModel;

use Violet\VioletConnect\Api\VioletGuestShippingInformationRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteRepository;
use Magento\Framework\Exception\InputException;
use Psr\Log\LoggerInterface;
use Violet\VioletConnect\Model\Quote\VioletShippingRate;
use Magento\Quote\Model\Cart\ShippingMethodConverter;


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
     * @var ShippingMethodConverter
     */
    private $shippingMethodConverter;


    /**
     * @param CartRepositoryInterface $quoteRepository
     * @param QuoteIdMaskFactory $quoteIdMaskFactory
     * @param \Violet\VioletConnect\Model\Security\PriceGuard $priceGuard
     * @param LoggerInterface $logger
     * @param ShippingMethodConverter $shippingMethodConverter
     */
    public function __construct(
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Magento\Quote\Model\QuoteIdMaskFactory $quoteIdMaskFactory,
        \Violet\VioletConnect\Model\Security\PriceGuard $priceGuard,
        LoggerInterface $logger,
        ShippingMethodConverter $shippingMethodConverter
    ) {
        $this->quoteRepository = $quoteRepository;
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->priceGuard = $priceGuard;
        $this->logger = $logger;
        $this->shippingMethodConverter = $shippingMethodConverter;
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
        $description = $this->addressHasShippingDescription($addressInformation)
            ? $addressInformation->getShippingMethodDescription()
            : null;

        // Collect Magento's own rates first (any earlier Violet price is dropped here).
        $quote->setExtShippingInfo(VioletShippingRate::compose($shippingMethod, null, $description));
        $shippingAddress=$quote->getShippingAddress();
        $shippingAddress->setCollectShippingRates(true)
                        ->collectShippingRates()
                        ->setShippingMethod($shippingMethod); //shipping method

        if ($shippingPrice !== null) {
            $rate = $this->findLiveRate($shippingAddress, $shippingMethod);
            if (!$rate) {
                // Magento refuses to place the order ("The shipping method is missing"), as before.
                $this->logger->warning(
                    'Violet shipping-information: no shipping rate for the selected method, shipping price not applied (quoteId='
                    . $quote->getId() . ', method=' . $shippingMethod . ')'
                );
            } elseif (!$this->isMagentoQuote($rate, $quote, $shippingPrice)) {
                // Violet chose its own price: keep it for the selected method and rebuild the rates.
                // The ApplyVioletShippingPrice plugin gives it to that method's rate whenever Magento
                // builds the rates, here and on any later rebuild, and Magento computes every total
                // from it, reading it in the store's shipping-price basis.
                $quote->setExtShippingInfo(VioletShippingRate::compose($shippingMethod, $shippingPrice, $description));
                $shippingAddress->setCollectShippingRates(true)
                                ->collectShippingRates()
                                ->setShippingMethod($shippingMethod);
            }
        }

        $quote->setPaymentMethod('violet'); //payment method

        $quote->save();

        // // Collect Totals & Save Quote
        $quote->collectTotals()->save();

         return $quote;
    }

    /**
     * The address's current (not deleted) rate for the method, if any.
     *
     * @param \Magento\Quote\Model\Quote\Address $shippingAddress
     * @param string $shippingMethod
     * @return \Magento\Quote\Model\Quote\Address\Rate|null
     */
    private function findLiveRate($shippingAddress, $shippingMethod)
    {
        foreach ($shippingAddress->getAllShippingRates() as $rate) {
            if ($rate->getCode() === $shippingMethod) {
                return $rate;
            }
        }
        return null;
    }

    /**
     * Whether Violet's price is Magento's own quote for this rate and address.
     *
     * Violet prices Magento shipping methods from Magento's own quote, worked out by this same
     * converter (the estimate-shipping-methods route): it shows and sends back price_incl_tax for
     * the shopper's address, and picks methods by amount (the rate price). price_incl_tax is not the
     * store's shipping-price basis when shipping prices are entered excluding tax or tax differs by
     * destination. When Violet's price is one of those figures, Magento's rate is kept as it is, so
     * the order matches Magento's own checkout.
     *
     * The converter gives amount and price_incl_tax in the quote (display) currency, and the rate's
     * own price as base_amount in the store's base currency. On a store that displays another
     * currency than its base, Violet may send either: the checkout path sends Magento's quote back
     * as given, and direct orders send a figure in the base currency. So both are matched, with
     * price_incl_tax brought to the base currency at Magento's own ratio (base_amount / amount).
     *
     * price_excl_tax is not matched: Violet never sends it, and on a store whose shipping prices
     * include tax a Violet price equal to it is Violet's own, tax-inclusive price.
     *
     * @param \Magento\Quote\Model\Quote\Address\Rate $rate
     * @param \Magento\Quote\Model\Quote $quote
     * @param float|string $price
     * @return bool
     */
    private function isMagentoQuote($rate, $quote, $price)
    {
        $method = $this->shippingMethodConverter->modelToDataObject($rate, $quote->getQuoteCurrencyCode());
        $amount = $method->getAmount();
        $inclTax = $method->getPriceInclTax();
        $baseAmount = $method->getBaseAmount();
        $quoted = [$amount, $inclTax, $baseAmount];
        if ($inclTax !== null && $baseAmount !== null && $amount !== null && (float) $amount > 0) {
            $quoted[] = (float) $inclTax * (float) $baseAmount / (float) $amount;
        }
        foreach ($quoted as $figure) {
            if ($figure !== null && abs((float) $figure - (float) $price) < 0.005) {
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
