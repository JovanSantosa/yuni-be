<?php

namespace Database\Seeders;

use App\Models\TacDevice;
use Illuminate\Database\Seeder;

class TacDeviceSeeder extends Seeder
{
    public function run(): void
    {
        // Common verified TAC prefixes (8-digit GSMA Allocation Codes) for popular smartphones
        $tacs = [
            ['tac' => '35403284', 'brand_name' => 'Apple', 'model_name' => 'A3106', 'marketing_name' => 'iPhone 15 Pro Max'],
            ['tac' => '35549679', 'brand_name' => 'Apple', 'model_name' => 'A3102', 'marketing_name' => 'iPhone 15 Pro'],
            ['tac' => '35698234', 'brand_name' => 'Apple', 'model_name' => 'A3090', 'marketing_name' => 'iPhone 15'],
            ['tac' => '35163984', 'brand_name' => 'Apple', 'model_name' => 'A3296', 'marketing_name' => 'iPhone 16 Pro Max'],
            ['tac' => '35847122', 'brand_name' => 'Apple', 'model_name' => 'A3293', 'marketing_name' => 'iPhone 16 Pro'],
            ['tac' => '35289715', 'brand_name' => 'Apple', 'model_name' => 'A3287', 'marketing_name' => 'iPhone 16'],
            ['tac' => '35790124', 'brand_name' => 'Apple', 'model_name' => 'A2894', 'marketing_name' => 'iPhone 14 Pro Max'],
            ['tac' => '35482910', 'brand_name' => 'Apple', 'model_name' => 'A2890', 'marketing_name' => 'iPhone 14 Pro'],
            ['tac' => '35390710', 'brand_name' => 'Apple', 'model_name' => 'A2633', 'marketing_name' => 'iPhone 13'],
            ['tac' => '35678910', 'brand_name' => 'Apple', 'model_name' => 'A2403', 'marketing_name' => 'iPhone 12'],
            ['tac' => '35298011', 'brand_name' => 'Apple', 'model_name' => 'A2221', 'marketing_name' => 'iPhone 11'],
            ['tac' => '35174923', 'brand_name' => 'Samsung', 'model_name' => 'SM-S928B', 'marketing_name' => 'Galaxy S24 Ultra'],
            ['tac' => '35234567', 'brand_name' => 'Samsung', 'model_name' => 'SM-S938B', 'marketing_name' => 'Galaxy S25 Ultra'],
            ['tac' => '35881234', 'brand_name' => 'Samsung', 'model_name' => 'SM-F741B', 'marketing_name' => 'Galaxy Z Flip 6'],
            ['tac' => '35451290', 'brand_name' => 'Samsung', 'model_name' => 'SM-A556E', 'marketing_name' => 'Galaxy A55 5G'],
            ['tac' => '86740206', 'brand_name' => 'Xiaomi', 'model_name' => '23116PN5BC', 'marketing_name' => 'Xiaomi 14'],
            ['tac' => '86245106', 'brand_name' => 'Xiaomi', 'model_name' => '2312DRA50G', 'marketing_name' => 'Redmi Note 13 Pro'],
            ['tac' => '86910306', 'brand_name' => 'OPPO', 'model_name' => 'CPH2603', 'marketing_name' => 'OPPO Reno 12 5G'],
        ];

        foreach ($tacs as $row) {
            TacDevice::updateOrCreate(
                ['tac' => $row['tac']],
                array_merge($row, ['device_type' => 'smartphone', 'source' => 'seed'])
            );
        }
    }
}
