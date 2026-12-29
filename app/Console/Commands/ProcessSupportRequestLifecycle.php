<?php

namespace App\Console\Commands;

use App\Enums\ItSupportRequestStatus;
use App\Models\SupportRequest;
use App\Services\ItSupportRequestAuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessSupportRequestLifecycle extends Command
{
    protected $signature = 'support-requests:process-lifecycle';

    protected $description = 'Release unstarted assignments and close requests awaiting requester confirmation';

    public function handle(ItSupportRequestAuditLogger $auditLogger): int
    {
        $this->releaseUnstartedAssignments($auditLogger);
        $this->closeUnconfirmedResolutions($auditLogger);

        return self::SUCCESS;
    }

    private function releaseUnstartedAssignments(ItSupportRequestAuditLogger $auditLogger): void
    {
        SupportRequest::query()
            ->where('status', ItSupportRequestStatus::Assigned->value)
            ->whereNull('started_at')
            ->whereNotNull('assigned_at')
            ->orderBy('requests_id')
            ->chunkById(100, function ($requests) use ($auditLogger): void {
                foreach ($requests as $request) {
                    if ($request->assigned_at->copy()->addWeekdays(1)->isFuture()) {
                        continue;
                    }

                    DB::transaction(function () use ($request, $auditLogger): void {
                        $lockedRequest = SupportRequest::query()
                            ->whereKey($request->getKey())
                            ->lockForUpdate()
                            ->firstOrFail();

                        if ($lockedRequest->status !== ItSupportRequestStatus::Assigned
                            || $lockedRequest->started_at !== null
                            || $lockedRequest->assigned_at === null
                            || $lockedRequest->assigned_at->copy()->addWeekdays(1)->isFuture()) {
                            return;
                        }

                        $fromStatus = $lockedRequest->status;
                        $lockedRequest->assigned_technician_id = null;
                        $lockedRequest->assigned_at = null;
                        $lockedRequest->status = ItSupportRequestStatus::Submitted;
                        $lockedRequest->save();
                        $auditLogger->record(
                            $lockedRequest,
                            null,
                            'auto_released',
                            $fromStatus,
                            $lockedRequest->status,
                            'Automatically returned to the queue after one working day without work starting.',
                        );
                    });
                }
            }, 'requests_id');
    }

    private function closeUnconfirmedResolutions(ItSupportRequestAuditLogger $auditLogger): void
    {
        SupportRequest::query()
            ->where('status', ItSupportRequestStatus::Resolved->value)
            ->whereNull('requester_confirmed_at')
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '<=', now()->subDays(3))
            ->orderBy('requests_id')
            ->chunkById(100, function ($requests) use ($auditLogger): void {
                foreach ($requests as $request) {
                    DB::transaction(function () use ($request, $auditLogger): void {
                        $lockedRequest = SupportRequest::query()
                            ->whereKey($request->getKey())
                            ->lockForUpdate()
                            ->firstOrFail();

                        if ($lockedRequest->status !== ItSupportRequestStatus::Resolved
                            || $lockedRequest->requester_confirmed_at !== null
                            || $lockedRequest->resolved_at === null
                            || $lockedRequest->resolved_at->gt(now()->subDays(3))) {
                            return;
                        }

                        $fromStatus = $lockedRequest->status;
                        $closedAt = now();
                        $lockedRequest->status = ItSupportRequestStatus::Closed;
                        $lockedRequest->closed_at = $closedAt;
                        $lockedRequest->completed_at = $closedAt;
                        $lockedRequest->save();
                        $auditLogger->record(
                            $lockedRequest,
                            null,
                            'auto_closed',
                            $fromStatus,
                            $lockedRequest->status,
                            'Automatically closed after three days without requester confirmation.',
                        );
                    });
                }
            }, 'requests_id');
    }
}
