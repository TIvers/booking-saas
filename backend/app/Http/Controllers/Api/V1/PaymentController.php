<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\CreateBookingPaymentAction;
use App\Models\Booking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController
{
    public function store(
        Request $request,
        Booking $booking,
        CreateBookingPaymentAction $action,
    ): JsonResponse {
        $result = $action->execute($booking, (int) $request->user()->getAuthIdentifier());

        return response()->json([
            'data' => [
                'id' => (int) $result['payment']->getKey(),
                'status' => $result['payment']->status->value,
                'amount_cents' => $result['payment']->amount_cents,
                'currency' => $result['payment']->currency,
                'confirmation_url' => $result['confirmation_url'],
            ],
        ], 201);
    }
}
