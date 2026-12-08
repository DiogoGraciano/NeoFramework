# NeoFramework Workflow

Pacote opcional de máquina de estados (workflow) para o NeoFramework Core, com suporte nativo a `BackedEnum` do PHP 8.4, atributos `#[Transition]`, `WorkflowBuilder`, guards programáticos, autorização via `PolicyRegistry`, eventos PSR-14 e exportação para Mermaid e Graphviz.

```bash
composer require neoframework/workflow
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Definindo um workflow com `BackedEnum` e `WorkflowBuilder`

```php
use NeoFramework\Workflow\Workflow;
use NeoFramework\Workflow\WorkflowBuilder;

enum OrderStatus: string
{
    case Draft = 'draft';
    case Paid = 'paid';
    case Shipped = 'shipped';
    case Cancelled = 'cancelled';
}

final class Order
{
    public OrderStatus $status = OrderStatus::Draft;

    public function __construct(public float $total = 100.0) {}
}

$definition = WorkflowBuilder::create('order')
    ->initial(OrderStatus::Draft)
    ->places(OrderStatus::cases())
    ->transition(
        name: 'pay',
        from: OrderStatus::Draft,
        to: OrderStatus::Paid,
        guard: static fn (Order $order): bool => $order->total > 0,
    )
    ->transition('ship', OrderStatus::Paid, OrderStatus::Shipped, ability: 'orders.ship')
    ->transition('cancel', [OrderStatus::Draft, OrderStatus::Paid], OrderStatus::Cancelled)
    ->build();

$workflow = new Workflow($definition, dispatcher: $dispatcher, policies: $policies);
$order = new Order(150.0);

if ($workflow->can($order, 'pay')) {
    $workflow->apply($order, 'pay'); // $order->status === OrderStatus::Paid
}
```

## Definição declarativa com `#[Transition]`

As transições também podem ser declaradas diretamente via atributos PHP 8.4 e opcionalmente referenciar métodos de guard (`guardMethod`) na instância alvo:

```php
use NeoFramework\Workflow\Attributes\Transition;
use NeoFramework\Workflow\WorkflowDefinition;

#[Transition(name: 'pay', from: [OrderStatus::Draft], to: OrderStatus::Paid, guardMethod: 'canPay')]
#[Transition(name: 'ship', from: [OrderStatus::Paid], to: OrderStatus::Shipped, ability: 'orders.ship')]
#[Transition(name: 'cancel', from: [OrderStatus::Draft, OrderStatus::Paid], to: OrderStatus::Cancelled)]
final class OrderWorkflow
{
    public function canPay(Order $order): bool
    {
        return $order->total > 0;
    }
}

$definition = WorkflowDefinition::fromAttributeClass(
    OrderWorkflow::class,
    'order',
    OrderStatus::Draft,
    new OrderWorkflow(),
);
```

## Autorização com `PolicyRegistry` e eventos PSR-14

Transições com `ability` exigem um `IdentityInterface` autenticado e aprovação no `PolicyRegistry` do Core. Além disso, cada transição dispara eventos PSR-14 na ordem:

1. `TransitionGuarded` — mutável; listeners podem chamar `$event->block('motivo')` para impedir a transição.
2. `TransitionLeave` — disparado antes da mudança do estado no `MarkingStoreInterface`.
3. `TransitionEntered` — disparado logo após a atualização do estado.
4. `TransitionCompleted` — disparado ao final da transição.

```php
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\PolicyRegistry;
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Workflow\Events\TransitionGuarded;

$policies = new PolicyRegistry();
$policies->register('orders.ship', static fn (IdentityInterface $user, Order $order): bool => $user->id() === 'operator-1');

$listenerProvider->on(TransitionGuarded::class, static function (TransitionGuarded $event): void {
    if ($event->transition === 'ship' && ($event->context['fraud_check'] ?? true) === false) {
        $event->block('Antifraude não aprovado.');
    }
});

$workflow = new Workflow($definition, dispatcher: $dispatcher, policies: $policies);
$workflow->apply($order, 'ship', new SimpleIdentity('operator-1'), ['fraud_check' => true]);
```

## Registro e exportação (`MermaidExporter` / `GraphvizExporter`)

```php
use NeoFramework\Workflow\Exporters\GraphvizExporter;
use NeoFramework\Workflow\Exporters\MermaidExporter;
use NeoFramework\Workflow\WorkflowRegistry;

$registry = (new WorkflowRegistry())->add($workflow, Order::class);
$resolved = $registry->forSubject($order);

$mermaid = (new MermaidExporter())->export($resolved->definition());
$dot = (new GraphvizExporter())->export($resolved->definition());
```
