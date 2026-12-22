<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Role;
use App\Models\User;
use App\Services\CenterAdminIntegrityService;
use App\Services\Learning\TeacherMembershipLockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantUserController extends Controller
{
    public function __construct(
        private TeacherMembershipLockService $membershipLocks,
        private CenterAdminIntegrityService $centerAdminIntegrity,
    ) {}

    /**
     * Resolve the center from request attributes or route parameter.
     */
    protected function resolveCenter(Request $request, Center|string $center): Center
    {
        if ($center instanceof Center) {
            return $center;
        }

        $current = $request->attributes->get('current_center');
        if ($current instanceof Center) {
            return $current;
        }

        return Center::query()
            ->where('slug', (string) $center)
            ->firstOrFail();
    }

    /**
     * List all users associated with the target center.
     */
    public function index(Request $request, Center|string $center): JsonResponse
    {
        $center = $this->resolveCenter($request, $center);
        $search = trim((string) $request->query('search', ''));
        $roleFilter = trim((string) $request->query('role', ''));
        $activeOnly = $request->boolean('active_only');

        $query = User::query()
            ->when($activeOnly, fn ($users) => $users->where('status', User::STATUS_ACTIVE))
            ->whereHas('centerMemberships', function ($q) use ($center, $roleFilter, $activeOnly) {
                $q->where('center_id', $center->id);
                if ($activeOnly) {
                    $q->where('status', 'active');
                }
                if (! empty($roleFilter)) {
                    $q->whereHas('roles', function ($rq) use ($roleFilter) {
                        $rq->where('key', $roleFilter);
                    });
                }
            })
            ->with([
                'centerMemberships' => function ($q) use ($center, $activeOnly) {
                    $q->where('center_id', $center->id)->when($activeOnly, fn ($membership) => $membership->where('status', 'active'))->with('roles');
                },
            ]);

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->orderBy('name')->paginate(20);

        $transformed = $users->through(function (User $user) use ($center) {
            $membership = $user->centerMemberships->firstWhere('center_id', $center->id);

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'global_status' => $user->status,
                'membership_status' => $membership?->status ?? 'active',
                'joined_at' => $membership?->created_at?->toISOString(),
                'roles' => $membership?->roles->map(fn (Role $r) => [
                    'id' => $r->id,
                    'key' => $r->key,
                    'name' => $r->name,
                ])->values() ?? [],
            ];
        });

        return response()->json($transformed);
    }

    /**
     * List available roles that can be assigned within the center.
     */
    public function availableRoles(Request $request): JsonResponse
    {
        $roles = Role::query()
            ->when(! $request->user()?->isPlatformAdmin(), fn ($query) => $query->where('key', '!=', 'assessment_reviewer'))
            ->select(['id', 'key', 'name', 'description'])
            ->orderBy('id')
            ->get();

        return response()->json([
            'roles' => $roles,
        ]);
    }

    /**
     * Add an existing or new user to this center with specified roles.
     */
    public function store(Request $request, Center|string $center): JsonResponse
    {
        $center = $this->resolveCenter($request, $center);
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', 'exists:roles,key'],
        ]);

        $normalizedEmail = strtolower(trim($validated['email']));
        $assigningReviewer = in_array('assessment_reviewer', $validated['roles'], true);
        abort_unless(! $assigningReviewer || $request->user()?->isPlatformAdmin(), 403, 'Assessment reviewer access is assigned by a platform administrator.');
        if ($assigningReviewer) {
            $validated['roles'] = array_values(array_unique([...$validated['roles'], 'center_admin']));
        }
        $roleIds = Role::query()->whereIn('key', $validated['roles'])->pluck('id')->all();

        [$user, $centerUser] = DB::transaction(function () use ($center, $normalizedEmail, $validated, $roleIds): array {
            $user = User::query()
                ->where('email', $normalizedEmail)
                ->lockForUpdate()
                ->first();

            if ($user === null) {
                $user = User::create([
                    'name' => trim($validated['name'] ?? '') ?: 'New Member',
                    'email' => $normalizedEmail,
                    'password' => null,
                    'status' => User::STATUS_ACTIVE,
                    'token_version' => 1,
                ]);

                $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            }

            $this->membershipLocks->lockUsers([(int) $user->id]);
            $centerUser = $this->membershipLocks
                ->lockMemberships($center, [(int) $user->id])
                ->get($user->id);

            if ($centerUser === null) {
                $centerUser = CenterUser::create([
                    'center_id' => $center->id,
                    'user_id' => $user->id,
                    'status' => 'active',
                ]);
            }

            $centerUser->roles()->syncWithoutDetaching($roleIds);
            $centerUser->load('roles');

            return [$user, $centerUser];
        }, 3);

        return response()->json([
            'message' => 'User added to center successfully.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'global_status' => $user->status,
                'membership_status' => $centerUser->status,
                'roles' => $centerUser->roles->map(fn (Role $role) => [
                    'id' => $role->id,
                    'key' => $role->key,
                    'name' => $role->name,
                ]),
            ],
        ], 201);
    }

    /**
     * Update roles for a user in this center.
     */
    public function updateRoles(
        Request $request,
        Center|string $center,
        User $user
    ): JsonResponse {
        $center = $this->resolveCenter($request, $center);

        $validated = $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', 'exists:roles,key'],
        ]);
        $assigningReviewer = in_array('assessment_reviewer', $validated['roles'], true);
        abort_unless(! $assigningReviewer || $request->user()?->isPlatformAdmin(), 403, 'Assessment reviewer access is assigned by a platform administrator.');
        if ($assigningReviewer) {
            $validated['roles'] = array_values(array_unique([...$validated['roles'], 'center_admin']));
        }

        $centerUser = DB::transaction(function () use (
            $request,
            $center,
            $user,
            $validated
        ): ?CenterUser {
            // Serialize admin-role mutations within this Center.
            Center::query()
                ->whereKey($center->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->membershipLocks->lockUsers([(int) $user->id]);
            $centerUser = $this->membershipLocks
                ->lockMemberships($center, [(int) $user->id])
                ->get($user->id);

            if ($centerUser === null) {
                return null;
            }

            // Verify the ORIGINAL role before changing the pivot.
            $willRemainAdmin = in_array(
                'center_admin',
                $validated['roles'],
                true
            );

            if (! $willRemainAdmin) {
                $this->centerAdminIntegrity->assertAnotherActiveCenterAdminRemains(
                    $center,
                    $centerUser,
                    'roles',
                    (bool) ($request->user()?->isPlatformAdmin())
                );
            }

            $roleIds = Role::query()
                ->whereIn('key', $validated['roles'])
                ->pluck('id')
                ->all();

            $centerUser->roles()->sync($roleIds);

            return $centerUser->load('roles');
        }, 3);

        if ($centerUser === null) {
            return response()->json([
                'message' => 'User is not a member of this center.',
            ], 404);
        }

        return response()->json([
            'message' => 'Roles updated successfully.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $centerUser->roles->map(
                    fn (Role $role) => [
                        'id' => $role->id,
                        'key' => $role->key,
                        'name' => $role->name,
                    ]
                ),
            ],
        ]);
    }

    /**
     * Update center membership status (active or suspended).
     */
    public function updateStatus(Request $request, Center|string $center, User $user): JsonResponse
    {
        $center = $this->resolveCenter($request, $center);
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:active,suspended'],
        ]);

        $centerUser = DB::transaction(function () use ($request, $center, $user, $validated): CenterUser {
            Center::query()->whereKey($center->id)->lockForUpdate()->firstOrFail();
            $this->membershipLocks->lockUsers([(int) $user->id]);

            $centerUser = $this->membershipLocks
                ->lockMemberships($center, [(int) $user->id])
                ->get($user->id);

            if ($centerUser === null) {
                abort(404);
            }

            if ($validated['status'] !== 'active') {
                $this->centerAdminIntegrity->assertAnotherActiveCenterAdminRemains(
                    $center,
                    $centerUser,
                    'status',
                    (bool) ($request->user()?->isPlatformAdmin())
                );
            }

            $centerUser->status = $validated['status'];
            $centerUser->save();

            return $centerUser;
        }, 3);

        return response()->json([
            'message' => 'Membership status updated successfully.',
            'status' => $centerUser->status,
        ]);
    }

    /**
     * Remove a user from this center.
     */
    public function destroy(
        Request $request,
        Center|string $center,
        User $user
    ): JsonResponse {
        $center = $this->resolveCenter($request, $center);

        DB::transaction(function () use ($request, $center, $user): void {
            Center::query()
                ->whereKey($center->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->membershipLocks->lockUsers([(int) $user->id]);
            $membership = $this->membershipLocks
                ->lockMemberships($center, [(int) $user->id])
                ->get($user->id);

            if ($membership === null) {
                abort(404);
            }

            $this->centerAdminIntegrity->assertAnotherActiveCenterAdminRemains(
                $center,
                $membership,
                'roles',
                (bool) ($request->user()?->isPlatformAdmin())
            );

            $membership->status = 'suspended';
            $membership->save();
        }, 3);

        return response()->json([
            'message' => 'User access to this center has been revoked.',
            'status' => 'suspended',
        ]);
    }
}
