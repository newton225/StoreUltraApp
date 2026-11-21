<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Models\Product;
use App\Models\ProductComponent;
use App\Models\Shop;
use App\Support\ListSort;
use App\Support\ProductPricing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    private const PER_PAGE = 30;

    /**
     * List the products with their shop and current price.
     */
    public function index(Request $request): Response
    {
        $showArchived = $request->boolean('archived');
        $search = trim($request->string('search')->toString());
        $sort = ListSort::resolve($request, Product::SORTABLE);

        return Inertia::render('products/index', [
            'products' => Product::query()
                ->when(! $showArchived, fn ($query) => $query->notArchived())
                ->when($search !== '', fn ($query) => $query->search($search))
                ->with(['shop:id,name', 'currentPrice', 'components.component.currentPrice'])
                ->sortedBy($sort['sort'], $sort['direction'])
                ->paginate(self::PER_PAGE, ['id', 'name', 'unit', 'shop_id', 'archived_at', 'labor_cost', 'other_cost'])
                ->withQueryString()
                ->through(function (Product $product): Product {
                    // What a unit costs to buy: its own price, or the sum of its components for a manufactured product.
                    $product->setAttribute('purchase_cost', app(ProductPricing::class)->purchasePrice($product));
                    $product->setAttribute('is_manufactured', $product->isManufactured());
                    $product->unsetRelation('components');

                    return $product;
                }),
            'showArchived' => $showArchived,
            'search' => $search,
            'sort' => $sort,
        ]);
    }

    /**
     * Show the form creating a product with its first price.
     */
    public function create(): Response
    {
        return Inertia::render('products/create', [
            'shops' => $this->shops(),
            'today' => today()->toDateString(),
            'componentOptions' => $this->componentOptions(),
        ]);
    }

    /**
     * Create a product and record its first price in the history.
     */
    public function store(StoreProductRequest $request): RedirectResponse
    {
        Gate::authorize('catalog.products');

        $product = DB::transaction(function () use ($request): Product {
            $product = Product::create($request->safe()->only(['name', 'unit', 'shop_id', 'pack_size', 'sellable']) + [
                'labor_cost' => empty($request->validated('components')) ? 0 : ($request->validated('labor_cost') ?? 0),
                'other_cost' => empty($request->validated('components')) ? 0 : ($request->validated('other_cost') ?? 0),
            ]);

            $product->prices()->create([
                'shop_id' => $product->shop_id,
                // A manufactured product has no price of its own: its purchase price is the sum of its components.
                'purchase_price' => $request->validated('purchase_price') ?? 0,
                'sale_price' => $request->validated('sale_price'),
                'effective_from' => $request->validated('effective_from') ?? today(),
                'created_by' => $request->user()->id,
            ]);

            foreach ($request->validated('components') ?? [] as $component) {
                $product->components()->create([
                    'component_product_id' => (int) $component['component_product_id'],
                    'quantity' => $component['quantity'],
                ]);
            }

            return $product;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('catalog.products.created')]);

        return to_route('products.edit', $product);
    }

    /**
     * Show a product with its full price history.
     */
    public function edit(Product $product): Response
    {
        return Inertia::render('products/edit', [
            'product' => $product->only(['id', 'name', 'unit', 'shop_id', 'pack_size', 'sellable', 'archived_at']),
            'laborCost' => $product->labor_cost,
            'otherCost' => $product->other_cost,
            'shops' => $this->shops(),
            'prices' => $product->prices()->get(['id', 'purchase_price', 'sale_price', 'effective_from']),
            'components' => $product->components()->with('component:id,name,unit')->get()->map(fn (ProductComponent $component): array => [
                'component_product_id' => $component->component_product_id,
                'name' => $component->component->name,
                'unit' => $component->component->unit,
                'quantity' => $component->quantity,
            ])->values(),
            // Only products bought as they are can be components: one level of composition.
            'componentOptions' => $this->componentOptions($product),
            'isManufactured' => $product->components()->exists(),
            'usedIn' => Product::query()
                ->whereIn('id', ProductComponent::query()->where('component_product_id', $product->id)->select('product_id'))
                ->orderBy('name')
                ->pluck('name')
                ->all(),
            'today' => today()->toDateString(),
        ]);
    }

    /**
     * Update the details of a product. Prices are never touched here.
     */
    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        Gate::authorize('catalog.products');

        $product->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('catalog.products.updated')]);

        return to_route('products.index');
    }

    /**
     * Archive a product: it leaves new compositions but stays in past orders.
     */
    public function archive(Product $product): RedirectResponse
    {
        $product->forceFill(['archived_at' => now()])->save();

        return back();
    }

    /**
     * Bring an archived product back.
     */
    public function restore(Product $product): RedirectResponse
    {
        $product->forceFill(['archived_at' => null])->save();

        return back();
    }

    /**
     * The products that can go into a composition: bought as they are (one level only), not archived.
     *
     * @return Collection<int, array{id: int, name: string, unit: string, purchase_price: int|float|null}>
     */
    private function componentOptions(?Product $except = null)
    {
        return Product::query()
            ->whereNull('archived_at')
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->whereDoesntHave('components')
            ->with('currentPrice')
            ->orderBy('name')
            ->get(['id', 'name', 'unit'])
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'unit' => $product->unit,
                'purchase_price' => $product->currentPrice?->purchase_price,
            ])
            ->values();
    }

    /**
     * @return Collection<int, Shop>
     */
    private function shops()
    {
        return Shop::query()->orderBy('name')->get(['id', 'name']);
    }
}
