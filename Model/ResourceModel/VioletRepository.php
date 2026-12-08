<?php
namespace Violet\VioletConnect\Model\ResourceModel;

use Violet\VioletConnect\Api\VioletRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnectionFactory;
use Violet\VioletConnect\Model\Data\VioletConfiguration;
use Violet\VioletConnect\Model\Data\StoreAdmin;

/**
 * Violet VioletRepositoryInterface
 *
 * @author     Rhen Zabel <rhen@violet.io>
 * @copyright  2018 Violet.io, Inc.
 * @since      1.0.1
 */
class VioletRepository implements VioletRepositoryInterface
{

    /**
     * @var LoggerInterface
     */
    private $logger;
    /**
     * @var ProductRepository
     */
    private $productRepository;
    /**
     * @var Status
     */
    private $productStatus;
    /**
     * @var Visibility
     */
    private $productVisibility;
    /**
     * @var CollectionFactory
     */
    private $productCollectionFactory;
    /**
     * @var VioletEntityFactory
     */
    private $violetEntityFactory;
    /**
     * @var EncryptorInterface
     */
    private $encryptor;
    /**
     * @var \Magento\Framework\App\ResourceConnection
     */
    private $resourceConnection;
    /**
     * @var \Magento\ConfigurableProduct\Model\Product\Type\Configurable
     */
    private $configurableType;
    /**
     * @var \Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\ConfigurableFactory
     */
    private $configurableResourceFactory;
    /**
     * @var \Magento\Catalog\Model\ProductFactory
     */
    private $productFactory;
    /**
     * @var \Magento\Sales\Api\ShipmentRepositoryInterface
     */
    private $shipmentRepository;
    /**
     * @var \Magento\Framework\Api\SearchCriteriaBuilder
     */
    private $searchCriteriaBuilder;

    /**
     * @param \Psr\Log\LoggerInterface $logger
     * @param \Magento\Catalog\Model\ProductRepository $productRepository
     * @param \Magento\Catalog\Model\Product\Attribute\Source\Status $productStatus
     * @param \Magento\Catalog\Model\Product\Visibility $productVisibility
     * @param \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $productCollectionFactory
     * @param \Violet\VioletConnect\Model\VioletEntityFactory $violetEntityFactory
     * @param \Magento\Framework\Encryption\EncryptorInterface $encryptor
     * @param \Magento\Framework\App\ResourceConnection $resourceConnection
     * @param \Magento\ConfigurableProduct\Model\Product\Type\Configurable $configurableType
     * @param \Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\ConfigurableFactory $configurableResourceFactory
     * @param \Magento\Catalog\Model\ProductFactory $productFactory
     * @param \Magento\Sales\Api\ShipmentRepositoryInterface $shipmentRepository
     * @param \Magento\Framework\Api\SearchCriteriaBuilder $searchCriteriaBuilder
     */
    public function __construct(
        \Psr\Log\LoggerInterface $logger,
        \Magento\Catalog\Model\ProductRepository $productRepository,
        \Magento\Catalog\Model\Product\Attribute\Source\Status $productStatus,
        \Magento\Catalog\Model\Product\Visibility $productVisibility,
        \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $productCollectionFactory,
        \Violet\VioletConnect\Model\VioletEntityFactory $violetEntityFactory,
        \Magento\Framework\Encryption\EncryptorInterface $encryptor,
        \Magento\Framework\App\ResourceConnection $resourceConnection,
        \Magento\ConfigurableProduct\Model\Product\Type\Configurable $configurableType,
        \Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\ConfigurableFactory $configurableResourceFactory,
        \Magento\Catalog\Model\ProductFactory $productFactory,
        \Magento\Sales\Api\ShipmentRepositoryInterface $shipmentRepository,
        \Magento\Framework\Api\SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
        $this->logger = $logger;
        $this->productRepository = $productRepository;
        $this->productStatus = $productStatus;
        $this->productVisibility = $productVisibility;
        $this->productCollectionFactory = $productCollectionFactory;
        $this->violetEntityFactory = $violetEntityFactory;
        $this->encryptor = $encryptor;
        $this->resourceConnection = $resourceConnection;
        $this->configurableType = $configurableType;
        $this->configurableResourceFactory = $configurableResourceFactory;
        $this->productFactory = $productFactory;
        $this->shipmentRepository = $shipmentRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
    }

