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
                ->where('slug', trim((string) $centerParam))
                ->first();
        } else {
            $headerSlug = trim((string) $request->header('X-Center-Slug'));

            $center = $headerSlug !== ''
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
            $method = strtoupper($request->method());
        
            // A suspended/inactive center is strictly read-only.
            if (! in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                return response()->json([
                    'message' => 'This center is inactive and is available in read-only mode.',
                    'code' => 'center_read_only',
                ], 423);
            }
        
            // Historical center data is visible only to Center Admin
            // or explicitly authorized Platform Admin users.
            if (! $isPlatformAdmin) {
                $isCenterAdmin = $membership !== null
                    && $membership->roles()
                        ->where('key', 'center_admin')
                        ->exists();
        
                if (! $isCenterAdmin) {
                    return response()->json([
                        'message' => 'Historical center access is restricted to Center Admins.',
                        'code' => 'center_historical_access_admin_only',
                    ], 403);
                }
            }
        }
        return $next($request);
    }
}
