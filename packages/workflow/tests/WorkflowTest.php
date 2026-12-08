<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Tests;

use BackedEnum;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\PolicyInterface;
use NeoFramework\Core\Auth\PolicyRegistry;
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Events\EventDispatcher;
use NeoFramework\Core\Events\ListenerProvider;
use NeoFramework\Core\Testing\FakeDispatcher;
use NeoFramework\Workflow\Attributes\Transition;
use NeoFramework\Workflow\Events\TransitionCompleted;
use NeoFramework\Workflow\Events\TransitionEntered;
use NeoFramework\Workflow\Events\TransitionGuarded;
use NeoFramework\Workflow\Events\TransitionLeave;
use NeoFramework\Workflow\Exceptions\TransitionNotAllowedException;
use NeoFramework\Workflow\Exceptions\WorkflowException;
use NeoFramework\Workflow\MarkingStoreInterface;
use NeoFramework\Workflow\PropertyMarkingStore;
use NeoFramework\Workflow\TransitionDefinition;
use NeoFramework\Workflow\Workflow;
use NeoFramework\Workflow\WorkflowBuilder;
use NeoFramework\Workflow\WorkflowDefinition;
use NeoFramework\Workflow\WorkflowRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

enum OrderStatus: string
{
    case Draft = 'draft';
    case Paid = 'paid';
    case Shipped = 'shipped';
    case Cancelled = 'cancelled';
}

enum StepCode: int
{
    case Created = 1;
    case Approved = 2;
}

interface OrderSubjectInterface
{
}

final class Order implements OrderSubjectInterface
{
    public OrderStatus $status;

    public function __construct(
        OrderStatus $status = OrderStatus::Draft,
        public float $total = 100.0,
    ) {
        $this->status = $status;
    }
}

final class EncapsulatedOrder
{
    public function __construct(
        private OrderStatus $status = OrderStatus::Draft,
        public float $total = 100.0,
    ) {
    }

    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    public function setStatus(OrderStatus $status): void
    {
        $this->status = $status;
    }
}

final class CustomStateOrder
{
    public mixed $state;

    public function __construct(OrderStatus $state = OrderStatus::Draft)
    {
        $this->state = $state;
    }
}

final class StringStatusOrder
{
    public string $status = 'draft';
}

final class NullableEnumOrder
{
    public ?OrderStatus $status = null;
}

final class IntEnumStep
{
    public StepCode $status = StepCode::Created;
}

#[Transition(name: 'pay', from: [OrderStatus::Draft], to: OrderStatus::Paid, guardMethod: 'canPay')]
#[Transition(name: 'ship', from: [OrderStatus::Paid], to: OrderStatus::Shipped, ability: 'orders.ship')]
#[Transition(name: 'cancel', from: [OrderStatus::Draft, OrderStatus::Paid], to: OrderStatus::Cancelled)]
final class OrderWorkflowDefinition
{
    public function canPay(Order $order): bool
    {
        return $order->total > 0;
    }
}

#[Transition(name: 'approve', from: [OrderStatus::Draft], to: OrderStatus::Paid, guardMethod: 'isPositive')]
final class SelfGuardedOrder
{
    public OrderStatus $status = OrderStatus::Draft;

    public function __construct(public float $amount = 50.0)
    {
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }
}

final class WorkflowTest extends TestCase
{
    public function testBuilderSupportsBackedEnumLifecycleAndEnabledTransitions(): void
    {
        $definition = WorkflowBuilder::create('order')
            ->initial(OrderStatus::Draft)
            ->places(OrderStatus::cases())
            ->transition('pay', OrderStatus::Draft, OrderStatus::Paid)
            ->transition('ship', OrderStatus::Paid, OrderStatus::Shipped)
            ->transition('cancel', [OrderStatus::Draft, OrderStatus::Paid], OrderStatus::Cancelled)
            ->build();

        self::assertSame('order', $definition->name);
        self::assertSame('draft', $definition->initialPlace);
        self::assertSame(['draft', 'paid', 'shipped', 'cancelled'], $definition->places);
        self::assertSame(OrderStatus::class, $definition->enumClass);

        $workflow = new Workflow($definition);
        $order = new Order();

        self::assertSame(OrderStatus::Draft, $workflow->marking($order));
        self::assertTrue($workflow->can($order, 'pay'));
        self::assertTrue($workflow->can($order, 'cancel'));
        self::assertFalse($workflow->can($order, 'ship'));
        self::assertFalse($workflow->can($order, 'unknown'));

        $enabled = array_map(
            static fn (TransitionDefinition $t): string => $t->name,
            $workflow->enabledTransitions($order),
        );
        self::assertSame(['pay', 'cancel'], $enabled);

        $workflow->apply($order, 'pay');
        self::assertSame(OrderStatus::Paid, $order->status);
        self::assertSame(OrderStatus::Paid, $workflow->marking($order));

        $enabledAfterPay = array_map(
            static fn (TransitionDefinition $t): string => $t->name,
            $workflow->enabledTransitions($order),
        );
        self::assertSame(['ship', 'cancel'], $enabledAfterPay);

        $workflow->apply($order, 'ship');
        self::assertSame(OrderStatus::Shipped, $order->status);
        self::assertSame([], $workflow->enabledTransitions($order));
    }

