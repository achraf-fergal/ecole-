<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\User;
use App\Services\Learning\CenterTimetableAvailabilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CenterAdminTimetableSettingsController extends Controller
{
    public function __construct(
        private CenterTimetableAvailabilityService $availability,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $center = $this->authorizedCenter($request);

        return response()->json([
            'data' => [
                'version' => 1,
                'timezone' => $center->timezone,
                'days' => $center->timetable_availability['days'] ?? [],
                'configured' => is_array($center->timetable_availability),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $center = $this->authorizedCenter($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $validated = $request->validate([
            'version' => ['required', 'integer'],
            'days' => ['required', 'array'],
        ]);
        $normalized = $this->availability->normalize($validated);

        $center = DB::transaction(function () use ($center, $normalized): Center {
            $lockedCenter = Center::query()
                ->whereKey($center->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedCenter->forceFill([
                'timetable_availability' => $normalized,
            ])->save();

            return $lockedCenter->refresh();
        }, 3);

        return response()->json([
            'data' => [
                'version' => 1,
                'timezone' => $center->timezone,
                'days' => $center->timetable_availability['days'] ?? [],
                'configured' => true,
            ],
        ]);
    }

    private function authorizedCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        $actor = $request->user();

        abort_unless($center instanceof Center, 404, 'Center context missing.');
        abort_unless(
            $actor instanceof User
                && $actor->isActive()
                && ($actor->isPlatformAdmin() || $actor->hasRoleInCenter($center, 'center_admin')),
            403,
            'Center administrator access required.'
        );

        return $center;
    }
}
