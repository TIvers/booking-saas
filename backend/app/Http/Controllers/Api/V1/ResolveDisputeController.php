<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\ResolveDisputeAction;
use App\Models\Dispute;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ResolveDisputeController
{
    public function update(
        Request $request,
        Dispute $dispute,
        ResolveDisputeAction $action,
    ): JsonResponse {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['refund', 'payout'])],
        ]);

        $dispute = $action->execute(
            $dispute,
            $data['decision'],
            (int) $request->user()->getAuthIdentifier(),
        );

        return response()->json([
            'data' => [
                'id' => (int) $dispute->getKey(),
                'status' => $dispute->status->value,
                'decision' => $dispute->decision,
                'decided_at' => $dispute->decided_at?->toIso8601String(),
            ],
        ]);
    }
}
