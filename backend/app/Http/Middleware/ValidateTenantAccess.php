<?php

namespace App\Http\Middleware;

use App\Models\Center;
use App\Models\CenterUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateTenantAccess
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $centerParam = $request->route('center');

        if ($centerParam instanceof Center) {
            $center = $centerParam;
        } elseif (is_string($centerParam) || is_numeric($centerParam)) {
            // Tenant routes use the center slug. Never cast a slug to an ID.
            $center = Center::query()
                ->where('slug', (string) $centerParam)
                ->first();
        } else {
            $headerSlug = $request->header('X-Center-Slug');

            $center = $headerSlug
                ? Center::query()
                    ->where('slug', $headerSlug)
                    ->first()
                : null;
        }

        if (! $center) {
            return response()->json([
                'message' => 'Center not found.',
            ], 404);
        }

        $membership = null;
        $isPlatformAdmin = $user->isPlatformAdmin();

        if (! $isPlatformAdmin) {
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

        if (! $center->isActive()) {
            $isCenterAdmin = $membership instanceof CenterUser
                && $membership->roles()
                    ->where('key', 'center_admin')
                    ->exists();

            if (! $isPlatformAdmin && ! $isCenterAdmin) {
                return response()->json([
                    'message' => 'Historical access to an inactive center is restricted to its administrators.',
                    'code' => 'center_historical_access_admin_only',
                ], 403);
            }

            if (! in_array($request->method(), self::SAFE_METHODS, true)) {
                return response()->json([
                    'message' => 'This center is inactive and is available in read-only mode.',
                    'code' => 'center_read_only',
                ], 423);
            }
        }

        return $next($request);
    }
}
