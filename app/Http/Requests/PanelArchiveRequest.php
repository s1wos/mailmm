<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PanelArchiveRequest extends FormRequest
{
    public function rules(): array
    {
        return $this->wantsJson() ? [
            'recipient' => ['nullable', 'string', 'max:254'],
            'search' => $this->user()->is_admin && ! $this->filled('recipient')
                ? ['nullable', 'string', 'between:2,254', 'not_regex:/\x00/'] : ['exclude'],
            'folder' => ['nullable', 'in:inbox,trash'],
            'q' => ['nullable', 'string', 'max:200', 'not_regex:/\x00/'],
            'cursor' => ['nullable', 'string', 'max:2048'],
        ] : [];
    }
}
