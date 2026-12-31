<?php

declare(strict_types=1);

use PhpOpcua\Client\OpcUaClientInterface;
use PhpOpcua\LaravelOpcua\Facades\Opcua;
use PhpOpcua\LaravelOpcua\OpcuaManager;

describe('Opcua Facade', function () {

    it('resolves to OpcuaManager class', function () {
        $accessor = (new ReflectionMethod(Opcua::class, 'getFacadeAccessor'))->invoke(null);

        expect($accessor)->toBe(OpcuaManager::class);
    });

    it('documents every method of the client and of the manager, with classes that exist', function () {
        $facade = new ReflectionClass(Opcua::class);
        preg_match_all('/@method static (\S+) (\w+)\(/', $facade->getDocComment(), $matches);
        $public = static fn (string $class): array => array_filter(
            array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC)),
            static fn (string $name): bool => !str_starts_with($name, '__'),
        );

        expect(array_values(array_diff([...$public(OpcUaClientInterface::class), ...$public(OpcuaManager::class)], $matches[2])))->toBe([]);

        preg_match_all('/^use ([\w\\\\]+);/m', file_get_contents($facade->getFileName()), $imports);
        foreach ($imports[1] as $import) {
            expect(class_exists($import) || interface_exists($import))->toBeTrue($import);
        }
    });
});
