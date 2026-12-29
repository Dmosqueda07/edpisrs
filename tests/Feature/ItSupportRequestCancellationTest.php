<?php

use App\Enums\ItSupportRequestStatus;
use App\Enums\Role;
use App\Models\SupportRequest;
use App\Models\RequestType;
use App\Models\User;
use App\Notifications\RequestReopened;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('allows a requester to cancel submitted requests and audits each cancellation', function (ItSupportRequestStatus $status) {
    $requester = User::factory()->create();
    $supportRequest = SupportRequest::factory()
        ->for($requester, 'requester')
        ->create(['status' => $status]);

    $this->actingAs($requester)
        ->patch(route('it-support-requests.cancel', $supportRequest), ['reason' => 'No longer needed.'])
        ->assertRedirect(route('it-support-requests.show', $supportRequest));

    expect($supportRequest->fresh()->status)->toBe(ItSupportRequestStatus::Cancelled)
        ->and($supportRequest->logs()->where('action', 'cancelled')->value('from_status'))->toBe($status->value)
        ->and($supportRequest->logs()->where('action', 'cancelled')->value('remarks'))->toBe('No longer needed.');

    $this->get(route('it-support-requests.show', $supportRequest))
        ->assertOk()
        ->assertSee('Cancellation reason')
        ->assertSee('No longer needed.');
})->with(['submitted' => [ItSupportRequestStatus::Submitted]]);

it('allows an administrator to cancel an unresolved request and denies cancellation by another requester', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $supportRequest = SupportRequest::factory()
        ->for($owner, 'requester')
        ->create(['status' => ItSupportRequestStatus::InProgress]);

    $this->actingAs($otherUser)
        ->patch(route('it-support-requests.cancel', $supportRequest))
        ->assertForbidden();

    $administrator = User::factory()->create(['role' => Role::Administrator]);
    $this->actingAs($administrator)
        ->patch(route('it-support-requests.cancel', $supportRequest), ['reason' => 'Duplicate request.'])
        ->assertRedirect(route('it-support-requests.show', $supportRequest));

    expect($supportRequest->fresh()->status)->toBe(ItSupportRequestStatus::Cancelled)
        ->and($supportRequest->logs()->where('action', 'cancelled')->value('user_id'))->toBe($administrator->user_id);
});

