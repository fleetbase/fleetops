<?php

require_once __DIR__ . '/../Manifests/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\ListPreload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The console's order list reads its drivers for the page at once; an order the model answers
 * with an error is answered as it is; and an order's stops or items print as one file.
 */
if (!class_exists('covAssign_LabelStop')) {
    /** A stop whose label says which it is; the label templates are the views', not this test's. */
    class covAssign_LabelStop extends Fleetbase\FleetOps\Models\Waypoint
    {
        public function label()
        {
            return '<html><head><style>.label{}</style></head><body>stop ' . $this->public_id . '</body></html>';
        }
    }

    class covAssign_LabelItem extends Fleetbase\FleetOps\Models\Entity
    {
        public function label()
        {
            return '<html><head><style>.label{}</style></head><body>item ' . $this->public_id . '</body></html>';
        }
    }

    /** The console's order controller, its order's stops and items printing their own labels. */
    class covAssign_LabelController extends OrderController
    {
        protected function findOrderLabelSubject(string $id): ?Order
        {
            $order = parent::findOrderLabelSubject($id);
            if ($order?->payload) {
                $order->payload->setRelation('waypointMarkers', covAssign_LabelStop::where('payload_uuid', $order->payload_uuid)->get());
                $order->payload->setRelation('entities', covAssign_LabelItem::where('payload_uuid', $order->payload_uuid)->get());
            }

            return $order;
        }
    }
}

if (!class_exists('covAssign_PdfFake')) {
    /** DomPDF's wrapper: keeps the HTML it is given and puts it out as the file. */
    class covAssign_PdfFake
    {
        public string $html = '';

        public function loadHTML(string $html, ?string $encoding = null): self
        {
            $this->html = $html;

            return $this;
        }

        public function output(): string
        {
            return 'PDF:' . $this->html;
        }

        public function __call($method, $arguments)
        {
            return $this;
        }
    }
}

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    app()->instance('dompdf.wrapper', new covAssign_PdfFake());
    Barryvdh\DomPDF\Facade\Pdf::clearResolvedInstance('dompdf.wrapper');
});

afterEach(function () {
    Barryvdh\DomPDF\Facade\Pdf::clearResolvedInstance('dompdf.wrapper');
    covManifests_Db::reset();
    Carbon::setTestNow();
});

