@props(['supportRequest', 'overdue' => false, 'typeName' => null])
@php
    $title = filled($supportRequest->summary) ? $supportRequest->summary : $supportRequest->support_type;
    $typeName = filled($typeName) ? $typeName : ($supportRequest->requestType?->name ?? $supportRequest->support_type);
    $ageDate = $supportRequest->requested_at ?? $supportRequest->created_at;
    $ageDays = (int) $ageDate->diffInDays(now());
    $ageLabel = $ageDays < 1 ? 'Today' : $ageDays.' '.Illuminate\Support\Str::plural('day', $ageDays);
    $statusClass = match ($supportRequest->status) {
        App\Enums\ItSupportRequestStatus::Assigned => 'bg-indigo-100 text-indigo-800',
        App\Enums\ItSupportRequestStatus::InProgress => 'bg-blue-100 text-blue-800',
        App\Enums\ItSupportRequestStatus::OnHold => 'bg-amber-100 text-amber-800',
        App\Enums\ItSupportRequestStatus::Resolved, App\Enums\ItSupportRequestStatus::Closed => 'bg-emerald-100 text-emerald-800',
        App\Enums\ItSupportRequestStatus::Cancelled => 'bg-gray-200 text-gray-700',
        default => 'bg-sky-100 text-sky-800',
    };
    $technician = $supportRequest->technician;
    $initials = $technician
        ? strtoupper(substr($technician->first_name ?? '', 0, 1).substr($technician->last_name ?? '', 0, 1))
        : '';
    $attachmentCount = (int) ($supportRequest->attachments_count ?? $supportRequest->attachments?->count() ?? 0);
    $reopenCount = (int) ($supportRequest->reopen_count ?? 0);
@endphp

<article tabindex="0" data-request-modal-url="{{ route('it-support-requests.show', $supportRequest) }}" wire:key="support-request-{{ $supportRequest->getKey() }}"
    class="flex min-h-[210px] cursor-pointer flex-col rounded-lg border border-gray-200 bg-white p-4 shadow-sm transition hover:border-blue-300 hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2">
    <div class="flex items-start justify-between gap-3">
        <span class="whitespace-nowrap text-sm font-semibold text-gray-900">{{ $supportRequest->ticket_no }}</span>
        <span class="inline-flex shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold {{ $statusClass }}">{{ Illuminate\Support\Str::headline($supportRequest->status->value) }}</span>
    </div>
    @if ($reopenCount > 0)
        <span class="mt-2 inline-flex w-fit rounded-full bg-blue-100 px-2.5 py-1 text-xs font-semibold text-blue-800">Reopened · {{ $reopenCount }}</span>
    @endif
    @if ($supportRequest->followUpOf)
        <p class="mt-2 text-xs text-blue-800">
            <a href="{{ route('it-support-requests.show', $supportRequest->followUpOf) }}" class="font-semibold underline" onclick="event.stopPropagation()">Follow-up of {{ $supportRequest->followUpOf->ticket_no }}</a>
        </p>
    @elseif ($supportRequest->followUps->isNotEmpty())
        @foreach ($supportRequest->followUps as $followUp)
            <p class="mt-2 text-xs text-blue-800">
                <a href="{{ route('it-support-requests.show', $followUp) }}" class="font-semibold underline" onclick="event.stopPropagation()">Follow-up of {{ $supportRequest->ticket_no }}: {{ $followUp->ticket_no }}</a>
            </p>
        @endforeach
    @endif

    <h3 class="mt-3 line-clamp-2 min-h-[2.5rem] text-base font-semibold leading-5 text-gray-900" title="{{ $title }}">{{ $title }}</h3>
    <p class="mt-1 text-xs font-medium text-gray-600">{{ $typeName }}</p>

    <div class="mt-3 flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="truncate text-sm font-medium text-gray-700">{{ $supportRequest->requester_name }}</p>
            <p class="truncate text-xs text-gray-500">{{ $supportRequest->division }}</p>
        </div>
        <div class="shrink-0 text-right">
            <p class="text-xs text-gray-500">{{ $ageLabel }}</p>
            @if ($overdue)
                <span class="mt-1 inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">Overdue</span>
            @endif
            @if ($attachmentCount > 0)
                <p class="mt-1 inline-flex items-center gap-1 text-xs text-gray-500">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 1 1-2.83-2.83l8.49-8.48" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    {{ $attachmentCount }}
                    <span class="sr-only">{{ Illuminate\Support\Str::plural('attachment', $attachmentCount) }}</span>
                </p>
            @endif
        </div>
    </div>

    <div class="mt-auto flex items-center justify-between gap-3 border-t border-gray-100 pt-3">
        @if ($technician)
            <div class="flex min-w-0 items-center gap-2">
                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-blue-100 text-xs font-semibold text-blue-800">{{ $initials ?: '?' }}</span>
                <span class="truncate text-xs font-medium text-gray-700">{{ $technician->full_name }}</span>
            </div>
        @else
            <span class="text-xs font-medium text-gray-500">Unclaimed</span>
        @endif
        @can('claim', $supportRequest)
            <form method="POST" action="{{ route('edp.it-support-requests.claim', $supportRequest) }}" class="shrink-0" onclick="event.stopPropagation()">
                @csrf
                @method('PATCH')
                <button type="submit" class="rounded-md border border-blue-200 px-3 py-1.5 text-sm font-medium text-blue-800 hover:bg-blue-50 focus:outline-none focus:ring-2 focus:ring-blue-500">Take ticket</button>
            </form>
        @endcan
    </div>
</article>