    /**
     * counts visible skus
     *
     * @api
     * 
     * @param string $dateUpdatedFrom
     *
     * @return int
     */
    public function skuCount($dateUpdatedFrom = null)
    {
        $pCol = $this->productCollectionFactory->create();
        $pCol->joinAttribute('status', 'catalog_product/status', 'entity_id', null, 'inner');
        $pCol->joinAttribute('visibility', 'catalog_product/visibility', 'entity_id', null, 'inner');
        $pCol->addAttributeToFilter('status', ['in' => $this->productStatus->getVisibleStatusIds()])
        ->addAttributeToFilter('visibility', ['in' => $this->productVisibility->getVisibleInSiteIds()]);

        if(!empty($dateUpdatedFrom)) {
            $fromDate = date('Y-m-d H:i:s', $dateUpdatedFrom);
            $pCol->addAttributeToFilter('updated_at', ['gteq' => $fromDate]);
        }

        return $pCol->getSize();
    }

    /**
     * gets visible skus
     *
     * @api
     *
     * @param int $page
     * @param int $pageSize
     * @param string $dateUpdatedFrom
     *
     * @return Magento\Catalog\Api\Data\ProductInterface[]
     */
    public function skus($page, $pageSize, $dateUpdatedFrom = null)
    {
        if ($page === null) {
            $page = 1;
        }
        if ($pageSize === null) {
            $pageSize = 20;
        }
        if ($pageSize > 50) {
            $pageSize = 50;
        }

        $products = [];

        $pCol = $this->productCollectionFactory->create();
        $pCol->joinAttribute('status', 'catalog_product/status', 'entity_id', null, 'inner');
        $pCol->joinAttribute('visibility', 'catalog_product/visibility', 'entity_id', null, 'inner');
        $pCol->addAttributeToFilter('status', ['in' => $this->productStatus->getVisibleStatusIds()])
        ->addAttributeToFilter('visibility', ['in' => $this->productVisibility->getVisibleInSiteIds()]);
        
        if(!empty($dateUpdatedFrom)) {
            $fromDate = date('Y-m-d H:i:s', $dateUpdatedFrom);
            $pCol->addAttributeToFilter('updated_at', ['gteq' => $fromDate]);
        }
        
        $pCol->setPageSize($pageSize)->setCurPage($page)->load();

        foreach ($pCol as $p) {
            $products[] = $this->loadProduct($p->getSku());
        }

        return $products;
    }

    /**
     * gets sku children
     *
     * @api
     *
     * @param string $sku
     *
     * @return Magento\Catalog\Api\Data\ProductInterface[]
     */
    public function skuChildren($sku)
    {
        $products = [];

        $product = $this->productRepository->get($sku);
        $childProducts = $this->configurableType->getUsedProducts($product);

        foreach ($childProducts as $childProduct) {
            $products[] = $this->loadProduct($childProduct->getSku());
        }

        return $products;
    }

    /**
     * gets sku parent
     *
     * @api
     *
     * @param string $sku
     *
     * @return Magento\Catalog\Api\Data\ProductInterface
     */
    public function skuParent($sku)
    {
        $childProduct = $this->loadProduct($sku);

        $parentProductIds = $this->configurableResourceFactory->create()
            ->getParentIdsByChild($childProduct->getId());

        // if parents exist
        if (!empty($parentProductIds)) {
            $parentProduct = $this->productFactory->create()->load($parentProductIds[0]);
            return $this->loadProduct($parentProduct->getSku());
        } else {
            return $childProduct;
        }
    }