    public function testAttributeDefinitionWithGuardMethodOnTargetInstance(): void
    {
        $definition = WorkflowDefinition::fromAttributeClass(
            OrderWorkflowDefinition::class,
            'order_attr',
            OrderStatus::Draft,
            new OrderWorkflowDefinition(),
        );

        $policies = new PolicyRegistry();
        $policies->register('orders.ship', static fn (IdentityInterface $id): bool => $id->id() === 'dispatcher-1');

        $workflow = new Workflow($definition, policies: $policies);

        $zeroOrder = new Order(OrderStatus::Draft, total: 0.0);
        self::assertFalse($workflow->can($zeroOrder, 'pay'));

        $validOrder = new Order(OrderStatus::Draft, total: 250.0);
        self::assertTrue($workflow->can($validOrder, 'pay'));
        $workflow->apply($validOrder, 'pay');
        self::assertSame(OrderStatus::Paid, $validOrder->status);

        $workflow->apply($validOrder, 'ship', new SimpleIdentity('dispatcher-1'));
        self::assertSame(OrderStatus::Shipped, $validOrder->status);
    }

    public function testAttributeDefinitionInvokesGuardMethodOnSubjectWhenTargetInstanceOmitted(): void
    {
        $definition = WorkflowDefinition::fromAttributeClass(
            SelfGuardedOrder::class,
            'self_order',
            OrderStatus::Draft,
        );

        $workflow = new Workflow($definition);

        $blocked = new SelfGuardedOrder(0.0);
        self::assertFalse($workflow->can($blocked, 'approve'));

        $allowed = new SelfGuardedOrder(10.0);
        self::assertTrue($workflow->can($allowed, 'approve'));
        $workflow->apply($allowed, 'approve');
        self::assertSame(OrderStatus::Paid, $allowed->status);
    }

    #[DataProvider('markingStoreSubjectsProvider')]
    public function testPropertyMarkingStoreReadsWritesAndHydratesBackedEnums(
        object $subject,
        PropertyMarkingStore $store,
        string|BackedEnum $expectedInitial,
        string|BackedEnum $newMarking,
        string|BackedEnum $expectedStored,
    ): void {
        self::assertSame($expectedInitial, $store->getMarking($subject));

        $store->setMarking($subject, $newMarking);

        self::assertSame($expectedStored, $store->getMarking($subject));
    }

    /**
     * @return iterable<string,array{0:object,1:PropertyMarkingStore,2:string|BackedEnum,3:string|BackedEnum,4:string|BackedEnum}>
     */
    public static function markingStoreSubjectsProvider(): iterable
    {
        yield 'public BackedEnum property hydrated from string' => [
            new Order(OrderStatus::Draft),
            new PropertyMarkingStore(),
            OrderStatus::Draft,
            'paid',
            OrderStatus::Paid,
        ];

        yield 'private property with getStatus/setStatus hydrated from string' => [
            new EncapsulatedOrder(OrderStatus::Draft),
            new PropertyMarkingStore(),
            OrderStatus::Draft,
            'paid',
            OrderStatus::Paid,
        ];

        yield 'untyped custom property preserves current BackedEnum' => [
            new CustomStateOrder(OrderStatus::Draft),
            new PropertyMarkingStore('state'),
            OrderStatus::Draft,
            'shipped',
            OrderStatus::Shipped,
        ];

        yield 'string typed property converts BackedEnum to string' => [
            new StringStatusOrder(),
            new PropertyMarkingStore(),
            'draft',
            OrderStatus::Paid,
            'paid',
        ];

        yield 'integer BackedEnum hydrates from string value' => [
            new IntEnumStep(),
            new PropertyMarkingStore(),
            StepCode::Created,
            '2',
            StepCode::Approved,
        ];
    }

