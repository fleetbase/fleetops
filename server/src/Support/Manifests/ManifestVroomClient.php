<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Orchestration\Engines\VroomOrchestrationEngine;
use Illuminate\Support\Facades\Http;

/**
 * The organisation's VROOM server, for sequencing one manifest.
 *
 * The connection (host, key, endpoint mode, and the host policy for an organisation's
 * own server) is the Orchestrator's VROOM engine's, so both talk to the same server in
 * the same way; this only hands it a ready-made problem.
 */
class ManifestVroomClient extends VroomOrchestrationEngine
{
    public const TIMEOUT = 6;

    public static function forCompany(?string $companyUuid): static
    {
        $client              = new static();
        $client->companyUuid = $companyUuid;

        return $client;
    }

    /**
     * Post a VROOM problem and return VROOM's answer.
     *
     * @throws \RuntimeException when the server is unreachable or answers with an error
     */
    public function solve(array $payload): array
    {
        $url = rtrim($this->resolveVroomBaseUri(), '/');
        if ($this->resolveVroomEndpointMode() !== 'binary') {
            $url .= '/solve';
        }
        if ($apiKey = $this->resolveVroomApiKey()) {
            $url .= '?api_key=' . urlencode($apiKey);
        }

        // A driver is waiting on this: a few seconds, not the Orchestrator's thirty.
        $response = Http::timeout(static::TIMEOUT)->connectTimeout(2)->post($url, $payload);
        if (!$response->successful()) {
            throw new \RuntimeException('VROOM returned HTTP ' . $response->status());
        }
        $result = $response->json();
        if (!is_array($result) || (int) ($result['code'] ?? 0) !== 0) {
            throw new \RuntimeException('VROOM answered with an error: ' . (is_array($result) ? ($result['error'] ?? 'code ' . ($result['code'] ?? '?')) : 'no body'));
        }

        return $result;
    }
}
