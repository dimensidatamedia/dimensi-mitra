<?php

declare(strict_types=1);

namespace App\Routers;

use PDO;
use Throwable;

final class RouterConnectionService
{
    public function __construct(
        private readonly PDO $db,
        private readonly RouterManagementService $routers
    ) {
    }

    public function monitor(int $routerId): array
    {
        try {
            $credentials = $this->routers->connectionCredentials($routerId);
            $client = new RouterOsApiClient(
                $credentials['address'],
                $credentials['port'],
                $credentials['tls'],
                8
            );
            $details = $client->readMonitoringSnapshot($credentials['username'], $credentials['password']);
            $family = RouterOsCompatibility::family($details['resource']['version'] ?? null);
            $detectedFamily = in_array($family, ['v6', 'v7'], true) ? $family : 'unknown';

            $statement = $this->db->prepare(
                'UPDATE routers
                 SET routeros_version = :version,
                     last_connected_at = UTC_TIMESTAMP(),
                     last_connection_error = NULL
                 WHERE id = :id'
            );
            $statement->execute(['version' => $detectedFamily, 'id' => $routerId]);

            $details['version_family'] = $detectedFamily;
            return ['success' => true, 'details' => $details];
        } catch (Throwable $exception) {
            $safeMessage = mb_substr($exception->getMessage(), 0, 500);
            $statement = $this->db->prepare(
                'UPDATE routers SET last_connection_error = :error WHERE id = :id'
            );
            $statement->execute(['error' => $safeMessage, 'id' => $routerId]);
            return ['success' => false, 'message' => $safeMessage];
        }
    }

    public function test(int $routerId): array
    {
        try {
            $credentials = $this->routers->connectionCredentials($routerId);
            $client = new RouterOsApiClient(
                $credentials['address'],
                $credentials['port'],
                $credentials['tls'],
                5
            );
            $details = $client->connect($credentials['username'], $credentials['password']);

            $detectedFamily = in_array($details['version_family'] ?? 'unknown', ['v6', 'v7'], true)
                ? $details['version_family']
                : 'unknown';
            $statement = $this->db->prepare(
                'UPDATE routers
                 SET routeros_version = :version,
                     last_connected_at = UTC_TIMESTAMP(),
                     last_connection_error = NULL
                 WHERE id = :id'
            );
            $statement->execute(['version' => $detectedFamily, 'id' => $routerId]);
            $details['version_family'] = $detectedFamily;

            return ['success' => true, 'details' => $details];
        } catch (Throwable $exception) {
            $safeMessage = mb_substr($exception->getMessage(), 0, 500);
            $statement = $this->db->prepare(
                'UPDATE routers SET last_connection_error = :error WHERE id = :id'
            );
            $statement->execute(['error' => $safeMessage, 'id' => $routerId]);

            return ['success' => false, 'message' => $safeMessage];
        }
    }
}
