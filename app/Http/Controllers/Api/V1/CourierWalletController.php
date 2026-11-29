<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CourierWalletEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Billetera de pagos Delivery, lado del motorizado, para la app Flutter —
 * solo lectura, mismo query que ya usa
 * App\Http\Controllers\CourierWalletController (web). El admin es quien
 * registra la liquidación real cuando efectivamente le transfiere.
 */
class CourierWalletController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $courierId = $request->user()->id;

        $entries = CourierWalletEntry::query()
            ->where('courier_user_id', $courierId)
            ->with(['delivery:id,public_id,recipient_name,distance_km,delivered_at', 'business:id,name'])
            ->latest()
            ->paginate(20);

        return response()->json([
            'balance' => CourierWalletEntry::balanceFor($courierId),
            'entries' => $entries->through(fn (CourierWalletEntry $entry) => [
                'id' => $entry->id,
                'direction' => $entry->direction,
                'amount' => (float) $entry->amount,
                'note' => $entry->note,
                'business' => $entry->business?->name,
                'delivery' => $entry->delivery ? [
                    'public_id' => $entry->delivery->public_id,
                    'recipient_name' => $entry->delivery->recipient_name,
                    'distance_km' => $entry->delivery->distance_km !== null ? (float) $entry->delivery->distance_km : null,
                ] : null,
                'created_at' => $entry->created_at,
            ]),
        ]);
    }
}
