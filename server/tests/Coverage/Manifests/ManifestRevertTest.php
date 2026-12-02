<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestRevert;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    covManifests_Db::driver();
    covManifests_Db::asDispatch();
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covManifests_rvEvent')) {
    /** A change in the route's history, as a row (json fields encoded). */
    function covManifests_rvEvent(string $uuid, string $type, array $attributes = []): ManifestEvent
    {
        $row = array_merge(['uuid' => $uuid, 'manifest_uuid' => 'manifest-1', 'company_uuid' => 'company-1', 'type' => $type, 'source' => 'dispatch', 'revision' => 1, 'created_at' => '2026-08-05 08:00:00'], $attributes);
        foreach (['before', 'after', 'meta'] as $json) {
            if (isset($row[$json]) && is_array($row[$json])) {
                $row[$json] = json_encode($row[$json]);
            }
        }
        covManifests_Db::insert('manifest_events', $row);

        return ManifestEvent::where('uuid', $uuid)->first();
    }
}

if (!class_exists('covManifests_RevertShiftingEvent')) {
    /** An event whose type reads as revertable to the history, then as something else. */
    class covManifests_RevertShiftingEvent extends ManifestEvent
    {
        public int $reads = 0;

        public function getTypeAttribute($value)
        {
            return $this->reads++ === 0 ? 'stop_pinned' : 'status';
        }
    }
}

test('a change that cannot be put back, or a route that is gone, is refused', function () {
    $reverted = covManifests_rvEvent('e-1', 'stop_pinned', ['meta' => ['reverted_at' => 'earlier']]);
    $status   = covManifests_rvEvent('e-2', 'status');
    $revert   = ManifestRevert::make();

    expect($revert->revert($reverted))->toBe(['refused', 422, 'not_revertable', 'This change was put back already.'])
        ->and($revert->revert($status))->toBe(['refused', 422, 'not_revertable', 'This change cannot be put back from the history.']);

    $pinned = covManifests_rvEvent('e-3', 'stop_pinned');
    expect($revert->revert($pinned))->toBe(['refused', 409, 'manifest_closed', 'This route was cancelled or deleted.']);
    covManifests_Db::manifest(['status' => 'cancelled']);
    expect($revert->revert($pinned))->toBe(['refused', 409, 'manifest_closed', 'This route was cancelled or deleted.']);

    Manifest::query()->update(['status' => 'active']);
    $shifting = new covManifests_RevertShiftingEvent();
    $shifting->setRawAttributes(['uuid' => 'e-4', 'manifest_uuid' => 'manifest-1', 'source' => 'dispatch']);
    expect($revert->revert($shifting))->toBe(['refused', 422, 'not_revertable', 'This change cannot be put back.']);
});

test('a reorder goes back to the old order of what is still to do, with stops added since kept after the one they follow', function () {
    covManifests_Db::manifest();
    covManifests_Db::stop('a', 1, ['status' => 'completed', 'label' => 'A']);
    covManifests_Db::stop('b', 2, ['status' => 'arrived', 'label' => 'B']);
    covManifests_Db::stop('g', 3, ['label' => 'G']);
    covManifests_Db::stop('e', 4, ['label' => 'E']);
    covManifests_Db::stop('f', 5, ['label' => 'F']);
    covManifests_Db::stop('c', 6, ['label' => 'C']);
    covManifests_Db::stop('d', 7, ['label' => 'D']);
    $event = covManifests_rvEvent('e-seq', 'sequenced', ['before' => ['stops' => ['stop_c', 'stop_d', 'stop_e', 42]], 'after' => ['stops' => ['stop_e', 'stop_c', 'stop_d']]]);

    $result = ManifestRevert::make()->revert($event);

    expect($result[0])->toBe('reverted')
        ->and($result[1])->toBeInstanceOf(Manifest::class)
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_a', 'stop_b', 'stop_g', 'stop_c', 'stop_d', 'stop_e', 'stop_f']);
    $meta = ManifestEvent::where('uuid', 'e-seq')->first()->meta;
    expect($meta['reverted_by'])->toBe('user-dispatch')
        ->and($meta['reverted_at'])->toBe('2026-08-05T09:00:00.000000Z');
    $sequenced = covManifests_Db::events('sequenced');
    expect(end($sequenced)->meta)->toMatchArray(['reverts' => 'e-seq']);

    // Already in that order now.
    $again = covManifests_rvEvent('e-seq2', 'sequenced', ['before' => ['stops' => ['stop_g', 'stop_c', 'stop_d', 'stop_e', 'stop_f']], 'after' => ['stops' => ['stop_g', 'stop_c', 'stop_d', 'stop_e', 'stop_f']]]);
    expect(ManifestRevert::make()->revert($again))->toBe(['refused', 409, 'nothing_to_revert', 'The route is already in that order.']);

    // No order recorded before the change.
    $empty = covManifests_rvEvent('e-seq3', 'sequenced', ['before' => ['stops' => [7]]]);
    expect(ManifestRevert::make()->revert($empty))->toBe(['refused', 422, 'not_revertable', 'The order before this change was not recorded.']);
});

