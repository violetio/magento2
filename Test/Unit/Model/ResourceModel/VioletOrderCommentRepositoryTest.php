<?php
namespace Violet\VioletConnect\Test\Unit\Model\ResourceModel;

use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Status\History;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Violet\VioletConnect\Model\ResourceModel\VioletOrderCommentRepository;

/**
 * Unit tests for the private order comment service.
 *
 * What the order's status and state do on a real store is checked against local Magento 2.4.6 and 2.4.9 stores,
 * because Order::addCommentToStatusHistory() and the order resource's state handler are Magento's own code. These
 * tests pin down what this service asks of Magento: it takes the order's own status, saves only the comment row and
 * never the order, and never touches the order's status or state.
 *
 * Written to run on PHPUnit 9 (Magento 2.4.6) and 12 (2.4.9): no data providers and no withConsecutive().
 * PHPUnit 9 ignores the attribute below, and so does PHP 7.4: it has no attributes and reads `#[...]` as a comment.
 */
#[AllowMockObjectsWithoutExpectations]
class VioletOrderCommentRepositoryTest extends TestCase
{
    private const ORDER_ID = 42;

    /** @var OrderRepositoryInterface|MockObject */
    private $orderRepository;
    /** @var OrderStatusHistoryRepositoryInterface|MockObject */
    private $historyRepository;
    /** @var LockManagerInterface|MockObject */
    private $lockManager;
    /** @var LoggerInterface|MockObject */
    private $logger;
    /** @var VioletOrderCommentRepository */
    private $service;

    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->historyRepository = $this->createMock(OrderStatusHistoryRepositoryInterface::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->service = new VioletOrderCommentRepository(
            $this->orderRepository,
            $this->historyRepository,
            $this->lockManager,
            $this->logger
        );
    }

    public function testAddsAPrivateCommentWithTheOrdersOwnStatusAndSavesOnlyTheComment()
    {
        $this->lockIsFree();
        $history = $this->createMock(History::class);
        $order = $this->orderWithComments([]);

        // addCommentToStatusHistory gets the comment and no status ($status stays false, so the comment takes the
        // order's own status and moves nothing), and the comment is not visible on the storefront
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->willReturnCallback(function (...$args) use ($history) {
                $this->assertSame('Duties: 12.34 EUR', $args[0]);
                $this->assertFalse($args[1] ?? false, 'no status passed');
                $this->assertFalse($args[2] ?? false, 'not visible on the storefront');
                return $history;
            });
        // the order's status and state are never written, and the order itself is never saved
        $order->expects($this->never())->method('setStatus');
        $order->expects($this->never())->method('setState');
        $order->expects($this->never())->method('save');
        $this->orderRepository->expects($this->never())->method('save');
        $this->orderRepository->expects($this->once())->method('get')->with(self::ORDER_ID)->willReturn($order);

        // tagged with the entity name, private, nobody notified
        $history->expects($this->once())->method('setEntityName')->with('violet_duties');
        $history->expects($this->once())->method('setIsCustomerNotified')->with(false);
        $history->expects($this->once())->method('setIsVisibleOnFront')->with(false);

        // only the comment row is saved
        $this->historyRepository->expects($this->once())->method('save')->with($this->identicalTo($history));

        $this->assertTrue($this->service->addPrivateComment(self::ORDER_ID, 'Duties: 12.34 EUR', 'violet_duties'));
    }

    public function testAddsNothingWhenTheOrderAlreadyHasACommentWithThatEntityName()
    {
        $this->lockIsFree();
        $order = $this->orderWithComments(['order', 'violet_duties']);
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->orderRepository->method('get')->willReturn($order);
        $this->orderRepository->expects($this->never())->method('save');
        $this->historyRepository->expects($this->never())->method('save');

        $this->assertFalse($this->service->addPrivateComment(self::ORDER_ID, 'Duties: 12.34 EUR', 'violet_duties'));
    }

    public function testOrdinaryCommentsAndOtherEntityNamesAreNotDuplicates()
    {
        $this->lockIsFree();
        // 'order' tags every ordinary comment; 'violet_note' is another Violet comment
        $order = $this->orderWithComments(['order', 'violet_note', 'Violet_Duties']);
        $history = $this->createMock(History::class);
        $order->expects($this->once())->method('addCommentToStatusHistory')->willReturn($history);
        $this->orderRepository->method('get')->willReturn($order);
        $this->historyRepository->expects($this->once())->method('save');

        $this->assertTrue($this->service->addPrivateComment(self::ORDER_ID, 'Duties', 'violet_duties'));
    }

    public function testAnUnknownOrderIsNotFoundAndTheLockIsReleased()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->lockManager->expects($this->once())->method('unlock');
        $this->orderRepository->method('get')->willThrowException(new NoSuchEntityException(__('Not found')));
        $this->historyRepository->expects($this->never())->method('save');

