<?php

namespace App\Livewire;

use App\Models\RequestType;
use App\Models\SupportRequest;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class ItSupportRequestForm extends Component
{
    public string $requestTypeId = '';

    public ?int $followUpOfId = null;

    public string $summary = '';

    /** @var array<string, string> */
    public array $prefillAnswers = [];

    public function mount(?SupportRequest $followUpOf = null): void
    {
        $this->followUpOfId = $followUpOf?->getKey();
        $this->requestTypeId = old('request_type_id', (string) ($followUpOf?->request_types_id ?? ''));
        $this->summary = old('summary', $followUpOf?->summary ?? '');
        $this->prefillAnswers = $followUpOf?->answers ?? [];
    }

    public function render(): View
    {
        $requestTypes = RequestType::active()->get();
        if ($this->followUpOfId !== null) {
            $followUpType = RequestType::query()->find($this->requestTypeId);
            if ($followUpType && ! $requestTypes->contains('request_types_id', $followUpType->getKey())) {
                $requestTypes->push($followUpType);
            }
        }
        $selectedType = $requestTypes->firstWhere('request_types_id', (int) $this->requestTypeId);
        $selectedDefinition = collect(config('request_forms.request_types'))
            ->firstWhere('key', $selectedType?->key);

        return view('livewire.it-support-request-form', [
            'requestTypes' => $requestTypes,
            'fields' => $selectedDefinition['fields'] ?? [],
            'followUpOf' => $this->followUpOfId === null
                ? null
                : SupportRequest::query()->findOrFail($this->followUpOfId),
        ]);
    }
}
