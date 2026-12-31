<?php

declare(strict_types=1);

use PhpOpcua\Client\Client;
use PhpOpcua\LaravelOpcua\OpcuaManager;
use PhpOpcua\LaravelOpcua\Tests\Integration\Helpers\TestHelper;
use PhpOpcua\SessionManager\Client\ManagedClient;
use PhpOpcua\SessionManager\Client\SocketConnection;

beforeAll(fn () => TestHelper::startDaemon());
afterAll(fn () => TestHelper::stopDaemon());

describe('Session manager', function () {

    it('serves the default connection without an explicit connect()', function () {
        $manager = TestHelper::createManagedManager();
        try {
            expect($manager->isSessionManagerRunning())->toBeTrue();
            expect($manager->read('i=2259')->getValue())->toBe(0);
            expect($manager->connection())->toBeInstanceOf(ManagedClient::class);
        } finally {
            $manager->disconnectAll();
        }
    })->group('integration');

    it('connect() opens again a session the daemon has closed', function () {
        $manager = TestHelper::createManagedManager();
        try {
            $client = $manager->connection();
            SocketConnection::send(TestHelper::SOCKET_PATH, ['command' => 'close', 'sessionId' => $client->getSessionId()]);

            expect($manager->connect()->read('i=2259')->getValue())->toBe(0);
        } finally {
            $manager->disconnectAll();
        }
    })->group('integration');

    it('gives way to direct connections when it was killed', function () {
        $path = sys_get_temp_dir() . '/opcua-killed-' . uniqid() . '.sock';
        fclose(stream_socket_server('unix://' . $path));
        file_exists($path) || touch($path);

        $manager = new OpcuaManager([
            'session_manager' => ['enabled' => true, 'socket_path' => $path],
            'connections' => ['default' => ['endpoint' => TestHelper::ENDPOINT_NO_SECURITY]],
        ]);
        try {
            expect($manager->isSessionManagerRunning())->toBeFalse();
            expect($manager->read('i=2259')->getValue())->toBe(0);
            expect($manager->connection())->toBeInstanceOf(Client::class);
        } finally {
            $manager->disconnectAll();
            unlink($path);
        }
    })->group('integration');
});
