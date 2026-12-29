<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterFaq;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PublicCenterFaqController extends Controller
{
    public function index(Request $request, Center $center): JsonResponse
    {
        abort_unless($center->isActive(), 404);

        $validated = $request->validate([
            'locale' => ['sometimes', 'string', 'max:35', 'regex:/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/'],
        ]);

        $locale = $validated['locale'] ?? $center->default_locale;

        $faqs = CenterFaq::query()
            ->forCenter((int) $center->id)
            ->published()
            ->where('locale', $locale)
            ->orderBy('id')
            ->get(['id', 'locale', 'category', 'question', 'answer']);

        return response()->json([
            'data' => $faqs,
            'meta' => [
                'locale' => $locale,
                'count' => $faqs->count(),
            ],
        ]);
    }
}
