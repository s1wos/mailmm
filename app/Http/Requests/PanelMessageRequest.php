<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PanelMessageRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->query();
    }

    public function rules(): array
    {
        $recipient = $this->query('recipient');
        $cursor = $this->query('cursor');
        $search = $this->query('q');
        $archiveSearch = $this->query('search');

        // Omit invalid optional parameters from the return link.
        return [
            'recipient' => is_string($recipient) && mb_strlen($recipient) <= 254 ? ['string'] : ['exclude'],
            'delivery' => in_array($this->query('delivery'), PanelArchiveRequest::DELIVERY_FILTERS, true) ? ['string'] : ['exclude'],
            'search' => is_string($archiveSearch) && mb_strlen($archiveSearch) >= 2 && mb_strlen($archiveSearch) <= 254 && ! str_contains($archiveSearch, "\0")
                ? ['string'] : ['exclude'],
            'folder' => in_array($this->query('folder'), ['inbox', 'trash'], true) ? ['string'] : ['exclude'],
            'cursor' => is_string($cursor) && strlen($cursor) <= 2048 ? ['string'] : ['exclude'],
            'q' => is_string($search) && mb_strlen($search) <= 200 && ! str_contains($search, "\0") ? ['string'] : ['exclude'],
        ];
    }
}
