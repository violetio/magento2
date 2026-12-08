<?php
namespace Violet\VioletConnect\Model\ResourceModel;

use Violet\VioletConnect\Api\VioletGuestCartItemRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteRepository;
use Magento\Framework\Exception\InputException;
use Violet\VioletConnect\Model\Quote\VioletItemPrice;

/**
 * Violet VioletGuestCartItemRepository
 *
 * @author     Rhen Zabel <rhen@violet.io>
 * @copyright  2024 Violet.io, Inc.
 * @since      1.2.0
 */
class VioletGuestCartItemRepository implements VioletGuestCartItemRepositoryInterface
{
    /**
     * @var ProductRepository
     */
    private $productRepository;
    /**
     * @var QuoteManagement
     */
    private $quoteManagement;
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
     * @param \Magento\Catalog\Model\ProductRepository $productRepository
     * @param CartRepositoryInterface $quoteRepository
     * @param QuoteIdMaskFactory $quoteIdMaskFactory
     * @param \Violet\VioletConnect\Model\Security\PriceGuard $priceGuard
     */
    public function __construct(
        \Magento\Catalog\Model\ProductRepository $productRepository,
        \Magento\Quote\Model\QuoteManagement $quoteManagement,
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Magento\Quote\Model\QuoteIdMaskFactory $quoteIdMaskFactory,
        \Violet\VioletConnect\Model\Security\PriceGuard $priceGuard
    ) {
        $this->productRepository = $productRepository;
        $this->quoteManagement = $quoteManagement;
        $this->quoteRepository = $quoteRepository;
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->priceGuard = $priceGuard;
    }

    /**
     * @return Magento\Catalog\Api\Data\ProductInterface
     */
    private function loadProduct($skuId)
    {
        return $this->productRepository->get($skuId);
    }

    /**
     * @param Magento\Quote\Api\Data\CartItemInterface $cartItem The item.
     * @return Magento\Quote\Api\Data\CartItemInterface Item.
     */
    public function save($cartItem)
    {
         $cartId = $cartItem->getQuoteId();
         if (!$cartId) {
             throw new InputException(
                 __('"%fieldName" is required. Enter and try again.', ['fieldName' => 'quoteId'])
             );
         }

        $quoteIdMask = $this->quoteIdMaskFactory->create()->load($cartId, 'masked_id');
        $cartItem->setQuoteId($quoteIdMask->getQuoteId());

        // load the quote using the unmasked ID
        $quote = $this->quoteRepository->get($quoteIdMask->getQuoteId());

         // Item prices are not re-frozen here: an item Violet priced keeps the custom price set when
         // it was added (below), and a catalog-priced item keeps catalog pricing. Copying
         // $item->getPrice() into the custom price, as earlier versions did, froze the tax-exclusive
         // figure that CommonTaxCollector::updateItemTaxInfo() leaves in `price`.
         $skuExists = false;
         foreach ($quote->getItems() as $item) {
            if ($item->getSku() == $cartItem->getSku()) {
                $item->setQty(intval($cartItem->getQty()));
                $item->save();
                $skuExists = true;
            }
         }

         // if the SKU does not yet exist in the cart add it
         if (!$skuExists) {

            // load a fresh instance — ProductRepository caches by SKU, and we mutate price below;
            // forceReload=true prevents attacker-chosen prices from bleeding across requests
            $product = $this->productRepository->get($cartItem->getSku(), false, null, true);

            // if a price is provided use this to override the default price
            if ($cartItem->getPrice() !== null) {
                $this->priceGuard->assertItemPrice($cartItem->getPrice(), $product);
                $product->setPrice($cartItem->getPrice());
                $product->setBasePrice($cartItem->getPrice());
                $product->setCustomPrice($cartItem->getPrice());
                $product->setOriginalCustomPrice($cartItem->getPrice());
            }

            // add the product to the quote
            $quoteItem = $quote->addProduct(
                $product,
                intval($cartItem->getQty())
            );

            // keep Violet's price on later requests, which reload the product at its catalog price
            if ($cartItem->getPrice() !== null && $quoteItem instanceof \Magento\Quote\Model\Quote\Item) {
                VioletItemPrice::apply($quoteItem, $cartItem->getPrice());
            }
        }

        // save before collecting totals to prevent custom pricing from be overridden
        $quote->save();

        // Collect Totals & Save Quote
        $quote->collectTotals()->save();

        // return the item that was part of the request
        foreach ($quote->getAllVisibleItems() as $item) {
            if (strcmp($item->getSku(), $cartItem->getSku()) === 0) {
                return $item;
            }
        }
        // fallback - return the first item in the collection if available
        $allItems = $quote->getAllVisibleItems();
        return !empty($allItems) ? $allItems[0] : null;
    }
}