    /**
     * get shipments of order
     *
     * @api
     *
     * @param int $orderId
     *
     * @return Magento\Sales\Api\Data\ShipmentInterface[]
     */
    public function orderShipments($orderId)
    {
        try {
            $searchCriteria = $this->searchCriteriaBuilder->addFilter('order_id', $orderId)->create();
            $shipments = $this->shipmentRepository->getList($searchCriteria);
            return $shipments->getItems();
        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage());
            return null;
        }
    }

    /**
     * @api
     *
     * @return \Violet\VioletConnect\Model\Data\StoreAdmin
     */
    public function storeAdmin()
    {
        try {
            $connection = $this->resourceConnection->getConnection();
            $tableName = $this->resourceConnection->getTableName('admin_user');

            $select = $connection->select()
                ->from($tableName, ['email', 'firstname', 'lastname'])
                ->where('is_active = ?', 1)
                ->limit(1);
            $adminResult = $connection->fetchRow($select);

            if (!$adminResult) {
                return null;
            }

            $admin = new StoreAdmin();
            $admin->setEmailAddress($adminResult['email']);
            $admin->setFirstName($adminResult['firstname']);
            $admin->setLastName($adminResult['lastname']);

            return $admin;

        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage());
            return null;
        }
    }

    /**
     * @api
     * 
     * @param \Violet\VioletConnect\Model\Data\VioletConfiguration $config
     *
     * @return \Violet\VioletConnect\Model\Data\VioletConfiguration
     */
    public function violetConfiguration($configuration)
    {
        try {
            // load existing violet entity
            $violetEntityModel = $this->violetEntityFactory->create();
            $violetEntity = $violetEntityModel->load(1);

            if (!empty($configuration->getMerchantId())) {
                $violetEntity->setMerchantId($configuration->getMerchantId());
            }

            if (!empty($configuration->getToken())) {
                $violetEntity->setToken($this->encryptor->encrypt($configuration->getToken()));
            }

            if (!is_null($configuration->getProductUpdateWebhooksEnabled())) {
                $violetEntity->setProductUpdateWebhooksEnabled($configuration->getProductUpdateWebhooksEnabled());
            }

            if (!is_null($configuration->getProductDeleteWebhooksEnabled())) {
                $violetEntity->setProductDeleteWebhooksEnabled($configuration->getProductDeleteWebhooksEnabled());
            }

            if (!is_null($configuration->getOrderWebhooksEnabled())) {
                $violetEntity->setOrderWebhooksEnabled($configuration->getOrderWebhooksEnabled());
            }

            $violetEntity->save();

            $configRes = new VioletConfiguration();
            $configRes->setMerchantId($violetEntity->getMerchantId());
            $configRes->setToken($violetEntity->getToken());
            $configRes->setProductUpdateWebhooksEnabled($violetEntity->getProductUpdateWebhooksEnabled());
            $configRes->setProductDeleteWebhooksEnabled($violetEntity->getProductDeleteWebhooksEnabled());
            $configRes->setOrderWebhooksEnabled($violetEntity->getOrderWebhooksEnabled());
            return $configRes;

        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage());
            return null;
        }
    }

    /**
     * @api
     *
     * @return \Violet\VioletConnect\Model\Data\VioletConfiguration
     */
    public function getVioletConfiguration()
    {
        try {
            // load existing violet entity
            $violetEntityModel = $this->violetEntityFactory->create();
            $violetEntity = $violetEntityModel->load(1);

            $configRes = new VioletConfiguration();
            $configRes->setMerchantId($violetEntity->getMerchantId());
            $configRes->setToken($violetEntity->getToken());
            $configRes->setProductUpdateWebhooksEnabled($violetEntity->getProductUpdateWebhooksEnabled());
            $configRes->setProductDeleteWebhooksEnabled($violetEntity->getProductDeleteWebhooksEnabled());
            $configRes->setOrderWebhooksEnabled($violetEntity->getOrderWebhooksEnabled());
            return $configRes;

        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage());
            return null;
        }
    }

    /**
     * @return Magento\Catalog\Api\Data\ProductInterface
     */
    private function loadProduct($skuId)
    {
        return $this->productRepository->get($skuId);
    }
}