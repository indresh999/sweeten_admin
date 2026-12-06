<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppOwnerUser;
use Illuminate\Http\Request;

class VendorLocationController extends Controller
{
    public function edit(AppOwnerUser $vendor)
    {
        return view('admin.vendors.location', compact('vendor'));
    }

    public function update(Request $request, AppOwnerUser $vendor)
    {
        $coordinates = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $vendor->update($coordinates);

        return redirect()->route('admin.vendors.location.edit', $vendor)
            ->with('location_saved', 'Shop location saved.');
    }
}
