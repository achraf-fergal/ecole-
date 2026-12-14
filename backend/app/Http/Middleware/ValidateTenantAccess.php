<?php

namespace App\Http\Middleware;

use App\Models\Center;
use App\Models\CenterUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateTenantAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $centerParam = $request->route('center');

        if ($centerParam instanceof Center) {
            $center = $centerParam;
        } elseif (is_string($centerParam) || is_numeric($centerParam)) {
            $center = Center::query()
                ->where('slug', (string) $centerParam)
                ->first();
        } else {
            $headerSlug = $request->header('X-Center-Slug');
            $center = $headerSlug
                ? Center::query()->where('slug', $headerSlug)->first()
                : null;
        }

        if (! $center) {
            return response()->json(['message' => 'Center not found.'], 404);
        }

        if (! $user->isPlatformAdmin()) {
            $membership = CenterUser::query()
                ->where('center_id', $center->id)
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->first();

            if (! $membership) {
                return response()->json([
                    'message' => 'Unauthorized access to this center.',
                ], 403);
            }

            $request->attributes->set('current_membership', $membership);
        }

        $request->attributes->set('current_center', $center);

        // Inactive centers are available for historical reads only.
        // Reactivation is handled by dedicated platform routes outside tenant operations.
        if (
            ! $center->isActive()
            && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
        ) {
            return response()->json([
                'message' => 'This center is inactive and is available in read-only mode.',
                'code' => 'center_read_only',
            ], 423);
        }

        return $next($request);
    }
}
