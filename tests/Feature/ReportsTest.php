<?php

use App\Enums\Division;
use App\Enums\ItSupportRequestStatus;
use App\Enums\Role;
use App\Models\RequestLog;
use App\Models\RequestType;
use App\Models\SupportRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function reportAdmin(): User
{
    return User::factory()->create(['role' => Role::Administrator]);
}

it('restricts reports to active administrators and super administrators', function () {
    $this->actingAs(User::factory()->create(['role' => Role::Staff]))
        ->get(route('reports.index'))->assertForbidden();

    $this->actingAs(User::factory()->create(['role' => Role::Administrator]))
        ->get(route('reports.index'))->assertOk();

    $this->actingAs(User::factory()->create(['role' => Role::SuperAdministrator]))
        ->get(route('reports.index'))->assertOk();

    $inactive = User::factory()->create(['role' => Role::Administrator, 'is_active' => false]);
    $this->actingAs($inactive)->get(route('reports.index'))->assertForbidden();
});

it('shows accomplishments completed on both date boundaries and their total', function () {
    $admin = reportAdmin();
    $requester = User::factory()->create();
    $type = RequestType::factory()->create(['name' => 'Device setup']);
    SupportRequest::factory()->for($requester, 'requester')->create([
        'request_types_id' => $type->getKey(), 'requested_at' => '2026-06-01 00:00:00', 'completed_at' => '2026-06-30 23:59:59',
        'resolution_notes' => 'Installed the required software', 'status' => ItSupportRequestStatus::Closed,
    ]);
    SupportRequest::factory()->for($requester, 'requester')->create([
        'requested_at' => '2026-06-30 23:59:59', 'completed_at' => '2026-07-01 00:00:00',
    ]);

    $this->actingAs($admin)->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30']))
        ->assertOk()->assertSee('Installed the required software')->assertSee('Total completed: 1');
});

it('uses the requester name snapshot in historical accomplishment reports', function () {
    $admin = reportAdmin();
    $requester = User::factory()->create(['first_name' => 'Current', 'last_name' => 'Name']);
    SupportRequest::factory()->for($requester, 'requester')->create([
        'requester_name' => 'Name At Submission',
        'requested_at' => '2026-06-15 12:00:00',
        'completed_at' => '2026-06-16 12:00:00',
        'status' => ItSupportRequestStatus::Closed,
    ]);

    $this->actingAs($admin)
        ->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30']))
        ->assertOk()
        ->assertSee('Name At Submission')
        ->assertDontSee('Current Name');
});

it('shows division counts and percentages from requests received in the period', function () {
    $admin = reportAdmin();
    $user = User::factory()->create();
    foreach ([Division::EDP, Division::EDP, Division::CA] as $division) {
        SupportRequest::factory()->for($user, 'requester')->create(['division' => $division->value, 'requested_at' => '2026-06-15 12:00:00']);
    }

    $this->actingAs($admin)->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30', 'tab' => 'division']))
        ->assertOk()->assertSee('66.7%')->assertSee('33.3%')->assertSee('100%');
});

it('orders request type counts from highest to lowest', function () {
    $admin = reportAdmin();
    $user = User::factory()->create();
    $common = RequestType::factory()->create(['name' => 'Password reset']);
    $rare = RequestType::factory()->create(['name' => 'New equipment']);
    foreach ([$common, $common, $rare] as $type) {
        SupportRequest::factory()->for($user, 'requester')->create(['request_types_id' => $type->getKey(), 'requested_at' => '2026-06-15 12:00:00']);
    }

    $this->actingAs($admin)->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30', 'tab' => 'type']))
        ->assertOk()->assertSeeInOrder(['Password reset', 'New equipment'])->assertSee('3');
});

it('reports reopen events and the percentage of requests reopened by type', function () {
    $admin = reportAdmin();
    $requester = User::factory()->create();
    $type = RequestType::factory()->create(['name' => 'Network support']);
    $requests = collect(range(1, 3))->map(fn () => SupportRequest::factory()->for($requester, 'requester')->create([
        'request_types_id' => $type->getKey(),
        'requested_at' => '2026-06-15 12:00:00',
    ]));

    foreach ([1, 2] as $index) {
        RequestLog::create([
            'requests_id' => $requests[0]->getKey(),
            'user_id' => $admin->getKey(),
            'action' => 'reopened',
            'from_status' => ItSupportRequestStatus::Resolved->value,
            'to_status' => ItSupportRequestStatus::Assigned->value,
            'remarks' => 'Follow-up needed.',
        ]);
    }

    $this->actingAs($admin)
        ->get(route('reports.index', [
            'preset' => 'custom',
            'start' => '2026-06-01',
            'end' => '2026-06-30',
            'tab' => 'type',
        ]))
        ->assertOk()
        ->assertSee('Reopens')
        ->assertSee('Reopen rate')
        ->assertSee('Network support')
        ->assertSee('33.3%')
        ->assertSee('2');
});

it('shows plain language turnaround averages per type and technician', function () {
    $admin = reportAdmin();
    $user = User::factory()->create();
    $technician = User::factory()->create(['division' => Division::EDP, 'role' => Role::Staff]);
    $type = RequestType::factory()->create(['name' => 'Network support']);
    SupportRequest::factory()->for($user, 'requester')->create([
        'request_types_id' => $type->getKey(), 'assigned_technician_id' => $technician->user_id,
        'requested_at' => '2026-06-10 00:00:00', 'assigned_at' => '2026-06-11 03:00:00', 'completed_at' => '2026-06-12 05:00:00',
    ]);

    $this->actingAs($admin)->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30', 'tab' => 'turnaround']))
        ->assertOk()->assertSee('Submission to claim')->assertSee('Claim to completion')
        ->assertSee('1 day 3 hours')->assertSee('1 day 2 hours')->assertSee('Network support')->assertSee($technician->full_name);
});

