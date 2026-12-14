<?php

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\ContactController;
use Illuminate\Http\Request;

/**
 * Covers the internal ContactController dropping a console-supplied login
 * account (`user_uuid` / `user`) from create and update requests. The fake
 * model reads the payload and calls the onBefore hook the way core-api does,
 * through a by-value closure, so the hook's own `unset()` cannot reach the
 * payload: the request must already be clean.
 */
class FleetOpsContactUserInputStop extends Error
{
}

class FleetOpsContactUserInputModelFake
{
    public array $payloads = [];

    public function createRecordFromRequest(Request $request, ?callable $onBefore = null, ?callable $onAfter = null): never
    {
        $this->capture($request, $onBefore, [$request]);
    }

    public function updateRecordFromRequest(Request $request, string $id, ?callable $onBefore = null, ?callable $onAfter = null): never
    {
        $this->capture($request, $onBefore, [$request, null]);
    }

    private function capture(Request $request, ?callable $onBefore, array $arguments): never
    {
        $input = $request->input('contact') ?? $request->all();

        // core-api passes hook arguments by value, so changes made by the hook are lost
        $hook = fn (...$args) => $args;
        $hook(...[...$arguments, $input]);

        $this->payloads[] = $input;

        throw new FleetOpsContactUserInputStop();
    }
}

class FleetOpsContactUserInputProbe extends ContactController
{
    public function __construct()
    {
        $this->model = new FleetOpsContactUserInputModelFake();
    }

    public function validateRequest(Request $request): void
    {
    }
}

test('contact create drops a console supplied login account from the payload', function () {
    $probe   = new FleetOpsContactUserInputProbe();
    $request = Request::create('/int/v1/contacts', 'POST', [
        'contact' => ['name' => 'Customer', 'type' => 'customer', 'user_uuid' => 'user-of-another-org', 'user' => ['uuid' => 'user-of-another-org']],
    ]);

    expect(fn () => $probe->createRecord($request))->toThrow(FleetOpsContactUserInputStop::class);

    expect($probe->model->payloads)->toBe([['name' => 'Customer', 'type' => 'customer']])
        ->and($request->input('contact'))->not->toHaveKey('user_uuid');
});

test('contact update drops a console supplied login account from the payload', function () {
    $probe   = new FleetOpsContactUserInputProbe();
    $request = Request::create('/int/v1/contacts/contact-1', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
        'contact' => ['name' => 'Customer', 'user_uuid' => 'user-of-another-org'],
    ]));

    expect(fn () => $probe->updateRecord($request, 'contact-1'))->toThrow(FleetOpsContactUserInputStop::class);

    expect($probe->model->payloads)->toBe([['name' => 'Customer']]);
});

test('a flat contact payload has its login account dropped from body and query', function () {
    $probe   = new FleetOpsContactUserInputProbe();
    $request = Request::create('/int/v1/contacts?user_uuid=user-in-query', 'POST', ['name' => 'Flat', 'user_uuid' => 'user-of-another-org', 'user' => 'user-of-another-org']);

    expect(fn () => $probe->createRecord($request))->toThrow(FleetOpsContactUserInputStop::class);

    expect($probe->model->payloads)->toBe([['name' => 'Flat']])
        ->and($request->query('user_uuid'))->toBeNull();
});
