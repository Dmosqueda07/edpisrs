<?php

namespace App\Http\Requests;

use App\Models\RequestType;
use App\Models\SupportRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreItSupportRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()) {
            return false;
        }

        if (! $this->filled('follow_up_of')) {
            return true;
        }

        $original = SupportRequest::query()->find($this->input('follow_up_of'));

        return $original !== null
            && $this->user()->can('followUp', $original)
            && (string) $original->request_types_id === (string) $this->input('request_type_id');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $requestType = RequestType::query()->find($this->input('request_type_id'));
        $definition = collect(config('request_forms.request_types'))
            ->firstWhere('key', $requestType?->key);
        $followUpOf = $this->filled('follow_up_of')
            ? SupportRequest::query()->find($this->input('follow_up_of'))
            : null;
        $allowedAnswerKeys = collect($definition['fields'] ?? [])
            ->pluck('key')
            ->all();
        $rules = [
            'summary' => ['required', 'string', 'max:120'],
            'request_type_id' => [
                'required',
                'integer',
                Rule::exists('request_types', 'request_types_id')->where(function ($query) use ($followUpOf): void {
                    $query->where('is_active', true);

                    if ($followUpOf) {
                        $query->orWhere('request_types_id', $followUpOf->request_types_id);
                    }
                }),
            ],
            'follow_up_of' => ['nullable', 'integer', Rule::exists('support_requests', 'requests_id')],
            'answers' => $allowedAnswerKeys === []
                ? ['required', 'array', Rule::in([])]
                : ['required', 'array:'.implode(',', $allowedAnswerKeys)],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => [
                'file',
                'max:5120',
                'mimetypes:application/pdf,image/jpeg,image/png,image/gif,image/webp',
            ],
            'certification' => ['accepted'],
        ];

        foreach ($definition['fields'] ?? [] as $field) {
            $rules["answers.{$field['key']}"] = ['required', 'string', 'max:10000'];
        }

        return $rules;
    }
}