        $this->expectException(NoSuchEntityException::class);
        $this->service->addPrivateComment(self::ORDER_ID, 'Duties', 'violet_duties');
    }

    public function testAFailureToSaveAnswers500NotARetryProof400AndTheLockIsReleased()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->lockManager->expects($this->once())->method('unlock');
        $order = $this->orderWithComments([]);
        $order->method('addCommentToStatusHistory')->willReturn($this->createMock(History::class));
        $this->orderRepository->method('get')->willReturn($order);
        $this->historyRepository->method('save')
            ->willThrowException(new CouldNotSaveException(__('Could not save'), new \RuntimeException('deadlock')));
        // logged with the order id and the entity name, without the underlying message
        $this->logger->expects($this->once())->method('error')->with($this->callback(function ($message) {
            return strpos($message, 'order ' . self::ORDER_ID) !== false
                && strpos($message, 'violet_duties') !== false
                && strpos($message, 'RuntimeException') !== false
                && strpos($message, 'deadlock') === false;
        }));

        try {
            $this->service->addPrivateComment(self::ORDER_ID, 'Duties', 'violet_duties');
            $this->fail('Expected an error');
        } catch (WebapiException $e) {
            // Magento's own CouldNotSaveException would be answered with 400, which callers do not retry
            $this->assertSame(WebapiException::HTTP_INTERNAL_ERROR, $e->getHttpCode());
        }
    }

    public function testLocksPerOrderAndEntityNameSoAConcurrentRetryCannotAddASecondComment()
    {
        $names = [];
        $this->lockManager->expects($this->exactly(2))->method('lock')
            ->willReturnCallback(function ($name, $timeout) use (&$names) {
                $names[] = $name;
                $this->assertGreaterThan(0, $timeout);
                return true;
            });
        $this->lockManager->expects($this->exactly(2))->method('unlock');
        $order = $this->orderWithComments([]);
        $order->method('addCommentToStatusHistory')->willReturn($this->createMock(History::class));
        $this->orderRepository->method('get')->willReturn($order);

        $this->service->addPrivateComment(self::ORDER_ID, 'Duties', 'violet_duties');
        $this->service->addPrivateComment(self::ORDER_ID + 1, 'Duties', 'violet_duties');

        $this->assertCount(2, array_unique($names), 'each order has its own lock');
        $this->assertStringContainsString((string) self::ORDER_ID, $names[0]);
        $this->assertLessThanOrEqual(64, strlen($names[0]), 'MySQL lock names are at most 64 characters');
    }

    public function testFailsWithoutAddingWhenAnotherRequestHoldsTheLock()
    {
        $this->lockManager->method('lock')->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->orderRepository->expects($this->never())->method('get');
        $this->historyRepository->expects($this->never())->method('save');

        try {
            $this->service->addPrivateComment(self::ORDER_ID, 'Duties', 'violet_duties');
            $this->fail('Expected an error');
        } catch (WebapiException $e) {
            $this->assertSame(WebapiException::HTTP_INTERNAL_ERROR, $e->getHttpCode());
        }
    }

    public function testRejectsInvalidInputBeforeTouchingTheOrder()
    {
        $this->lockManager->expects($this->never())->method('lock');
        $this->orderRepository->expects($this->never())->method('get');
        $this->historyRepository->expects($this->never())->method('save');

        $cases = [
            'empty comment' => ['', 'violet_duties'],
            'blank comment' => ["  \n ", 'violet_duties'],
            'comment is not text' => [['x'], 'violet_duties'],
            'comment over 65,535 bytes' => [str_repeat('a', 65536), 'violet_duties'],
            'empty entity name' => ['Duties', ''],
            'blank entity name' => ['Duties', '   '],
            'entity name is not text' => ['Duties', 5],
            'entity name over 32 characters' => ['Duties', str_repeat('n', 33)],
            "reserved entity name 'order'" => ['Duties', 'order'],
            "reserved entity name 'Invoice'" => ['Duties', 'Invoice'],
            "reserved entity name 'SHIPMENT'" => ['Duties', 'SHIPMENT'],
            "reserved entity name 'creditmemo'" => ['Duties', 'creditmemo'],
        ];
        foreach ($cases as $label => [$comment, $entityName]) {
            try {
                $this->service->addPrivateComment(self::ORDER_ID, $comment, $entityName);
                $this->fail('Expected InputException for ' . $label);
            } catch (InputException $e) {
                $this->assertTrue($e->wasErrorAdded(), $label);
            }
        }
    }

    public function testAcceptsAnEntityNameOfExactly32Characters()
    {
        $this->lockIsFree();
        $order = $this->orderWithComments([]);
        $order->method('addCommentToStatusHistory')->willReturn($this->createMock(History::class));
        $this->orderRepository->method('get')->willReturn($order);

        $this->assertTrue($this->service->addPrivateComment(self::ORDER_ID, 'Duties', str_repeat('n', 32)));
    }

    private function lockIsFree(): void
    {
        $this->lockManager->expects($this->once())->method('lock')->willReturn(true);
        $this->lockManager->expects($this->once())->method('unlock');
    }

    /**
     * An order whose existing comments carry the given entity names.
     *
     * @param string[] $entityNames
     * @return Order|MockObject
     */
    private function orderWithComments(array $entityNames)
    {
        $existing = [];
        foreach ($entityNames as $name) {
            $comment = $this->createStub(History::class);
            $comment->method('getEntityName')->willReturn($name);
            $existing[] = $comment;
        }
        $order = $this->createMock(Order::class);
        $order->method('getStatusHistoryCollection')->willReturn(new \ArrayIterator($existing));
        return $order;
    }
}
