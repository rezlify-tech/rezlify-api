<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Category tree and the extra fields sellers fill for each category.
 * Safe to run again: existing categories and fields are updated, not duplicated.
 */
class CategorySeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->tree() as $rootIndex => $root) {
            $parent = Category::updateOrCreate(
                ['slug' => Str::slug($root['name'])],
                ['name' => $root['name'], 'icon' => $root['icon'], 'parent_id' => null, 'sort_order' => $rootIndex, 'is_active' => true],
            );

            foreach ($root['children'] as $childIndex => $child) {
                $category = Category::updateOrCreate(
                    ['slug' => Str::slug($child['name'])],
                    ['name' => $child['name'], 'icon' => $child['icon'] ?? $root['icon'], 'parent_id' => $parent->id, 'sort_order' => $childIndex, 'is_active' => true],
                );

                foreach ($child['fields'] as $fieldIndex => $field) {
                    $category->fields()->updateOrCreate(
                        ['key' => $field['key']],
                        [
                            'label' => $field['label'],
                            'type' => $field['type'],
                            'options' => $field['options'],
                            'is_required' => $field['required'],
                            'is_filterable' => $field['filterable'],
                            'sort_order' => $fieldIndex,
                        ],
                    );
                }
            }
        }
    }

    /* ------------------------------ field helpers ----------------------------- */

    private static function select(string $key, string $label, array $options, bool $required = false, bool $filterable = true): array
    {
        return compact('key', 'label', 'options', 'required', 'filterable') + ['type' => 'select'];
    }

    private static function text(string $key, string $label, bool $required = false, bool $filterable = false): array
    {
        return compact('key', 'label', 'required', 'filterable') + ['type' => 'text', 'options' => null];
    }

    private static function number(string $key, string $label, bool $required = false, bool $filterable = false): array
    {
        return compact('key', 'label', 'required', 'filterable') + ['type' => 'number', 'options' => null];
    }

    private static function boolean(string $key, string $label, bool $filterable = true): array
    {
        return compact('key', 'label', 'filterable') + ['type' => 'boolean', 'options' => null, 'required' => false];
    }

    /* --------------------------------- options -------------------------------- */

    private const PHONE_BRANDS = ['Apple', 'Samsung', 'Tecno', 'Infinix', 'itel', 'Xiaomi', 'Redmi', 'Oppo', 'Vivo', 'Realme', 'Google Pixel', 'OnePlus', 'Nokia', 'Huawei', 'Other'];
    private const STORAGE = ['16GB', '32GB', '64GB', '128GB', '256GB', '512GB', '1TB'];
    private const PHONE_RAM = ['2GB', '3GB', '4GB', '6GB', '8GB', '12GB', '16GB'];
    private const LAPTOP_BRANDS = ['Apple', 'HP', 'Dell', 'Lenovo', 'Asus', 'Acer', 'Microsoft', 'Samsung', 'Toshiba', 'Other'];
    private const PROCESSORS = [
        'Intel Celeron / Pentium', 'Intel Core i3', 'Intel Core i5', 'Intel Core i7', 'Intel Core i9', 'Intel Core Ultra',
        'AMD Ryzen 3', 'AMD Ryzen 5', 'AMD Ryzen 7', 'AMD Ryzen 9',
        'Apple M1', 'Apple M2', 'Apple M3', 'Apple M4', 'Other',
    ];
    private const LAPTOP_RAM = ['4GB', '8GB', '12GB', '16GB', '24GB', '32GB', '64GB'];
    private const LAPTOP_STORAGE = ['128GB', '256GB', '512GB', '1TB', '2TB'];

    /* ---------------------------------- tree ---------------------------------- */

    private function tree(): array
    {
        return [
            [
                'name' => 'Phones & Tablets',
                'icon' => 'phone',
                'children' => [
                    [
                        'name' => 'Mobile Phones',
                        'fields' => [
                            self::select('brand', 'Brand', self::PHONE_BRANDS, required: true),
                            self::text('model', 'Model (e.g. iPhone 13 Pro)', required: true),
                            self::select('storage', 'Storage', self::STORAGE, required: true),
                            self::select('ram', 'RAM', self::PHONE_RAM),
                            self::number('battery_health', 'Battery health (%)'),
                            self::text('colour', 'Colour'),
                            self::boolean('dual_sim', 'Dual SIM'),
                            self::text('imei', 'IMEI (kept private, used for checks)', filterable: false),
                        ],
                    ],
                    [
                        'name' => 'Tablets',
                        'fields' => [
                            self::select('brand', 'Brand', ['Apple', 'Samsung', 'Lenovo', 'Xiaomi', 'Huawei', 'Amazon', 'Other'], required: true),
                            self::text('model', 'Model (e.g. iPad Air 5)', required: true),
                            self::select('storage', 'Storage', self::STORAGE, required: true),
                            self::select('connectivity', 'Connectivity', ['Wi-Fi only', 'Wi-Fi + Cellular']),
                        ],
                    ],
                    [
                        'name' => 'Phone & Tablet Accessories',
                        'icon' => 'headphones',
                        'fields' => [
                            self::select('type', 'Type', ['Charger', 'Power bank', 'Earbuds / Headphones', 'Smartwatch', 'Phone case', 'Screen protector', 'Cable', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Computers',
                'icon' => 'laptop',
                'children' => [
                    [
                        'name' => 'Laptops',
                        'fields' => [
                            self::select('brand', 'Brand', self::LAPTOP_BRANDS, required: true),
                            self::text('model', 'Model (e.g. HP EliteBook 840 G5)', required: true),
                            self::select('processor', 'Processor', self::PROCESSORS, required: true),
                            self::select('ram', 'RAM', self::LAPTOP_RAM, required: true),
                            self::select('storage', 'Storage', self::LAPTOP_STORAGE, required: true),
                            self::select('storage_type', 'Storage type', ['SSD', 'HDD', 'SSD + HDD']),
                            self::number('screen_size', 'Screen size (inches)'),
                            self::boolean('touchscreen', 'Touchscreen'),
                        ],
                    ],
                    [
                        'name' => 'Desktops & Monitors',
                        'fields' => [
                            self::select('type', 'Type', ['Desktop', 'All-in-one', 'Monitor', 'Mac mini / Mac Studio'], required: true),
                            self::text('brand', 'Brand'),
                            self::select('processor', 'Processor', self::PROCESSORS),
                            self::select('ram', 'RAM', self::LAPTOP_RAM),
                            self::number('screen_size', 'Screen size (inches)'),
                        ],
                    ],
                    [
                        'name' => 'Computer Accessories',
                        'fields' => [
                            self::select('type', 'Type', ['Keyboard', 'Mouse', 'Laptop bag', 'Charger', 'External drive / Flash', 'Printer', 'Router / MiFi', 'UPS', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'TV, Audio & Gaming',
                'icon' => 'tv',
                'children' => [
                    [
                        'name' => 'TVs',
                        'fields' => [
                            self::select('brand', 'Brand', ['Samsung', 'LG', 'Hisense', 'Sony', 'TCL', 'Polystar', 'Scanfrost', 'Other'], required: true),
                            self::number('screen_size', 'Screen size (inches)', required: true, filterable: true),
                            self::boolean('smart_tv', 'Smart TV'),
                        ],
                    ],
                    [
                        'name' => 'Speakers & Sound Systems',
                        'icon' => 'speaker',
                        'fields' => [
                            self::select('type', 'Type', ['Bluetooth speaker', 'Soundbar', 'Home theatre', 'Sound system', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        'name' => 'Video Games & Consoles',
                        'icon' => 'gamepad',
                        'fields' => [
                            self::select('type', 'Type', ['Console', 'Game', 'Controller', 'Accessory'], required: true),
                            self::select('platform', 'Platform', ['PlayStation 5', 'PlayStation 4', 'Xbox Series X|S', 'Xbox One', 'Nintendo Switch', 'PC', 'Other'], required: true),
                        ],
                    ],
                    [
                        'name' => 'Cameras',
                        'icon' => 'camera',
                        'fields' => [
                            self::select('type', 'Type', ['DSLR', 'Mirrorless', 'Action camera', 'Lens', 'Drone', 'Accessory'], required: true),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Power & Solar',
                'icon' => 'bolt',
                'children' => [
                    [
                        'name' => 'Generators',
                        'fields' => [
                            self::text('brand', 'Brand', required: true),
                            self::number('capacity_kva', 'Capacity (kVA)', required: true, filterable: true),
                            self::select('fuel_type', 'Fuel type', ['Petrol', 'Diesel', 'Gas', 'Dual fuel'], required: true),
                            self::boolean('soundproof', 'Soundproof'),
                        ],
                    ],
                    [
                        'name' => 'Inverters & Batteries',
                        'fields' => [
                            self::select('type', 'Type', ['Inverter', 'Battery', 'Inverter + battery set', 'Power station'], required: true),
                            self::number('capacity_kva', 'Capacity (kVA)', filterable: true),
                            self::select('battery_type', 'Battery type', ['Lithium', 'Tubular', 'Gel / AGM', 'Not applicable']),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        'name' => 'Solar Panels',
                        'icon' => 'sun',
                        'fields' => [
                            self::number('wattage', 'Wattage per panel (W)', required: true, filterable: true),
                            self::select('panel_type', 'Panel type', ['Monocrystalline', 'Polycrystalline', 'Not sure']),
                            self::number('quantity_in_set', 'Panels in this listing'),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Home & Appliances',
                'icon' => 'home',
                'children' => [
                    [
                        'name' => 'Kitchen Appliances',
                        'icon' => 'fridge',
                        'fields' => [
                            self::select('type', 'Type', ['Fridge', 'Freezer', 'Microwave', 'Blender', 'Gas cooker', 'Oven', 'Air fryer', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        // Not "Home Appliances": that slug would clash with the parent "Home & Appliances".
                        'name' => 'Appliances',
                        'fields' => [
                            self::select('type', 'Type', ['Air conditioner', 'Washing machine', 'Fan', 'Rechargeable fan / lamp', 'Iron', 'Water dispenser', 'Vacuum cleaner', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        'name' => 'Furniture',
                        'icon' => 'sofa',
                        'fields' => [
                            self::select('type', 'Type', ['Bed', 'Mattress', 'Sofa', 'Chair', 'Table', 'Wardrobe', 'Shelf', 'Office furniture', 'Other'], required: true),
                            self::text('material', 'Material'),
                        ],
                    ],
                    [
                        'name' => 'Kitchenware & Decor',
                        'fields' => [
                            self::text('type', 'What is it?', required: true),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Fashion & Beauty',
                'icon' => 'shirt',
                'children' => [
                    [
                        'name' => "Men's Fashion",
                        'fields' => [
                            self::select('type', 'Type', ['Clothing', 'Native wear', 'Shoes', 'Watches', 'Bags', 'Accessories'], required: true),
                            self::text('size', 'Size'),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        'name' => "Women's Fashion",
                        'fields' => [
                            self::select('type', 'Type', ['Clothing', 'Native wear', 'Shoes', 'Bags', 'Jewellery', 'Watches', 'Accessories'], required: true),
                            self::text('size', 'Size'),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        'name' => 'Hair & Wigs',
                        'icon' => 'sparkles',
                        'fields' => [
                            self::select('type', 'Type', ['Wig', 'Hair extensions / Bundles', 'Hair products'], required: true),
                            self::select('hair_type', 'Hair type', ['Human hair', 'Synthetic', 'Blend']),
                            self::number('length_inches', 'Length (inches)', filterable: true),
                        ],
                    ],
                    [
                        'name' => 'Beauty & Personal Care',
                        'icon' => 'sparkles',
                        'fields' => [
                            self::select('type', 'Type', ['Skincare', 'Makeup', 'Fragrance', 'Hair care', 'Grooming', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Books & Education',
                'icon' => 'book',
                'children' => [
                    [
                        'name' => 'Textbooks',
                        'fields' => [
                            self::text('author', 'Author'),
                            self::text('edition', 'Edition'),
                            self::text('course_code', 'Course code (e.g. CSC 201)', filterable: true),
                            self::text('institution', 'School / Institution', filterable: true),
                            self::text('isbn', 'ISBN'),
                        ],
                    ],
                    [
                        'name' => 'Novels & General Books',
                        'fields' => [
                            self::text('author', 'Author'),
                            self::select('genre', 'Genre', ['Fiction', 'Non-fiction', 'Christian / Religious', 'Business & Finance', 'Self-help', 'Children', 'Other']),
                        ],
                    ],
                    [
                        'name' => 'Past Questions & Study Materials',
                        'fields' => [
                            self::text('institution', 'School / Exam (e.g. FUTA, JAMB, WAEC)', required: true, filterable: true),
                            self::text('course_code', 'Course / Subject', filterable: true),
                            self::text('year', 'Year(s)'),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Students & Kids',
                'icon' => 'backpack',
                'children' => [
                    [
                        'name' => 'Hostel Essentials',
                        'fields' => [
                            self::select('type', 'Type', ['Mattress', 'Reading table / Chair', 'Rechargeable lamp / Fan', 'Cooking items', 'Storage box', 'Other'], required: true),
                        ],
                    ],
                    [
                        'name' => 'Baby Gear',
                        'icon' => 'baby',
                        'fields' => [
                            self::select('type', 'Type', ['Stroller', 'Car seat', 'Cot / Crib', 'Walker', 'Baby carrier', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        'name' => "Kids' Clothing & Toys",
                        'fields' => [
                            self::select('type', 'Type', ['Clothing', 'Shoes', 'Toys', 'School items'], required: true),
                            self::text('age_range', 'Age range (e.g. 3-5 years)'),
                        ],
                    ],
                ],
            ],
        ];
    }
}
