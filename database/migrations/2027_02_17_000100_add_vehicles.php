<?php

use App\Models\Category;
use App\Models\CategoryAttribute;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vehicles and vehicle parts in the marketplace. The makes, models and parts sellers pick from
 * are rows staff can change in the admin. Vehicle ads take no payment: buyers chat or call.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehicle_items')) {
            Schema::create('vehicle_items', function (Blueprint $table) {
                $table->id();
                $table->string('list', 20)->index();
                $table->foreignId('parent_id')->nullable()->constrained('vehicle_items')->cascadeOnDelete();
                $table->string('name', 60);
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('listing_fits')) {
            // Which vehicles a part fits.
            Schema::create('listing_fits', function (Blueprint $table) {
                $table->id();
                $table->foreignUlid('listing_id')->constrained()->cascadeOnDelete();
                $table->string('make', 60);
                $table->string('model', 60)->nullable();
                $table->unsignedSmallInteger('year_from')->nullable();
                $table->unsignedSmallInteger('year_to')->nullable();
                $table->index(['make', 'model']);
            });
        }
        if (! Schema::hasColumn('listings', 'contact_phone')) {
            // Only filled when the seller chooses to show a number on this ad.
            Schema::table('listings', fn (Blueprint $table) => $table->string('contact_phone', 20)->nullable());
        }

        if (! DB::table('vehicle_items')->exists()) {
            $now = now();
            $add = fn (string $list, ?int $parent, string $name, int $sort) => DB::table('vehicle_items')->insertGetId(
                ['list' => $list, 'parent_id' => $parent, 'name' => $name, 'sort' => $sort, 'created_at' => $now, 'updated_at' => $now]
            );
            foreach ($this->lists() as $list => $items) {
                $i = 0;
                foreach ($items as $name => $children) {
                    $id = $add($list, null, (string) $name, ++$i);
                    foreach ($children as $n => $child) {
                        $add($list, $id, $child, $n + 1);
                    }
                }
            }
        }

        $root = Category::query()->updateOrCreate(['slug' => 'vehicles'], [
            'name' => 'Vehicles', 'icon' => 'car', 'is_active' => true,
            'sort_order' => (int) Category::query()->whereNull('parent_id')->where('slug', '!=', 'vehicles')->max('sort_order') + 1,
        ]);
        $years = array_map('strval', range(2027, 1980));

        foreach ([
            ['cars', 'Cars', [
                ['make', 'Make', 'text', null, true, true, null],
                ['model', 'Model', 'text', null, true, true, null],
                ['year', 'Year', 'select', $years, true, true, null],
                ['trim', 'Trim (e.g. SE, XLE)', 'text', null, false, false, null],
                ['mileage', 'Mileage (km)', 'number', null, false, true, null],
                ['transmission', 'Gear', 'select', ['Automatic', 'Manual'], false, true, null],
                ['fuel', 'Fuel', 'select', ['Petrol', 'Diesel', 'Hybrid', 'Electric', 'CNG'], false, true, null],
                ['engine', 'Engine size (e.g. 2.5L)', 'text', null, false, false, null],
                ['body', 'Body', 'select', ['Saloon', 'SUV', 'Hatchback', 'Wagon', 'Coupe', 'Convertible', 'Pickup', 'Minivan'], false, true, null],
                ['colour', 'Colour', 'select', ['Black', 'White', 'Grey', 'Silver', 'Gold', 'Blue', 'Navy', 'Green', 'Red', 'Wine', 'Brown', 'Beige / Cream', 'Yellow', 'Orange', 'Other'], false, true, null],
                ['duty_paid', 'Customs duty paid', 'select', ['Yes', 'No'], false, false, null],
                ['registered', 'Registered', 'select', ['Yes', 'No'], false, false, null],
                ['history', 'Accident or repaint', 'select', ['No', 'Repainted', 'Small accident, repaired', 'Big accident, repaired'], false, false, null],
                ['documents', 'Original documents', 'boolean', null, false, false, null],
                ['ac', 'AC works', 'boolean', null, false, false, null],
                ['leather', 'Leather seats', 'boolean', null, false, false, null],
                ['camera', 'Reverse camera', 'boolean', null, false, false, null],
                ['sunroof', 'Sunroof', 'boolean', null, false, false, null],
                ['keyless', 'Keyless start', 'boolean', null, false, false, null],
            ]],
            ['motorcycles', 'Motorcycles', [
                ['make', 'Make', 'text', null, true, true, null],
                ['model', 'Model', 'text', null, false, true, null],
                ['year', 'Year', 'select', $years, true, true, null],
                ['engine_cc', 'Engine size (cc)', 'number', null, false, false, null],
                ['mileage', 'Mileage (km)', 'number', null, false, true, null],
                ['colour', 'Colour', 'select', ['Black', 'White', 'Grey', 'Silver', 'Gold', 'Blue', 'Navy', 'Green', 'Red', 'Wine', 'Brown', 'Beige / Cream', 'Yellow', 'Orange', 'Other'], false, true, null],
                ['registered', 'Registered', 'select', ['Yes', 'No'], false, false, null],
            ]],
            ['tricycles', 'Tricycles (Keke)', [
                ['make', 'Make', 'text', null, true, true, null],
                ['model', 'Model', 'text', null, false, true, null],
                ['year', 'Year', 'select', $years, true, true, null],
                ['use', 'Use', 'select', ['Passenger', 'Cargo'], true, true, null],
                ['fuel', 'Fuel', 'select', ['Petrol', 'CNG', 'Electric'], false, true, null],
                ['registered', 'Registered', 'select', ['Yes', 'No'], false, false, null],
            ]],
            ['buses-vans', 'Buses & Vans', [
                ['make', 'Make', 'text', null, true, true, null],
                ['model', 'Model', 'text', null, true, true, null],
                ['year', 'Year', 'select', $years, true, true, null],
                ['seats', 'Number of seats', 'number', null, false, false, null],
                ['use', 'Use', 'select', ['Passenger', 'Goods'], false, true, null],
                ['transmission', 'Gear', 'select', ['Automatic', 'Manual'], false, true, null],
                ['fuel', 'Fuel', 'select', ['Petrol', 'Diesel', 'Hybrid', 'Electric', 'CNG'], false, true, null],
                ['mileage', 'Mileage (km)', 'number', null, false, true, null],
                ['colour', 'Colour', 'select', ['Black', 'White', 'Grey', 'Silver', 'Gold', 'Blue', 'Navy', 'Green', 'Red', 'Wine', 'Brown', 'Beige / Cream', 'Yellow', 'Orange', 'Other'], false, true, null],
                ['duty_paid', 'Customs duty paid', 'select', ['Yes', 'No'], false, false, null],
                ['registered', 'Registered', 'select', ['Yes', 'No'], false, false, null],
                ['ac', 'AC works', 'boolean', null, false, false, null],
            ]],
            ['trucks-trailers', 'Trucks & Trailers', [
                ['make', 'Make', 'text', null, true, true, null],
                ['model', 'Model', 'text', null, false, true, null],
                ['year', 'Year', 'select', $years, true, true, null],
                ['kind', 'Kind', 'select', ['Tipper', 'Flatbed', 'Tanker', 'Container carrier', 'Trailer', 'Box truck', 'Other'], true, true, null],
                ['tonnes', 'Tonnes', 'number', null, false, false, null],
                ['transmission', 'Gear', 'select', ['Automatic', 'Manual'], false, true, null],
                ['mileage', 'Mileage (km)', 'number', null, false, true, null],
                ['registered', 'Registered', 'select', ['Yes', 'No'], false, false, null],
            ]],
            ['machines', 'Farm & Site Machines', [
                ['make', 'Make', 'text', null, true, true, null],
                ['model', 'Model', 'text', null, false, true, null],
                ['year', 'Year', 'select', $years, false, true, null],
                ['kind', 'Kind', 'select', ['Tractor', 'Excavator', 'Loader', 'Bulldozer', 'Grader', 'Roller', 'Forklift', 'Crane', 'Other'], true, true, null],
                ['hours', 'Hours used', 'number', null, false, false, null],
            ]],
            ['vehicle-parts', 'Vehicle Parts', [
                ['group', 'Part group', 'text', null, true, true, null],
                ['part', 'Part', 'text', null, true, true, null],
                ['fit', 'It fits', 'select', ['A particular vehicle', 'Any vehicle'], true, false, null],
                ['position', 'Position', 'select', ['Front', 'Rear', 'Left', 'Right', 'Both'], false, false, null],
                ['quality', 'Quality', 'select', ['Original', 'Aftermarket'], false, true, null],
                ['brand', 'Brand', 'text', null, false, false, null],
                ['part_number', 'Part number', 'text', null, false, false, null],
                ['tyre_size', 'Size (e.g. 205/55 R16)', 'text', null, false, false, ['group' => ['Tyres & wheels']]],
                ['battery_ah', 'Battery capacity (Ah)', 'number', null, false, false, ['part' => ['Battery']]],
                ['oil_grade', 'Grade (e.g. 5W-30)', 'text', null, false, false, ['group' => ['Oils & fluids']]],
                ['litres', 'Litres', 'number', null, false, false, ['group' => ['Oils & fluids']]],
            ]],
        ] as $i => [$slug, $name, $fields]) {
            $category = Category::query()->updateOrCreate(['slug' => $slug], [
                'parent_id' => $root->id, 'name' => $name, 'sort_order' => $i + 1, 'is_active' => true,
                'conditions' => $slug === 'vehicle-parts'
                    ? ['brand_new' => 'New', 'foreign_used' => 'Tokunbo', 'nigerian_used' => 'Nigerian used', 'refurbished' => 'Refurbished']
                    : ['brand_new' => 'Brand new', 'foreign_used' => 'Tokunbo', 'nigerian_used' => 'Nigerian used', 'faulty' => 'Accidented / needs repair'],
            ]);
            foreach ($fields as $n => [$key, $label, $type, $options, $required, $filterable, $when]) {
                CategoryAttribute::query()->updateOrCreate(['category_id' => $category->id, 'key' => $key], [
                    'label' => $label, 'type' => $type, 'options' => $options, 'show_when' => $when,
                    'is_required' => $required, 'is_filterable' => $filterable, 'sort_order' => $n + 1,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Ads may already sit in these categories, so they are left in place.
    }

    private function lists(): array
    {
        return [
        'car' => [
            'Toyota' => ['Camry', 'Corolla', 'Matrix', 'Yaris', 'Avalon', 'Venza', 'RAV4', 'Highlander', '4Runner', 'Sequoia', 'Land Cruiser', 'Prado', 'Sienna', 'Hilux', 'Tacoma', 'Tundra'],
            'Lexus' => ['ES', 'IS', 'GS', 'LS', 'NX', 'RX', 'GX', 'LX'],
            'Honda' => ['Accord', 'Civic', 'City', 'CR-V', 'HR-V', 'Pilot', 'Crosstour', 'Odyssey', 'Element'],
            'Mercedes-Benz' => ['A', 'C', 'E', 'S', 'CLA', 'CLS', 'GLA', 'GLK', 'GLC', 'ML', 'GLE', 'GL', 'GLS', 'G-Class'],
            'Hyundai' => ['Accent', 'Elantra', 'Sonata', 'Azera', 'Creta', 'Tucson', 'ix35', 'Santa Fe', 'Palisade'],
            'Kia' => ['Picanto', 'Rio', 'Cerato', 'Optima', 'Sportage', 'Sorento', 'Mohave'],
            'Nissan' => ['Almera', 'Sentra', 'Altima', 'Maxima', 'Rogue', 'Murano', 'X-Trail', 'Xterra', 'Pathfinder', 'Armada', 'Frontier'],
            'Ford' => ['Focus', 'Fusion', 'Taurus', 'Escape', 'Edge', 'Explorer', 'Expedition', 'Ranger', 'F-150'],
            'Mazda' => ['2', '3', '6', 'CX-5', 'CX-7', 'CX-9', 'BT-50'],
            'Mitsubishi' => ['Lancer', 'Galant', 'ASX', 'Outlander', 'Pajero', 'Montero', 'L200'],
            'Peugeot' => ['206', '207', '301', '307', '406', '407', '504', '508', '3008', '5008'],
            'Volkswagen' => ['Golf', 'Jetta', 'Passat', 'Tiguan', 'Touareg', 'Sharan', 'Amarok'],
            'BMW' => ['1', '3', '5', '7 Series', 'X1', 'X3', 'X5', 'X6', 'X7'],
            'Audi' => ['A3', 'A4', 'A6', 'A8', 'Q3', 'Q5', 'Q7'],
            'Acura' => ['TSX', 'TL', 'TLX', 'RDX', 'MDX', 'ZDX'],
            'Infiniti' => ['G', 'Q50', 'FX', 'QX50', 'QX60', 'QX80'],
            'Land Rover' => ['Discovery', 'Defender', 'Freelander', 'Range Rover', 'Sport', 'Evoque', 'Velar'],
            'Jeep' => ['Compass', 'Liberty', 'Cherokee', 'Grand Cherokee', 'Wrangler'],
            'Chevrolet' => ['Aveo', 'Cruze', 'Malibu', 'Captiva', 'Equinox', 'Traverse', 'Tahoe'],
            'Suzuki' => ['Alto', 'Swift', 'Vitara', 'Grand Vitara', 'Jimny'],
            'Innoson (IVM)' => [],
            'GAC' => [],
            'Changan' => [],
            'Geely' => [],
            'Chery' => [],
            'JAC' => [],
            'Volvo' => [],
            'Porsche' => [],
            'Subaru' => [],
            'Pontiac' => [],
            'Dodge' => [],
            'Chrysler' => [],
            'Renault' => [],
            'Fiat' => [],
            'BYD' => [],
        ],
        'motorcycle' => [
            'Bajaj' => [],
            'TVS' => [],
            'Honda' => [],
            'Yamaha' => [],
            'Suzuki' => [],
            'Haojue' => [],
            'Qlink' => [],
            'Jincheng' => [],
            'Kymco' => [],
            'Lifan' => [],
            'Daylong' => [],
        ],
        'keke' => [
            'Bajaj' => [],
            'TVS' => [],
            'Piaggio' => [],
        ],
        'bus' => [
            'Toyota' => ['HiAce', 'Coaster'],
            'Nissan' => ['Urvan', 'Civilian'],
            'Mercedes-Benz' => ['Sprinter'],
            'Ford' => ['Transit'],
            'Volkswagen' => ['LT', 'Transporter'],
            'Mazda' => ['E-series'],
        ],
        'truck' => [
            'Mack' => [],
            'MAN' => [],
            'Sinotruk (Howo)' => [],
            'Mercedes-Benz' => [],
            'DAF' => [],
            'Iveco' => [],
            'Scania' => [],
            'Isuzu' => [],
            'Fuso' => [],
        ],
        'machine' => [
            'Caterpillar' => [],
            'Komatsu' => [],
            'JCB' => [],
            'John Deere' => [],
            'Massey Ferguson' => [],
        ],
        'part' => [
            'Engine' => ['Complete engine', 'Cylinder head', 'Gasket', 'Pistons & rings', 'Timing belt / chain', 'Oil pump', 'Engine mount', 'Turbo', 'Filters', 'Spark plugs'],
            'Gearbox & drive' => ['Gearbox', 'Clutch plate', 'Pressure plate', 'Torque converter', 'CV joint', 'Drive shaft', 'Differential'],
            'Brakes' => ['Brake pads', 'Shoes', 'Discs', 'Drums', 'Master cylinder', 'Caliper', 'ABS pump', 'Brake hose'],
            'Suspension & steering' => ['Shock absorbers', 'Springs', 'Control arm', 'Ball joint', 'Bushings', 'Tie rod', 'Steering rack', 'Power steering pump', 'Wheel bearing'],
            'Electrical' => ['Battery', 'Alternator', 'Starter', 'ECU (brain box)', 'Sensors', 'Ignition coil', 'Fuses & relays', 'Wiring harness', 'Horn'],
            'Cooling & AC' => ['Radiator', 'Radiator fan', 'Water pump', 'Thermostat', 'AC compressor', 'Condenser', 'Evaporator', 'Blower'],
            'Fuel & exhaust' => ['Fuel pump', 'Injectors', 'Throttle body', 'Fuel tank', 'Exhaust pipe', 'Silencer', 'Catalytic converter', 'CNG kit'],
            'Body' => ['Bumper', 'Bonnet', 'Fender', 'Door', 'Boot lid', 'Grille', 'Side mirror', 'Running board', 'Roof rack'],
            'Lights & glass' => ['Headlamp', 'Tail lamp', 'Fog lamp', 'Indicator', 'Windscreen', 'Door glass', 'Wipers', 'Window regulator'],
            'Tyres & wheels' => ['Tyres', 'Rims', 'Alloy wheels', 'Spare wheel', 'Wheel caps', 'Tubes'],
            'Interior' => ['Seats', 'Seat covers', 'Dashboard', 'Steering wheel', 'Airbags', 'Floor mats', 'Door trim'],
            'Electronics & accessories' => ['Stereo / Android screen', 'Reverse camera', 'Tracker', 'Alarm', 'Speakers', 'Dash camera', 'Jack & tools'],
            'Oils & fluids' => ['Engine oil', 'Gear oil', 'Brake fluid', 'Coolant', 'Grease', 'Additives'],
            'Motorcycle & keke parts' => ['Engine', 'Chain & sprocket', 'Tyres', 'Battery', 'Plug', 'Clutch', 'Brake shoes', 'Body panels'],
            'Truck parts' => ['Engine', 'Gearbox', 'Axle', 'Leaf springs', 'Air brake', 'Trailer parts', 'Tyres'],
        ],
        ];
    }
};
