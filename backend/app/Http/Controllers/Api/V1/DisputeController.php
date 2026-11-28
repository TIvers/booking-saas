<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\OpenDisputeAction;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DisputeController
{
    public function store(
        Request $request,
        Payment $payment,
        OpenDisputeAction $action,
    ): JsonResponse {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $dispute = $action->execute(
            $payment,
            (int) $request->user()->getAuthIdentifier(),
            $data['reason'],
        );

        return response()->json([
            'data' => [
                'id' => (int) $dispute->getKey(),
                'status' => $dispute->status->value,
                'reason' => $dispute->reason,
                'created_at' => $dispute->created_at?->toIso8601String(),
            ],
        ], 201);
    }
}
