<?php
namespace Violet\VioletConnect\Api;

/**
 * Interface VioletOrderCommentRepositoryInterface
 *
 * Adds a private comment to an order without touching anything else on the order.
 *
 * @since 1.4.8
 */
interface VioletOrderCommentRepositoryInterface
{
    /**
     * Add a private comment to an order, once per order and entity name.
     *
     * The comment is stored with the order's own current status and is not touched by the order's state or
     * status. It is hidden from the storefront and no email is sent. If the order already has a comment with the
     * same entity name, nothing is added.
     *
     * @param int $orderId The order's entity id.
     * @param string $comment The comment text.
     * @param string $entityName A name that tags the comment, at most 32 characters, for example violet_duties.
     * @return bool True when the comment was added, false when the order already has a comment with this entity name.
     * @throws \Magento\Framework\Exception\InputException The comment or the entity name is not valid.
     * @throws \Magento\Framework\Exception\NoSuchEntityException The order does not exist.
     */
    public function addPrivateComment($orderId, $comment, $entityName);
}
