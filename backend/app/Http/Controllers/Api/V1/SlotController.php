<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\BookingTemplate;
use App\Models\Service;
use App\Models\Staff;
use App\Services\Slots\SlotGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SlotController
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant')->getKey();
        $tenant = $request->attributes->get('tenant');
        if ($tenant->is_frozen || $tenant->archived_at !== null) {
            return response()->json(['data' => []]);
        }

        $anyStaff = $request->boolean('any_staff');
        $bookingTemplate = $tenant->settings['booking_template'] ?? BookingTemplate::ServiceFirst->value;
        if ($bookingTemplate === BookingTemplate::ResourceFirst->value) {
            throw ValidationException::withMessages([
                'resource_id' => ['Для бронирования ресурса используйте его endpoint доступности.'],
            ]);
        }
        if ($bookingTemplate === BookingTemplate::Restaurant->value) {
            throw ValidationException::withMessages([
                'guest_count' => ['Для бронирования столика используйте endpoint доступности ресторана.'],
            ]);
        }

        $anyStaffTemplate = $bookingTemplate
            === BookingTemplate::AnyAvailable->value;
        if ($anyStaff !== $anyStaffTemplate) {
            throw ValidationException::withMessages([
                'any_staff' => ['Выбор специалиста должен соответствовать шаблону онлайн-записи организации.'],
            ]);
        }

        $data = $request->validate([
            'any_staff' => ['sometimes', 'boolean'],
            'staff_id' => [
                $anyStaff ? 'nullable' : 'required',
                'integer',
                Rule::exists('staff', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'location_id' => [
                $anyStaff ? 'required' : 'nullable',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'service_id' => [
                'required',
                'integer',
                Rule::exists('services', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $service = Service::query()->findOrFail($data['service_id']);

        if ($anyStaff) {
            $staffMembers = Staff::query()
                ->with('location')
                ->where('location_id', $data['location_id'])
                ->where('is_active', true)
                ->whereHas('services', fn ($query) => $query->where('services.id', $service->getKey()))
                ->get();
        } else {
            $staff = Staff::query()->with('location')->findOrFail($data['staff_id']);
            if (! $staff->location->is_active) {
                return response()->json(['data' => []]);
            }

            if (! $staff->services()->where('services.id', $service->getKey())->exists()) {
                throw ValidationException::withMessages([
                    'service_id' => ['The selected staff member does not provide this service.'],
                ]);
            }

            $staffMembers = collect([$staff]);
        }

        if ($staffMembers->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $date = CarbonImmutable::parse($data['date'], $staffMembers->first()->location->timezone);
        $generator = new SlotGenerator(
            stepMinutes: (int) config('booking.slot_step_minutes'),
            minLeadMinutes: (int) (
                $service->booking_lead_time_minutes
                ?? $tenant->booking_lead_time_minutes
                ?? config('booking.min_lead_minutes')
            ),
        );
        $slotsByStart = [];
        foreach ($staffMembers as $staffMember) {
            foreach ($generator->forDay($staffMember, $service, $date) as $slot) {
                $slotsByStart[$slot->startsAt->utc()->toIso8601String()] = $slot->toArray();
            }
        }
        ksort($slotsByStart);

        return response()->json([
            'data' => array_values($slotsByStart),
        ]);
    }
}
