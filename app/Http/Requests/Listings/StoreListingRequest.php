<?php

namespace App\Http\Requests\Listings;

use App\Enums\ListingCondition;
use App\Models\Category;
use App\Models\City;
use App\Models\State;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /api/listings (multipart/form-data)
 *
 * category, title, description, condition, price (naira), negotiable (1/0), quantity,
 * state (slug), city (name), delivery[] (meetup, seller_delivery), specs[key], photos[]
 */
class StoreListingRequest extends FormRequest
{
    private ?Category $categoryModel = null;

    private ?State $stateModel = null;

    private ?City $cityModel = null;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $bool = fn ($v) => in_array($v, [true, 1, '1', 'true', 'yes', 'on'], true);

        $specs = collect((array) $this->input('specs', []))
            ->map(fn ($v) => is_string($v) ? trim($v) : $v)
            ->filter(fn ($v) => $v !== null && $v !== '')
            ->all();

        // Vehicle ads are never delivered through Rezlify, so there is nothing to choose.
        $chatOnly = \Illuminate\Support\Facades\DB::table('categories as c')->join('categories as p', 'p.id', '=', 'c.parent_id')
            ->where('c.slug', (string) $this->input('category'))->whereIn('p.slug', \App\Support\ChatOnly::ROOTS)->exists();
        if ($chatOnly && ! $this->input('delivery')) {
            $this->merge(['delivery' => ['meetup']]);
        }
        if ($this->has('contact_phone')) {
            $raw = trim((string) $this->input('contact_phone'));
            $this->merge(['contact_phone' => $raw === '' ? null : (\App\Support\Phone::normalize($raw) ?? 'invalid')]);
        }

        // A property has no condition or quantity to choose.
        if (\App\Support\Property::isCategory((string) $this->input('category'))) {
            $this->merge(['condition' => 'nigerian_used', 'quantity' => 1]);
        }