if (!function_exists('covAssign_labels')) {
    /** An order with two stops, each with an item; the second stop's item listed first. */
    function covAssign_labelOrder(): void
    {
        covManifests_Db::driver();
        covManifests_Db::place('a', 51.50, -0.12);
        covManifests_Db::place('b', 51.52, -0.12);
        covManifests_Db::order('o', [], [], [
            'w-b' => ['place_uuid' => 'b', 'type' => 'dropoff', 'order' => 1],
            'w-a' => ['place_uuid' => 'a', 'type' => 'pickup', 'order' => 0],
        ]);
        foreach (['i-b' => 'b', 'i-a' => 'a', 'i-x' => 'elsewhere'] as $item => $place) {
            covManifests_Db::insert('entities', ['uuid' => $item, 'public_id' => 'entity_' . $item, 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o', 'destination_uuid' => $place, 'name' => 'Crate ' . $place, 'type' => 'item', 'created_at' => covManifests_Db::now()]);
        }
    }

    /** [status, body] of the labels asked for. */
    function covAssign_labels(string $id, array $input): array
    {
        $response = (new covAssign_LabelController())->label($id, new Request($input));

        return [$response->getStatusCode(), $response->getData(true)];
    }

    /** The pages of the file: each label's body, in order. */
    function covAssign_pages(array $body): array
    {
        $html = substr(base64_decode($body['data']), strlen('PDF:'));
        preg_match_all('/<div style="[^"]*">(.*?)<\/div>/s', $html, $pages);

        return $pages[1];
    }
}

test('an order\'s stops print as one file, a label a page, in the order of the stops', function () {
    covAssign_labelOrder();

    [$status, $body] = covAssign_labels('order_o', ['every' => 'stops']);

    expect($status)->toBe(200)
        ->and($body['count'])->toBe(2)
        ->and(covAssign_pages($body))->toBe(['stop waypoint_w-a', 'stop waypoint_w-b'])
        ->and(substr_count(base64_decode($body['data']), 'page-break-before: always;'))->toBe(1);
});

test('an order\'s items print in the order of the stops they go to, those going elsewhere last', function () {
    covAssign_labelOrder();

    [$status, $body] = covAssign_labels('o', ['every' => 'items']);

    expect($status)->toBe(200)
        ->and($body['count'])->toBe(3)
        ->and(covAssign_pages($body))->toBe(['item entity_i-a', 'item entity_i-b', 'item entity_i-x']);
});

test('labels are refused for an order not found, an unknown kind, and an order with none', function () {
    covAssign_labelOrder();
    covManifests_Db::order('bare', [], null);
    covManifests_Db::order('empty', [], []);

    expect(covAssign_labels('order_nowhere', ['every' => 'stops']))->toBe([422, ['error' => 'Unable to render labels.']])
        ->and(covAssign_labels('order_o', ['every' => 'pages']))->toBe([422, ['error' => 'Unable to render labels.']])
        ->and(covAssign_labels('order_bare', ['every' => 'stops']))->toBe([422, ['error' => 'The stops of this order have no labels of their own.']])
        ->and(covAssign_labels('order_bare', ['every' => 'items']))->toBe([422, ['error' => 'There are no items on this order.']])
        ->and(covAssign_labels('order_empty', ['every' => 'items']))->toBe([422, ['error' => 'There are no items on this order.']]);
});

test('more than two hundred labels are refused', function () {
    covManifests_Db::order('big', [], []);
    foreach (range(1, 201) as $i) {
        covManifests_Db::insert('entities', ['uuid' => 'e-' . $i, 'public_id' => 'entity_' . $i, 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-big', 'name' => 'Parcel ' . $i, 'created_at' => covManifests_Db::now()]);
    }

    expect(covAssign_labels('order_big', ['every' => 'items']))->toBe([422, ['error' => 'That is more than 200 labels. Print them a stop at a time.']]);
});

test('the order list reads its drivers for the whole page at once', function () {
    covManifests_Db::driver();
    covManifests_Db::order('o', [], null);
    $orders = Order::with(['driverAssigned', 'vehicleAssigned'])->get();

    $preload = new ReflectionMethod(OrderController::class, 'preloadList');
    $preload->invoke(new OrderController(), $orders);

    $driver = $orders->first()->driverAssigned;
    expect($driver->relationLoaded('user'))->toBeTrue()
        ->and($driver->relationLoaded('vehicle'))->toBeTrue()
        ->and($driver->relationLoaded('currentOrder'))->toBeTrue()
        ->and((int) $driver->orders_count)->toBe(1);
});

test('a page of no vehicles reads nothing more', function () {
    covManifests_Db::$connection->enableQueryLog();

    ListPreload::vehicles([]);

    expect(covManifests_Db::$connection->getQueryLog())->toBe([]);
});

test('an error the order model answers with is the answer to the console', function () {
    // Another file's validator is put back afterwards.
    try {
        $previous = app()->bound('validator') ? app('validator') : null;
    } catch (Throwable) {
        $previous = null;
    }
    app()->instance('validator', new class {
        public function make($data = [], $rules = [], $messages = [], $attributes = [])
        {
            return new class {
                public function fails()
                {
                    return false;
                }
            };
        }
    });
    Illuminate\Support\Facades\Validator::clearResolvedInstance('validator');

    $controller        = new OrderController();
    $controller->model = new class extends Order {
        public function createRecordFromRequest($request, ?callable $onBefore = null, ?callable $onAfter = null, array $options = [])
        {
            return new JsonResponse(['error' => 'This customer cannot order now.'], 409);
        }
    };

    try {
        $response = $controller->createRecord(Request::create('/int/v1/orders', 'POST', ['order' => ['type' => 'transport', 'payload' => ['type' => 'transport']]]));

        expect($response)->toBeInstanceOf(JsonResponse::class)
            ->and($response->getStatusCode())->toBe(409)
            ->and($response->getData(true))->toBe(['error' => 'This customer cannot order now.']);
    } finally {
        $previous ? app()->instance('validator', $previous) : app()->forgetInstance('validator');
        Illuminate\Support\Facades\Validator::clearResolvedInstance('validator');
    }
});