    public function testPropertyMarkingStoreHydratesNullableUninitializedEnumAndStdClass(): void
    {
        $store = new PropertyMarkingStore();
        $nullable = new NullableEnumOrder();
        $store->setMarking($nullable, 'paid');
        self::assertSame(OrderStatus::Paid, $nullable->status);

        $dynamic = new stdClass();
        $dynamic->status = 'draft';
        self::assertSame('draft', $store->getMarking($dynamic));
        $store->setMarking($dynamic, 'paid');
        self::assertSame('paid', $dynamic->status);
    }

    public function testCallableGuardsReceiveSubjectIdentityAndContext(): void
    {
        $definition = WorkflowBuilder::create('order_guards')
            ->initial(OrderStatus::Draft)
            ->transition(
                name: 'pay',
                from: OrderStatus::Draft,
                to: OrderStatus::Paid,
                guard: static function (Order $order, ?IdentityInterface $identity, array $context): bool {
                    return $order->total > 0 && $identity !== null && ($context['verified'] ?? false) === true;
                },
            )
            ->transition(
                name: 'cancel',
                from: OrderStatus::Draft,
                to: OrderStatus::Cancelled,
                guard: static fn (Order $order, array $context): bool => ($context['allow_cancel'] ?? false) === true,
            )
            ->build();

        $workflow = new Workflow($definition);
        $order = new Order(OrderStatus::Draft, 99.9);
        $user = new SimpleIdentity('user-42');

        self::assertFalse($workflow->can($order, 'pay', null, ['verified' => true]));
        self::assertFalse($workflow->can($order, 'pay', $user, ['verified' => false]));
        self::assertTrue($workflow->can($order, 'pay', $user, ['verified' => true]));

        self::assertFalse($workflow->can($order, 'cancel', $user, ['allow_cancel' => false]));
        self::assertTrue($workflow->can($order, 'cancel', $user, ['allow_cancel' => true]));

        $workflow->apply($order, 'pay', $user, ['verified' => true]);
        self::assertSame(OrderStatus::Paid, $order->status);
    }

    public function testPolicyRegistryAuthorizationChecksUnauthenticatedUnauthorizedAndAuthorized(): void
    {
        $policies = new PolicyRegistry();
        $policies->register('orders.ship', new class implements PolicyInterface {
            public function allows(IdentityInterface $identity, mixed $subject = null): bool
            {
                return $identity->id() === 'admin-1' && $subject instanceof Order && $subject->total >= 50.0;
            }
        });

        $definition = WorkflowBuilder::create('order_policy')
            ->initial(OrderStatus::Paid)
            ->transition('ship', OrderStatus::Paid, OrderStatus::Shipped, ability: 'orders.ship')
            ->build();

        $workflow = new Workflow($definition, policies: $policies);
        $order = new Order(OrderStatus::Paid, total: 100.0);

        self::assertFalse($workflow->can($order, 'ship', null));
        self::assertFalse($workflow->can($order, 'ship', new SimpleIdentity('guest-1')));
        self::assertTrue($workflow->can($order, 'ship', new SimpleIdentity('admin-1')));

        try {
            $workflow->apply($order, 'ship', null);
            self::fail('Expected TransitionNotAllowedException when identity is null.');
        } catch (TransitionNotAllowedException $e) {
            self::assertSame('ship', $e->transition);
            self::assertSame('paid', $e->fromState);
            self::assertNotNull($e->blockReason);
            self::assertStringContainsString('Authentication required', $e->blockReason);
        }

        try {
            $workflow->apply($order, 'ship', new SimpleIdentity('guest-1'));
            self::fail('Expected TransitionNotAllowedException when identity is unauthorized.');
        } catch (TransitionNotAllowedException $e) {
            self::assertSame('ship', $e->transition);
            self::assertSame('paid', $e->fromState);
            self::assertNotNull($e->blockReason);
            self::assertStringContainsString('not authorized', $e->blockReason);
        }

        $workflow->apply($order, 'ship', new SimpleIdentity('admin-1'));
        self::assertSame(OrderStatus::Shipped, $order->status);
    }

    public function testTransitionBlockedWhenAbilityRequiredWithoutPolicyRegistry(): void
    {
        $definition = WorkflowBuilder::create('no_policies')
            ->initial('open')
            ->transition('close', 'open', 'closed', ability: 'tickets.close')
            ->build();

        $workflow = new Workflow($definition);
        $ticket = new class {
            public string $status = 'open';
        };

        self::assertFalse($workflow->can($ticket, 'close', new SimpleIdentity('user-1')));
    }

