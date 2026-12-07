<?php

use Fleetbase\FleetOps\Support\GettingStarted;
use Fleetbase\Models\Company;
use Illuminate\Http\Request;

class FleetOpsGettingStartedProbe extends GettingStarted
{
    public function callHelper(string $method): array
    {
        $reflection = new ReflectionMethod(GettingStarted::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($this);
    }
}

test('getting started recommendations expose the onboarding cards', function () {
    $company = new Company(['uuid' => 'company-uuid']);
    $helper  = new FleetOpsGettingStartedProbe($company);

    $recommendations = $helper->callHelper('recommendations');

    expect($recommendations)->toHaveCount(4)
        ->and(array_column($recommendations, 'key'))->toBe([
            'route_optimization',
            'live_fleet',
            'service_rates',
            'customer_portal',
        ])
        ->and($recommendations[0])->toMatchArray([
            'title'  => 'Route Optimization',
            'accent' => 'blue',
        ]);
});
