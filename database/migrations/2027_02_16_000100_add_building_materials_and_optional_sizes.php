<?php

use App\Models\Category;
use App\Models\CategoryAttribute;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Building materials in the marketplace, and clothes and shoe sizes no longer compulsory. */
return new class extends Migration
{
    public function up(): void
    {
        $fashion = DB::table('categories')->whereIn('slug', ['mens-fashion', 'womens-fashion', 'kids-clothing-toys'])->pluck('id');
        DB::table('category_attributes')->whereIn('category_id', $fashion)->whereIn('key', ['size', 'shoe_size'])->update(['is_required' => false]);

        $root = Category::query()->updateOrCreate(['slug' => 'building-materials'], [
            'name' => 'Building Materials', 'icon' => 'bricks', 'is_active' => true,
            'sort_order' => (int) Category::query()->whereNull('parent_id')->where('slug', '!=', 'building-materials')->max('sort_order') + 1,
        ]);

        // slug, name, types, sold per, brand label, size label
        foreach ([
        ['cement-blocks', 'Cement & Blocks', ['Cement', 'Blocks', 'Interlocking stones', 'Other'], ['Bag', 'Piece', 'Trip', 'Tonne'], 'Brand (e.g. Dangote, BUA)', null],
        ['sand-stones', 'Sand & Stones', ['Sharp sand', 'Plaster sand', 'Filling sand / laterite', 'Granite', 'Gravel', 'Stone dust', 'Other'], ['Trip', 'Tonne', 'Bag'], null, 'Load size (e.g. 20 tonnes)'],
        ['iron-steel', 'Iron & Steel', ['Iron rods', 'BRC mesh', 'Binding wire', 'Pipes & angle iron', 'Steel sheets', 'Nails', 'Other'], ['Length', 'Tonne', 'Roll', 'Bag', 'Piece'], 'Brand', 'Size (e.g. 12mm)'],
        ['roofing-wood', 'Roofing & Wood', ['Roofing sheets', 'Stone-coated roofing', 'Planks', 'Plywood / boards', 'POP & ceiling', 'Gutters', 'Other'], ['Piece', 'Metre', 'Bundle', 'Square metre', 'Bag'], 'Brand', 'Size or gauge'],
        ['tiles-paint', 'Tiles & Paint', ['Floor tiles', 'Wall tiles', 'Paint', 'Screeding / putty', 'Tile adhesive', 'Wallpaper', 'Other'], ['Carton', 'Square metre', 'Bucket', 'Bag', 'Piece'], 'Brand', 'Size (e.g. 60 x 60cm, 20 litres)'],
        ['plumbing-electrical', 'Plumbing & Electrical', ['Pipes & fittings', 'Water tank', 'Water pump', 'Toilet & basin', 'Cables & wires', 'Switches & sockets', 'Lighting', 'Other'], ['Piece', 'Roll', 'Length', 'Set', 'Pack'], 'Brand', 'Size or rating'],
        ['doors-windows', 'Doors, Windows & Gates', ['Security door', 'Wooden door', 'Aluminium window', 'Burglary proof', 'Gate', 'Glass', 'Other'], ['Piece', 'Set', 'Square metre'], null, 'Size'],
        ] as $i => [$slug, $name, $types, $units, $brand, $size]) {
            $category = Category::query()->updateOrCreate(['slug' => $slug], [
                'parent_id' => $root->id, 'name' => $name, 'sort_order' => $i + 1, 'is_active' => true,
                'conditions' => ['brand_new' => 'Brand new', 'nigerian_used' => 'Used / left over'],
            ]);
            $fields = [
                ['type', 'Type', 'select', $types, true, true],
                $brand ? ['brand', $brand, 'text', null, false, false] : null,
                $size ? ['size', $size, 'text', null, false, false] : null,
                ['unit', 'Sold per', 'select', $units, true, true],
            ];
            foreach (array_values(array_filter($fields)) as $n => [$key, $label, $type, $options, $required, $filterable]) {
                CategoryAttribute::query()->updateOrCreate(['category_id' => $category->id, 'key' => $key], [
                    'label' => $label, 'type' => $type, 'options' => $options,
                    'is_required' => $required, 'is_filterable' => $filterable, 'sort_order' => $n + 1,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Ads may already sit in these categories, so they are left in place.
    }
};
