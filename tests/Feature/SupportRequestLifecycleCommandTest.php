<?php

use App\Enums\ItSupportRequestStatus;
use App\Models\RequestLog;
use App\Models\SupportRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

it('releases an assigned request after one working day without starting work', function () {
    Carbon::setTestNow('2026-10-09 15:00:00');
    try {
        $technician = User::factory()->create();
        $supportRequest = SupportRequest::factory()->create([
            'assigned_technician_id' => $technician->getKey(),
            'assigned_at' => now(),
            'started_at' => null,
            'status' => ItSupportRequestStatus::Assigned,
        ]);

        Carbon::setTestNow('2026-10-12 14:59:59');
        Artisan::call('support-requests:process-lifecycle');
        expect($supportRequest->fresh()->status)->toBe(ItSupportRequestStatus::Assigned);

        Carbon::setTestNow('2026-10-12 15:00:00');
        Artisan::call('support-requests:process-lifecycle');
        $supportRequest->refresh();
        $log = RequestLog::query()->where('requests_id', $supportRequest->getKey())->where('action', 'auto_released')->firstOrFail();

        expect($supportRequest->status)->toBe(ItSupportRequestStatus::Submitted)
            ->and($supportRequest->assigned_technician_id)->toBeNull()
            ->and($log->to_status)->toBe(ItSupportRequestStatus::Submitted->value)
            ->and($log->remarks)->toContain('one working day');
    } finally {
        Carbon::setTestNow();
    }
});

it('automatically closes resolved requests after three days without requester confirmation', function () {
    Carbon::setTestNow('2026-10-12 10:00:00');
    try {
        $dueRequest = SupportRequest::factory()->create([
            'status' => ItSupportRequestStatus::Resolved,
            'resolved_at' => now()->subDays(3),
            'requester_confirmed_at' => null,
        ]);
        $notDueRequest = SupportRequest::factory()->create([
            'status' => ItSupportRequestStatus::Resolved,
            'resolved_at' => now()->subDays(3)->addSecond(),
            'requester_confirmed_at' => null,
        ]);

        Artisan::call('support-requests:process-lifecycle');

        $dueRequest->refresh();
        expect($dueRequest->status)->toBe(ItSupportRequestStatus::Closed)
            ->and($dueRequest->closed_at)->not->toBeNull()
            ->and($dueRequest->completed_at)->not->toBeNull()
            ->and($dueRequest->logs()->where('action', 'auto_closed')->value('to_status'))
            ->toBe(ItSupportRequestStatus::Closed->value)
            ->and($notDueRequest->fresh()->status)->toBe(ItSupportRequestStatus::Resolved);
    } finally {
        Carbon::setTestNow();
    }
});
