<?php

namespace App\Livewire;

use App\Enums\ItSupportRequestStatus;
use App\Services\RequestOverdueQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class MyItSupportRequests extends Component
{
    use WithPagination;

    #[Url]
    public string $status = '';

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function render(RequestOverdueQuery $overdueQuery): View
    {
        $user = auth()->user();

        abort_unless($user, 403);

        $this->validate([
            'status' => [Rule::when($this->status !== '', Rule::in(array_column(ItSupportRequestStatus::cases(), 'value')))],
        ]);

        return view('livewire.my-it-support-requests', [
            'requests' => $user->itSupportRequests()
                ->with(['technician', 'requestType', 'followUpOf', 'followUps'])
                ->withCount([
                    'attachments',
                    'logs as reopen_count' => fn ($query) => $query->where('action', 'reopened'),
                ])
                ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
                ->orderByRaw('COALESCE(requested_at, created_at) ASC')
                ->orderBy('requests_id')
                ->paginate(10)
                ->withQueryString(),
            'overdueCutoff' => $overdueQuery->cutoff(),
        ]);
    }
}
