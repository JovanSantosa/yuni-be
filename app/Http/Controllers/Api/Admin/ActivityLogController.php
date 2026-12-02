<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request, ActivityLogger $logger)
    {
        $logger->pruneExpiredIfDue();

        $query = ActivityLog::query();

        if ($request->filled('module') && $request->module !== 'all') {
            $query->where('module', $request->module);
        }

        if ($request->filled('action') && $request->action !== 'all') {
            $query->where('action', $request->action);
        }

        if ($request->filled('branch') && $request->branch !== 'all') {
            $query->where('branch', $request->branch);
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('description', 'like', "%{$s}%")
                    ->orWhere('subject_label', 'like', "%{$s}%")
                    ->orWhere('actor_name', 'like', "%{$s}%")
                    ->orWhere('action', 'like', "%{$s}%")
                    ->orWhere('ip_address', 'like', "%{$s}%");
            });
        }

        $today = Carbon::today()->toDateString();
        $summary = [
            'today_count' => ActivityLog::whereDate('created_at', $today)->count(),
            'today_logins' => ActivityLog::where('module', 'auth')->where('action', 'login')->whereDate('created_at', $today)->count(),
            'total_count' => ActivityLog::count(),
            'retention_months' => 6,
        ];

        $perPage = max(1, min((int) ($request->per_page ?? 20), 100));
        $paginated = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);

        return response()->json(array_merge($paginated->toArray(), [
            'summary' => $summary,
        ]));
    }
}