it('returns a cancellation success response to the modal and limits the optional reason to 300 characters', function () {
    $requester = User::factory()->create();
    $supportRequest = SupportRequest::factory()->for($requester, 'requester')->create([
        'status' => ItSupportRequestStatus::Submitted,
    ]);

    $this->actingAs($requester)
        ->withHeader('Accept', 'application/json')
        ->patch(route('it-support-requests.cancel', $supportRequest), ['reason' => 'Done.'])
        ->assertOk()
        ->assertJsonPath('status', 'cancelled')
        ->assertJsonPath('message', "Request {$supportRequest->ticket_no} was cancelled.");

    $anotherRequest = SupportRequest::factory()->for($requester, 'requester')->create([
        'status' => ItSupportRequestStatus::Submitted,
    ]);

    $this->withHeader('Accept', 'application/json')
        ->patch(route('it-support-requests.cancel', $anotherRequest), ['reason' => str_repeat('x', 301)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');

    expect($anotherRequest->fresh()->status)->toBe(ItSupportRequestStatus::Submitted);
});

it('keeps the cancellation action available when the database returns the requester id as a string', function () {
    $requester = User::factory()->create(['role' => Role::Staff]);
    $supportRequest = SupportRequest::factory()
        ->for($requester, 'requester')
        ->create(['status' => ItSupportRequestStatus::Submitted]);
    $supportRequest->setAttribute('requester_user_id', (string) $requester->getKey());

    expect(Gate::forUser($requester)->allows('cancel', $supportRequest))->toBeTrue();
});

it('does not allow cancellation after resolution or repeated cancellation', function () {
    $requester = User::factory()->create();
    $supportRequest = SupportRequest::factory()->for($requester, 'requester')->create([
        'status' => ItSupportRequestStatus::Resolved,
        'resolved_at' => now(),
    ]);

    $this->actingAs($requester)
        ->patch(route('it-support-requests.cancel', $supportRequest))
        ->assertForbidden();

    $administrator = User::factory()->create(['role' => Role::Administrator]);
    $this->actingAs($administrator)
        ->patch(route('it-support-requests.cancel', $supportRequest))
        ->assertForbidden();
});

it('allows the requester to reopen a resolved request within three days with a reason and the same technician', function () {
    Carbon::setTestNow('2026-10-08 10:00:00');
    try {
        Notification::fake();
        $requester = User::factory()->create();
        $technician = User::factory()->create([
            'division' => \App\Enums\Division::EDP,
            'role' => Role::Staff,
        ]);
        $supportRequest = SupportRequest::factory()
            ->for($requester, 'requester')
            ->create([
                'assigned_technician_id' => $technician->user_id,
                'status' => ItSupportRequestStatus::Resolved,
                'resolved_at' => now()->subDays(2),
                'resolved_by_user_id' => $technician->user_id,
                'completed_at' => now()->subDays(2),
                'requester_confirmed_at' => now()->subDays(2),
                'resolution_notes' => 'The first repair resolved the issue.',
            ]);

        $this->actingAs($requester)
            ->patch(route('it-support-requests.reopen', $supportRequest), ['reason' => 'The issue returned.'])
            ->assertRedirect(route('it-support-requests.show', $supportRequest));

        $reopenLog = $supportRequest->logs()->where('action', 'reopened')->firstOrFail();
        expect($supportRequest->fresh()->status)->toBe(ItSupportRequestStatus::Assigned)
            ->and($supportRequest->fresh()->assigned_technician_id)->toBe($technician->user_id)
            ->and($supportRequest->fresh()->resolved_at)->toBeNull()
            ->and($supportRequest->fresh()->completed_at)->toBeNull()
            ->and($supportRequest->fresh()->requester_confirmed_at)->toBeNull()
            ->and($reopenLog->from_status)->toBe(ItSupportRequestStatus::Resolved->value)
            ->and($reopenLog->to_status)->toBe(ItSupportRequestStatus::Assigned->value)
            ->and($reopenLog->remarks)->toContain('Reason: The issue returned.')
            ->and($reopenLog->remarks)->toContain('The first repair resolved the issue.');

        Notification::assertSentTo($requester, RequestReopened::class);
        Notification::assertSentTo($technician, RequestReopened::class);
        $this->actingAs($technician)
            ->get(route('it-support-requests.show', $supportRequest))
            ->assertOk()
            ->assertSee('Reopened · 1');
        $this->get(route('edp.it-support-requests.index', ['tab' => 'assigned']))
            ->assertOk()
            ->assertSee('Reopened · 1');
    } finally {
        Carbon::setTestNow();
    }
});

it('allows the resolving technician and active administrators to reopen within three days', function (Role $role) {
    Carbon::setTestNow('2026-10-08 10:00:00');
    try {
        $requester = User::factory()->create();
        $technician = User::factory()->create([
            'division' => \App\Enums\Division::EDP,
            'role' => Role::Staff,
        ]);
        $supportRequest = SupportRequest::factory()->for($requester, 'requester')->create([
            'assigned_technician_id' => $technician->getKey(),
            'resolved_by_user_id' => $technician->getKey(),
            'status' => ItSupportRequestStatus::Resolved,
            'resolved_at' => now()->subDay(),
        ]);
        $actor = in_array($role, [Role::Administrator, Role::SuperAdministrator], true)
            ? User::factory()->create(['role' => $role])
            : $technician;

        $this->actingAs($actor)
            ->patch(route('it-support-requests.reopen', $supportRequest), ['reason' => str_repeat('r', 301)])
            ->assertSessionHasErrors('reason');

        $this->patch(route('it-support-requests.reopen', $supportRequest), ['reason' => 'Reopen for further work.'])
            ->assertRedirect(route('it-support-requests.show', $supportRequest));
    } finally {
        Carbon::setTestNow();
    }
})->with([
    'resolving technician' => [Role::Staff],
    'administrator' => [Role::Administrator],
    'super administrator' => [Role::SuperAdministrator],
]);

it('requires a reopen reason and denies other users or requests outside three days', function () {
    Carbon::setTestNow('2026-10-08 10:00:00');
    try {
        $requester = User::factory()->create();
        $otherUser = User::factory()->create();
        $technician = User::factory()->create();
        $recentRequest = SupportRequest::factory()->for($requester, 'requester')->create([
            'assigned_technician_id' => $technician->user_id,
            'status' => ItSupportRequestStatus::Resolved,
            'resolved_at' => now()->subDay(),
        ]);
        $expiredRequest = SupportRequest::factory()->for($requester, 'requester')->create([
            'assigned_technician_id' => $technician->user_id,
            'status' => ItSupportRequestStatus::Resolved,
            'resolved_at' => now()->subDays(3)->subSecond(),
        ]);

        $this->actingAs($requester)
            ->patch(route('it-support-requests.reopen', $recentRequest))
            ->assertSessionHasErrors('reason');

        $this->actingAs($otherUser)
            ->patch(route('it-support-requests.reopen', $recentRequest), ['reason' => 'Wrong requester.'])
            ->assertForbidden();

        $otherTechnician = User::factory()->create([
            'division' => \App\Enums\Division::EDP,
            'role' => Role::Staff,
        ]);
        $recentRequest->update(['resolved_by_user_id' => $technician->getKey()]);
        $this->actingAs($otherTechnician)
            ->patch(route('it-support-requests.reopen', $recentRequest), ['reason' => 'Not the resolver.'])
            ->assertForbidden();

        $this->actingAs($requester)
            ->patch(route('it-support-requests.reopen', $expiredRequest), ['reason' => 'Too late.'])
            ->assertForbidden();

        $this->get(route('it-support-requests.show', $expiredRequest))
            ->assertOk()
            ->assertSee('Submit a follow-up');
    } finally {
        Carbon::setTestNow();
    }
});

it('submits a follow-up with the original type, answers, and linked ticket references', function () {
    $requester = User::factory()->create();
    $type = RequestType::factory()->create([
        'key' => 'check-repair-computer',
        'name' => 'Check / Repair Computer',
    ]);
    $original = SupportRequest::factory()->for($requester, 'requester')->create([
        'request_types_id' => $type->getKey(),
        'summary' => 'Computer will not start',
        'answers' => ['details' => 'The power light blinks twice.'],
        'status' => ItSupportRequestStatus::Closed,
    ]);

    $this->actingAs($requester)
        ->get(route('it-support-requests.show', $original))
        ->assertOk()
        ->assertSee('Submit a follow-up');
    $this->patch(route('it-support-requests.reopen', $original), ['reason' => 'It is closed.'])
        ->assertForbidden();

    $this->get(route('it-support-requests.create', ['follow_up_of' => $original->getKey()]))
        ->assertOk()
        ->assertSee('value="Computer will not start"', false)
        ->assertSee('The power light blinks twice.');

    $type->update(['is_active' => false]);
    $this->post(route('it-support-requests.store'), [
        'follow_up_of' => $original->getKey(),
        'summary' => 'Computer still will not start',
        'request_type_id' => $type->getKey(),
        'answers' => ['details' => 'The power light still blinks twice.'],
        'certification' => '1',
    ])->assertRedirect();

    $followUp = SupportRequest::query()->where('follow_up_of_requests_id', $original->getKey())->firstOrFail();
    expect($followUp->request_types_id)->toBe($original->request_types_id)
        ->and($followUp->answers)->toBe(['details' => 'The power light still blinks twice.']);

    $this->get(route('it-support-requests.show', $followUp))
        ->assertOk()
        ->assertSee('Follow-up of '.$original->ticket_no);
    $this->get(route('it-support-requests.show', $original))
        ->assertOk()
        ->assertSee('Follow-up of '.$original->ticket_no.': '.$followUp->ticket_no);
});
