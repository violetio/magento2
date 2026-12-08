<?php
namespace Violet\VioletConnect\Model\ResourceModel;

use Violet\VioletConnect\Api\VioletGuestBillingAddressRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteRepository;
use Magento\Quote\Api\BillingAddressManagementInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Validator\EmailAddress as EmailAddressValidator;

/**
 * Violet VioletGuestBillingAddressRepository
 *
 * @author     Rhen Zabel <rhen@violet.io>
 * @copyright  2024 Violet.io, Inc.
 * @since      1.2.0
 */
class VioletGuestBillingAddressRepository implements VioletGuestBillingAddressRepositoryInterface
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
     * @var BillingAddressManagementInterface
     */
    private $billingAddressManagement;
    /**
     * @var QuoteAddressValidator
     */
    protected $addressValidator;
    /**
     * @var EmailAddressValidator
     */
    private $emailValidator;

    /**
     * @param CartRepositoryInterface $quoteRepository
     * @param QuoteIdMaskFactory $quoteIdMaskFactory
     * @param BillingAddressManagementInterface $billingAddressManagement
     * @param QuoteAddressValidator $addressValidator Address validator.
     * @param EmailAddressValidator $emailValidator
     */
    public function __construct(
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Magento\Quote\Model\QuoteIdMaskFactory $quoteIdMaskFactory,
        \Magento\Quote\Api\BillingAddressManagementInterface $billingAddressManagement,
        \Magento\Quote\Model\QuoteAddressValidator $addressValidator,
        EmailAddressValidator $emailValidator
    ) {
        $this->quoteRepository = $quoteRepository;
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->billingAddressManagement = $billingAddressManagement;
        $this->addressValidator = $addressValidator;
        $this->emailValidator = $emailValidator;
    }

    /**
     * Assign a specified billing address to a specified guest cart.
     *
     * @param string $cartId The cart ID.
     * @param \Magento\Quote\Api\Data\AddressInterface $address Billing address data.
     * @param bool $useForShipping
     * @return int Address ID.
     * @throws \Magento\Framework\Exception\NoSuchEntityException The specified guest cart does not exist.
     * @throws \Magento\Framework\Exception\InputException The specified cart ID or address data is not valid.
     */
    public function assign($cartId, \Magento\Quote\Api\Data\AddressInterface $address, $useForShipping = false) {
        if (!$cartId) {
            throw new InputException(
                __('"%fieldName" is required. Enter and try again.', ['fieldName' => 'quoteId'])
            );
        }

        $quoteIdMask = $this->quoteIdMaskFactory->create()->load($cartId, 'masked_id');
        if (!$quoteIdMask->getQuoteId()) {
            throw new NoSuchEntityException(__('No such cart exists.'));
        }

        // load the quote using the unmasked ID
        $quote = $this->quoteRepository->get($quoteIdMask->getQuoteId());

        if (!$quote->getCustomerIsGuest()) {
            throw new InputException(__('Only guest carts are supported by this endpoint.'));
        }

        // extract the items before saving the guest cart
        $items = $quote->getItems();

        // validate the address
        $this->addressValidator->validateForCart($quote, $address);

        // validate the email explicitly before persisting it onto the quote
        $newEmail = $address->getEmail();
        if (!is_string($newEmail) || $newEmail === '' || !$this->emailValidator->isValid($newEmail)) {
            throw new InputException(__('A valid email address is required.'));
        }

        // do not silently replace an email already associated with a quote that has items —
        // that would allow an arbitrary-email-on-cart primitive via the Violet admin token
        $existingEmail = $quote->getCustomerEmail();
        if (is_string($existingEmail) && $existingEmail !== ''
            && strcasecmp($existingEmail, $newEmail) !== 0
            && !empty($items)
        ) {
            throw new InputException(__('Cart is already associated with a different email.'));
        }

        // apply billing address and customer email to quote
        $quote->setBillingAddress($address);
        $quote->setCustomerEmail($newEmail);

        // if requested apply billing address as shipping address
        if ($useForShipping) {
            $quote->setShippingAddress($address);  
        }

        $quote->save();

        // Item prices are left to Magento. Items Violet priced already carry their price as a
        // Magento custom price (set when they were added); catalog-priced items keep catalog
        // pricing, as in Magento's own checkout. Copying $item->getPrice() into the custom price
        // here, as earlier versions did, froze the tax-exclusive figure that
        // CommonTaxCollector::updateItemTaxInfo() leaves in `price`, which Magento then read as
        // tax-inclusive on stores whose catalog prices include tax.

        // // Collect Totals & Save Quote
        $quote->collectTotals()->save();

        return $quote->getBillingAddress()->getId();
    }
}