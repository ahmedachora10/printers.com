<?php

namespace App\Http\Controllers;

use App\Actions\NetworkDevice\SaveNetworkDeviceAction;
use App\Http\Requests\NetworkDevice\SaveNetworkDeviceRequest;
use App\Models\NetworkDevice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Task 146 — network devices (a settings tab). Deletion is soft: old reconciliation rows keep
 * pointing at the device and the report reads it.
 */
class NetworkDeviceController extends Controller
{
    public function store(SaveNetworkDeviceRequest $request, SaveNetworkDeviceAction $action): RedirectResponse
    {
        Gate::authorize('create', NetworkDevice::class);

        $action->handle($request->validated());

        return back()->with('success', 'تم إضافة الجهاز');
    }

    public function update(SaveNetworkDeviceRequest $request, NetworkDevice $networkDevice, SaveNetworkDeviceAction $action): RedirectResponse
    {
        Gate::authorize('update', $networkDevice);

        $action->handle($request->validated(), $networkDevice);

        return back()->with('success', 'تم تحديث الجهاز');
    }

    public function destroy(NetworkDevice $networkDevice): RedirectResponse
    {
        Gate::authorize('delete', $networkDevice);

        $networkDevice->delete();

        return back()->with('success', 'تم حذف الجهاز');
    }
}
