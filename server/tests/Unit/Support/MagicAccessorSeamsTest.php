<?php

use Fleetbase\FleetOps\Flow\FlowResource;

/**
 * Covers the magic accessors that fall back to a real declared property when a
 * key is not present in the backing attribute array. That fallback only fires
 * for keys the object actually declares, which ordinary attribute access never
 * reaches.
 */
test('flow resource lookups prefer attributes then declared properties', function () {
    $resource = new FlowResource(['code' => 'dispatched', 'status' => 'Dispatched']);

    // Keys present in the attribute array win
    expect($resource->get('code'))->toBe('dispatched')
        ->and($resource->get('status'))->toBe('Dispatched');

    // A declared property is returned when the key is not an attribute
    $resource->extra = 'declared-value';
    expect($resource->get('extra'))->toBe('declared-value');

    // Anything else falls through to the default
    expect($resource->get('missing', 'fallback'))->toBe('fallback');
});
