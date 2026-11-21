<?php

namespace App\Http\Controllers;

use App\Actions\Purchases\CancelPurchaseOrder;
use App\Actions\Purchases\CreateRestockPurchaseOrder;
use App\Actions\Purchases\GeneratePurchaseOrders;
use App\Actions\Purchases\ReceivePurchaseOrder;
use App\Actions\Purchases\SendPurchaseOrder;
use App\Enums\OrderStatus;
use App\Enums\PurchaseOrderStatus;
use App\Exceptions\InvalidPurchaseOperation;
use App\Http\Requests\GeneratePurchaseOrdersRequest;
use App\Http\Requests\ReceivePurchaseRequest;
use App\Http\Requests\StoreRestockPurchaseRequest;
use App\Models\Document;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemNeed;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Shop;
use App\Models\ShopPayment;
use App\Models\Zone;
use App\Support\AdvanceAllocation;
use App\Support\BusinessSettings;
use App\Support\ListSort;
use App\Support\ProductPricing;
use App\Support\ShopAccounts;
use App\Support\WeekCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseController extends Controller
{
    private const PER_PAGE = 25;

    /**
     * List the purchase orders of a week, with how the advances are split and what each shop is owed.
     */
    public function index(Request $request, WeekCalendar $calendar, ShopAccounts $accounts, BusinessSettings $settings): Response
    {
        $week = $calendar->startOf($request->date('week') ?? now());
        $shopId = $request->integer('shop') ?: null;
        $zoneId = $request->integer('zone') ?: null;
        $status = PurchaseOrderStatus::tryFrom($request->string('status')->toString());
        $sort = ListSort::resolve($request, PurchaseOrder::SORTABLE);

        $purchaseOrders = PurchaseOrder::query()
            ->with('shop:id,name', 'zone:id,name')
            ->withSum(['payments as paid_sum' => fn (Builder $payments) => $payments->where('kind', ShopPayment::KIND_PAYMENT)], 'amount')
            ->withSum(['payments as refunded_sum' => fn (Builder $payments) => $payments->where('kind', ShopPayment::KIND_REFUND)], 'amount')
            ->whereDate('week', $week)
            ->when($shopId !== null, fn (Builder $query) => $query->where('shop_id', $shopId))
            ->when($zoneId !== null, fn (Builder $query) => $query->where('zone_id', $zoneId))
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status->value))
            ->sortedBy($sort['sort'], $sort['direction'])
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (PurchaseOrder $purchase): array => [
                'id' => $purchase->id,
                'reference' => $purchase->reference,
                'shop' => ['id' => $purchase->shop->id, 'name' => $purchase->shop->name],
                'week' => $purchase->week->toDateString(),
                'status' => $purchase->status->value,
                'kind' => $purchase->kind,
                'zone' => $purchase->zone?->name,
                'expected_total' => $purchase->expected_total,
                'actual_total' => $purchase->actual_total,
                'amount_due' => $purchase->amountDue(),
                'net_paid' => (int) $purchase->getAttribute('paid_sum') - (int) $purchase->getAttribute('refunded_sum'),
            ]);

        $pending = OrderItem::query()
            ->whereNull('purchase_order_id')
            ->whereHas('order', fn (Builder $orders) => $orders
                ->whereIn('status', OrderStatus::purchasableValues((bool) $settings->get('purchase_on_credit')))
                ->whereDate('delivery_week', $week)
                ->when($zoneId !== null, fn (Builder $query) => $query->whereHas('client', fn (Builder $clients) => $clients->where('zone_id', $zoneId))));

        return Inertia::render('purchases/index', [
            'purchaseOrders' => $purchaseOrders,
            'week' => $week->toDateString(),
            'weeks' => $calendar->known($request->user(), $week),
            'filters' => ['shop' => $shopId, 'status' => $status?->value, 'zone' => $zoneId],
            'zones' => Zone::query()->orderBy('name')->get(['id', 'name']),
            'sort' => $sort,
            'statuses' => array_column(PurchaseOrderStatus::cases(), 'value'),
            'shops' => Shop::query()->orderBy('name')->get(['id', 'name']),
            'pending_lines' => (clone $pending)->whereNotNull('shop_id')->count(),
            'unassigned_lines' => (clone $pending)->whereNull('shop_id')->count(),
            'week_purchase_orders' => PurchaseOrder::query()->whereDate('week', $week)->when($zoneId !== null, fn (Builder $query) => $query->where('zone_id', $zoneId))->count(),
            'summary' => $this->weekSummary($week),
            'accounts' => $accounts->all(),
        ]);
    }

    /**
     * Group the needs of a week into purchase orders.
     */
    public function generate(GeneratePurchaseOrdersRequest $request, GeneratePurchaseOrders $generate, WeekCalendar $calendar): RedirectResponse
    {
        $week = CarbonImmutable::parse($request->validated('week'));
        $zoneId = $request->integer('zone_id') ?: null;
        $result = $generate->handle($week, $request->user(), $zoneId);

        Inertia::flash('toast', [
            'type' => $result['unassigned'] > 0 ? 'warning' : 'success',
            'message' => __('purchases.generated', $result),
        ]);

        return to_route('purchases.index', array_filter(['week' => $calendar->startOf($week)->toDateString(), 'zone' => $zoneId]));
    }

    /**
     * The form of a purchase order made to fill the stock: the shop, then the products it sells, in whole packages.
     */
    public function createRestock(ProductPricing $pricing): Response
    {
        return Inertia::render('purchases/restock', [
            'zones' => Zone::query()->orderBy('name')->get(['id', 'name']),
            'shops' => Shop::query()->orderBy('name')->get(['id', 'name'])->map(fn (Shop $shop): array => [
                'id' => $shop->id,
                'name' => $shop->name,
                'products' => Product::query()
                    ->where('shop_id', $shop->id)
                    ->whereNull('archived_at')
                    ->whereDoesntHave('components')
                    ->with('currentPrice')
                    ->orderBy('name')
                    ->get()
                    ->map(fn (Product $product): array => [
                        'id' => $product->id,
                        'name' => $product->name,
                        'unit' => $product->unit,
                        'pack_size' => $product->pack_size,
                        'price' => $pricing->purchasePrice($product),
                    ])->values(),
            ])->values(),
        ]);
    }

    /**
     * Create a purchase order to fill the stock.
     */
    public function storeRestock(StoreRestockPurchaseRequest $request, CreateRestockPurchaseOrder $create): RedirectResponse
    {
        $purchase = $create->handle(
            Shop::query()->findOrFail($request->integer('shop_id')),
            array_values(array_map(fn (array $line): array => ['product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity']], $request->validated('lines'))),
            $request->user(),
            $request->integer('zone_id') ?: null,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('purchases.restock.created', ['reference' => $purchase->reference])]);

        return to_route('purchases.show', $purchase);
    }

    /**
     * Show a purchase order with its lines, the gaps between ordered and received, and its payments.
     */
    public function show(PurchaseOrder $purchaseOrder): Response
    {
        $purchaseOrder->load('shop:id,name', 'zone:id,name', 'items.product', 'payments.method', 'payments.payer:id,name');

        // For each line: what the customer orders need of it and how much of that the stock already gave.
        $needs = OrderItemNeed::query()
            ->whereIn('purchase_order_item_id', $purchaseOrder->items->pluck('id'))
            ->selectRaw('purchase_order_item_id, sum(quantity) as needed, sum(quantity_from_stock) as from_stock')
            ->groupBy('purchase_order_item_id')
            ->get()
            ->keyBy('purchase_order_item_id');

        $status = $purchaseOrder->status;

        return Inertia::render('purchases/show', [
            'purchase' => [
                'id' => $purchaseOrder->id,
                'reference' => $purchaseOrder->reference,
                'shop' => ['id' => $purchaseOrder->shop->id, 'name' => $purchaseOrder->shop->name],
                'week' => $purchaseOrder->week->toDateString(),
                'zone' => $purchaseOrder->zone?->name,
                'status' => $status->value,
                'kind' => $purchaseOrder->kind,
                'sent_at' => $purchaseOrder->sent_at?->toIso8601String(),
                'expected_total' => $purchaseOrder->expected_total,
                'actual_total' => $purchaseOrder->actual_total,
                'amount_due' => $purchaseOrder->amountDue(),
                'net_paid' => $purchaseOrder->netPaid(),
                'orders_count' => $purchaseOrder->orderItems()->distinct()->count('order_id'),
                'items' => $purchaseOrder->items->map(fn (PurchaseOrderItem $item): array => [
                    'id' => $item->id,
                    'product_name' => $item->product->name,
                    'unit' => $item->product->unit,
                    'quantity_ordered' => $item->quantity_ordered,
                    'needed' => $needs->get($item->id)?->needed,
                    'from_stock' => $needs->get($item->id)?->from_stock,
                    'quantity_received' => $item->quantity_received,
                    'shortfall' => $item->quantity_ordered - $item->quantity_received,
                    'unit_price_expected' => $item->unit_price_expected,
                    'unit_price_actual' => $item->unit_price_actual,
                    'price_variance' => $item->unit_price_actual === null ? 0 : round($item->unit_price_actual - $item->unit_price_expected, 2),
                ])->values(),
                'payments' => $purchaseOrder->payments->sortByDesc('id')->map(fn (ShopPayment $payment): array => [
                    'id' => $payment->id,
                    'kind' => $payment->kind,
                    'amount' => $payment->amount,
                    'method' => $payment->method->name,
                    'reference' => $payment->reference,
                    'paid_on' => $payment->paid_on->toDateString(),
                    'payer' => $payment->payer?->name,
                    'has_invoice' => $payment->invoice_path !== null,
                ])->values(),
                'can_send' => $status === PurchaseOrderStatus::Draft && Gate::allows('purchases.send'),
                'can_cancel' => $status === PurchaseOrderStatus::Draft && Gate::allows('purchases.cancel'),
                'can_receive' => $status->canReceive() && Gate::allows('purchases.receive'),
                'document' => ($document = Document::query()
                    ->where('type', 'purchase_order')
                    ->where('subject_type', PurchaseOrder::class)
                    ->where('subject_id', $purchaseOrder->id)
                    ->whereNull('cancelled_at')
                    ->first()) === null ? null : ['id' => $document->id, 'number' => $document->number],
            ],
            'methods' => PaymentMethod::query()->where('active', true)->orderBy('label_fr')->get()
                ->map(fn (PaymentMethod $method): array => ['id' => $method->id, 'name' => $method->name, 'requires_reference' => $method->requires_reference])
                ->values(),
            'today' => today()->toDateString(),
        ]);
    }

    /**
     * Mark a draft as sent to the shop.
     */
    public function send(Request $request, PurchaseOrder $purchaseOrder, SendPurchaseOrder $send): RedirectResponse
    {
        return $this->run(fn () => $send->handle($purchaseOrder, $request->user()), 'purchases.sent');
    }

    /**
     * Record the goods received.
     */
    public function receive(ReceivePurchaseRequest $request, PurchaseOrder $purchaseOrder, ReceivePurchaseOrder $receive): RedirectResponse
    {
        $lines = [];

        foreach ($request->validated('items') as $line) {
            $lines[] = [
                'id' => (int) $line['id'],
                'quantity_received' => (int) $line['quantity_received'],
                'unit_price_actual' => isset($line['unit_price_actual']) ? (float) $line['unit_price_actual'] : null,
            ];
        }

        return $this->run(fn () => $receive->handle($purchaseOrder, $lines, $request->user()), 'purchases.received');
    }

    /**
     * Cancel a draft.
     */
    public function cancel(Request $request, PurchaseOrder $purchaseOrder, CancelPurchaseOrder $cancel): RedirectResponse
    {
        return $this->run(fn () => $cancel->handle($purchaseOrder, $request->user()), 'purchases.cancelled');
    }

    /**
     * Run an action and turn its refusal into a form error.
     */
    private function run(callable $action, string $successKey): RedirectResponse
    {
        try {
            $action();
        } catch (InvalidPurchaseOperation $exception) {
            return back()->withErrors([$exception->field => __($exception->messageKey)]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __($successKey)]);

        return back();
    }

    /**
     * The advances received for the week, split between the shops in proportion to their purchases.
     *
     * @return array{advances: int, shops: array<int, array{shop_id: int, name: string, purchase: int, allocated_advance: int, to_finance: int}>}
     */
    private function weekSummary(CarbonImmutable $week): array
    {
        $advances = Order::query()
            ->whereDate('delivery_week', $week)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->get()
            ->sum(fn (Order $order): int => $order->netPaid());

        $purchases = PurchaseOrder::query()
            ->with('shop:id,name', 'zone:id,name')
            ->whereDate('week', $week)
            ->where('status', '!=', PurchaseOrderStatus::Cancelled->value)
            ->get()
            ->groupBy('shop_id');

        $weights = $purchases->map(fn ($group): int => (int) $group->sum('expected_total'))->all();
        $shares = AdvanceAllocation::split((int) $advances, $weights);

        $rows = $purchases->map(fn ($group, $shopId): array => [
            'shop_id' => (int) $shopId,
            'name' => $group->first()->shop->name,
            'purchase' => $weights[$shopId],
            'allocated_advance' => $shares[$shopId],
            'to_finance' => $weights[$shopId] - $shares[$shopId],
        ])->sortBy('name')->values()->all();

        return ['advances' => (int) $advances, 'shops' => $rows];
    }
}
