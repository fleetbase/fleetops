<?php

use Fleetbase\FleetOps\Support\Routing\StopOrder;

/** Drive times between points on a line, a minute apart per step; the start is the first. */
function fleetopsLineMatrix(array $at): array
{
    return array_map(fn ($from) => array_map(fn ($to) => abs($from - $to) * 60.0, $at), $at);
}

test('the shortest order visits what is on the way first', function () {
    $order = new StopOrder([[], [], []], fleetopsLineMatrix([0, 9, 3, 6]), false);

    expect($order->best())->toBe([1, 2, 0])
        ->and($order->measure([1, 2, 0])['driving'])->toBe(540.0);
});

test('keeping to the windows goes the longer way to be on time', function () {
    // The far stop closes after ten minutes, the near ones do not.
    $stops = [[], [], ['closes' => 600]];
    $at    = fleetopsLineMatrix([0, 2, 5, -9]);

    expect((new StopOrder($stops, $at, false))->best())->toBe([0, 1, 2])
        ->and((new StopOrder($stops, $at, true))->best())->toBe([2, 0, 1])
        ->and((new StopOrder($stops, $at, true))->measure([0, 1, 2])['late'])->toBe(1);
});

test('a pickup stays ahead of what comes after it, and the last address stays last', function () {
    $at = fleetopsLineMatrix([0, 8, 2, 1]);

    expect((new StopOrder([['pickup' => true], [], []], $at, false))->best()[0])->toBe(0)
        ->and((new StopOrder([['hold' => 'first'], [], ['hold' => 'last']], $at, false))->best())->toBe([0, 1, 2]);
});

test('a long route is improved, keeping its rules', function () {
    $places = [0, 12, 3, 9, 1, 11, 4, 8, 2, 10, 6, 5, 7];
    $stops  = array_fill(0, 12, []);
    $order  = new StopOrder($stops, fleetopsLineMatrix($places), false);

    expect($order->measure($order->best())['driving'])->toBe(720.0);

    $stops[0] = ['pickup' => true];
    expect((new StopOrder($stops, fleetopsLineMatrix($places), true))->best()[0])->toBe(0);
});

test('waiting for a window counts, and one stop has one order', function () {
    $order = new StopOrder([['opens' => 900, 'service' => 60]], fleetopsLineMatrix([0, 5]), true);

    expect($order->best())->toBe([0])
        ->and($order->measure([0])['ends'])->toBe(960.0);
});
