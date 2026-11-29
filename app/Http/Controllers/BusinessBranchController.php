<?php

namespace App\Http\Controllers;

use App\Models\BusinessBranch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sucursales de un negocio — CRUD scoped al negocio del usuario logueado
 * (mismo patrón sin FormRequest que Admin\LocationController).
 */
class BusinessBranchController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'sector_id' => ['nullable', 'integer', 'exists:sectors,id'],
            'contact_name' => ['nullable', 'string', 'max:100'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
        ]);

        $business->branches()->create($validated + ['is_active' => true]);

        return back()->with('status', 'Sucursal creada.');
    }

    public function update(Request $request, BusinessBranch $branch): RedirectResponse
    {
        $this->authorizeBranch($request, $branch);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'sector_id' => ['nullable', 'integer', 'exists:sectors,id'],
            'contact_name' => ['nullable', 'string', 'max:100'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
        ]);

        $validated['is_active'] ??= true;

        $branch->update($validated);

        return back()->with('status', 'Sucursal actualizada.');
    }

    public function destroy(Request $request, BusinessBranch $branch): RedirectResponse
    {
        $this->authorizeBranch($request, $branch);

        $branch->delete();

        return back()->with('status', 'Sucursal eliminada.');
    }

    private function authorizeBranch(Request $request, BusinessBranch $branch): void
    {
        abort_unless($request->user()->business?->id === $branch->business_id, 403);
    }
}
