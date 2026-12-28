<?php

namespace App\Http\Requests\Listings;

use App\Models\SiteProduct;

/**
 * The marketplace details for a product: category, condition, place and delivery. The rest of the ad comes from
 * the product, and is checked by the same rules as any new ad.
 */
class ProductListingRequest extends StoreListingRequest
{
    public ?SiteProduct $product = null;

    protected function prepareForValidation(): void
    {
        $this->product = SiteProduct::query()->where('user_id', $this->user()->id)->findOrFail((int) $this->route('id'));

        $this->merge([
            'title' => mb_substr($this->product->name, 0, 120),
            'description' => mb_substr((string) $this->product->description, 0, 5000),
            'price' => intdiv($this->product->price, 100),
            'quantity' => max(1, min(9999, (int) floor(\App\Services\Listings\ProductMarket::total($this->product)))),
        ]);
        parent::prepareForValidation();
    }

    public function rules(): array
    {
        return collect(parent::rules())->except(['photos', 'photos.*'])->all();
    }
}
