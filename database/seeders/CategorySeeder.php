<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Support\SizeChart;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Category tree, the details sellers fill for each category, and which conditions fit it.
 * Safe to run again: existing categories and details are updated, and details no longer
 * in this list are removed from the form (old ads keep their saved values).
 *
 * Details can depend on another answer: ['when' => ['type' => ['Shoes']]] shows a detail
 * only when Type is Shoes. Keep in sync with the website's src/lib/mock/category-fields.ts.
 */
class CategorySeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->tree() as $rootIndex => $root) {
            $parent = Category::updateOrCreate(
                ['slug' => Str::slug($root['name'])],
                [
                    'name' => $root['name'], 'icon' => $root['icon'], 'parent_id' => null,
                    'conditions' => $root['conditions'] ?? null, 'sort_order' => $rootIndex, 'is_active' => true,
                ],
            );

            foreach ($root['children'] as $childIndex => $child) {
                $category = Category::updateOrCreate(
                    ['slug' => Str::slug($child['name'])],
                    [
                        'name' => $child['name'], 'icon' => $child['icon'] ?? $root['icon'], 'parent_id' => $parent->id,
                        'conditions' => $child['conditions'] ?? $root['conditions'] ?? null,
                        'sort_order' => $childIndex, 'is_active' => true,
                        'is_perishable' => $child['perishable'] ?? false,
                    ],
                );

                foreach ($child['fields'] as $fieldIndex => $field) {
                    $category->fields()->updateOrCreate(
                        ['key' => $field['key']],
                        [
                            'label' => $field['label'],
                            'type' => $field['type'],
                            'options' => $field['options'],
                            'show_when' => $field['when'],
                            'is_required' => $field['required'],
                            'is_filterable' => $field['filterable'],
                            'sort_order' => $fieldIndex,
                        ],
                    );
                }

                // Details dropped from the list leave the form (and filters).
                $category->fields()->whereNotIn('key', array_column($child['fields'], 'key'))->delete();
            }
        }
    }

    /* ------------------------------ field helpers ----------------------------- */

    private static function select(string $key, string $label, array $options, bool $required = false, bool $filterable = true, ?array $when = null): array
    {
        return compact('key', 'label', 'options', 'required', 'filterable', 'when') + ['type' => 'select'];
    }

    private static function text(string $key, string $label, bool $required = false, bool $filterable = false, ?array $when = null): array
    {
        return compact('key', 'label', 'required', 'filterable', 'when') + ['type' => 'text', 'options' => null];
    }

    private static function number(string $key, string $label, bool $required = false, bool $filterable = false, ?array $when = null): array
    {
        return compact('key', 'label', 'required', 'filterable', 'when') + ['type' => 'number', 'options' => null];
    }

    private static function date(string $key, string $label, bool $required = false, ?array $when = null): array
    {
        return compact('key', 'label', 'required', 'when') + ['type' => 'date', 'options' => null, 'filterable' => false];
    }

    private static function boolean(string $key, string $label, bool $filterable = true, ?array $when = null): array
    {
        return compact('key', 'label', 'filterable', 'when') + ['type' => 'boolean', 'options' => null, 'required' => false];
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
    private const COLOURS = ['Black', 'White', 'Grey', 'Silver', 'Gold', 'Rose gold', 'Blue', 'Navy', 'Green', 'Red', 'Pink', 'Purple', 'Yellow', 'Orange', 'Brown', 'Beige / Cream', 'Multicolour', 'Other'];
    private const SCREEN = ['No scratches', 'Light scratches', 'Cracked'];

    private const MEN_SIZES = ['XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL and above'];
    // Sizes are stored one way (shoes: the number used in Nigeria; dresses: UK size) and shown
    // in Nigerian, UK or US sizing as each person prefers. See App\Support\SizeChart.
    private const FABRICS = ['Cotton', 'Linen', 'Denim', 'Wool', 'Polyester', 'Ankara / Wax print', 'Lace', 'Aso-oke', 'Silk / Satin', 'Chiffon', 'Leather', 'Other'];
    private const KID_AGES = ['0-6 months', '6-12 months', '1-2 years', '3-4 years', '5-6 years', '7-9 years', '10-12 years', '13+ years'];

    /* ------------------------------- conditions ------------------------------- */

    // Clothes and shoes: "refurbished" and "faulty" don't fit; thrift (okrika) is its own thing.
    private const WEAR = ['brand_new' => 'Brand new', 'foreign_used' => 'Thrift / okrika', 'nigerian_used' => 'Fairly used'];
    // Things you can't really refurbish.
    private const GOODS = ['brand_new' => 'Brand new', 'foreign_used' => 'Foreign used', 'nigerian_used' => 'Used', 'faulty' => 'Needs repair'];
    private const BOOKS = ['brand_new' => 'New', 'nigerian_used' => 'Used'];
    private const BEAUTY = ['brand_new' => 'New / sealed', 'nigerian_used' => 'Opened / used'];
    // Food is only ever new.
    private const FOOD = ['brand_new' => 'New / sealed'];
    private const FRESH = ['brand_new' => 'Fresh'];

    /* ------------------------------ food helpers ------------------------------ */

    // How food is sold, including the market measures people use.
    private const FOOD_UNITS = [
        'Bag', 'Half bag', 'Carton', 'Pack', 'Crate', 'Bottle', 'Keg / gallon', 'Tin', 'Sachet', 'Roll', 'Piece',
        'Kg', 'Litre', 'Mudu', 'Derica', 'Paint bucket', 'Basket', 'Tuber', 'Bunch', 'Dozen', 'Other',
    ];

    /** The questions every grocery has: what it is, how it's sold, retail or wholesale. */
    private static function grocery(array $types, bool $packaged = true): array
    {
        return array_values(array_filter([
            self::select('type', 'Type', $types, required: true),
            $packaged ? self::text('brand', 'Brand') : null,
            self::text('pack_size', 'Size (e.g. 50kg, 25 litres, carton of 40)', required: $packaged),
            self::select('unit', 'Sold per', self::FOOD_UNITS, required: true),
            self::select('sale_type', 'Retail or wholesale', ['Retail', 'Wholesale'], required: true),
            self::number('min_order', 'Minimum order (wholesale)', when: ['sale_type' => ['Wholesale']]),
            $packaged ? self::date('best_before', 'Best before') : null,
            $packaged ? self::text('nafdac', 'NAFDAC number') : null,
        ]));
    }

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
                            self::select('colour', 'Colour', self::COLOURS),
                            self::number('battery_health', 'Battery health (%)'),
                            self::select('screen', 'Screen', self::SCREEN),
                            self::select('sim', 'SIM', ['Single SIM', 'Dual SIM', 'eSIM only', 'SIM + eSIM']),
                            self::boolean('box', 'Comes with box', filterable: false),
                            self::text('imei', 'IMEI (kept private, used for checks)'),
                        ],
                    ],
                    [
                        'name' => 'Tablets',
                        'fields' => [
                            self::select('brand', 'Brand', ['Apple', 'Samsung', 'Lenovo', 'Xiaomi', 'Huawei', 'Amazon', 'Tecno', 'Infinix', 'Other'], required: true),
                            self::text('model', 'Model (e.g. iPad Air 5)', required: true),
                            self::select('storage', 'Storage', self::STORAGE, required: true),
                            self::select('connectivity', 'Connectivity', ['Wi-Fi only', 'Wi-Fi + Cellular']),
                            self::select('colour', 'Colour', self::COLOURS),
                            self::select('screen', 'Screen', self::SCREEN),
                            self::boolean('pen', 'Comes with pen / pencil', filterable: false),
                        ],
                    ],
                    [
                        'name' => 'Phone & Tablet Accessories',
                        'icon' => 'headphones',
                        'fields' => [
                            self::select('type', 'Type', ['Charger', 'Power bank', 'Earbuds / Headphones', 'Smartwatch', 'Phone case', 'Screen protector', 'Cable', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                            self::text('compatible_with', 'Works with (e.g. iPhone 13, Type-C phones)', when: ['type' => ['Charger', 'Phone case', 'Screen protector', 'Cable']]),
                            self::select('capacity_mah', 'Capacity', ['5,000mAh', '10,000mAh', '20,000mAh', '30,000mAh', '40,000mAh+'], when: ['type' => ['Power bank']]),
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
                            self::select('graphics', 'Graphics', ['Built-in', 'NVIDIA graphics card', 'AMD graphics card']),
                            self::select('screen_size', 'Screen size', ['11-12"', '13-14"', '15-16"', '17"+']),
                            self::boolean('touchscreen', 'Touchscreen'),
                            self::boolean('backlit_keyboard', 'Backlit keyboard'),
                            self::select('battery', 'Battery lasts', ['Under 1 hour', '1-3 hours', '3-5 hours', '5+ hours'], filterable: false),
                        ],
                    ],
                    [
                        'name' => 'Desktops & Monitors',
                        'fields' => [
                            self::select('type', 'Type', ['Desktop', 'All-in-one', 'Monitor', 'Mac mini / Mac Studio'], required: true),
                            self::text('brand', 'Brand'),
                            self::select('processor', 'Processor', self::PROCESSORS, when: ['type' => ['Desktop', 'All-in-one', 'Mac mini / Mac Studio']]),
                            self::select('ram', 'RAM', self::LAPTOP_RAM, when: ['type' => ['Desktop', 'All-in-one', 'Mac mini / Mac Studio']]),
                            self::select('storage', 'Storage', self::LAPTOP_STORAGE, when: ['type' => ['Desktop', 'All-in-one', 'Mac mini / Mac Studio']]),
                            self::select('screen_size', 'Screen size', ['19-22"', '23-24"', '27"', '32"+'], when: ['type' => ['Monitor', 'All-in-one']]),
                            self::select('resolution', 'Resolution', ['HD', 'Full HD (1080p)', '2K / QHD', '4K'], when: ['type' => ['Monitor', 'All-in-one']]),
                        ],
                    ],
                    [
                        'name' => 'Computer Accessories',
                        'fields' => [
                            self::select('type', 'Type', ['Keyboard', 'Mouse', 'Laptop bag', 'Charger', 'External drive / Flash', 'Printer', 'Router / MiFi', 'UPS', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                            self::select('capacity', 'Capacity', ['16GB', '32GB', '64GB', '128GB', '256GB', '512GB', '1TB', '2TB+'], when: ['type' => ['External drive / Flash']]),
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
                            self::select('resolution', 'Resolution', ['HD', 'Full HD', '4K UHD', '8K']),
                            self::select('display', 'Display', ['LED', 'QLED', 'OLED', 'Other']),
                            self::boolean('smart_tv', 'Smart TV'),
                        ],
                    ],
                    [
                        'name' => 'Speakers & Sound Systems',
                        'icon' => 'speaker',
                        'fields' => [
                            self::select('type', 'Type', ['Bluetooth speaker', 'Soundbar', 'Home theatre', 'Sound system', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                            self::boolean('bluetooth', 'Bluetooth'),
                        ],
                    ],
                    [
                        'name' => 'Video Games & Consoles',
                        'icon' => 'gamepad',
                        'fields' => [
                            self::select('type', 'Type', ['Console', 'Game', 'Controller', 'Accessory'], required: true),
                            self::select('platform', 'Platform', ['PlayStation 5', 'PlayStation 4', 'Xbox Series X|S', 'Xbox One', 'Nintendo Switch', 'PC', 'Other'], required: true),
                            self::select('edition', 'Edition', ['Disc', 'Digital (no disc drive)', 'Slim', 'Pro'], when: ['type' => ['Console']]),
                            self::select('console_storage', 'Storage', ['500GB', '825GB', '1TB', '2TB'], when: ['type' => ['Console']]),
                            self::number('controllers', 'Controllers included', when: ['type' => ['Console']]),
                            self::text('game_title', 'Game title (e.g. FC 25)', when: ['type' => ['Game']]),
                        ],
                    ],
                    [
                        'name' => 'Cameras',
                        'icon' => 'camera',
                        'fields' => [
                            self::select('type', 'Type', ['DSLR', 'Mirrorless', 'Action camera', 'Lens', 'Drone', 'Accessory'], required: true),
                            self::select('brand', 'Brand', ['Canon', 'Nikon', 'Sony', 'Fujifilm', 'Panasonic', 'GoPro', 'DJI', 'Other']),
                            self::text('model', 'Model'),
                            self::text('mount', 'Lens mount (e.g. Canon EF)', when: ['type' => ['Lens']]),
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
                            self::select('start', 'Starting', ['Manual (pull)', 'Key start', 'Remote start']),
                            self::boolean('soundproof', 'Soundproof'),
                        ],
                    ],
                    [
                        'name' => 'Inverters & Batteries',
                        'fields' => [
                            self::select('type', 'Type', ['Inverter', 'Battery', 'Inverter + battery set', 'Power station'], required: true),
                            self::number('capacity_kva', 'Capacity (kVA)', filterable: true, when: ['type' => ['Inverter', 'Inverter + battery set', 'Power station']]),
                            self::select('battery_type', 'Battery type', ['Lithium', 'Tubular', 'Gel / AGM'], when: ['type' => ['Battery', 'Inverter + battery set', 'Power station']]),
                            self::number('battery_ah', 'Battery capacity (Ah)', when: ['type' => ['Battery', 'Inverter + battery set']]),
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
                            self::number('capacity_litres', 'Capacity (litres)', filterable: true, when: ['type' => ['Fridge', 'Freezer', 'Microwave', 'Oven']]),
                            self::select('burners', 'Burners', ['2', '3', '4', '5', '6'], when: ['type' => ['Gas cooker']]),
                            self::boolean('inverter', 'Inverter (saves power)', when: ['type' => ['Fridge', 'Freezer']]),
                        ],
                    ],
                    [
                        // Not "Home Appliances": that slug would clash with the parent "Home & Appliances".
                        'name' => 'Appliances',
                        'fields' => [
                            self::select('type', 'Type', ['Air conditioner', 'Washing machine', 'Fan', 'Rechargeable fan / lamp', 'Iron', 'Water dispenser', 'Vacuum cleaner', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                            self::select('ac_capacity', 'Capacity', ['1HP', '1.5HP', '2HP', '2.5HP', '3HP and above'], when: ['type' => ['Air conditioner']]),
                            self::select('ac_type', 'AC type', ['Split', 'Window', 'Standing', 'Portable'], when: ['type' => ['Air conditioner']]),
                            self::boolean('inverter', 'Inverter (saves power)', when: ['type' => ['Air conditioner', 'Washing machine']]),
                            self::number('capacity_kg', 'Load (kg)', when: ['type' => ['Washing machine']]),
                            self::select('loading', 'Loading', ['Front load', 'Top load', 'Twin tub'], when: ['type' => ['Washing machine']]),
                        ],
                    ],
                    [
                        'name' => 'Furniture',
                        'icon' => 'sofa',
                        'conditions' => self::GOODS,
                        'fields' => [
                            self::select('type', 'Type', ['Bed', 'Mattress', 'Sofa', 'Chair', 'Table', 'Wardrobe', 'Shelf', 'Office furniture', 'Other'], required: true),
                            self::select('bed_size', 'Size', ['Single (3.5ft)', 'Double (4.5ft)', 'Queen (5ft)', 'King (6ft)'], when: ['type' => ['Bed', 'Mattress']]),
                            self::number('thickness_inches', 'Thickness (inches)', when: ['type' => ['Mattress']]),
                            self::select('seats', 'Seats', ['1 seater', '2 seater', '3 seater', 'L-shape', '5 seater set', '7 seater set and above'], when: ['type' => ['Sofa']]),
                            self::select('material', 'Material', ['Wood', 'Metal', 'Glass', 'Plastic', 'Fabric', 'Leather', 'Foam', 'Mixed'], when: ['type' => ['Bed', 'Sofa', 'Chair', 'Table', 'Wardrobe', 'Shelf', 'Office furniture', 'Other']]),
                            self::select('colour', 'Colour', self::COLOURS),
                        ],
                    ],
                    [
                        'name' => 'Kitchenware & Decor',
                        'conditions' => self::GOODS,
                        'fields' => [
                            self::text('type', 'What is it?', required: true),
                            self::select('colour', 'Colour', self::COLOURS),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Food & Groceries',
                'icon' => 'basket',
                'conditions' => self::FOOD,
                'children' => [
                    [
                        'name' => 'Rice, Grains & Flour',
                        'fields' => self::grocery(['Rice', 'Beans', 'Garri', 'Semovita', 'Flour', 'Yam flour (elubo)', 'Poundo yam', 'Oats', 'Corn / maize', 'Millet', 'Other']),
                    ],
                    [
                        'name' => 'Oils, Spices & Seasoning',
                        'fields' => self::grocery(['Vegetable oil', 'Palm oil', 'Groundnut oil', 'Seasoning cubes', 'Spices', 'Tomato paste', 'Salt', 'Other']),
                    ],
                    [
                        'name' => 'Provisions',
                        'fields' => self::grocery(['Noodles', 'Pasta / spaghetti', 'Cereal', 'Milk', 'Sugar', 'Tea / coffee', 'Beverage drinks (Milo, Bournvita…)', 'Biscuits & snacks', 'Canned food', 'Other']),
                    ],
                    [
                        'name' => 'Drinks & Water',
                        'fields' => self::grocery(['Soft drinks', 'Malt', 'Juice', 'Energy drinks', 'Bottled water', 'Sachet water', 'Yoghurt', 'Other']),
                    ],
                    [
                        'name' => 'Fresh Food',
                        'conditions' => self::FRESH,
                        'perishable' => true,
                        'fields' => self::grocery(['Yam', 'Other tubers', 'Pepper & tomatoes', 'Onions', 'Vegetables', 'Fruits', 'Plantain', 'Eggs', 'Other'], packaged: false),
                    ],
                    [
                        'name' => 'Meat, Fish & Frozen',
                        'conditions' => self::FRESH,
                        'perishable' => true,
                        'fields' => [
                            ...self::grocery(['Frozen chicken', 'Turkey', 'Frozen fish', 'Dried / smoked fish', 'Beef / goat meat', 'Snails', 'Other'], packaged: false),
                            self::select('kept', 'Kept', ['Frozen', 'Fresh', 'Dried / smoked'], required: true),
                        ],
                    ],
                    [
                        'name' => 'Baby Food',
                        'fields' => self::grocery(['Infant formula', 'Baby cereal', 'Other']),
                    ],
                    [
                        'name' => 'Household Supplies',
                        'fields' => self::grocery(['Detergent', 'Soap', 'Tissue', 'Cleaning products', 'Air freshener', 'Other']),
                    ],
                ],
            ],
            [
                'name' => 'Fashion & Beauty',
                'icon' => 'shirt',
                'conditions' => self::WEAR,
                'children' => [
                    [
                        'name' => "Men's Fashion",
                        'fields' => [
                            self::select('type', 'Type', ['Clothing', 'Native wear', 'Shoes', 'Watches', 'Bags', 'Accessories'], required: true),
                            self::select('item', 'Item', ['T-shirt', 'Shirt', 'Polo', 'Trousers', 'Jeans', 'Shorts', 'Suit / Blazer', 'Jacket / Hoodie', 'Joggers / Tracksuit', 'Underwear / Singlet', 'Other'], required: true, when: ['type' => ['Clothing']]),
                            self::select('native_style', 'Style', ['Agbada', 'Senator', 'Kaftan', 'Dashiki', 'Buba & sokoto', 'Other'], required: true, when: ['type' => ['Native wear']]),
                            self::select('size', 'Size', self::MEN_SIZES, required: true, when: ['type' => ['Clothing', 'Native wear']]),
                            self::select('shoe_style', 'Shoe type', ['Sneakers', 'Corporate / formal', 'Loafers', 'Sandals / Slippers', 'Boots', 'Other'], required: true, when: ['type' => ['Shoes']]),
                            self::select('shoe_size', 'Shoe size', SizeChart::values('men_shoes'), required: true, when: ['type' => ['Shoes']]),
                            self::select('material', 'Fabric', self::FABRICS, when: ['type' => ['Clothing', 'Native wear']]),
                            self::select('colour', 'Colour', self::COLOURS),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        'name' => "Women's Fashion",
                        'fields' => [
                            self::select('type', 'Type', ['Clothing', 'Native wear', 'Shoes', 'Bags', 'Jewellery', 'Watches', 'Accessories'], required: true),
                            self::select('item', 'Item', ['Dress / Gown', 'Top / Blouse', 'Skirt', 'Trousers / Jeans', 'Two-piece set', 'Jumpsuit', 'Jacket', 'Nightwear / Lingerie', 'Other'], required: true, when: ['type' => ['Clothing']]),
                            self::select('native_style', 'Style', ['Ankara', 'Lace', 'Aso-oke / Aso-ebi', 'Iro & buba', 'Kaftan / Bubu', 'Other'], required: true, when: ['type' => ['Native wear']]),
                            self::select('size', 'Size', SizeChart::values('women_clothing'), required: true, when: ['type' => ['Clothing', 'Native wear']]),
                            self::select('shoe_style', 'Shoe type', ['Heels', 'Flats', 'Sandals / Slippers', 'Sneakers', 'Wedges', 'Boots', 'Other'], required: true, when: ['type' => ['Shoes']]),
                            self::select('shoe_size', 'Shoe size', SizeChart::values('women_shoes'), required: true, when: ['type' => ['Shoes']]),
                            self::select('bag_type', 'Bag type', ['Handbag', 'Tote', 'Clutch', 'Crossbody', 'Backpack', 'Travel bag'], when: ['type' => ['Bags']]),
                            self::select('jewellery_material', 'Made of', ['Gold', 'Silver', 'Gold-plated', 'Stainless steel', 'Beads', 'Fashion jewellery'], when: ['type' => ['Jewellery']]),
                            self::select('material', 'Fabric', self::FABRICS, when: ['type' => ['Clothing', 'Native wear']]),
                            self::select('colour', 'Colour', self::COLOURS),
                            self::text('brand', 'Brand'),
                        ],
                    ],
                    [
                        'name' => 'Hair & Wigs',
                        'icon' => 'sparkles',
                        'conditions' => ['brand_new' => 'Brand new', 'nigerian_used' => 'Used'],
                        'fields' => [
                            self::select('type', 'Type', ['Wig', 'Hair extensions / Bundles', 'Hair products'], required: true),
                            self::select('hair_type', 'Hair type', ['Human hair', 'Synthetic', 'Blend'], when: ['type' => ['Wig', 'Hair extensions / Bundles']]),
                            self::select('texture', 'Texture', ['Straight', 'Bone straight', 'Body wave', 'Deep wave', 'Curly', 'Kinky'], when: ['type' => ['Wig', 'Hair extensions / Bundles']]),
                            self::select('lace', 'Lace', ['Frontal', 'Closure', 'Full lace', 'No lace'], when: ['type' => ['Wig']]),
                            self::number('length_inches', 'Length (inches)', filterable: true, when: ['type' => ['Wig', 'Hair extensions / Bundles']]),
                            self::select('colour', 'Colour', ['Natural black', 'Brown', 'Blonde', 'Burgundy', 'Ombre', 'Other'], when: ['type' => ['Wig', 'Hair extensions / Bundles']]),
                        ],
                    ],
                    [
                        'name' => 'Beauty & Personal Care',
                        'icon' => 'sparkles',
                        'conditions' => self::BEAUTY,
                        'fields' => [
                            self::select('type', 'Type', ['Skincare', 'Makeup', 'Fragrance', 'Hair care', 'Grooming', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                            self::select('for', 'For', ['Women', 'Men', 'Everyone']),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Books & Education',
                'icon' => 'book',
                'conditions' => self::BOOKS,
                'children' => [
                    [
                        'name' => 'Textbooks',
                        'fields' => [
                            self::text('author', 'Author'),
                            self::text('edition', 'Edition'),
                            self::text('course_code', 'Course code (e.g. CSC 201)', filterable: true),
                            self::text('institution', 'School / Institution', filterable: true),
                            self::text('isbn', 'ISBN'),
                            self::boolean('marked', 'Has notes or highlights', filterable: false),
                        ],
                    ],
                    [
                        'name' => 'Novels & General Books',
                        'fields' => [
                            self::text('author', 'Author'),
                            self::select('genre', 'Genre', ['Fiction', 'Non-fiction', 'Christian / Religious', 'Business & Finance', 'Self-help', 'Children', 'Other']),
                            self::select('format', 'Format', ['Paperback', 'Hardcover']),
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
                'conditions' => ['brand_new' => 'Brand new', 'foreign_used' => 'Foreign used', 'nigerian_used' => 'Used'],
                'children' => [
                    [
                        'name' => 'Hostel Essentials',
                        'fields' => [
                            self::select('type', 'Type', ['Mattress', 'Reading table / Chair', 'Rechargeable lamp / Fan', 'Cooking items', 'Storage box', 'Other'], required: true),
                            self::select('bed_size', 'Size', ['Single (3.5ft)', 'Double (4.5ft)'], when: ['type' => ['Mattress']]),
                        ],
                    ],
                    [
                        'name' => 'Baby Gear',
                        'icon' => 'baby',
                        'fields' => [
                            self::select('type', 'Type', ['Stroller', 'Car seat', 'Cot / Crib', 'Walker', 'Baby carrier', 'Other'], required: true),
                            self::text('brand', 'Brand'),
                            self::select('age_range', 'Age', self::KID_AGES),
                        ],
                    ],
                    [
                        'name' => "Kids' Clothing & Toys",
                        'conditions' => self::WEAR,
                        'fields' => [
                            self::select('type', 'Type', ['Clothing', 'Shoes', 'Toys', 'School items'], required: true),
                            self::select('gender', 'For', ['Boy', 'Girl', 'Any'], when: ['type' => ['Clothing', 'Shoes']]),
                            self::select('age_range', 'Age', self::KID_AGES, required: true),
                            self::select('shoe_size', 'Shoe size', SizeChart::values('kids_shoes'), when: ['type' => ['Shoes']]),
                            self::select('colour', 'Colour', self::COLOURS, when: ['type' => ['Clothing', 'Shoes']]),
                        ],
                    ],
                ],
            ],
        ];
    }
}
