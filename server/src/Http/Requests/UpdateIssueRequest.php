<?php

namespace Fleetbase\FleetOps\Http\Requests;

class UpdateIssueRequest extends CreateIssueRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            // Only when sent: closing or reopening an issue changes its status alone.
            'report'       => ['sometimes', 'required'],
            'order'        => ['nullable', 'exists:orders,public_id'],
            'order_uuid'   => ['nullable', 'exists:orders,uuid'],
            'category'     => ['nullable'],
            'type'         => ['nullable'],
            'priority'     => ['nullable'],
            'tags'         => ['nullable', 'array'],
            'tags.*'       => ['string'],
        ];
    }
}
