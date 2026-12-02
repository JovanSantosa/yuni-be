<?php

namespace Database\Seeders;

use App\Models\Account;
use Illuminate\Database\Seeder;

class AccountSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            // Assets
            ['code' => '1001', 'name' => 'Kas Tunai Room 330', 'type' => 'asset', 'subtype' => 'cash', 'branch' => 'room330'],
            ['code' => '1002', 'name' => 'Kas Tunai Room 281', 'type' => 'asset', 'subtype' => 'cash', 'branch' => 'room281'],
            ['code' => '1003', 'name' => 'Rekening Bank Taiwan', 'type' => 'asset', 'subtype' => 'bank', 'branch' => null],
            ['code' => '1004', 'name' => 'Line Pay / E-Wallet', 'type' => 'asset', 'subtype' => 'ewallet', 'branch' => null],
            ['code' => '1101', 'name' => 'Piutang Cicilan Pelanggan', 'type' => 'asset', 'subtype' => 'receivable', 'branch' => null],
            ['code' => '1201', 'name' => 'Persediaan Barang Dagang', 'type' => 'asset', 'subtype' => 'inventory', 'branch' => null],

            // Liabilities
            ['code' => '2001', 'name' => 'Hutang Supplier', 'type' => 'liability', 'subtype' => 'payable', 'branch' => null],

            // Equity
            ['code' => '3001', 'name' => 'Modal Disetor Owner', 'type' => 'equity', 'subtype' => 'capital', 'branch' => null],
            ['code' => '3002', 'name' => 'Prive / Penarikan Owner', 'type' => 'equity', 'subtype' => 'drawing', 'branch' => null],
            ['code' => '3003', 'name' => 'Laba Ditahan', 'type' => 'equity', 'subtype' => 'retained_earnings', 'branch' => null],

            // Revenue
            ['code' => '4001', 'name' => 'Pendapatan Penjualan', 'type' => 'revenue', 'subtype' => 'sales', 'branch' => null],
            ['code' => '4002', 'name' => 'Pendapatan Admin & Bunga Cicilan', 'type' => 'revenue', 'subtype' => 'other_income', 'branch' => null],
            ['code' => '4003', 'name' => 'Diskon & Retur Penjualan', 'type' => 'revenue', 'subtype' => 'contra_revenue', 'branch' => null],
            ['code' => '4004', 'name' => 'Pendapatan Jasa Servis', 'type' => 'revenue', 'subtype' => 'service', 'branch' => null],

            // COGS & Expenses
            ['code' => '5001', 'name' => 'Harga Pokok Penjualan (HPP)', 'type' => 'cogs', 'subtype' => 'cogs', 'branch' => null],
            ['code' => '6001', 'name' => 'Beban Sewa Toko', 'type' => 'expense', 'subtype' => 'opex', 'branch' => null],
            ['code' => '6002', 'name' => 'Beban Gaji Karyawan', 'type' => 'expense', 'subtype' => 'opex', 'branch' => null],
            ['code' => '6003', 'name' => 'Beban Listrik, Air & Internet', 'type' => 'expense', 'subtype' => 'opex', 'branch' => null],
            ['code' => '6004', 'name' => 'Beban Servis & Perlengkapan', 'type' => 'expense', 'subtype' => 'opex', 'branch' => null],
            ['code' => '6005', 'name' => 'Beban Iklan & Operasional Lain', 'type' => 'expense', 'subtype' => 'opex', 'branch' => null],
        ];

        foreach ($accounts as $account) {
            Account::updateOrCreate(
                ['code' => $account['code']],
                array_merge($account, ['is_system' => true, 'is_active' => true])
            );
        }
    }
}
