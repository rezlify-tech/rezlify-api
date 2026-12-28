<?php

use App\Models\Category;
use App\Models\CategoryAttribute;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Property for rent or sale. No payment for the property itself: people chat or call.
 * Staff may charge for posting one, and posters are asked whether it is still available.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'total_cost' => fn (Blueprint $t) => $t->unsignedBigInteger('total_cost')->nullable(),
            'fee_due' => fn (Blueprint $t) => $t->unsignedBigInteger('fee_due')->nullable(),
            'confirmed_at' => fn (Blueprint $t) => $t->timestamp('confirmed_at')->nullable(),
            'asked_at' => fn (Blueprint $t) => $t->timestamp('asked_at')->nullable(),
        ] as $column => $add) {
            if (! Schema::hasColumn('listings', $column)) {
                Schema::table('listings', fn (Blueprint $t) => $add($t));
            }
        }

        if (! Schema::hasTable('property_fee_payments')) {
            Schema::create('property_fee_payments', function (Blueprint $table) {
                $table->id();
                // The record of the money stays if the ad is deleted.
                $table->foreignUlid('listing_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
                $table->string('title', 160);
                $table->unsignedBigInteger('amount');
                $table->unsignedBigInteger('fees')->default(0);
                $table->string('reference', 40)->unique();
                $table->string('status', 12)->default('pending');
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
                $table->index(['listing_id', 'status']);
            });
        }

        $root = Category::query()->updateOrCreate(['slug' => 'property'], [
            'name' => 'Property', 'icon' => 'home', 'is_active' => true,
            'sort_order' => (int) Category::query()->whereNull('parent_id')->where('slug', '!=', 'property')->max('sort_order') + 1,
        ]);

        $many = array_map('strval', range(0, 10));
        $furnishing = ['Unfurnished', 'Semi furnished', 'Furnished'];
        $who = ['Owner', 'Agent', 'Current tenant'];
        $features = [['water', 'Steady water'], ['prepaid', 'Prepaid meter'], ['fenced', 'Fenced'], ['parking', 'Parking'], ['security', 'Security'], ['borehole', 'Borehole'], ['tiled', 'Tiled'], ['wardrobes', 'Wardrobes']];
        $titles = ['C of O', "Governor's consent", 'Deed of assignment', 'Survey plan', 'Family receipt', 'None yet'];

        // [key, label, type, options, required, filterable]
        $type = fn (array $options) => ['property_type', 'Property type', 'select', $options, true, true];
        $rooms = [
            ['bedrooms', 'Bedrooms', 'select', $many, true, true],
            ['bathrooms', 'Bathrooms', 'select', $many, false, false],
            ['toilets', 'Toilets', 'select', $many, false, false],
            ['furnishing', 'Furnishing', 'select', $furnishing, false, true],
        ];
        $landmark = ['landmark', 'Street or landmark', 'text', null, true, false];
        $has = array_map(fn ($f) => [$f[0], $f[1], 'boolean', null, false, false], $features);
        $poster = ['poster', 'Listed by', 'select', $who, true, true];
        $fees = [
            ['agency_fee', 'Agency fee (₦)', 'number', null, false, false],
            ['agreement_fee', 'Agreement fee (₦)', 'number', null, false, false],
            ['caution_fee', 'Caution deposit (₦)', 'number', null, false, false],
            ['service_charge', 'Service charge (₦)', 'number', null, false, false],
        ];
        $flats = ['Single room', 'Self contain', 'Mini flat', '1 bedroom flat', '2 bedroom flat', '3 bedroom flat', '4 bedroom flat', 'Duplex', 'Bungalow', 'Other'];

        foreach ([
            ['house-rent', 'House for rent', [$type($flats), ...$rooms, $landmark, ...$has, $poster, ...$fees]],
            ['house-sale', 'House for sale', [$type(['Bungalow', 'Duplex', 'Block of flats', 'Semi-detached', 'Terrace', 'Flat', 'Uncompleted building', 'Other']), ...$rooms, ['title_doc', 'Title document', 'select', $titles, false, true], $landmark, ...$has, $poster, $fees[0], $fees[1]]],
            ['short-let', 'Short let', [$type(['Room', 'Studio', '1 bedroom flat', '2 bedroom flat', '3 bedroom flat', 'Whole house', 'Other']), ...$rooms, $landmark, ...$has, $poster, $fees[2], $fees[3]]],
            ['land', 'Land', [$type(['Residential', 'Commercial', 'Farm land', 'Mixed use', 'Other']), ['land_size', 'Size (e.g. 1 plot, 100 x 100 ft)', 'text', null, true, false], ['title_doc', 'Title document', 'select', $titles, false, true], $landmark, ['fenced', 'Fenced', 'boolean', null, false, false], $poster, $fees[0], $fees[1]]],
            ['shop-office', 'Shop or office', [$type(['Shop', 'Office', 'Warehouse', 'Hall', 'Other']), ['land_size', 'Size (e.g. 10 x 12 ft)', 'text', null, false, false], $landmark, ...$has, $poster, ...$fees]],
            ['roommate', 'Roommate', [$type(['Own room', 'Shared room']), ['furnishing', 'Furnishing', 'select', $furnishing, false, true], ['wanted', 'Who can apply', 'select', ['Male', 'Female', 'Anyone'], true, true], $landmark, ...$has, $poster, $fees[2], $fees[3]]],
        ] as $i => [$slug, $name, $fields]) {
            $category = Category::query()->updateOrCreate(['slug' => $slug], [
                'name' => $name, 'parent_id' => $root->id, 'icon' => 'home', 'is_active' => true, 'sort_order' => $i + 1,
                // Property has no condition to choose; the ad form fills this in.
                'conditions' => ['nigerian_used' => 'Property'],
            ]);
            foreach ($fields as $n => [$key, $label, $kind, $options, $required, $filterable]) {
                CategoryAttribute::query()->updateOrCreate(['category_id' => $category->id, 'key' => $key], [
                    'label' => $label, 'type' => $kind, 'options' => $options, 'is_required' => $required,
                    'is_filterable' => $filterable, 'sort_order' => $n + 1,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('property_fee_payments');
    }
};