test('a reorder is not put back over waypoints it moved that are done since, or over a lock', function () {
    covManifests_Db::manifest();
    covManifests_Db::stop('c', 1, ['label' => 'Corner']);
    covManifests_Db::stop('d', 2, ['label' => 'Depot']);
    covManifests_Db::stop('e', 3, ['label' => 'Exit']);
    $event = covManifests_rvEvent('e-seq', 'sequenced', ['before' => ['stops' => ['stop_c', 'stop_d', 'stop_e']], 'after' => ['stops' => ['stop_e', 'stop_c', 'stop_d']]]);

    covManifests_Db::$connection->table('manifest_stops')->where('uuid', 'c')->update(['status' => 'completed', 'updated_at' => '2026-08-05 08:30:00']);
    expect(ManifestRevert::make()->revert($event))->toBe(['refused', 409, 'done_since', 'This can no longer be put back: Corner has been done since.']);

    covManifests_Db::$connection->table('manifest_stops')->where('uuid', 'd')->update(['status' => 'skipped', 'updated_at' => '2026-08-05 08:40:00']);
    $undated = covManifests_rvEvent('e-undated', 'sequenced', ['created_at' => null, 'before' => ['stops' => ['stop_c', 'stop_d', 'stop_e']], 'after' => ['stops' => ['stop_e', 'stop_c', 'stop_d']]]);
    expect(ManifestRevert::make()->revert($undated))->toBe(['refused', 409, 'done_since', 'This can no longer be put back: Corner, Depot have been done since.']);

    // An old order that would put an order's drop-off before its pickup.
    covManifests_Db::$connection->table('manifest_stops')->update(['status' => 'pending']);
    covManifests_Db::place('pick', 51.5, -0.1);
    covManifests_Db::place('drop', 51.6, -0.2);
    covManifests_Db::order('o1', [], ['pickup_uuid' => 'pick', 'dropoff_uuid' => 'drop']);
    covManifests_Db::stop('pickup', 4, ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1', 'place_uuid' => 'pick']);
    covManifests_Db::stop('dropoff', 5, ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1', 'place_uuid' => 'drop']);
    $swapped = covManifests_rvEvent('e-swap', 'sequenced', ['before' => ['stops' => ['stop_dropoff', 'stop_pickup', 'stop_c', 'stop_d', 'stop_e']], 'after' => ['stops' => ['stop_pickup', 'stop_dropoff', 'stop_c', 'stop_d', 'stop_e']]]);
    $result  = ManifestRevert::make()->revert($swapped);
    expect($result[0])->toBe('refused')
        ->and($result[2])->toBe('precedence')
        ->and($result[3])->toStartWith('This can no longer be put back: An order\'s waypoints must keep their order');
});

test('a stop added comes off again while it is still to do', function () {
    covManifests_Db::manifest();
    covManifests_Db::stop('fuel', 1, ['kind' => 'fuel', 'label' => 'Shell']);
    covManifests_Db::stop('here', 2, ['status' => 'arrived']);
    covManifests_Db::stop('done', 3, ['status' => 'completed']);
    covManifests_Db::stop('ord', 4, ['order_uuid' => 'o1', 'kind' => 'order_point']);
    $revert = ManifestRevert::make();

    expect($revert->revert(covManifests_rvEvent('e-0', 'stop_added')))->toBe(['refused', 409, 'stop_gone', 'That waypoint is not on the route any more.'])
        ->and($revert->revert(covManifests_rvEvent('e-1', 'stop_added', ['manifest_stop_uuid' => 'gone'])))->toBe(['refused', 409, 'stop_gone', 'That waypoint is not on the route any more.'])
        ->and($revert->revert(covManifests_rvEvent('e-2', 'stop_added', ['manifest_stop_uuid' => 'ord'])))->toBe(['refused', 422, 'order_stop', 'This waypoint is part of an order; it comes off the route with the order.'])
        ->and($revert->revert(covManifests_rvEvent('e-3', 'stop_added', ['manifest_stop_uuid' => 'here'])))->toBe(['refused', 409, 'done_since', 'The driver is at this waypoint now.'])
        ->and($revert->revert(covManifests_rvEvent('e-4', 'stop_added', ['manifest_stop_uuid' => 'done'])))->toBe(['refused', 409, 'done_since', 'This waypoint has been done since.']);

    $result = $revert->revert(covManifests_rvEvent('e-5', 'stop_added', ['manifest_stop_uuid' => 'fuel']));
    expect($result[0])->toBe('reverted')
        ->and(ManifestStop::where('uuid', 'fuel')->exists())->toBeFalse()
        ->and(ManifestStop::withTrashed()->where('uuid', 'fuel')->first()->trashed())->toBeTrue();
    $removed = covManifests_Db::events('stop_removed');
    expect(end($removed)->meta)->toBe(['reason' => 'reverted', 'reverts' => 'e-5']);
});

test('a stop added to a route the builder made goes with the route when it was all there was', function () {
    covManifests_Db::manifest(['status' => 'draft', 'meta' => json_encode(['origin' => 'auto'])]);
    covManifests_Db::stop('only', 1, ['kind' => 'fuel']);

    $result = ManifestRevert::make()->revert(covManifests_rvEvent('e-1', 'stop_added', ['manifest_stop_uuid' => 'only']));

    expect($result[0])->toBe('reverted')
        ->and(Manifest::where('uuid', 'manifest-1')->exists())->toBeFalse();
    $removed = covManifests_Db::events('stop_removed');
    expect(end($removed)->meta)->toMatchArray(['reverts' => 'e-1']);
});

test('a stop removed comes back, still to do, where it was', function () {
    covManifests_Db::manifest(['status' => 'completed']);
    covManifests_Db::stop('done', 1, ['status' => 'completed']);
    covManifests_Db::stop('b', 2, []);
    covManifests_Db::stop('c', 3, []);
    covManifests_Db::stop('back', 4, ['status' => 'skipped']);
    covManifests_Db::stop('ord', 5, ['order_uuid' => 'o1']);
    covManifests_Db::$connection->table('manifest_stops')->whereIn('uuid', ['back', 'ord'])->update(['deleted_at' => '2026-08-05 08:10:00']);
    $revert = ManifestRevert::make();

    expect($revert->revert(covManifests_rvEvent('e-0', 'stop_removed')))->toBe(['refused', 409, 'stop_gone', 'That waypoint cannot be found.'])
        ->and($revert->revert(covManifests_rvEvent('e-1', 'stop_removed', ['manifest_stop_uuid' => 'ord'])))->toBe(['refused', 422, 'order_stop', 'This waypoint is part of an order; it comes back with the order.'])
        ->and($revert->revert(covManifests_rvEvent('e-2', 'stop_removed', ['manifest_stop_uuid' => 'b'])))->toBe(['refused', 409, 'nothing_to_revert', 'That waypoint is on the route already.']);

    $result = $revert->revert(covManifests_rvEvent('e-3', 'stop_removed', ['manifest_stop_uuid' => 'back', 'before' => ['sequence' => 3]]));

    expect($result[0])->toBe('reverted')
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_done', 'stop_b', 'stop_back', 'stop_c'])
        ->and(ManifestStop::where('uuid', 'back')->value('status'))->toBe('pending')
        ->and(Manifest::where('uuid', 'manifest-1')->value('status'))->not->toBe('completed');
    $added = covManifests_Db::events('stop_added');
    expect(end($added)->meta['reverts'])->toBe('e-3')
        ->and(end($added)->manifest_stop_uuid)->toBe('back');
});

test('a pin is lifted, and the reorder it made put back when it is the latest', function () {
    covManifests_Db::manifest();
    covManifests_Db::stop('c', 1, ['label' => 'C']);
    covManifests_Db::stop('d', 2, ['label' => 'D', 'locked' => 1, 'meta' => json_encode(['locked_by' => 'dispatch', 'locked_at' => 'x'])]);
    covManifests_Db::stop('e', 3, ['label' => 'E']);
    covManifests_Db::stop('done', 4, ['status' => 'completed']);
    $revert = ManifestRevert::make();

    expect($revert->revert(covManifests_rvEvent('e-0', 'stop_pinned')))->toBe(['refused', 409, 'stop_gone', 'That waypoint is not on the route any more.'])
        ->and($revert->revert(covManifests_rvEvent('e-1', 'stop_pinned', ['manifest_stop_uuid' => 'done'])))->toBe(['refused', 409, 'done_since', 'This waypoint has been done since.']);

    // The pin moved D up from last: the reorder it made goes back too.
    covManifests_rvEvent('e-seq', 'sequenced', ['created_at' => '2026-08-05 08:05:00', 'before' => ['stops' => ['stop_c', 'stop_e', 'stop_d']], 'after' => ['stops' => ['stop_c', 'stop_d', 'stop_e']], 'meta' => ['source' => 'pin', 'pinned' => 'stop_d']]);
    $pin    = covManifests_rvEvent('e-pin', 'stop_pinned', ['manifest_stop_uuid' => 'd', 'created_at' => '2026-08-05 08:05:00']);
    $result = $revert->revert($pin);

    expect($result[0])->toBe('reverted')
        ->and(ManifestStop::where('uuid', 'd')->value('locked'))->toBeFalsy()
        ->and(ManifestStop::where('uuid', 'd')->first()->meta)->toBeNull()
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_done', 'stop_c', 'stop_e', 'stop_d'])
        ->and(ManifestEvent::where('uuid', 'e-seq')->first()->meta)->toHaveKey('reverted_by', 'user-dispatch');
    $unpinned = covManifests_Db::events('stop_unpinned');
    expect(end($unpinned)->meta)->toBe(['locked_by' => 'dispatch', 'reverts' => 'e-pin']);

    // Not locked any more, and the latest reorder is not the pin's: only marked put back.
    $later = covManifests_rvEvent('e-pin2', 'stop_pinned', ['manifest_stop_uuid' => 'c']);
    expect($revert->revert($later)[0])->toBe('reverted')
        ->and(count(covManifests_Db::events('stop_unpinned')))->toBe(1);

    // A pin reorder that can no longer be put back leaves that reorder as it was.
    covManifests_rvEvent('e-seq2', 'sequenced', ['created_at' => '2026-08-05 08:59:00', 'before' => ['stops' => ['stop_c', 'stop_e', 'stop_d']], 'after' => ['stops' => ['stop_c', 'stop_e', 'stop_d']], 'meta' => ['source' => 'pin', 'pinned' => 'stop_d']]);
    $third = covManifests_rvEvent('e-pin3', 'stop_pinned', ['manifest_stop_uuid' => 'd']);
    expect($revert->revert($third)[0])->toBe('reverted')
        ->and(ManifestEvent::where('uuid', 'e-seq2')->first()->meta)->not->toHaveKey('reverted_at');
});

test('an unpin is put back as the lock it was', function () {
    covManifests_Db::manifest(['revision' => 4]);
    covManifests_Db::stop('c', 1, []);
    covManifests_Db::stop('d', 2, []);
    covManifests_Db::stop('locked', 3, ['locked' => 1]);
    covManifests_Db::stop('done', 4, ['status' => 'skipped']);
    $revert = ManifestRevert::make();

    expect($revert->revert(covManifests_rvEvent('e-0', 'stop_unpinned')))->toBe(['refused', 409, 'stop_gone', 'That waypoint is not on the route any more.'])
        ->and($revert->revert(covManifests_rvEvent('e-1', 'stop_unpinned', ['manifest_stop_uuid' => 'done'])))->toBe(['refused', 409, 'done_since', 'This waypoint has been done since.'])
        ->and($revert->revert(covManifests_rvEvent('e-2', 'stop_unpinned', ['manifest_stop_uuid' => 'locked'])))->toBe(['refused', 409, 'nothing_to_revert', 'That waypoint is locked already.']);

    expect($revert->revert(covManifests_rvEvent('e-3', 'stop_unpinned', ['manifest_stop_uuid' => 'c', 'meta' => ['locked_by' => 'driver']]))[0])->toBe('reverted')
        ->and($revert->revert(covManifests_rvEvent('e-4', 'stop_unpinned', ['manifest_stop_uuid' => 'd']))[0])->toBe('reverted')
        ->and(ManifestStop::where('uuid', 'c')->first()->meta['locked_by'])->toBe('driver')
        ->and(ManifestStop::where('uuid', 'd')->first()->meta['locked_by'])->toBe('dispatch')
        ->and((int) Manifest::where('uuid', 'manifest-1')->value('revision'))->toBe(6);
    $pinned = covManifests_Db::events('stop_pinned');
    expect(array_map(fn ($e) => $e->meta, array_slice($pinned, -2)))->toBe([['locked_by' => 'driver', 'reverts' => 'e-3'], ['locked_by' => 'dispatch', 'reverts' => 'e-4']]);
});
