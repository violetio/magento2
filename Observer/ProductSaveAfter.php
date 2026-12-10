<?php
namespace Violet\VioletConnect\Observer;

use Magento\Framework\Event\ObserverInterface;

/**
 * Violet After Product Save Event
 *
 * @copyright  2017 Violet.io, Inc.
 * @since      1.0.1
 */
class ProductSaveAfter implements ObserverInterface
{
    /**
     * @var \Psr\Log\LoggerInterface
     */
    private $logger;
    /**
     * @var \Violet\VioletConnect\Helper\Client
     */
    private $vClient;
    /**
     * @var \Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\ConfigurableFactory
     */
    private $configurableResourceFactory;
    /**
     * @var \Magento\Catalog\Model\ProductFactory
     */
    private $productFactory;

    public function __construct(
        \Psr\Log\LoggerInterface $logger,
        \Violet\VioletConnect\Helper\Client $violetClient,
        \Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\ConfigurableFactory $configurableResourceFactory,
        \Magento\Catalog\Model\ProductFactory $productFactory
    ) {
        $this->logger = $logger;
        $this->vClient = $violetClient;
        $this->configurableResourceFactory = $configurableResourceFactory;
        $this->productFactory = $productFactory;
    }

    /**
     * Observe Product Update
     */
    public function execute(\Magento\Framework\Event\Observer $observer)
    {
        try {
            $mageProduct = $observer->getProduct();
            $productId = $mageProduct->getSku();

            // handle hidden product
            if ($mageProduct->getTypeId() == "simple" && $mageProduct->getVisibility() == 1) {
                $parentProductIds = $this->configurableResourceFactory->create()
                    ->getParentIdsByChild($mageProduct->getId());

                if (!empty($parentProductIds)) {
                    $parentProduct = $this->productFactory->create()->load($parentProductIds[0]);
                    $productId = $parentProduct->getSku();
                }
            }

            $this->vClient->productUpdated($productId);

        } catch (\Exception $e) {
            $this->logger->info("Error notifying Violet of product update: " . $e->getMessage());
        }
    }
}
