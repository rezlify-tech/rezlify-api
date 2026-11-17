<?php

namespace App\Http\Requests\Listings;

/**
 * POST /api/me/listings/{id} (multipart/form-data): edit an ad.
 *
 * The same fields as posting an ad, plus the photo order:
 *   order[]   "p12" keeps existing photo 12, "n0" is the first new upload, "n1" the second…
 *             The first one is the cover. Existing photos left out are deleted.
 *   photos[]  new uploads only (optional)
 */
class UpdateListingRequest extends StoreListingRequest
{
    public function rules(): array
    {
        $maxPhotos = (int) config('rezlify.listings.max_photos', 10);

        $rules = parent::rules();
        $rules['photos'] = ['nullable', 'array', "max:{$maxPhotos}"];
        $rules['order'] = ['required', 'array', 'min:1', "max:{$maxPhotos}"];
        $rules['order.*'] = ['string', 'distinct', 'regex:/^(p\d+|n\d+)$/'];

        return $rules;
    }

    public function messages(): array
    {
        return parent::messages() + [
            'order.required' => 'Keep or add at least one photo.',
            'order.min' => 'Keep or add at least one photo.',
            'order.max' => 'You can have up to :max photos.',
        ];
    }
}
