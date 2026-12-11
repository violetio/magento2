<?php
namespace Violet\VioletConnect\Model\ResourceModel;

use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Psr\Log\LoggerInterface;
use Violet\VioletConnect\Api\VioletOrderCommentRepositoryInterface;

/**
 * Violet VioletOrderCommentRepository
 *
 * Adds a private comment to an order and leaves the order alone.
 *
 * Magento's own comment route (POST /V1/orders/:id/comments, `OrderManagementInterface::addComment`) is not safe
 * for this before 2.4.7: it writes the comment's status onto the order, and a comment without a status sets the
 * order's status to null (Magento AC-1342), which drops the order from the admin grid.
 *
 * The comment is created through `Order::addCommentToStatusHistory()` with no status, so it takes the order's own
 * status, and only that history row is saved. The order is never saved. Saving it (the way Magento's admin
 * comment does) runs the order resource's state handler (`ResourceModel\Order::save()`), which moves an order on
 * every save when its quantities and totals say it should be complete or closed. On local 2.4.6-p15 and 2.4.9
 * stores that moved a complete order with nothing paid to closed, and a fully shipped order still in processing to
 * complete. It also fires the `sales_order_save_*` events and refreshes the order's grid row. Saving the history
 * row alone cannot change the order's status, state or anything else on it.
 *
 * A comment is added once per order and entity name. A lock closes the gap between the check and the insert, so a
 * retry that arrives while the first request is still running cannot add a second one.
 *
 * @copyright  2026 Violet.io, Inc.
 * @since      1.4.8
 */
class VioletOrderCommentRepository implements VioletOrderCommentRepositoryInterface
{
    /**
     * `sales_order_status_history.entity_name` is varchar(32).
     */
    private const ENTITY_NAME_MAX_LENGTH = 32;

    /**
     * `sales_order_status_history.comment` is text: 65,535 bytes.
     */
    private const COMMENT_MAX_BYTES = 65535;

    /**
     * Entity names Magento uses itself. 'order' tags every ordinary order comment, so using it here would make
     * every order that has a comment look like it already has this one.
     */
    private const RESERVED_ENTITY_NAMES = ['order', 'invoice', 'shipment', 'creditmemo'];

    /**
     * Seconds to wait for another request that is adding the same comment to the same order.
     */
    private const LOCK_TIMEOUT = 10;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;
    /**
     * @var OrderStatusHistoryRepositoryInterface
     */
    private $historyRepository;
    /**
     * @var LockManagerInterface
     */
    private $lockManager;
    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderStatusHistoryRepositoryInterface $historyRepository
     * @param LockManagerInterface $lockManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        \Magento\Sales\Api\OrderStatusHistoryRepositoryInterface $historyRepository,
        \Magento\Framework\Lock\LockManagerInterface $lockManager,
        \Psr\Log\LoggerInterface $logger
    ) {
        $this->orderRepository = $orderRepository;
        $this->historyRepository = $historyRepository;
        $this->lockManager = $lockManager;
        $this->logger = $logger;
    }

    /**
     * @inheritdoc
     */
    public function addPrivateComment($orderId, $comment, $entityName)
    {
        $this->validate($comment, $entityName);

        // A retry that arrives while the first request is still running must not add a second comment.
        $lockName = 'violet_order_comment_' . (int) $orderId . '_' . substr(hash('sha256', $entityName), 0, 32);
        if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
            throw new WebapiException(
                __('Another request is adding this comment to the order. Try again.'),
                0,
                WebapiException::HTTP_INTERNAL_ERROR
            );
        }

        try {
            return $this->addOnce($orderId, $comment, $entityName);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    /**
     * Add the comment unless the order already has one with this entity name. The caller holds the lock.
     *
     * @param int $orderId
     * @param string $comment
     * @param string $entityName
     * @return bool
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     * @throws WebapiException
     */
    private function addOnce($orderId, $comment, $entityName)
    {
        // an unknown id answers 404
        $order = $this->orderRepository->get($orderId);

        // once per order and entity name. The collection is read from the database here, after the lock is held.
        foreach ($order->getStatusHistoryCollection() as $existing) {
            if ($existing->getEntityName() === $entityName) {
                return false;
            }
        }

        // $status defaults to false: the comment takes the order's own status
        $history = $order->addCommentToStatusHistory($comment);
        $history->setEntityName($entityName);
        $history->setIsCustomerNotified(false);
        $history->setIsVisibleOnFront(false);

        // Save the comment only. See the class comment for why the order itself is not saved.
        try {
            $this->historyRepository->save($history);
        } catch (CouldNotSaveException $e) {
            // Magento's repository wraps every failure in an exception the webapi answers with 400, which tells the
            // caller not to retry. The comment was valid; this is on the server, so answer 500. Log ids and where
            // it failed, not the message.
            $cause = $e->getPrevious() ?: $e;
            $this->logger->error(
                'Violet: could not add a private comment to order ' . (int) $orderId
                . ' (entityName=' . $entityName . ', exception=' . get_class($cause)
                . ' at ' . basename($cause->getFile()) . ':' . $cause->getLine() . ')'
            );
            throw new WebapiException(
                __('The comment could not be added to the order.'),
                0,
                WebapiException::HTTP_INTERNAL_ERROR
            );
        }

        return true;
    }

    /**
     * Check the caller's input.
     *
     * @param mixed $comment
     * @param mixed $entityName
     * @throws InputException
     */
    private function validate($comment, $entityName)
    {
        $exception = new InputException();

        if (!is_string($comment) || trim($comment) === '') {
            $exception->addError(__('"%fieldName" is required. Enter and try again.', ['fieldName' => 'comment']));
        } elseif (strlen($comment) > self::COMMENT_MAX_BYTES) {
            $exception->addError(
                __('"%fieldName" is too long. It can have at most %max bytes.', [
                    'fieldName' => 'comment',
                    'max' => self::COMMENT_MAX_BYTES,
                ])
            );
        }

        if (!is_string($entityName) || trim($entityName) === '') {
            $exception->addError(__('"%fieldName" is required. Enter and try again.', ['fieldName' => 'entityName']));
        } elseif (mb_strlen($entityName, 'UTF-8') > self::ENTITY_NAME_MAX_LENGTH) {
            $exception->addError(
                __('"%fieldName" is too long. It can have at most %max characters.', [
                    'fieldName' => 'entityName',
                    'max' => self::ENTITY_NAME_MAX_LENGTH,
                ])
            );
        } elseif (in_array(strtolower($entityName), self::RESERVED_ENTITY_NAMES, true)) {
            $exception->addError(
                __('"%fieldName" cannot be %value. Magento uses that name itself.', [
                    'fieldName' => 'entityName',
                    'value' => $entityName,
                ])
            );
        }

        if ($exception->wasErrorAdded()) {
            throw $exception;
        }
    }
}
