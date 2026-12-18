<?php

use Fleetbase\FleetOps\Support\PageCounts;

/**
 * PageCounts: one cache entry per company, and only the pages a user may list.
 */
test('the cache key is per company', function () {
    expect(PageCounts::cacheKey('company-a'))->toBe('fleetops:page-counts:company-a')
        ->and(PageCounts::cacheKey('company-a'))->not->toBe(PageCounts::cacheKey('company-b'));
});

test('only the counts of pages the user may list are given', function () {
    $counts = ['order' => 12, 'driver' => 4, 'part' => 0];

    expect(PageCounts::allowed($counts, fn (string $model) => $model !== 'driver'))
        ->toBe(['order' => 12, 'part' => 0]);
});

test('customers are counted on their own and shown to whoever may list contacts', function () {
    expect(PageCounts::MODELS['customer'][1])->toBe(['type' => 'customer'])
        ->and(PageCounts::MODELS['contact'][1])->toBe(['type' => 'contact'])
        ->and(PageCounts::permissionFor('customer'))->toBe('list contact')
        ->and(PageCounts::permissionFor('driver'))->toBe('list driver');
});

test('every counted model is a model class', function () {
    foreach (PageCounts::MODELS as $name => $entry) {
        expect(class_exists($entry[0]))->toBeTrue($name);
    }
});
