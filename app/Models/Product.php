<?php

namespace App\Models;

use App\Casts\Amount;
use App\Models\Concerns\Audited;
use App\Support\Search;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A product of the catalog. Its prices live in the price history.
 *
 * @property int $id
 * @property string $name
 * @property string $unit
 * @property int|null $shop_id
 * @property bool $sellable Whether the product can be put in a kit (false: only a component or bought for the stock).
 * @property int|float $labor_cost Labour cost added to the components for one manufactured unit (0 for a bought product).
 * @property int|float $other_cost Other costs (transport, packaging...) added to the components for one manufactured unit.
 * @property int $pack_size Units sold by the shop in one package (1 when sold one by one).
 * @property Carbon|null $archived_at
 */
#[Fillable(['name', 'unit', 'shop_id', 'pack_size', 'sellable', 'labor_cost', 'other_cost'])]
class Product extends Model
{
    use Audited;

    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'pack_size' => 'integer', 'sellable' => 'boolean', 'labor_cost' => Amount::class, 'other_cost' => Amount::class];
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * Every price the product ever had, newest first.
     *
     * @return HasMany<ProductPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class)
            ->orderByDesc('effective_from')
            ->orderByDesc('id');
    }

    /**
     * The latest price already in effect.
     *
     * @return HasOne<ProductPrice, $this>
     */
    public function currentPrice(): HasOne
    {
        return $this->hasOne(ProductPrice::class)->ofMany(
            ['effective_from' => 'max', 'id' => 'max'],
            fn (Builder $query) => $query->whereDate('effective_from', '<=', today()),
        );
    }

    /**
     * What is in stock for the product (no row until the first movement).
     *
     * @return HasOne<ProductStock, $this>
     */
    public function stock(): HasOne
    {
        return $this->hasOne(ProductStock::class);
    }

    /**
     * What a manufactured product is made of. Empty for a product that is bought as it is.
     *
     * @return HasMany<ProductComponent, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(ProductComponent::class)->orderBy('id');
    }

    /**
     * Whether the product is made of other products: then it is never bought itself, its components are (it never
     * appears on a purchase order).
     */
    public function isManufactured(): bool
    {
        return $this->components->isNotEmpty();
    }

    /**
     * The columns a list of products can be sorted by (the keys of the column headers).
     */
    public const SORTABLE = ['name', 'shop'];

    /**
     * Sorts a list of products by one of the SORTABLE keys, by name when none is given.
     *
     * @param  Builder<Product>  $query
     * @param  'asc'|'desc'  $direction
     * @return Builder<Product>
     */
    public function scopeSortedBy(Builder $query, ?string $sort, string $direction = 'asc'): Builder
    {
        return (match ($sort) {
            'shop' => $query->orderBy(Shop::query()->select('name')->whereColumn('shops.id', 'products.shop_id'), $direction),
            default => $query->orderBy('name', $sort === 'name' ? $direction : 'asc'),
        })->orderBy('id');
    }

    /**
     * Match a term against the name of the product and the name of its shop.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        return $query->where(function (Builder $inner) use ($term): void {
            Search::contains($inner, 'name', $term);
            $inner->orWhereHas('shop', fn (Builder $shops) => Search::contains($shops, 'name', $term));
        });
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeNotArchived(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }
}