it('loads the request type by its renamed primary key in accomplishment reports', function () {
    $admin = reportAdmin();
    $type = RequestType::factory()->create(['name' => 'Current type name']);
    SupportRequest::factory()->create([
        'request_types_id' => $type->getKey(),
        'support_type' => 'Type name at submission',
        'requested_at' => '2026-06-15 12:00:00',
        'completed_at' => '2026-06-16 12:00:00',
        'status' => ItSupportRequestStatus::Closed,
    ]);

    // SQLite reads an unknown quoted column as a string, so check the loaded relation, not just the status code.
    $this->actingAs($admin)
        ->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30']))
        ->assertOk()
        ->assertViewHas('completed', fn ($completed): bool => $completed->sole()->requestType?->name === 'Current type name');
});

it('keeps the original claim time in turnaround averages after a ticket is reopened', function () {
    Notification::fake();
    $requester = User::factory()->create();
    $technician = User::factory()->create(['division' => Division::EDP, 'role' => Role::Staff]);
    $type = RequestType::factory()->create(['name' => 'Network support']);

    try {
        Carbon::setTestNow('2026-06-10 00:00:00');
        $supportRequest = SupportRequest::factory()->for($requester, 'requester')->create(['request_types_id' => $type->getKey()]);

        Carbon::setTestNow('2026-06-10 01:00:00');
        $this->actingAs($technician)->patch(route('edp.it-support-requests.claim', $supportRequest))->assertRedirect();
        $this->patch(route('it-support-requests.start', $supportRequest))->assertRedirect();
        $this->patch(route('it-support-requests.resolve', $supportRequest), ['resolution_notes' => 'First fix.'])->assertRedirect();

        Carbon::setTestNow('2026-06-12 01:00:00');
        $this->actingAs($requester)->patch(route('it-support-requests.reopen', $supportRequest), ['reason' => 'It returned.'])->assertRedirect();

        Carbon::setTestNow('2026-06-13 01:00:00');
        $this->actingAs($technician)->patch(route('it-support-requests.start', $supportRequest))->assertRedirect();
        $this->patch(route('it-support-requests.resolve', $supportRequest), ['resolution_notes' => 'Second fix.'])->assertRedirect();
        $this->actingAs($requester)->patch(route('it-support-requests.complete', $supportRequest))->assertRedirect();
    } finally {
        Carbon::setTestNow();
    }

    $expected = ['claim' => '1 hour', 'completion' => '3 days'];
    $this->actingAs(reportAdmin())
        ->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30', 'tab' => 'turnaround']))
        ->assertOk()
        ->assertViewHas('turnaround', fn (array $turnaround): bool => $turnaround['types']['Network support'] === $expected
            && $turnaround['technicians'][$technician->full_name] === $expected);
});

it('measures response from the first pickup and work time from the last pickup', function (string $firstAction, string $lastAction) {
    $technician = User::factory()->create(['division' => Division::EDP, 'role' => Role::Staff]);
    $type = RequestType::factory()->create(['name' => 'Network support']);
    $supportRequest = SupportRequest::factory()->create([
        'request_types_id' => $type->getKey(),
        'assigned_technician_id' => $technician->getKey(),
        'requested_at' => '2026-06-10 00:00:00',
        'assigned_at' => '2026-06-10 06:00:00',
        'completed_at' => '2026-06-10 07:00:00',
        'status' => ItSupportRequestStatus::Closed,
    ]);
    foreach ([$firstAction => '2026-06-10 01:00:00', $lastAction => '2026-06-10 05:00:00'] as $action => $pickedUpAt) {
        RequestLog::create(['requests_id' => $supportRequest->getKey(), 'action' => $action, 'created_at' => $pickedUpAt]);
    }

    $this->actingAs(reportAdmin())
        ->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30', 'tab' => 'turnaround']))
        ->assertOk()
        ->assertViewHas('turnaround', fn (array $turnaround): bool => $turnaround['types']['Network support'] === ['claim' => '1 hour', 'completion' => '2 hours']);
})->with([
    'legacy assignment then claim' => ['assigned', 'claimed'],
    'legacy assignment then reassignment' => ['assigned', 'reassigned'],
]);

it('summarizes all request statuses for the received date range', function () {
    $admin = reportAdmin();
    $user = User::factory()->create();
    foreach ([ItSupportRequestStatus::Submitted, ItSupportRequestStatus::Resolved, ItSupportRequestStatus::Closed] as $status) {
        SupportRequest::factory()->for($user, 'requester')->create(['status' => $status, 'requested_at' => '2026-06-15 12:00:00']);
    }

    $this->actingAs($admin)->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-01', 'end' => '2026-06-30', 'tab' => 'status']))
        ->assertOk()->assertSee('Open')->assertSee('1')->assertSee('Resolved')->assertSee('2');
});

it('validates custom date ranges', function () {
    $this->actingAs(reportAdmin())->get(route('reports.index', ['preset' => 'custom', 'start' => '2026-06-30', 'end' => '2026-06-01']))
        ->assertSessionHasErrors('end');
});