    public function testTransitionGuardedEventCanBlockWithCustomReasonAndStopsExecution(): void
    {
        $provider = new ListenerProvider();
        $secondListenerCalled = false;

        $provider->on(TransitionGuarded::class, static function (TransitionGuarded $event): void {
            self::assertSame('order', $event->workflowName);
            self::assertSame('pay', $event->transition);
            self::assertSame('draft', $event->from);
            self::assertSame('paid', $event->to);
            self::assertSame('buyer-1', $event->identity?->id());
            self::assertSame(['gateway' => 'offline'], $event->context);

            $event->block('Gateway de pagamento indisponível');
        }, priority: 10);

        $provider->on(TransitionGuarded::class, static function () use (&$secondListenerCalled): void {
            $secondListenerCalled = true;
        }, priority: 0);

        $leaveCalled = false;
        $provider->on(TransitionLeave::class, static function () use (&$leaveCalled): void {
            $leaveCalled = true;
        });

        $dispatcher = new EventDispatcher($provider);
        $definition = WorkflowBuilder::create('order')
            ->initial(OrderStatus::Draft)
            ->transition('pay', OrderStatus::Draft, OrderStatus::Paid)
            ->build();

        $workflow = new Workflow($definition, dispatcher: $dispatcher);
        $order = new Order(OrderStatus::Draft);
        $identity = new SimpleIdentity('buyer-1');

        self::assertFalse($workflow->can($order, 'pay', $identity, ['gateway' => 'offline']));
        self::assertFalse($secondListenerCalled);
        self::assertSame([], $workflow->enabledTransitions($order, $identity, ['gateway' => 'offline']));

        try {
            $workflow->apply($order, 'pay', $identity, ['gateway' => 'offline']);
            self::fail('Expected TransitionNotAllowedException when TransitionGuarded blocks.');
        } catch (TransitionNotAllowedException $e) {
            self::assertSame('pay', $e->transition);
            self::assertSame('draft', $e->fromState);
            self::assertSame('Gateway de pagamento indisponível', $e->blockReason);
            self::assertStringContainsString('Gateway de pagamento indisponível', $e->getMessage());
        }

        self::assertSame(OrderStatus::Draft, $order->status);
        self::assertFalse($leaveCalled);
    }

    public function testApplyDispatchesEventsInExactOrderAndUpdatesMarkingBetweenLeaveAndEntered(): void
    {
        $provider = new ListenerProvider();
        $timeline = [];

        $provider->on(TransitionGuarded::class, static function (TransitionGuarded $event) use (&$timeline): void {
            $order = $event->subject;
            self::assertInstanceOf(Order::class, $order);
            $timeline[] = ['event' => $event::class, 'status' => $order->status];
        });

        $provider->on(TransitionLeave::class, static function (TransitionLeave $event) use (&$timeline): void {
            $order = $event->subject;
            self::assertInstanceOf(Order::class, $order);
            $timeline[] = ['event' => $event::class, 'status' => $order->status];
        });

        $provider->on(TransitionEntered::class, static function (TransitionEntered $event) use (&$timeline): void {
            $order = $event->subject;
            self::assertInstanceOf(Order::class, $order);
            $timeline[] = ['event' => $event::class, 'status' => $order->status];
        });

        $provider->on(TransitionCompleted::class, static function (TransitionCompleted $event) use (&$timeline): void {
            $order = $event->subject;
            self::assertInstanceOf(Order::class, $order);
            $timeline[] = ['event' => $event::class, 'status' => $order->status];
        });

        $dispatcher = new EventDispatcher($provider);
        $definition = WorkflowBuilder::create('order')
            ->initial(OrderStatus::Draft)
            ->transition('pay', OrderStatus::Draft, OrderStatus::Paid)
            ->build();

        $workflow = new Workflow($definition, dispatcher: $dispatcher);
        $order = new Order(OrderStatus::Draft);
        $identity = new SimpleIdentity('cashier-1');

        $workflow->apply($order, 'pay', $identity, ['tx' => 'abc-123']);

        self::assertSame([
            ['event' => TransitionGuarded::class, 'status' => OrderStatus::Draft],
            ['event' => TransitionLeave::class, 'status' => OrderStatus::Draft],
            ['event' => TransitionEntered::class, 'status' => OrderStatus::Paid],
            ['event' => TransitionCompleted::class, 'status' => OrderStatus::Paid],
        ], $timeline);

        $fakeDispatcher = new FakeDispatcher();
        $fakeWorkflow = new Workflow($definition, dispatcher: $fakeDispatcher);
        $order2 = new Order(OrderStatus::Draft);

        $fakeWorkflow->apply($order2, 'pay', $identity, ['tx' => 'xyz-999']);

        self::assertSame([
            TransitionGuarded::class,
            TransitionLeave::class,
            TransitionEntered::class,
            TransitionCompleted::class,
        ], $fakeDispatcher->classesDispatched());
    }

