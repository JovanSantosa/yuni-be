<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Laravel\Facades\Image;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $query = Customer::withCount(['sales', 'installmentPlans', 'serviceOrders']);

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%")
                    ->orWhere('whatsapp', 'like', "%{$s}%")
                    ->orWhere('id_number', 'like', "%{$s}%");
            });
        }

        return response()->json(['data' => $query->orderBy('name')->get()]);
    }

    public function store(Request $request)
    {
        $data = $this->validateCustomer($request, isUpdate: false);

        if ($request->hasFile('photo')) {
            $data['photo_path'] = $this->storeCustomerPhoto($request->file('photo'));
        }

        unset($data['photo'], $data['remove_photo']);

        return response()->json(['data' => Customer::create($data)], 201);
    }

    public function update(Request $request, Customer $customer)
    {
        $data = $this->validateCustomer($request, isUpdate: true);

        if ($request->hasFile('photo')) {
            $newPath = $this->storeCustomerPhoto($request->file('photo'));
            $this->deleteLocalPhoto($customer->photo_path);
            $data['photo_path'] = $newPath;
        } elseif ($request->boolean('remove_photo')) {
            $this->deleteLocalPhoto($customer->photo_path);
            $data['photo_path'] = null;
        }

        unset($data['photo'], $data['remove_photo']);

        $customer->update($data);

        return response()->json(['data' => $customer->fresh()]);
    }

    public function destroy(Customer $customer)
    {
        if (
            $customer->sales()->exists()
            || $customer->installmentPlans()->exists()
            || $customer->purchases()->exists()
            || $customer->serviceOrders()->exists()
        ) {
            return response()->json([
                'message' => 'Tidak bisa hapus pelanggan yang masih memiliki riwayat transaksi, servis, buyback, atau cicilan.',
            ], 422);
        }

        $customer->delete();

        return response()->json(['message' => 'Pelanggan berhasil dihapus.']);
    }

    /**
     * Validate customer input fields including optional verification photo (customer + ARC).
     */
    private function validateCustomer(Request $request, bool $isUpdate): array
    {
        return $request->validate([
            'name' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'whatsapp' => ['nullable', 'string', 'max:50'],
            'id_number' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'photo' => ['nullable', 'image', 'max:10240'],
            'remove_photo' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * Compress and store customer verification photo on the public disk as WebP.
     */
    private function storeCustomerPhoto(UploadedFile $file): string
    {
        $directory = 'customers';
        $filename = 'customer_' . uniqid() . '.webp';

        Storage::disk('public')->makeDirectory($directory);
        $fullPath = Storage::disk('public')->path("{$directory}/{$filename}");

        $image = Image::decode($file);
        $image->scaleDown(width: 1400);
        $image->save($fullPath, quality: 85);

        return "{$directory}/{$filename}";
    }

    /**
     * Remove a previously stored local verification photo if present.
     */
    private function deleteLocalPhoto(?string $path): void
    {
        if ($path && ! str_starts_with($path, 'http://') && ! str_starts_with($path, 'https://')) {
            Storage::disk('public')->delete($path);
        }
    }
}
