<?php
namespace Violet\VioletConnect\Model\ResourceModel;

use Violet\VioletConnect\Api\VioletGuestShippingInformationRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\QuoteRepository;
use Magento\Framework\Exception\InputException;
use Psr\Log\LoggerInterface;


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
        $shippingAddress=$quote->getShippingAddress();
        $shippingAddress->setCollectShippingRates(true)
                        ->collectShippingRates()
                        ->setShippingMethod($shippingMethod); //shipping method

        if ($shippingPrice !== null) {
            $this->applyShippingPriceToRate($quote, $shippingAddress, $shippingMethod, $shippingPrice);
        }

        $quote->setPaymentMethod('violet'); //payment method

        // compose and apply custom shipping info if any exists
        $quote->setExtShippingInfo($this->composeExtShippingInfo($addressInformation));

        $quote->save();

        // // Collect Totals & Save Quote
        $quote->collectTotals()->save();

         return $quote;
    }

    /**
     * Put the shipping price Violet sends on the selected shipping rate, so that Magento treats
     * it exactly as it treats a carrier's own rate price: in the store's shipping-price basis
     * (Tax > Calculation Settings > Shipping Prices), in base currency, and taxed with the
     * shipping tax class and the destination's rates. Magento computes every total from it.
     *
     * Relies on Magento core (the same in 2.4.6 to 2.4.9 and 2.4-develop):
     * - Quote\Model\Quote\Address\Total\Shipping::collect() sets shipping_amount and
     *   base_shipping_amount from the selected rate's getPrice().
     * - Quote\Model\Quote\Address::collectShippingRates() returns early while
     *   collect_shipping_rates is off (collectShippingRates() above turns it off), so the stored
     *   rate keeps this price through every later totals pass: Payment::importData() and
     *   QuoteManagement::placeOrder() in VioletGuestCartRepository::placeOrder().
     * - Tax\Model\Sales\Total\Quote\CommonTaxCollector::getShippingDataObject() and
     *   processShippingTaxInfo() split it into shipping excl./incl. tax and shipping tax.
     *
     * @param Quote $quote
     * @param Address $shippingAddress
     * @param string $shippingMethod carrier_method code
     * @param float|string $shippingPrice
     * @return void
     */
    private function applyShippingPriceToRate(Quote $quote, Address $shippingAddress, $shippingMethod, $shippingPrice)
    {
        foreach ($shippingAddress->getAllShippingRates() as $rate) {
            if ($rate->getCode() === $shippingMethod) {
                $rate->setPrice((float) $shippingPrice);
                return;
            }
        }

        // No rate for the selected method: Magento refuses to place the order
        // ("The shipping method is missing"), as it did before this price was applied here.
        $this->logger->warning(
            'Violet shipping-information: no shipping rate for the selected method, shipping price not applied (quoteId='
            . $quote->getId() . ', method=' . $shippingMethod . ')'
        );
    }


    /**
     * The shipping price is applied to the selected rate (applyShippingPriceToRate), so only the
     * description is stored. BeforeSalesOrderPlaced applies it to the order.
     *
     * @param VioletShippingInformation $addressInformation
     */
    private function composeExtShippingInfo(\Violet\VioletConnect\Model\Data\VioletShippingInformation $addressInformation) {
        if (!$this->addressHasShippingDescription($addressInformation)) return null;

        return json_encode(["shipping_description" => $addressInformation->getShippingMethodDescription()]);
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
