<?php

declare(strict_types=1);

namespace App\\Sales;

use App\\Routers\\RouterManagementService;
use App\\Routers\\RouterOsApiClient;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class FirstLoginSaleSyncService
{
    public function __construct(
        private readonly PDO $db,
        private readonly RouterManagementService $routers
    ) {
    }

    /**
     * Reconcile router usage counters into first-login sales.
     * This method is intended to be called by the Sync Center worker, not a public request.
     *
     * @return array{observed:int,created:int,already_recorded:int,errors:array<int,array<string,string>>}
     */
    public function syncRouter(int $routerId): array
    {
        $credentials = $this->routers->connectionCredentials($routerId);
        $client = new RouterOsApiClient($credentials['address'], $credentials['port'], $credentials['tls'], 10);
        $users = $client->listUsedDimensiVoucherUsers($credentials['username'], $credentials['password']);
        $sales = new FirstLoginSaleService($this->db);
        $result = ['observed' => count($users), 'created' => 0, 'already_recorded' => 0, 'errors' => []];
        $observedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        foreach ($users as $user) {
            try {
                $record = $sales->recordFirstLogin(
                    $routerId,
                    $user['username'],
                    'router_sync',
                    $observedAt,
                    [
                        'router_comment' => $user['comment'],
                        'router_uptime' => $user['uptime'],
                        'bytes_in' => $user['bytes_in'],
                        'bytes_out' => $user['bytes_out'],
                    ]
                );
                if ($record['created']) $result['created']++;
                else $result['already_recorded']++;
            } catch (\\Throwable $exception) {
                $result['errors'][] = [
                    'username' => $user['username'],
                    'message' => mb_substr($exception->getMessage(), 0, 300),
                ];
            }
        }
        return $result;
    }
}