        $this->merge([
            'title' => trim((string) $this->input('title')),
            'description' => trim((string) $this->input('description')),
            'price' => preg_replace('/\D/', '', (string) $this->input('price')),
            'negotiable' => $bool($this->input('negotiable')),
            'quantity' => $this->input('quantity', 1),
            'specs' => $specs,
        ]);
    }

    public function rules(): array
    {
        $maxPhotos = (int) config('rezlify.listings.max_photos', 10);
        $maxKb = (int) config('rezlify.listings.photo_max_kb', 10240);

        return [
            'category' => ['required', 'string', 'exists:categories,slug'],
            'title' => ['required', 'string', 'min:5', 'max:120'],
            'description' => ['required', 'string', 'min:20', 'max:5000'],
            'condition' => ['required', Rule::enum(ListingCondition::class)],
            'price' => ['required', 'integer', 'min:100', 'max:100000000000'],
            'negotiable' => ['boolean'],
            'quantity' => ['required', 'integer', 'min:1', 'max:9999'],
            'state' => ['required', 'string', 'exists:states,slug'],
            'city' => ['required', 'string', 'max:80'],
            'delivery' => ['required', 'array', 'min:1'],
            'delivery.*' => ['string', Rule::in(['meetup', 'seller_delivery'])],
            'specs' => ['array'],
            'contact_phone' => ['nullable', 'string', 'regex:/^\+234[789][01]\d{8}$/'],
            'fits' => ['nullable', 'array', 'max:10'],
            'fits.*.make' => ['required', 'string', 'max:60'],
            'fits.*.model' => ['nullable', 'string', 'max:60'],
            'fits.*.from' => ['nullable', 'integer', 'between:1980,2027'],
            'fits.*.to' => ['nullable', 'integer', 'between:1980,2027'],
            'specs.*' => ['nullable', 'string', 'max:120'],
            'photos' => ['required', 'array', 'min:1', "max:{$maxPhotos}"],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', "max:{$maxKb}"],
        ];
    }

    public function messages(): array
    {
        return [
            'contact_phone.regex' => 'Enter a Nigerian mobile number, like 0803 123 4567.',
            'fits.*.make.required' => 'Choose the make it fits.',
            'photos.required' => 'Add at least one photo.',
            'photos.max' => 'You can add up to :max photos.',
            'photos.*.max' => 'Each photo must be 10MB or smaller.',
            'photos.*.image' => 'Only photos (JPG, PNG or WebP) can be uploaded.',
            'price.min' => 'Enter a price of at least ₦100.',
            'delivery.required' => 'Pick at least one way to get the item to the buyer.',
        ];
    }

    /** Checks that need the database: leaf category, city in state, and the category's own fields. */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $category = Category::with('fields')->where('slug', $this->input('category'))->where('is_active', true)->first();
                if (! $category || Category::where('parent_id', $category->id)->exists()) {
                    $validator->errors()->add('category', 'Pick a specific category, e.g. Mobile Phones.');

                    return;
                }

                $state = State::where('slug', $this->input('state'))->first();
                $city = $state
                    ? City::where('state_id', $state->id)->where('slug', Str::slug((string) $this->input('city')))->first()
                    : null;
                if (! $city) {
                    $validator->errors()->add('city', 'Choose a city in the selected state.');
                }

                // Each category has its own list of conditions (clothes: thrift / fairly used, no "refurbished").
                $conditions = $category->conditionOptions();
                if (! array_key_exists((string) $this->input('condition'), $conditions)) {
                    $validator->errors()->add('condition', 'Choose one of: '.implode(', ', $conditions).'.');
                }

                $specs = (array) $this->input('specs', []);
                foreach ($category->fields as $field) {
                    // Details that depend on another answer (shoe size only for shoes) are skipped and dropped when they don't apply.
                    if (! $field->appliesTo($specs)) {
                        unset($specs[$field->key]);

                        continue;
                    }

                    $value = $specs[$field->key] ?? null;
                    $name = trim(preg_replace('/\s*\(.*\)$/', '', $field->label));

                    if ($field->is_required && ($value === null || $value === '')) {
                        $validator->errors()->add("specs.{$field->key}", "{$name} is required.");

                        continue;
                    }
                    if ($value === null || $value === '') {
                        continue;
                    }
                    if ($field->type === 'select' && ! in_array($value, $field->options ?? [], true)) {
                        if ($field->is_required) {
                            $validator->errors()->add("specs.{$field->key}", "Choose a valid {$name}.");
                        } else {
                            // An optional detail with an old or unknown answer (e.g. colour typed as "Sierra Blue"
                            // before it became a list) is left out instead of blocking the save.
                            unset($specs[$field->key]);
                        }

                        continue;
                    }
                    if ($field->type === 'date') {
                        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
                        if (! $date || $date->format('Y-m-d') !== (string) $value) {
                            $validator->errors()->add("specs.{$field->key}", "Choose a valid {$name} date.");
                        } elseif ($field->key === 'best_before' && (string) $value < now('Africa/Lagos')->toDateString()) {
                            // Food past its date can't be listed.
                            $validator->errors()->add("specs.{$field->key}", 'This date has already passed. Food past its best-before date can\'t be sold on Rezlify.');
                        }

                        continue;
                    }
                    if ($field->type === 'number' && ! is_numeric($value)) {
                        $validator->errors()->add("specs.{$field->key}", "{$name} must be a number.");
                    }
                    if ($field->type === 'boolean') {
                        $specs[$field->key] = in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true) ? 'yes' : 'no';
                    }
                }

                if (($specs['fit'] ?? null) === 'A particular vehicle' && ! $this->input('fits')) {
                    $validator->errors()->add('fits', 'Say which vehicle it fits.');
                }

                if (\App\Support\Property::isCategory($category->slug)) {
                    if ($this instanceof ProductListingRequest) {
                        $validator->errors()->add('category', 'Post property from Sell, not from your products.');
                    } elseif (! $this instanceof UpdateListingRequest && count((array) $this->file('photos')) < 3) {
                        $validator->errors()->add('photos', 'Add at least 3 photos of the property.');
                    }
                }
                // Posting a property may carry a fee, so an ad can't be turned into one (or back).
                if ($this instanceof UpdateListingRequest) {
                    $current = \App\Models\Listing::query()->with('category')->find($this->route('id'));
                    if ($current && \App\Support\Property::is($current) !== \App\Support\Property::isCategory($category->slug)) {
                        $validator->errors()->add('category', 'An ad can\'t be moved into or out of Property. Post a new ad instead.');
                    }
                }

                // Only keep keys this category actually has.
                $allowed = $category->fields->pluck('key')->all();
                $this->merge(['specs' => array_intersect_key($specs, array_flip($allowed))]);

                $this->categoryModel = $category;
                $this->stateModel = $state;
                $this->cityModel = $city;
            },
        ];
    }

    public function categoryModel(): Category
    {
        return $this->categoryModel;
    }

    public function stateModel(): State
    {
        return $this->stateModel;
    }

    public function cityModel(): City
    {
        return $this->cityModel;
    }
}
