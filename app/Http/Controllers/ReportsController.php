<?php

namespace App\Http\Controllers;

use App\Enums\ItSupportRequestStatus;
use App\Models\RequestType;
use App\Models\SupportRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportsController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'preset' => ['nullable', 'in:this_month,last_month,this_quarter,custom'],
            'start' => ['nullable', 'date'],
            'end' => ['nullable', 'date', 'after_or_equal:start'],
            'tab' => ['nullable', 'in:accomplishments,division,type,turnaround,status'],
            'technician' => ['nullable', 'integer'],
        ]);

        $preset = $validated['preset'] ?? 'this_month';
        [$start, $end] = $this->period($preset, $validated['start'] ?? null, $validated['end'] ?? null);
        $from = $start->startOfDay();
        $until = $end->addDay()->startOfDay();
        $tab = $validated['tab'] ?? 'accomplishments';
        $technicianId = $validated['technician'] ?? null;

        $completed = SupportRequest::query()
            ->with(['requestType:request_types_id,name', 'technician:user_id,first_name,last_name'])
            ->where('completed_at', '>=', $from)
            ->where('completed_at', '<', $until)
            ->when($technicianId, fn ($query) => $query->where('assigned_technician_id', $technicianId))
            ->orderBy('completed_at')
            ->get(['requests_id', 'ticket_no', 'requested_at', 'completed_at', 'requester_user_id', 'requester_name', 'division', 'request_types_id', 'assigned_technician_id', 'support_type', 'resolution_notes']);

        $base = fn () => DB::table('support_requests')->where('requested_at', '>=', $from)->where('requested_at', '<', $until);
        $divisionRows = (clone $base())->select('division', DB::raw('COUNT(*) as total'))->groupBy('division')->orderBy('division')->get();
        $typeRows = (clone $base())->leftJoin('request_types', 'support_requests.request_types_id', '=', 'request_types.request_types_id')
            ->select('support_requests.request_types_id', 'request_types.name as name', DB::raw('COUNT(*) as total'))
            ->groupBy('support_requests.request_types_id', 'request_types.name')
            ->orderByDesc('total')
            ->orderBy('name')
            ->get();
        $typeReopenMetrics = DB::table('request_logs')
            ->join('support_requests', 'request_logs.requests_id', '=', 'support_requests.requests_id')
            ->where('request_logs.action', 'reopened')
            ->where('support_requests.requested_at', '>=', $from)
            ->where('support_requests.requested_at', '<', $until)
            ->select('support_requests.request_types_id')
            ->selectRaw('COUNT(*) AS reopen_count')
            ->selectRaw('COUNT(DISTINCT request_logs.requests_id) AS reopened_requests')
            ->groupBy('support_requests.request_types_id')
            ->get()
            ->keyBy('request_types_id');
        $typeRows->transform(function ($row) use ($typeReopenMetrics): object {
            $metrics = $typeReopenMetrics->get($row->request_types_id);
            $row->reopen_count = (int) ($metrics->reopen_count ?? 0);
            $row->reopen_rate = (int) $row->total > 0
                ? (int) round(((int) ($metrics->reopened_requests ?? 0) / (int) $row->total) * 1000) / 10
                : 0;

            return $row;
        });

        $statusRows = (clone $base())->select('status', DB::raw('COUNT(*) as total'))->groupBy('status')->get();
        $statusCounts = [];
        foreach (ItSupportRequestStatus::cases() as $status) {
            $statusCounts[$status->value] = (int) ($statusRows->firstWhere('status', $status->value)->total ?? 0);
        }

        $turnaroundRequests = (clone $base())->get(['requests_id', 'request_types_id', 'assigned_technician_id', 'requested_at', 'assigned_at', 'completed_at']);
        // Reopening overwrites assigned_at, so pickup times come from the ticket history.
        // Tickets created before self-service claiming were logged as assigned or reassigned.
        $pickups = DB::table('request_logs')
            ->join('support_requests', 'request_logs.requests_id', '=', 'support_requests.requests_id')
            ->whereIn('request_logs.action', ['claimed', 'assigned', 'reassigned'])
            ->where('support_requests.requested_at', '>=', $from)
            ->where('support_requests.requested_at', '<', $until)
            ->select('request_logs.requests_id')
            ->selectRaw('MIN(request_logs.created_at) AS first_pickup_at')
            ->selectRaw('MAX(request_logs.created_at) AS last_pickup_at')
            ->groupBy('request_logs.requests_id')
            ->get()
            ->keyBy('requests_id');
        $typeNames = RequestType::query()->pluck('name', 'request_types_id');
        $technicians = User::query()->whereIn('user_id', $turnaroundRequests->pluck('assigned_technician_id')->filter()->unique())
            ->get(['user_id', 'first_name', 'last_name'])->keyBy('user_id');
        $turnaround = ['types' => [], 'technicians' => []];
        foreach ($turnaroundRequests as $row) {
            $pickup = $row->assigned_at ? $pickups->get($row->requests_id) : null;
            $row->first_pickup_at = $pickup->first_pickup_at ?? $row->assigned_at;
            $row->last_pickup_at = $pickup->last_pickup_at ?? $row->assigned_at;
            $typeName = $typeNames[$row->request_types_id] ?? 'Unknown type';
            $this->addDuration($turnaround['types'], $typeName, $row);
            $technicianName = $technicians[$row->assigned_technician_id]->full_name ?? 'Unassigned';
            $this->addDuration($turnaround['technicians'], $technicianName, $row);
        }
        foreach (['types', 'technicians'] as $group) {
            foreach ($turnaround[$group] as &$metrics) {
                foreach (['claim', 'completion'] as $metric) {
                    $metrics[$metric] = $metrics[$metric]['count'] ? $this->duration((int) round($metrics[$metric]['seconds'] / $metrics[$metric]['count'])) : 'No data';
                }
            }
            unset($metrics);
        }

        $divisionTotal = (int) $divisionRows->sum('total');
        $technicianOptions = User::technicians()->orderBy('first_name')->orderBy('last_name')->get(['user_id', 'first_name', 'last_name']);

        return view('reports.index', compact('preset', 'start', 'end', 'tab', 'technicianId', 'completed', 'divisionRows', 'divisionTotal', 'typeRows', 'statusCounts', 'turnaround', 'technicianOptions'));
    }

    private function period(string $preset, ?string $start, ?string $end): array
    {
        $today = CarbonImmutable::today();

        return match ($preset) {
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'this_quarter' => [$today->startOfQuarter(), $today->endOfQuarter()],
            'custom' => [CarbonImmutable::parse($start ?? $today->startOfMonth()->toDateString()), CarbonImmutable::parse($end ?? $today->toDateString())],
            default => [$today->startOfMonth(), $today->endOfMonth()],
        };
    }

    private function addDuration(array &$groups, string $key, object $request): void
    {
        $groups[$key] ??= ['claim' => ['seconds' => 0, 'count' => 0], 'completion' => ['seconds' => 0, 'count' => 0]];
        $requested = $request->requested_at ? CarbonImmutable::parse($request->requested_at) : null;
        $firstPickup = $request->first_pickup_at ? CarbonImmutable::parse($request->first_pickup_at) : null;
        $lastPickup = $request->last_pickup_at ? CarbonImmutable::parse($request->last_pickup_at) : null;
        $completed = $request->completed_at ? CarbonImmutable::parse($request->completed_at) : null;
        if ($requested && $firstPickup && $firstPickup->greaterThanOrEqualTo($requested)) {
            $groups[$key]['claim']['seconds'] += $requested->diffInSeconds($firstPickup);
            $groups[$key]['claim']['count']++;
        }
        if ($lastPickup && $completed && $completed->greaterThanOrEqualTo($lastPickup)) {
            $groups[$key]['completion']['seconds'] += $lastPickup->diffInSeconds($completed);
            $groups[$key]['completion']['count']++;
        }
    }

    private function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($days) {
            $parts[] = $days.' '.($days === 1 ? 'day' : 'days');
        }
        if ($hours) {
            $parts[] = $hours.' '.($hours === 1 ? 'hour' : 'hours');
        }
        if ($minutes && count($parts) < 2) {
            $parts[] = $minutes.' '.($minutes === 1 ? 'minute' : 'minutes');
        }

        return $parts ? implode(' ', $parts) : 'Less than a minute';
    }
}
