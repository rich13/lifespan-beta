<?php

namespace App\Http\Controllers;

use App\Exceptions\StoryAccessClashException;
use App\Http\Requests\ProfileUpdateRequest;
use App\Models\Span;
use App\Models\SpanPermission;
use App\Models\User;
use App\Services\PersonalSpanPrivacyService;
use App\Services\StoryAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class SettingsController extends Controller
{
    /**
     * Show the main settings page
     */
    public function index(): View
    {
        $user = auth()->user();

        // Load only personalSpan; avoid loading createdSpans/updatedSpans to prevent
        // memory exhaustion for users with many spans (stats use count() queries).
        $user->load('personalSpan');

        // Get user statistics
        $stats = [
            'total_spans_created' => $user->createdSpans()->count(),
            'total_spans_updated' => $user->updatedSpans()->count(),
            'public_spans' => $user->createdSpans()->where('access_level', 'public')->count(),
            'private_spans' => $user->createdSpans()->where('access_level', 'private')->count(),
            'shared_spans' => $user->createdSpans()->where('access_level', 'shared')->count(),
        ];
        
        // Get recent activity
        $recentSpans = $user->createdSpans()
            ->with('type')
            ->orderBy('updated_at', 'desc')
            ->limit(5)
            ->get();
            
        // Get connection statistics if user has a personal span
        $connectionStats = [];
        if ($user->personalSpan) {
            $personalSpan = $user->personalSpan;
            
            $connectionStats = [
                'total_connections' => $personalSpan->connectionsAsSubject()->count() + $personalSpan->connectionsAsObject()->count(),
                'connections_as_subject' => $personalSpan->connectionsAsSubject()->count(),
                'connections_as_object' => $personalSpan->connectionsAsObject()->count(),
                'temporal_connections' => $personalSpan->connectionsAsSubject()
                    ->whereNotNull('connection_span_id')
                    ->whereHas('connectionSpan', function($query) {
                        $query->whereNotNull('start_year');
                    })
                    ->count(),
            ];
            
            // Get recent connections
            $recentConnections = $personalSpan->connectionsAsSubject()
                ->with(['child', 'type', 'connectionSpan'])
                ->orderBy('created_at', 'desc')
                ->limit(3)
                ->get();
        } else {
            $recentConnections = collect();
        }
        
        // Get account statistics
        $accountStats = [
            'member_since' => $user->created_at->diffForHumans(),
            'last_active' => $user->updated_at->diffForHumans(),
            'email_verified' => $user->email_verified_at ? $user->email_verified_at->diffForHumans() : 'Not verified',
        ];
        
        return view('settings.index', [
            'user' => $user,
            'stats' => $stats,
            'connectionStats' => $connectionStats,
            'accountStats' => $accountStats,
            'recentSpans' => $recentSpans,
            'recentConnections' => $recentConnections,
        ]);
    }

    /**
     * Show the import settings page
     */
    public function import(): View
    {
        return view('settings.import');
    }

    /**
     * Show the notifications settings page
     */
    public function notifications(): View
    {
        return view('settings.notifications');
    }

    /**
     * Show the groups settings page
     */
    public function groups(): View
    {
        $user = auth()->user();
        
        // Get groups the user is a member of
        $memberGroups = $user->groups()
            ->with(['owner.personalSpan', 'users.personalSpan'])
            ->orderBy('name')
            ->get();
            
        // Get groups the user owns
        $ownedGroups = $user->ownedGroups()
            ->with(['users.personalSpan'])
            ->orderBy('name')
            ->get();
        
        return view('settings.groups', [
            'user' => $user,
            'memberGroups' => $memberGroups,
            'ownedGroups' => $ownedGroups,
        ]);
    }

    /**
     * Show the privacy settings page
     */
    public function privacy(PersonalSpanPrivacyService $privacy): View
    {
        $dashboard = $privacy->dashboardFor(auth()->user());

        return view('settings.privacy', $dashboard);
    }

    /**
     * Update a span's access level from the privacy dashboard.
     */
    public function updatePrivacyAccess(Request $request, Span $span): JsonResponse
    {
        $user = auth()->user();
        if (!$user || !app(PersonalSpanPrivacyService::class)->userCanChangeAccess($user, $span)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        $validated = $request->validate([
            'access_level' => 'required|in:public,private,shared',
        ]);

        try {
            $span->changeAccessLevel($validated['access_level']);
        } catch (StoryAccessClashException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        if ($span->type_id === 'story') {
            app(StoryAccessService::class)->syncFeatureConnectionAccess($span->fresh());
        }

        return response()->json([
            'success' => true,
            'message' => 'Access level updated successfully',
            'access_level' => $span->fresh()->access_level,
            'dashboard' => app(PersonalSpanPrivacyService::class)->dashboardStateFor($user),
        ]);
    }

    /**
     * List group permissions for a span on the privacy dashboard.
     */
    public function privacyGroupPermissions(Span $span): JsonResponse
    {
        $user = auth()->user();
        if (!$user || !app(PersonalSpanPrivacyService::class)->userCanChangeAccess($user, $span)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        $groups = $user->groups()->orderBy('name')->get()->map(function ($group) use ($span) {
            $hasPermission = $group->spanPermissions()
                ->where('span_id', $span->id)
                ->where('permission_type', 'view')
                ->exists();

            return [
                'id' => $group->id,
                'name' => $group->name,
                'user_count' => $group->users()->count(),
                'has_permission' => $hasPermission,
            ];
        });

        return response()->json([
            'success' => true,
            'groups' => $groups,
        ]);
    }

    /**
     * Update group permissions for a span on the privacy dashboard.
     */
    public function updatePrivacyGroupPermissions(Request $request, Span $span): JsonResponse
    {
        $user = auth()->user();
        if (!$user || !app(PersonalSpanPrivacyService::class)->userCanChangeAccess($user, $span)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        $request->validate([
            'groups' => 'required|array',
            'groups.*' => 'uuid|exists:groups,id',
        ]);

        $userGroupIds = $user->groups()->pluck('id')->toArray();
        $validGroupIds = array_values(array_intersect($request->groups, $userGroupIds));
        $remainingGroupIds = $span->spanPermissions()
            ->whereNotNull('group_id')
            ->whereNotIn('group_id', $userGroupIds)
            ->pluck('group_id')
            ->all();
        $newGroupIds = array_values(array_unique(array_merge($remainingGroupIds, $validGroupIds)));

        try {
            app(StoryAccessService::class)->assertCanChangeGroups($span, $newGroupIds);
        } catch (StoryAccessClashException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        SpanPermission::where('span_id', $span->id)
            ->whereIn('group_id', $userGroupIds)
            ->delete();

        foreach ($validGroupIds as $groupId) {
            SpanPermission::firstOrCreate([
                'span_id' => $span->id,
                'group_id' => $groupId,
            ], [
                'permission_type' => 'view',
            ]);
        }

        if ($span->access_level === 'private' && $validGroupIds !== []) {
            $span->access_level = 'shared';
            $span->save();
        }

        if ($span->type_id === 'story') {
            app(StoryAccessService::class)->syncFeatureConnectionAccess($span->fresh());
        }

        return response()->json([
            'success' => true,
            'message' => 'Group permissions updated successfully',
            'dashboard' => app(PersonalSpanPrivacyService::class)->dashboardStateFor($user),
        ]);
    }

    /**
     * Show the account settings page
     */
    public function account(): View
    {
        $user = auth()->user();
        
        // Get account statistics
        $accountStats = [
            'member_since' => $user->created_at->diffForHumans(),
            'last_active' => $user->updated_at->diffForHumans(),
            'email_verified' => $user->email_verified_at ? $user->email_verified_at->diffForHumans() : 'Not verified',
        ];
        
        return view('settings.account', [
            'user' => $user,
            'accountStats' => $accountStats,
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function updateProfile(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        
        // Update email if changed
        if ($request->has('email') && $user->email !== $request->email) {
            $user->email = $request->email;
            $user->email_verified_at = null;
        }

        // Update name in personal span if changed
        if ($request->has('name') && $user->personalSpan && $user->personalSpan->name !== $request->name) {
            $user->personalSpan->name = $request->name;
            $user->personalSpan->save();
        }

        $user->save();

        return Redirect::route('settings.account')->with('status', 'profile-updated');
    }

    /**
     * Update the user's password.
     */
    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        return back()->with('status', 'password-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        // Prevent admin users from deleting their accounts
        if ($request->user()->is_admin) {
            abort(403, 'Admin accounts cannot be deleted.');
        }

        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $systemUser = User::where('email', 'system@lifespan.app')->first();

        // Create system user if it doesn't exist
        if (!$systemUser) {
            $systemUser = User::create([
                'email' => 'system@lifespan.app',
                'password' => Hash::make(Str::random(32)),
                'is_admin' => true,
                'email_verified_at' => now(),
            ]);
        }

        // Get the personal span ID before deleting
        $personalSpanId = $user->personal_span_id;

        // First, nullify the personal_span_id reference
        if ($personalSpanId) {
            $user->personal_span_id = null;
            $user->save();
        }

        // Now we can safely delete the personal span
        if ($personalSpanId) {
            Span::where('id', $personalSpanId)->delete();
        }

        // Then transfer ownership of remaining spans to system user
        Span::where('owner_id', $user->id)->update(['owner_id' => $systemUser->id]);
        Span::where('updater_id', $user->id)->update(['updater_id' => $systemUser->id]);

        Auth::logout();

        // Now we can safely delete the user
        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
} 