    public function testApplyThrowsTransitionNotAllowedExceptionForInvalidTransitionOrState(): void
    {
        $definition = WorkflowBuilder::create('order')
            ->initial(OrderStatus::Draft)
            ->transition('pay', OrderStatus::Draft, OrderStatus::Paid)
            ->transition('ship', OrderStatus::Paid, OrderStatus::Shipped)
            ->build();

        $workflow = new Workflow($definition);
        $order = new Order(OrderStatus::Draft);

        try {
            $workflow->apply($order, 'ship');
            self::fail('Expected TransitionNotAllowedException for invalid source state.');
        } catch (TransitionNotAllowedException $e) {
            self::assertInstanceOf(WorkflowException::class, $e);
            self::assertSame('ship', $e->transition);
            self::assertSame('draft', $e->fromState);
            self::assertNotNull($e->blockReason);
        }

        try {
            $workflow->apply($order, 'nonexistent');
            self::fail('Expected TransitionNotAllowedException for unknown transition.');
        } catch (TransitionNotAllowedException $e) {
            self::assertSame('nonexistent', $e->transition);
            self::assertSame('draft', $e->fromState);
            self::assertNotNull($e->blockReason);
        }
    }

    public function testCustomMarkingStoreReceivesContextAndUpdatesMarking(): void
    {
        $capturedContext = [];
        $store = new class($capturedContext) implements MarkingStoreInterface {
            private string $state = 'pending';

            /** @param array<string,mixed> $capturedContext */
            public function __construct(private array &$capturedContext)
            {
            }

            public function getMarking(object $subject): string
            {
                return $this->state;
            }

            public function setMarking(object $subject, string|BackedEnum $marking, array $context = []): void
            {
                $this->state = $marking instanceof BackedEnum ? (string) $marking->value : $marking;
                $this->capturedContext = $context;
            }
        };

        $definition = WorkflowBuilder::create('custom')
            ->initial('pending')
            ->transition('confirm', 'pending', 'confirmed')
            ->build();

        $workflow = new Workflow($definition, markingStore: $store);
        $subject = new stdClass();
        $workflow->apply($subject, 'confirm', context: ['source' => 'webhook']);

        self::assertSame('confirmed', $workflow->marking($subject));
        self::assertSame(['source' => 'webhook'], $capturedContext);
    }

    public function testWorkflowRegistryRegistersAndResolvesByNameAndSubject(): void
    {
        $orderWorkflow = new Workflow(
            WorkflowBuilder::create('order')
                ->initial(OrderStatus::Draft)
                ->transition('pay', OrderStatus::Draft, OrderStatus::Paid)
                ->build(),
        );

        $ticketWorkflow = new Workflow(
            WorkflowBuilder::create('ticket')
                ->initial('open')
                ->transition('close', 'open', 'closed')
                ->build(),
        );

        $registry = (new WorkflowRegistry())
            ->add($orderWorkflow, OrderSubjectInterface::class)
            ->add($ticketWorkflow, EncapsulatedOrder::class);

        self::assertTrue($registry->has('order'));
        self::assertFalse($registry->has('missing'));
        self::assertSame($orderWorkflow, $registry->get('order'));
        self::assertSame($orderWorkflow, $registry->forSubject(new Order()));
        self::assertSame($orderWorkflow, $registry->forSubject(Order::class));
        self::assertSame($ticketWorkflow, $registry->forSubject(EncapsulatedOrder::class));
        self::assertCount(2, $registry->all());

        $this->expectException(WorkflowException::class);
        $registry->forSubject(StringStatusOrder::class);
    }

    public function testWorkflowBuilderRejectsMissingInitialPlace(): void
    {
        $this->expectException(WorkflowException::class);

        WorkflowBuilder::create('invalid')
            ->transition('a', 's1', 's2')
            ->build();
    }
}
