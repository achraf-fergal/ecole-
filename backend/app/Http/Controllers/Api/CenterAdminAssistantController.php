<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\CenterUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CenterAdminAssistantController extends Controller
{
    public function faqs(Request $request): JsonResponse
    {
        $center = $this->center($request);

        return response()->json([
            'data' => CenterFaq::query()
                ->forCenter((int) $center->id)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    public function storeFaq(Request $request): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $validated = $request->validate([
            'locale' => ['required', 'string', 'max:35', 'regex:/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/'],
            'category' => ['nullable', 'string', 'max:80'],
            'question' => ['required', 'string', 'min:5', 'max:500'],
            'answer' => ['required', 'string', 'min:5', 'max:5000'],
            'keywords' => ['nullable', 'array', 'max:20'],
            'keywords.*' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $faq = CenterFaq::query()->create([
            ...$validated,
            'center_id' => $center->id,
            'keywords' => array_values(array_unique($validated['keywords'] ?? [])),
            'status' => CenterFaq::STATUS_DRAFT,
            'published_at' => null,
            'created_by_user_id' => $this->membership($request)?->user_id,
            'updated_by_user_id' => $this->membership($request)?->user_id,
        ]);

        return response()->json(['data' => $faq], 201);
    }

    public function updateFaq(Request $request, int $faq): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $validated = $request->validate([
            'locale' => ['sometimes', 'required', 'string', 'max:35', 'regex:/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/'],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'question' => ['sometimes', 'required', 'string', 'min:5', 'max:500'],
            'answer' => ['sometimes', 'required', 'string', 'min:5', 'max:5000'],
            'keywords' => ['sometimes', 'nullable', 'array', 'max:20'],
            'keywords.*' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $record = CenterFaq::query()
            ->forCenter((int) $center->id)
            ->whereKey($faq)
            ->firstOrFail();

        $record->fill($validated);
        if (array_key_exists('keywords', $validated)) {
            $record->keywords = array_values(array_unique($validated['keywords'] ?? []));
        }

        // Any content edit returns a published answer to draft until it is reviewed again.
        $record->status = CenterFaq::STATUS_DRAFT;
        $record->published_at = null;
        $record->updated_by_user_id = $this->membership($request)?->user_id;
        $record->save();

        return response()->json(['data' => $record->fresh()]);
    }

    public function publishFaq(Request $request, int $faq): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $record = CenterFaq::query()
            ->forCenter((int) $center->id)
            ->whereKey($faq)
            ->firstOrFail();

        $record->update([
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
            'updated_by_user_id' => $this->membership($request)?->user_id,
        ]);

        return response()->json(['data' => $record->fresh()]);
    }

    public function unpublishFaq(Request $request, int $faq): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $record = CenterFaq::query()
            ->forCenter((int) $center->id)
            ->whereKey($faq)
            ->firstOrFail();

        $record->update([
            'status' => CenterFaq::STATUS_DRAFT,
            'published_at' => null,
            'updated_by_user_id' => $this->membership($request)?->user_id,
        ]);

        return response()->json(['data' => $record->fresh()]);
    }

    private function center(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        return $center;
    }

    private function membership(Request $request): ?CenterUser
    {
        $membership = $request->attributes->get('current_membership');

        return $membership instanceof CenterUser ? $membership : null;
    }
}
