<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\UserActivityLog;
use App\Models\User;
use App\Support\ActivityPageGuide;
use Illuminate\Support\Facades\Auth;

class ActivityLogController extends Controller
{
    public function index(Request $request, ActivityPageGuide $guide)
    {
        $query = UserActivityLog::query();

        foreach (['user_id', 'role', 'action'] as $field) {
            if (is_string($request->query($field)) && $request->query($field) !== '') {
                $query->where($field, $request->query($field));
            }
        }

        if (is_string($request->query('search')) && $request->query('search') !== '') {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('url', 'like', "%{$search}%")
                    ->orWhere('target_element', 'like', "%{$search}%");
            });
        }

        $counts = (clone $query)->select('action', \DB::raw('COUNT(*) as total'))
            ->groupBy('action')->pluck('total', 'action');
        $summary = [
            'visits' => (int) ($counts['visit'] ?? 0),
            'clicks' => (int) ($counts['click'] ?? 0),
            'users' => (clone $query)->distinct()->count('user_id'),
            'total' => (int) $counts->sum(),
        ];

        $topPages = (clone $query)->where('action', 'visit')
            ->select('url', \DB::raw('COUNT(*) as total'))
            ->groupBy('url')->orderByDesc('total')->limit(50)->get()
            ->groupBy(fn ($page) => $guide->label($page->url))
            ->map(fn ($pages, $label) => ['label' => $label, 'total' => $pages->sum('total')])
            ->sortByDesc('total')->take(5)->values();

        $logs = $query->with('user:id,name,role')->orderByDesc('created_at')
            ->orderByDesc('id')->paginate(50)->withQueryString();
        $users = User::orderBy('name')->get(['id', 'name', 'role']);
        $roles = UserActivityLog::distinct()->whereNotNull('role')->orderBy('role')->pluck('role');

        $shortcutRoles = ['admin' => 'Admin', 'operating' => 'Operating', 'owner' => 'Owner'];
        $shortcutRole = $request->query('shortcut_role', $request->query('role', 'admin'));
        if (!is_string($shortcutRole) || !isset($shortcutRoles[$shortcutRole])) {
            $shortcutRole = 'admin';
        }

        $locked = User::lockedModulesForRole($shortcutRole);
        $defaults = User::defaultModulesForRole($shortcutRole);
        $shortcuts = array_filter($guide->shortcuts($shortcutRole), function ($item) use ($shortcutRole, $locked, $defaults) {
            if ($shortcutRole === 'owner') {
                return true;
            }
            $module = $item['module'];

            return $locked[$module]['on'] ?? in_array($module, $defaults, true);
        });

        return view('owner.activity-logs.index', compact(
            'logs', 'users', 'roles', 'summary', 'topPages', 'guide', 'shortcutRoles', 'shortcutRole', 'shortcuts'
        ));
    }

    public function store(Request $request)
    {
        if (!Auth::check()) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $user = Auth::user();
        
        // Exclude owner/dev from logging
        if (in_array($user->role, ['owner', 'developer'])) {
            return response()->json(['message' => 'Ignored'], 200);
        }

        $validated = $request->validate([
            'url' => 'required|string|max:500',
            'action' => 'required|string|max:50',
            'target_element' => 'nullable|string|max:500',
            'duration_ms' => 'nullable|integer',
        ]);

        defer(function () use ($user, $validated) {
            UserActivityLog::create([
                'user_id' => $user->id,
                'role' => $user->role,
                'url' => $validated['url'] ?? '',
                'action' => $validated['action'] ?? '',
                'target_element' => $validated['target_element'] ?? null,
                'duration_ms' => $validated['duration_ms'] ?? null,
            ]);
        });

        return response()->json(['message' => 'Logged successfully']);
    }
}
