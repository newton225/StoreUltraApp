<?php

namespace App\Http\Controllers;

use App\Actions\Orders\CollectAdvancesForZone;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\CreateOrdersForZone;
use App\Actions\Orders\DeliverKitsForZone;
use App\Actions\Orders\IssueProformasForZone;
use App\Actions\Stock\CheckDeliveryStock;
use App\Enums\ClientStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentKind;
use App\Enums\PermissionAction;
use App\Exceptions\OrderPricesMissing;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Client;
use App\Models\Delivery;
use App\Models\Document;
use App\Models\ExpenseAllocation;
use App\Models\Invoice;
use App\Models\Kit;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\ProductComponent;
use App\Models\User;
use App\Support\BusinessSettings;
use App\Support\DeliveryReceiver;
use App\Support\ListSort;
use App\Support\OrderDocumentArchive;
use App\Support\OrderNeeds;
use App\Support\OrderProfit;
use App\Support\Search;
use App\Support\WeekCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    private const PER_PAGE = 25;

    /**
     * List the orders the user may see, newest week first.
     */
    public function index(Request $request, WeekCalendar $calendar, IssueProformasForZone $proformas, OrderDocumentArchive $archive, CollectAdvancesForZone $collect, DeliverKitsForZone $deliver): Response
    {
        $user = $request->user();
        $search = trim($request->string('search')->toString());
        $status = OrderStatus::tryFrom($request->string('status')->toString());
        $week = $request->date('week');
        $sort = ListSort::resolve($request, Order::SORTABLE);

        $orders = Order::query()
            ->visibleTo($user)
            ->with('client:id,name,reference')
            ->when($search !== '', fn ($query) => $query->where(function ($inner) use ($search): void {
                Search::contains($inner, 'reference', $search);
                $inner->orWhereHas('client', function ($clients) use ($search): void {
                    Search::contains($clients, 'name', $search);
                    Search::contains($clients, 'reference', $search, or: true);
                });
            }))
            ->when($status !== null, fn ($query) => $query->where('status', $status->value))
            ->when($week !== null, fn ($query) => $query->whereDate('delivery_week', $calendar->startOf($week)))
            ->sortedBy($sort['sort'], $sort['direction'])
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $documents = $archive->idsByOrder($orders->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all());
        $paid = Payment::query()
            ->whereIn('order_id', $orders->getCollection()->pluck('id'))
            ->selectRaw("order_id, coalesce(sum(case when kind = 'refund' then -amount else amount end), 0) as total")
            ->groupBy('order_id')
            ->pluck('total', 'order_id');
        $orders->through(fn (Order $order): array => [
            ...$this->listed($order),
            'advance_due' => $order->advance_due,
            'advance_paid' => min((int) $paid->get($order->id, 0), $order->advance_due),
            'remaining' => $order->status === OrderStatus::Cancelled ? 0 : max(0, $order->total_sale - (int) $paid->get($order->id, 0)),
            'proforma_document' => $documents['proforma'][$order->id] ?? null,
            'invoice_document' => $documents['invoice'][$order->id] ?? null,
        ]);

        return Inertia::render('orders/index', [
            'orders' => $orders,
            'filters' => [
                'search' => $search,
                'status' => $status?->value,
                'week' => $week === null ? null : $calendar->startOf($week)->toDateString(),
                ...$sort,
            ],
            'weeks' => $calendar->known($user, ...($week === null ? [] : [$week])),
            'statuses' => OrderStatus::workflowValues(),
            'canCreate' => $user->can('create', Order::class) && $user->can('orders.create'),
            'statusCounts' => Order::query()->visibleTo($user)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn (mixed $total): int => (int) $total)->all(),
            'batchRights' => [
                'proforma' => $user->can('manage-orders') && $user->can('orders.batch'),
                'collect' => $user->can('manage-orders') && $user->can('orders.record_payment'),
                'deliver' => $user->can('manage-orders') && $user->can('orders.record_delivery'),
            ],
            'proformaZones' => $user->can('manage-orders') && $user->can('orders.batch') ? $proformas->zones($user) : [],
            'archiveChoices' => $archive->choices($user),
            'collectZones' => $user->can('manage-orders') && $user->can('orders.record_payment') ? $collect->zones($user) : [],
            'deliveryZones' => $user->can('manage-orders') && $user->can('orders.record_delivery') ? $deliver->zones($user) : [],
            'deliveryAgents' => $user->can('manage-orders') ? User::query()->where('role', 'agent')->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'collectors' => $user->can('manage-orders') ? User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'currentUserId' => $user->id,
            'paymentMethods' => $user->can('manage-orders')
                ? PaymentMethod::query()->where('active', true)->orderBy('label_fr')->get()
                    ->map(fn (PaymentMethod $method): array => ['id' => $method->id, 'name' => $method->name, 'requires_reference' => $method->requires_reference])
                    ->values()
                : [],
        ]);
    }

    /**
     * Show the form creating an order by hand.
     */
    public function create(Request $request, BusinessSettings $settings, CreateOrdersForZone $batch): Response
    {
        Gate::authorize('create', Order::class);

        $mode = $request->query('mode') === 'zone' ? 'zone' : 'single';
        $zoneId = $request->integer('zone');
        $batchWeek = $request->filled('batch_week') ? $request->date('batch_week') : null;

        return Inertia::render('orders/create', [
            // Only the first ones: the list searches the others on the server as the user types (ClientLookupController).
            'clients' => Client::query()
                ->visibleTo($request->user())
                ->where('status', ClientStatus::Active->value)
                ->tap(fn ($query) => Search::orderBy($query, 'name'))
                ->orderBy('id')
                ->limit(ClientLookupController::LIMIT)
                ->get(['id', 'name', 'reference']),
            'kits' => Kit::query()->where('active', true)->orderBy('name_fr')->get()->map(fn (Kit $kit): array => ['id' => $kit->id, 'name' => $kit->name]),
            'defaults' => [
                'kits_count' => $settings->get('kits_per_client'),
                'advance_due' => $settings->get('advance_amount'),
                'delivery_week' => today()->toDateString(),
            ],
            'mode' => $mode,
            'zones' => $mode === 'zone' ? $batch->zones($request->user()) : [],
            'zone' => $zoneId > 0 ? (string) $zoneId : '',
            'batchWeek' => $batchWeek?->toDateString(),
            'candidates' => $mode === 'zone' && $zoneId > 0 ? $batch->candidates($zoneId, $batchWeek, $request->user()) : [],
        ]);
    }

    /**
     * Create an order by hand with the kit version in effect for its week.
     */
    public function store(StoreOrderRequest $request, CreateOrder $createOrder, WeekCalendar $calendar): RedirectResponse
    {
        Gate::authorize('orders.create');

        $week = $calendar->startOf(CarbonImmutable::parse($request->validated('delivery_week')));
        $kit = Kit::findOrFail($request->integer('kit_id'));
        $version = $kit->versionForWeek($week);

        try {
            $order = $createOrder->handle(
                client: Client::findOrFail($request->integer('client_id')),
                version: $version ?? throw OrderPricesMissing::forKit(null),
                kitsCount: (int) $request->validated('kits_count'),
                deliveryWeek: $week,
                advanceAmount: (int) $request->validated('advance_due'),
                author: $request->user(),
                notes: $request->validated('notes'),
            );
        } catch (OrderPricesMissing) {
            return back()->withErrors(['kit_id' => __('orders.errors.prices_missing')])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.created')]);

        return to_route('orders.show', $order);
    }

    /**
     * Show an order: its frozen lines, its totals and its history.
     */
    public function show(Order $order, BusinessSettings $settings): Response
    {
        Gate::authorize('view', $order);

        $order->load('client:id,name,reference', 'kitVersion.kit', 'items.product.components.component:id,name,unit', 'items.needs', 'statusChanges.user:id,name', 'payments.method', 'payments.collector:id,name', 'payments.recorder:id,name', 'deliveries.agent:id,name');

        $netPaid = $order->netPaid();
        $remainingKits = $order->remainingKits();
        $isAgent = request()->user()->isRestrictedToZones();
        $seesCosts = Gate::allows('view-profit');
        $reversedIds = $order->payments->pluck('reverses_payment_id')->filter()->all();

        return Inertia::render('orders/show', [
            'order' => [
                ...$this->listed($order),
                'advance_due' => $order->advance_due,
                // What the goods cost and what is earned stay on the server for those who may not see the profit.
                ...($seesCosts ? [
                    'total_purchase_expected' => $order->total_purchase_expected,
                    'margin_expected' => $order->total_sale - $order->total_purchase_expected,
                ] : []),
                'notes' => $order->notes,
                'kit' => ['name' => $order->kitVersion->kit->name, 'version' => $order->kitVersion->version],
                'allowed_next' => $order->status->allowedNext(),
                'password_steps' => [
                    ...array_map(fn (OrderStatus $status): string => $status->value, array_filter(OrderStatus::cases(), fn (OrderStatus $status): bool => $status->needsPassword())),
                    ...($order->payments->isNotEmpty() ? [OrderStatus::Cancelled->value] : []),
                ],
                'items' => $order->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'product_name' => $item->product->name,
                    'unit' => $item->product->unit,
                    'quantity' => $item->quantity,
                    ...($seesCosts ? ['unit_purchase_price' => $item->unit_purchase_price] : []),
                    'line_sale_total' => $item->line_sale_total,
                    'from_stock' => (int) $item->needs->sum('quantity_from_stock'),
                    // What a manufactured product is made of, for the units ordered, with what the stock already gave.
                    'components' => $item->product->components->reject(fn (): bool => ! $item->product->isManufactured())->map(fn (ProductComponent $component): array => [
                        'name' => $component->component->name,
                        'unit' => $component->component->unit,
                        'quantity' => OrderNeeds::wholeUnits($item->quantity * $component->quantity),
                        'from_stock' => (int) ($item->needs->firstWhere('product_id', $component->component_product_id)?->quantity_from_stock ?? 0),
                    ])->values(),
                ])->values(),
                'discounts' => $order->discounts()->with('user:id,name')->get()->map(fn ($discount): array => [
                    'id' => $discount->id,
                    'amount' => $discount->amount,
                    'reason' => $discount->reason,
                    'total_before' => $discount->total_before,
                    'total_after' => $discount->total_after,
                    'user' => $discount->user?->name,
                    'at' => $discount->created_at?->toIso8601String(),
                ])->values(),
                'may_discount' => $order->status->isCancellable()
                    && request()->user()->can('transition', $order)
                    && request()->user()->canDo(PermissionAction::OrdersDiscount)
                    && $order->total_sale > $netPaid,
                'history' => $order->statusChanges->map(fn ($change): array => [
                    'id' => $change->id,
                    'from' => $change->from->value,
                    'to' => $change->to->value,
                    'reason' => $change->reason,
                    'user' => $change->user?->name,
                    'at' => $change->created_at?->toIso8601String(),
                ])->values(),
            ],
            'payments' => [
                'items' => $order->payments->sortByDesc('id')->map(fn ($payment): array => [
                    'id' => $payment->id,
                    'receipt_number' => $payment->receipt_number,
                    'kind' => $payment->kind->value,
                    'amount' => $payment->amount,
                    'method' => $payment->method->name,
                    'method_id' => $payment->payment_method_id,
                    'reference' => $payment->reference,
                    'payer_name' => $payment->payer_name,
                    'payer_phone' => $payment->payer_phone,
                    'paid_on' => $payment->paid_on->toDateString(),
                    'collector' => $payment->collector?->name,
                    'recorder' => $payment->recorder?->name,
                    'reverses_receipt' => $payment->reverses_payment_id === null
                        ? null
                        : $order->payments->firstWhere('id', $payment->reverses_payment_id)?->receipt_number,
                    'reversed' => in_array($payment->id, $reversedIds, true),
                    'has_proof' => $payment->proof_path !== null,
                ])->values(),
                'net_paid' => $netPaid,
                'balance_due' => max(0, $order->total_sale - $netPaid),
                'advance_outstanding' => max(0, $order->advance_due - $netPaid),
                'advance_blocking' => (bool) $settings->get('advance_required') && $netPaid < $order->advance_due,
                'methods' => PaymentMethod::query()->where('active', true)->orderBy('label_fr')->get()
                    ->map(fn (PaymentMethod $method): array => ['id' => $method->id, 'name' => $method->name, 'requires_reference' => $method->requires_reference])
                    ->values(),
                'allowed_kinds' => $this->allowedPaymentKinds($order, request()->user()->can('refund', $order)),
                'client_name' => $order->client?->name,
                'current_user_id' => request()->user()->id,
                'current_user_name' => request()->user()->name,
                'collectors' => $isAgent
                    ? []
                    : User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            ],
            'delivery' => [
                'items' => $order->deliveries->sortByDesc('id')->map(fn ($delivery): array => [
                    'id' => $delivery->id,
                    'reference' => $delivery->reference,
                    'kits_delivered' => $delivery->kits_delivered,
                    'delivered_on' => $delivery->delivered_on->toDateString(),
                    'agent' => $delivery->agent?->name,
                    'received_by' => $delivery->received_by,
                    'has_signature' => $delivery->signature_path !== null,
                    'notes' => $delivery->notes,
                ])->values(),
                'remaining_kits' => $remainingKits,
                'max_kits' => $order->status->canBeDelivered() && $remainingKits > 0 ? app(CheckDeliveryStock::class)->maxKits($order) : 0,
                'short_products' => $order->status->canBeDelivered() && $remainingKits > 0 ? app(CheckDeliveryStock::class)->shortProducts($order) : [],
                'can_deliver' => $order->status->canBeDelivered() && $remainingKits > 0 && Gate::allows('orders.record_delivery'),
                'signature_required' => (bool) $settings->get('delivery_signature_required'),
                'default_receiver' => DeliveryReceiver::for($order->client_id),
                'is_agent' => $isAgent,
                'agents' => $isAgent
                    ? []
                    : User::query()->where('role', 'agent')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            ],
            'documents' => $this->documentsFor($order, $settings),
            'profit' => Gate::allows('view-profit') ? $this->profitFor($order) : null,
            'canTransition' => request()->user()->can('transition', $order),
            'today' => today()->toDateString(),
        ]);
    }

    /**
     * What the order should have earned and what it really earned, with the costs it carries.
     *
     * @return array<string, mixed>
     */
    private function profitFor(Order $order): array
    {
        return [
            ...app(OrderProfit::class)->forOrder($order),
            'expenses' => ExpenseAllocation::query()
                ->with('expense.type')
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->get()
                ->map(fn (ExpenseAllocation $allocation): array => [
                    'id' => $allocation->id,
                    'type' => $allocation->expense->type->name,
                    'amount' => $allocation->amount,
                    'incurred_on' => $allocation->expense->incurred_on->toDateString(),
                    'cancelled' => $allocation->expense->isCancelled(),
                ])
                ->values(),
        ];
    }

    /**
     * What can be issued for this order (proforma, invoice, receipts, delivery notes) and what already was.
     *
     * @return array<string, mixed>
     */
    private function documentsFor(Order $order, BusinessSettings $settings): array
    {
        $canManage = request()->user()->can('manage-orders');
        $canIssue = Gate::allows('orders.issue_documents');
        $invoice = Invoice::query()->where('order_id', $order->id)->whereNull('cancelled_at')->first();

        $subjects = [
            [Order::class, [$order->id]],
            [Payment::class, $order->payments->pluck('id')->all()],
            [Delivery::class, $order->deliveries->pluck('id')->all()],
            [Invoice::class, $invoice === null ? [] : [$invoice->id]],
        ];

        $active = Document::query()
            ->whereNull('cancelled_at')
            ->where(function ($query) use ($subjects): void {
                foreach ($subjects as [$class, $ids]) {
                    $query->orWhere(fn ($inner) => $inner->where('subject_type', $class)->whereIn('subject_id', $ids));
                }
            })
            ->get()
            ->keyBy(fn (Document $document): string => $document->type->value.'|'.$document->subject_type.'|'.$document->subject_id);

        $find = fn (string $type, string $class, ?int $id): ?array => ($document = $active->get($type.'|'.$class.'|'.$id)) === null
            ? null
            : ['id' => $document->id, 'number' => $document->number, 'locale' => $document->locale];

        $invoiceable = in_array($order->status, [OrderStatus::Delivered, OrderStatus::Settled, OrderStatus::Closed], true);

        // Listed in the order of the process: proforma, advance receipts, delivery notes, invoice, then the balance
        // and refund receipts; inside a step, oldest first.
        $steps = [
            [10, '', 0, [
                'type' => 'proforma',
                'subject_id' => $order->id,
                'label' => null,
                'document' => $find('proforma', Order::class, $order->id),
                'can_issue' => $canIssue && $order->status !== OrderStatus::Cancelled,
            ]],
            [40, '', 0, [
                'type' => 'invoice',
                'subject_id' => $order->id,
                'label' => null,
                'document' => $find('invoice', Invoice::class, $invoice?->id),
                'can_issue' => $canIssue && $invoiceable && $invoice === null,
            ]],
        ];

        foreach ($order->payments as $payment) {
            $steps[] = [$payment->kind === PaymentKind::Advance ? 20 : 50, $payment->paid_on->toDateString(), $payment->id, [
                'type' => 'receipt',
                'subject_id' => $payment->id,
                'label' => $payment->receipt_number,
                'detail' => ['kind' => $payment->kind->value, 'amount' => $payment->amount, 'on' => $payment->paid_on->toDateString()],
                'document' => $find('receipt', Payment::class, $payment->id),
                'can_issue' => $canIssue,
            ]];
        }

        foreach ($order->deliveries as $delivery) {
            $steps[] = [30, $delivery->delivered_on->toDateString(), $delivery->id, [
                'type' => 'delivery_note',
                'subject_id' => $delivery->id,
                'label' => $delivery->reference,
                'detail' => ['kits' => $delivery->kits_delivered, 'on' => $delivery->delivered_on->toDateString()],
                'document' => $find('delivery_note', Delivery::class, $delivery->id),
                'can_issue' => $canIssue,
            ]];
        }

        usort($steps, fn (array $x, array $y): int => [$x[0], $x[1], $x[2]] <=> [$y[0], $y[1], $y[2]]);
        $targets = array_map(fn (array $step): array => $step[3], $steps);

        return [
            'targets' => $targets,
            'fne_required' => $settings->get('fne_mode') === 'required',
            'invoice' => $invoice === null ? null : [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'fne_status' => $invoice->fne_status,
                'fne_number' => $invoice->fne_number,
            ],
            'can_manage' => $canManage && Gate::allows('orders.fne'),
        ];
    }

    /**
     * The kinds of payment the user can record now for this order.
     *
     * @return array<int, string>
     */
    private function allowedPaymentKinds(Order $order, bool $canRefund): array
    {
        $kinds = [];

        foreach ([PaymentKind::Advance, PaymentKind::Balance] as $kind) {
            if (Gate::allows('orders.record_payment') && in_array($order->status, $kind->allowedStatuses() ?? [], true)) {
                $kinds[] = $kind->value;
            }
        }

        if ($canRefund && Gate::allows('orders.record_payment')) {
            $kinds[] = PaymentKind::Refund->value;
        }

        return $kinds;
    }

    /**
     * @return array{id: int, reference: string|null, client: array{id: int, name: string}|null, delivery_week: string, status: string, kits_count: int, total_sale: int}
     */
    private function listed(Order $order): array
    {
        return [
            'id' => $order->id,
            'reference' => $order->reference,
            'client' => $order->client === null ? null : ['id' => $order->client->id, 'name' => $order->client->name],
            'delivery_week' => $order->delivery_week->toDateString(),
            'status' => $order->status->value,
            'kits_count' => $order->kits_count,
            'total_sale' => $order->total_sale,
        ];
    }
}
