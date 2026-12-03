<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\IssueController as InternalIssueController;
use Fleetbase\FleetOps\Http\Requests\CreateIssueRequest;
use Fleetbase\FleetOps\Http\Requests\UpdateIssueRequest;
use Fleetbase\FleetOps\Http\Resources\v1\Issue as DeletedIssue;
use Fleetbase\FleetOps\Http\Resources\v1\Issue as IssueResource;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Issue;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverIssues;
use Fleetbase\FleetOps\Support\InspectionFileStore;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\File;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class IssueController extends Controller
{
    /**
     * Creates a new Fleetbase Issue resource.
     *
     * @param \Fleetbase\Http\Requests\CreateIssueRequest $request
     *
     * @return \Fleetbase\Http\Resources\Entity
     */
    public function create(CreateIssueRequest $request)
    {
        // get request input
        $input = $request->only([
            'driver',
            'location',
            'category',
            'type',
            'report',
            'priority',
            'tags',
            'status',
        ]);

        // Find driver who is reporting
        try {
            $driver = $this->findDriverRecord($request->input('driver'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Driver reporting issue not found.',
                ],
                404
            );
        }

        // A report from the app starts where every report starts; its status is dispatch's to set.
        if (DriverIssues::isUserTokenRequest($request)) {
            unset($input['status']);
        }

        // get the user uuid
        $input['company_uuid']      = $driver->company_uuid;
        $input['driver_uuid']       = $driver->uuid;
        $input['reported_by_uuid']  = $driver->user_uuid;
        $input['vehicle_uuid']      = $driver->vehicle_uuid;

        // The order the issue is about. The request only checks that such an
        // order exists somewhere; this looks for it in the driver's own
        // organization, so an id from another one links nothing.
        if ($request->filled('order')) {
            $orderUuid = $this->findOrderUuid($request->input('order'), $driver->company_uuid);
            if (!$orderUuid) {
                return $this->jsonResponse(
                    [
                        'error' => 'Order the issue is about not found.',
                    ],
                    404
                );
            }

            $input['order_uuid'] = $orderUuid;
        }

        // create the issue
        $issue = $this->createIssue($input);

        // Photos sent with the report travel in its body, so a report the app
        // kept while it had no signal still arrives with them.
        $this->storePhotos($issue, (array) $request->input('photos', []), $driver->user_uuid);

        // response the driver resource
        return $this->issueResource($this->withPublicRelations($issue));
    }

    /**
     * Updates new Fleetbase Issue resource.
     *
     * @param string                                      $id
     * @param \Fleetbase\Http\Requests\UpdateIssueRequest $request
     *
     * @return \Fleetbase\Http\Resources\Issue
     */
    public function update($id, UpdateIssueRequest $request)
    {
        // find for the issue
        try {
            $issue = $this->findIssueRecord($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Issue resource not found.',
                ],
                404
            );
        }

        $input = $request->only([
            'category',
            'type',
            'report',
            'priority',
            'tags',
            'status',
        ]);

        // A driver's own token (the Navigator app) may only close or reopen an
        // issue they reported, and only as their organization allows.
        if ($request->filled('status') && DriverIssues::isUserTokenRequest($request)) {
            $refusal = DriverIssues::refusalForDriverStatus($issue, $request->input('status'), session('user'));
            if ($refusal) {
                return $this->jsonResponse(
                    [
                        'error' => $refusal,
                    ],
                    403
                );
            }
        }

        // `order` relinks the issue; sent empty it unlinks it.
        if ($request->exists('order')) {
            $orderUuid = $request->filled('order') ? $this->findOrderUuid($request->input('order'), $issue->company_uuid) : null;
            if ($request->filled('order') && !$orderUuid) {
                return $this->jsonResponse(
                    [
                        'error' => 'Order the issue is about not found.',
                    ],
                    404
                );
            }

            $input['order_uuid'] = $orderUuid;
        }

        // update the issue, with the signed-in user as who changed it, so the
        // history (and the driver's own timeline) can say who it was. Reset
        // after: Octane keeps the resolver between requests.
        $causer = session('user') ? \Fleetbase\Models\User::where('uuid', session('user'))->first() : null;
        if ($causer) {
            \Spatie\Activitylog\Facades\CauserResolver::setCauser($causer);
        }

        try {
            $issue->update($input);
        } finally {
            if ($causer) {
                \Spatie\Activitylog\Facades\CauserResolver::setCauser(null);
            }
        }

        // response the issue resource
        return $this->issueResource($this->withPublicRelations($issue));
    }

    /**
     * Query for Fleetbase Issue resources.
     *
     * @return \Fleetbase\Http\Resources\FleetCollection
     */
    public function query(Request $request)
    {
        $results = $this->queryIssues($request);
        $issues  = $results instanceof \Illuminate\Pagination\AbstractPaginator ? $results->getCollection() : $results;

        if ($issues instanceof \Illuminate\Support\Collection) {
            // The order each issue is about, in two queries for the whole list
            // rather than two per row.
            if ($issues instanceof \Illuminate\Database\Eloquent\Collection) {
                $issues->load(['order.trackingNumber']);
            }

            // The newest note or status change on each, for the driver's list.
            $this->withLatestUpdates($issues);
        }

        return $this->issueResourceCollection($results);
    }

    /**
     * Finds a single Fleetbase Issue resources.
     *
     * @return \Fleetbase\Http\Resources\ContactCollection
     */
    public function find($id)
    {
        // find for the issue
        try {
            $issue = $this->findIssueRecord($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Issue resource not found.',
                ],
                404
            );
        }

        $this->withLatestUpdates(collect([$issue]));

        // response the issue resource
        return $this->issueResource($this->withPublicRelations($issue));
    }

    /**
     * GET /v1/issues/{id}/timeline — what has happened to an issue since it was filed.
     *
     * The same events the console draws, built by the same code, for an issue
     * in the caller's organization. What goes out is narrower than what the
     * console gets: the console's events carry record uuids as ids and print
     * them into the text when a linked record changes, and the public API does
     * not hand out uuids.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function timeline($id)
    {
        try {
            $issue = $this->findIssueRecord($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Issue resource not found.',
                ],
                404
            );
        }

        $viewer = session('user');
        $events = collect($this->timelineEventsFor($issue))
            // Internal (console-only) notes stay in the console.
            ->reject(fn ($event) => data_get($event, 'meta.visibility') === 'internal')
            ->map(fn ($event) => $this->publicTimelineEvent((array) $event, is_string($viewer) ? $viewer : null))
            ->values()
            ->all();

        return $this->jsonResponse(['events' => $events], 200);
    }

    /**
     * Deletes a Fleetbase Issue resources.
     *
     * @return \Fleetbase\Http\Resources\FleetCollection
     */
    public function delete($id)
    {
        // find for the driver
        try {
            $issue = $this->findIssueRecord($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Issue resource not found.',
                ],
                404
            );
        }

        // delete the issue
        $issue->delete();

        // response the issue resource
        return $this->deletedIssueResource($issue);
    }

    /**
     * The console's timeline for the issue, as plain arrays. The console's
     * handler checks the issue against the session's organization itself.
     */
    protected function timelineEventsFor(Issue $issue): array
    {
        $response = app(InternalIssueController::class)->timeline($issue->uuid);
        if (!method_exists($response, 'getData') || $response->getStatusCode() !== 200) {
            return [];
        }

        return (array) data_get($response->getData(true), 'events', []);
    }

    /**
     * One timeline event without anything that identifies a record by uuid.
     *
     * The id becomes a short hash of the console's (still stable, so a list
     * can key on it). A change to a linked record (`assigned_to_uuid`,
     * `order_uuid`…) says only that it changed: its old and new values are
     * uuids. The icon and tone are the console's own drawing hints and stay
     * behind.
     */
    protected function publicTimelineEvent(array $event, ?string $viewerUuid = null): array
    {
        $field       = data_get($event, 'meta.field');
        $linksRecord = is_string($field) && Str::endsWith($field, '_uuid');
        $meta        = [];

        if (is_string($field)) {
            $meta['field'] = $linksRecord ? Str::beforeLast($field, '_uuid') : $field;
            if (!$linksRecord) {
                $meta['from'] = data_get($event, 'meta.from');
                $meta['to']   = data_get($event, 'meta.to');
            }
        }

        foreach (['file_name', 'file_url', 'file_content_type'] as $key) {
            if (data_get($event, "meta.$key") !== null) {
                $meta[$key] = data_get($event, "meta.$key");
            }
        }

        // A note is read in full (the console's line is cut short), and says
        // which comment it is so a reply can be matched to it.
        $description = data_get($event, 'description');
        if (data_get($event, 'type') === 'correspondence_added') {
            $description = data_get($event, 'meta.content', $description);
            if (is_string(data_get($event, 'meta.comment_public_id'))) {
                $meta['comment_id'] = data_get($event, 'meta.comment_public_id');
            }
        }

        // Whether the person reading did this themselves: the driver's own report, notes and photos.
        $actorUuid      = data_get($event, 'meta.actor_uuid');
        $meta['by_you'] = $viewerUuid !== null && is_string($actorUuid) && $actorUuid === $viewerUuid;

        return [
            'id'          => 'event_' . substr(sha1((string) data_get($event, 'id')), 0, 16),
            'type'        => data_get($event, 'type'),
            'label'       => data_get($event, 'label'),
            'description' => $linksRecord ? Str::headline($meta['field']) . ' changed.' : $description,
            'actor_name'  => data_get($event, 'actor_name'),
            'created_at'  => data_get($event, 'created_at'),
            'meta'        => $meta ?: new \stdClass(),
        ];
    }

    /**
     * What a public caller reads with an issue: its photos, and the order it
     * is about. Neither is loaded with the model by default.
     */
    protected function withPublicRelations(Issue $issue): Issue
    {
        return $issue->load(['files', 'order.trackingNumber']);
    }

    /**
     * Each issue's newest note (not an internal one) or status change, as
     * `latest_update` on the public resource. Read for the whole list at once.
     */
    protected function withLatestUpdates($issues): void
    {
        $viewer = session('user');
        $latest = DriverIssues::latestUpdates(collect($issues), is_string($viewer) ? $viewer : null);
        foreach ($issues as $issue) {
            if ($issue instanceof Issue) {
                $issue->setRelation('latestUpdate', $latest[$issue->uuid] ?? null);
            }
        }
    }

    /**
     * Files the photos sent with a report on the issue, as the reporter's.
     * At most five; anything that is not an image in base64 is skipped.
     */
    protected function storePhotos(Issue $issue, array $photos, ?string $uploaderUuid): int
    {
        $stored = 0;
        foreach (array_slice(array_values(array_filter($photos, 'is_string')), 0, 5) as $photo) {
            try {
                $data        = $photo;
                $contentType = null;
                if (preg_match('/^data:(?<type>[^;]+);base64,(?<data>.+)$/s', $photo, $matches)) {
                    $contentType = $matches['type'];
                    $data        = $matches['data'];
                }

                $data        = (string) preg_replace('/\s+/', '', $data);
                $contentType = $contentType ?? InspectionFileStore::sniffContentType($data);
                if (!Str::startsWith($contentType, 'image/')) {
                    continue;
                }

                $extension = Str::after($contentType, 'image/') === 'png' ? 'png' : 'jpg';
                $file      = File::createFromBase64($data, Str::lower(Str::random(20)) . '.' . $extension, 'issues/' . $issue->uuid, 'issue_photo', $contentType);
                if (!$file instanceof File) {
                    continue;
                }

                $file->company_uuid  = $issue->company_uuid;
                $file->uploader_uuid = $uploaderUuid ?? $file->uploader_uuid;
                $file->setSubject($issue, 'issue_photo');
                $stored++;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Unable to store a photo sent with an issue', ['issue' => $issue->public_id, 'error' => $e->getMessage()]);
            }
        }

        return $stored;
    }

    protected function findOrderUuid(?string $id, ?string $companyUuid): ?string
    {
        if (!$id) {
            return null;
        }

        return Order::where('public_id', $id)->where('company_uuid', $companyUuid)->value('uuid');
    }

    protected function findDriverRecord(?string $id): Driver
    {
        return Driver::findRecordOrFail($id);
    }

    protected function createIssue(array $input): Issue
    {
        return Issue::create($input);
    }

    protected function findIssueRecord(string $id): Issue
    {
        return Issue::findRecordOrFail($id);
    }

    protected function queryIssues(Request $request)
    {
        // `group`: the driver's word for where issues stand (open, in_progress,
        // resolved, closed), each standing for the statuses it covers.
        $group = $request->input('group');
        if (!in_array($group, [DriverIssues::GROUP_OPEN, DriverIssues::GROUP_IN_PROGRESS, DriverIssues::GROUP_RESOLVED, DriverIssues::GROUP_CLOSED], true)) {
            return Issue::queryWithRequest($request);
        }

        return Issue::queryWithRequest($request, function ($query) use ($group) {
            if ($group === DriverIssues::GROUP_OPEN) {
                $others = array_merge(
                    DriverIssues::storedStatusesOf(DriverIssues::GROUP_IN_PROGRESS),
                    DriverIssues::storedStatusesOf(DriverIssues::GROUP_RESOLVED),
                    DriverIssues::storedStatusesOf(DriverIssues::GROUP_CLOSED)
                );
                $query->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', $others));

                return;
            }

            $query->whereIn('status', DriverIssues::storedStatusesOf($group));
        });
    }

    protected function issueResource(Issue $issue)
    {
        return new IssueResource($issue);
    }

    protected function issueResourceCollection($results)
    {
        return IssueResource::collection($results);
    }

    protected function deletedIssueResource(Issue $issue)
    {
        return new DeletedIssue($issue);
    }

    protected function jsonResponse(array $payload, int $status)
    {
        return response()->json($payload, $status);
    }
}
