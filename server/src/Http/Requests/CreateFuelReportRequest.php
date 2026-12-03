<?php

namespace Fleetbase\FleetOps\Http\Requests;

use Fleetbase\Http\Requests\FleetbaseRequest;

class CreateFuelReportRequest extends FleetbaseRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return request()->session()->has('api_credential') || request()->session()->has('is_sanctum_token');
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        // requiredIf(POST), not required: UpdateFuelReportRequest extends this class, so a
        // flat `required` made every partial update fail — PUT /v1/fuel-reports/{id} with
        // just {"status": "approved"} answered "The driver field is required."
        //
        // `driver` is the clearest case: the update action's $request->only() list does not
        // even include it, so validation demanded a field the endpoint then discarded.
        // CreateFuelTransactionRequest solves the same create/update inheritance with
        // Rule::requiredIf(isMethod('POST')); a plain conditional is used here because
        // illuminate/validation is not autoloadable in the package's test harness.
        $requiredOnCreate = $this->isMethod('POST') ? ['required'] : ['sometimes'];

        return [
            'driver'          => $requiredOnCreate,
            'odometer'        => $requiredOnCreate,
            'volume'          => $requiredOnCreate,
            'metric_unit'     => ['nullable'],
            'location'        => ['nullable'],
            'amount'          => ['nullable'],
            'station'         => ['nullable', 'string', 'max:191'],
            'fuel_type'       => ['nullable', 'string', 'max:64'],
            'note'            => ['nullable', 'string', 'max:2000'],
            // The vehicle filled up, when it is not the driver's assigned one (or they have none).
            'vehicle'         => ['nullable', 'string'],
            // When the fill-up happened, as the receipt says: the report itself may be sent later.
            'filled_at'       => ['nullable', 'date'],
            // What the app's own checks noticed ("odometer_behind", "over_tank", "price_off").
            'flags'           => ['nullable', 'array'],
            'flags.*'         => ['string', 'max:64'],
            // The receipt photo, in base64, sent with the report so it can wait for signal with it.
            'photos'          => ['nullable', 'array', 'max:2'],
            'photos.*'        => ['string'],
        ];
    }
}
