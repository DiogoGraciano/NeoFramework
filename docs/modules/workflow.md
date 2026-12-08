# Workflow e Estados

O módulo `NeoFramework\Workflow` implementa uma máquina de estados tipada para o NeoFramework Core com suporte nativo a `BackedEnum` do PHP 8.4, definição declarativa com `#[Transition]`, `WorkflowBuilder`, guards programáticos, autorização por `PolicyRegistry`, eventos PSR-14 e exportação para Mermaid e Graphviz.

## Instalação

```bash
composer require neoframework/workflow
```

## Definindo um workflow com `WorkflowBuilder`

```php
<?php
declare(strict_types=1);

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

Você também pode informar `->enum(OrderStatus::class)` ou `->places(OrderStatus::class)` no `WorkflowBuilder`. Se misturar tipos de `BackedEnum` diferentes no mesmo workflow, uma `WorkflowException` é lançada.

Os callables de `guard` aceitam assinaturas flexíveis resolvidas por reflexão em `TransitionDefinition::invokeGuard()`: sem parâmetros, apenas `($subject)`, `($identity)`, `($context)`, ou combinados como `($subject, $identity, $context)` (ou `($subject, $context, $identity)` quando o segundo parâmetro for tipado como `array`).

## Definição declarativa com `#[Transition]`

As transições podem ser declaradas diretamente via atributos `#[Transition]` na classe da entidade ou em uma classe dedicada de workflow:

```php
<?php
declare(strict_types=1);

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
    class: OrderWorkflow::class,
    name: 'order',
    initialPlace: OrderStatus::Draft,
    attributeTargetInstance: new OrderWorkflow(),
);
```

Quando `guardMethod` aponta para um método público da própria classe de entidade (e não de uma classe separada), o parâmetro `$attributeTargetInstance` pode ser omitido e o método é invocado no próprio `$subject`.

## Armazenamento de estado (`MarkingStoreInterface`)

Por padrão, `Workflow` utiliza `PropertyMarkingStore(property: 'status', enumClass: $definition->enumClass)`:

- Lê e grava diretamente propriedades públicas (como `$order->status`) ou métodos `getStatus()` / `setStatus()`.
- Preserva e hidrata automaticamente instâncias de `BackedEnum` (incluindo enums baseadas em `string` ou `int`).
- Para persistência customizada, implemente `NeoFramework\Workflow\MarkingStoreInterface` (`getMarking()` e `setMarking()`) e passe no construtor do `Workflow`.

## Autorização com `PolicyRegistry` e eventos PSR-14

Transições com `ability` exigem um `IdentityInterface` autenticado e aprovação no `PolicyRegistry` do Core. Além disso, o `Workflow` dispara quatro eventos PSR-14 em sequência:

1. `TransitionGuarded` (implementa `Psr\EventDispatcher\StoppableEventInterface`): listeners podem chamar `$event->block('motivo')` para barrar a transição antes de qualquer alteração de estado.
2. `TransitionLeave`: disparado imediatamente antes da troca de estado no `MarkingStoreInterface`.
3. `TransitionEntered`: disparado logo após a atualização do estado no sujeito.
4. `TransitionCompleted`: disparado ao final da transição.

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\PolicyRegistry;
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Workflow\Events\TransitionGuarded;
use NeoFramework\Workflow\Workflow;

$policies = new PolicyRegistry();
$policies->register(
    'orders.ship',
    static fn (IdentityInterface $user, Order $order): bool => $user->id() === 'operator-1',
);

$listenerProvider->on(TransitionGuarded::class, static function (TransitionGuarded $event): void {
    if ($event->transition === 'ship' && ($event->context['fraud_check'] ?? true) === false) {
        $event->block('Antifraude não aprovado.');
    }
});

$workflow = new Workflow($definition, dispatcher: $dispatcher, policies: $policies);
$workflow->apply($order, 'ship', new SimpleIdentity('operator-1'), ['fraud_check' => true]);

// Consulta de transições disponíveis no estado atual:
$available = $workflow->enabledTransitions($order, new SimpleIdentity('operator-1'));
```

Quando uma transição não existe, parte de um estado inválido, falha na policy, falha no guard ou é bloqueada por `TransitionGuarded`, `apply()` lança `NeoFramework\Workflow\Exceptions\TransitionNotAllowedException` (subclasse de `WorkflowException`), expondo `$transition`, `$fromState` e `$blockReason`.

## Registro e exportação de diagramas

Use `WorkflowRegistry` para mapear workflows por nome e por classe de sujeito (inclusive subclasses via `is_a`), e exporte o grafo para Mermaid (`stateDiagram-v2`) ou Graphviz (`digraph`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Workflow\Exporters\GraphvizExporter;
use NeoFramework\Workflow\Exporters\MermaidExporter;
use NeoFramework\Workflow\WorkflowRegistry;

$registry = (new WorkflowRegistry())->add($workflow, Order::class);
$resolved = $registry->forSubject($order);

$mermaid = (new MermaidExporter())->export($resolved->definition());
$dot = (new GraphvizExporter())->export($resolved->definition());
```

> [!NOTE]
> Quando múltiplas definições estão associadas ao mesmo sujeito no `WorkflowRegistry`, informe o segundo argumento em `forSubject($order, 'order')` para evitar ambiguidade.

Veja também [Autenticação e autorização](/reference/auth) e [Eventos (PSR-14)](/operations/events).
