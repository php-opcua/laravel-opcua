<?php

declare(strict_types=1);

use PhpOpcua\LaravelOpcua\Tests\Integration\Helpers\TestHelper;
use PhpOpcua\Client\Exception\ServiceException;

beforeAll(fn() => TestHelper::startDaemon());
afterAll(fn() => TestHelper::stopDaemon());

foreach (['direct' => 'createDirectManager', 'managed' => 'createManagedManager'] as $mode => $factory) {

    describe("Historical data access via OpcuaManager ({$mode} mode)", function () use ($factory) {

        it('reads raw historical data', function () use ($factory) {
            $manager = TestHelper::$factory();
            try {
                $client = $manager->connect();
                $nodeId = TestHelper::browseToNode($client, ['TestServer', 'Historical', 'HistoricalCounter']);

                $history = $client->historyReadRaw(
                    $nodeId,
                    new \DateTimeImmutable('-1 hour'),
                    new \DateTimeImmutable('now'),
                );

                expect($history)->not->toBeEmpty();
                expect($history[0]->getValue())->toBeInt();
            } finally {
                TestHelper::safeDisconnect('default', $manager);
            }
        })->group('integration');

        it('historyReadAtTime reports a server that does not support it', function () use ($factory) {
            $manager = TestHelper::$factory();
            try {
                $client = $manager->connect();

                $histNodeId = TestHelper::browseToNode($client, ['TestServer', 'Historical', 'HistoricalCounter']);

                $timestamps = [
                    new \DateTimeImmutable('-30 minutes'),
                    new \DateTimeImmutable('-15 minutes'),
                    new \DateTimeImmutable('now'),
                ];

                expect(fn () => $client->historyReadAtTime($histNodeId, $timestamps))
                    ->toThrow(ServiceException::class, 'BadHistoryOperationUnsupported');
            } finally {
                TestHelper::safeDisconnect('default', $manager);
            }
        })->group('integration');

    })->group('integration');

}
