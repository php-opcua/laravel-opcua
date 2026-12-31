<?php

declare(strict_types=1);

namespace PhpOpcua\LaravelOpcua;

use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\ClientBuilderInterface;
use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\OpcUaClientInterface;
use PhpOpcua\Client\Module\ContinuationLimit;
use PhpOpcua\Client\Security\SecurityMode;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\TrustStore\FileTrustStore;
use PhpOpcua\Client\TrustStore\TrustPolicy;
use PhpOpcua\SessionManager\Client\ManagedClient;
use PhpOpcua\LaravelOpcua\Logging\TimestampedLogger;
use PhpOpcua\SessionManager\Ipc\TransportFactory;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Console\Logger\ConsoleLogger;
use SensitiveParameter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Manages OPC UA client connections within a Laravel application.
 *
 * @see OpcUaClientInterface
 */
class OpcuaManager
{
    /** ENOENT, and ECONNREFUSED on macOS, Linux and Windows. */
    private const NOBODY_LISTENS = [2, 61, 111, 10061];

    /** @var array<string, OpcUaClientInterface> */
    protected array $connections = [];

    /** @var array<string, string> Endpoints of the connections opened with connectTo(). */
    protected array $adHocEndpoints = [];

    /** Runtime override applied via setLogger(); takes precedence over per-connection config. */
    protected ?LoggerInterface $runtimeLogger = null;

    /**
     * @param array $config
     * @param ?LoggerInterface $defaultLogger
     * @param ?CacheInterface $defaultCache
     * @param ?EventDispatcherInterface $defaultEventDispatcher
     * @param ?\Closure(string): ?LoggerInterface $loggerResolver Resolves a log channel name to a logger instance. Used to honour the per-connection 'log_channel' config key without needing a Facade in config files.
     */
    public function __construct(
        #[SensitiveParameter]
        protected array $config,
        protected ?LoggerInterface $defaultLogger = null,
        protected ?CacheInterface $defaultCache = null,
        protected ?EventDispatcherInterface $defaultEventDispatcher = null,
        protected ?\Closure $loggerResolver = null,
    ) {}

    /**
     * Resolve the logger to apply for a given connection config.
     *
     * Priority:
     *   1. Runtime override set via setLogger() / useConsoleLogger()
     *   2. $config['logger'] (LoggerInterface instance)
     *   3. $config['log_channel'] (string, resolved via the loggerResolver)
     *   4. The default logger injected at construction
     *
     * @param array $config
     * @return ?LoggerInterface
     */
    protected function resolveLogger(#[SensitiveParameter] array $config): ?LoggerInterface
    {
        if ($this->runtimeLogger !== null) {
            return $this->runtimeLogger;
        }

        if (isset($config['logger']) && $config['logger'] instanceof LoggerInterface) {
            return $config['logger'];
        }

        if (!empty($config['log_channel']) && is_string($config['log_channel']) && $this->loggerResolver !== null) {
            $resolved = ($this->loggerResolver)($config['log_channel']);
            if ($resolved instanceof LoggerInterface) {
                return $resolved;
            }
        }

        return $this->defaultLogger;
    }

    /**
     * Set a logger at runtime.
     *
     * @param LoggerInterface $logger
     * @return $this
     */
    public function setLogger(LoggerInterface $logger): self
    {
        $this->runtimeLogger = $logger;

        foreach ($this->connections as $client) {
            if (method_exists($client, 'setLogger')) {
                $client->setLogger($logger);
            }
        }

        return $this;
    }

    /**
     * Convenience: attach a Symfony ConsoleLogger that respects the command's
     * verbosity flags (-v, -vv, -vvv). Applies to all current and future
     * connections.
     *
     * Default mapping (Symfony ConsoleLogger):
     *   error/warning     → always shown
     *   notice            → -v
     *   info              → -vv
     *   debug             → -vvv
     *
     * By default each line is prefixed with a millisecond-precision timestamp.
     * Pass $dateFormat = null to disable, or any DateTime format to customize.
     *
     * @param OutputInterface $output
     * @param array<string,int> $verbosityMap
     * @param array<string,string> $formatLevelMap
     * @param ?string $dateFormat DateTime format for the timestamp prefix, or null to disable.
     * @return $this
     */
    public function useConsoleLogger(
        OutputInterface $output,
        array $verbosityMap = [],
        array $formatLevelMap = [],
        ?string $dateFormat = 'Y-m-d H:i:s.v',
    ): self {
        if (!class_exists(ConsoleLogger::class)) {
            throw new \RuntimeException('Symfony ConsoleLogger is not available. Install symfony/console.');
        }

        $logger = new ConsoleLogger($output, $verbosityMap, $formatLevelMap);

        if ($dateFormat !== null) {
            $logger = new TimestampedLogger($logger, $dateFormat);
        }

        return $this->setLogger($logger);
    }

    /**
     * Get the runtime logger override, if any.
     *
     * @return ?LoggerInterface
     */
    public function getLogger(): ?LoggerInterface
    {
        return $this->runtimeLogger;
    }

    /**
     * Get an OPC UA client connection by name.
     *
     * The client is connected to the configured endpoint, directly or through the daemon,
     * the first time the connection is requested.
     *
     * @param ?string $name
     * @return OpcUaClientInterface
     */
    public function connection(?string $name = null): OpcUaClientInterface
    {
        $name ??= $this->getDefaultConnection();

        if (!isset($this->connections[$name])) {
            $this->connections[$name] = $this->makeConnection($name);
        }

        return $this->connections[$name];
    }

    /**
     * Get the default connection name.
     *
     * @return string
     */
    public function getDefaultConnection(): string
    {
        return $this->config['default'] ?? 'default';
    }

    /**
     * Create a new connection instance.
     *
     * Configures a ManagedClient or a ClientBuilder and connects it to the configured endpoint.
     *
     * @param string $name
     * @return OpcUaClientInterface
     *
     * @throws \InvalidArgumentException
     */
    protected function makeConnection(string $name): OpcUaClientInterface
    {
        $connectionConfig = $this->config['connections'][$name] ?? null;

        if ($connectionConfig === null) {
            throw new \InvalidArgumentException("OPC UA connection [{$name}] is not configured.");
        }

        $smConfig = $this->config['session_manager'] ?? [];

        if ($this->shouldUseSessionManager($smConfig)) {
            $client = $this->createManagedClient($smConfig);
            $this->configureManagedClient($client, $connectionConfig);
            $client->connect($connectionConfig['endpoint']);
            return $client;
        }

        $builder = $this->createBuilder();
        $this->configureBuilder($builder, $connectionConfig);
        return $builder->connect($connectionConfig['endpoint']);
    }

    /**
     * Create a ManagedClient instance for daemon-proxied connections.
     *
     * @param array $smConfig
     * @return ManagedClient
     */
    protected function createManagedClient(#[SensitiveParameter] array $smConfig): ManagedClient
    {
        return new ManagedClient(
            socketPath: $smConfig['socket_path'],
            timeout: 30.0,
            authToken: $smConfig['auth_token'] ?? null,
        );
    }

    /**
     * Create a ClientBuilder instance for direct connections.
     *
     * @return ClientBuilderInterface
     */
    protected function createBuilder(): ClientBuilderInterface
    {
        return ClientBuilder::create();
    }

    /**
     * Determine if the session manager daemon is available and should be used.
     *
     * @param array $smConfig
     * @return bool
     */
    protected function shouldUseSessionManager(#[SensitiveParameter] array $smConfig): bool
    {
        if (!($smConfig['enabled'] ?? true)) {
            return false;
        }

        $endpoint = $smConfig['socket_path'] ?? null;

        return $endpoint !== null && $this->isDaemonListening($endpoint);
    }

    /**
     * Tell whether a daemon accepts connections on the endpoint.
     *
     * A daemon that was killed leaves its socket file behind, so the file alone proves nothing.
     * A socket that exists but cannot be opened for another reason, such as its permissions,
     * counts as a running daemon: the first call then reports the actual problem.
     *
     * @param string $endpoint
     * @return bool
     */
    protected function isDaemonListening(string $endpoint): bool
    {
        $unixPath = TransportFactory::toUnixPath($endpoint);

        if ($unixPath !== null && !file_exists($unixPath)) {
            return false;
        }

        $socket = @stream_socket_client($unixPath !== null ? 'unix://' . $unixPath : $endpoint, $errorCode, $errorMessage, 1.0);
        if ($socket !== false) {
            fclose($socket);

            return true;
        }

        if ($unixPath !== null && !in_array($errorCode, self::NOBODY_LISTENS, true)) {
            return true;
        }

        ($this->runtimeLogger ?? $this->defaultLogger)?->notice(
            'The OPC UA session manager does not answer on {endpoint}: using direct connections',
            ['endpoint' => $endpoint],
        );

        return false;
    }

    /**
     * Apply connection configuration to a ClientBuilder for direct mode.
     *
     * @param ClientBuilderInterface $builder
     * @param array $config
     * @return void
     */
    protected function configureBuilder(ClientBuilderInterface $builder, #[SensitiveParameter] array $config): void
    {
        if (!empty($config['security_policy'])) {
            $policy = SecurityPolicy::from(
                $this->resolveSecurityPolicyUri($config['security_policy'])
            );
            $builder->setSecurityPolicy($policy);
        }

        if (!empty($config['security_mode'])) {
            $mode = $this->resolveSecurityMode($config['security_mode']);
            $builder->setSecurityMode($mode);
        }

        if (!empty($config['username'])) {
            $builder->setUserCredentials($config['username'], $config['password'] ?? '');
        }

        if (!empty($config['client_certificate']) && !empty($config['client_key'])) {
            $builder->setClientCertificate(
                $config['client_certificate'],
                $config['client_key'],
                $config['ca_certificate'] ?? null,
            );
        }

        if (!empty($config['user_certificate']) && !empty($config['user_key'])) {
            $builder->setUserCertificate(
                $config['user_certificate'],
                $config['user_key'],
            );
        }

        if (isset($config['timeout']) && $config['timeout'] !== null) {
            $builder->setTimeout((float) $config['timeout']);
        }

        if (isset($config['auto_retry']) && $config['auto_retry'] !== null) {
            $builder->setAutoRetry((int) $config['auto_retry']);
        }

        if (isset($config['batch_size']) && $config['batch_size'] !== null) {
            $builder->setBatchSize((int) $config['batch_size']);
        }

        if (isset($config['browse_max_depth']) && $config['browse_max_depth'] !== null) {
            $builder->setDefaultBrowseMaxDepth((int) $config['browse_max_depth']);
        }

        $logger = $this->resolveLogger($config);
        if ($logger !== null) {
            $builder->setLogger($logger);
        }

        if (array_key_exists('cache', $config)) {
            if ($config['cache'] instanceof CacheInterface) {
                $builder->setCache($config['cache']);
            } elseif ($config['cache'] === null) {
                $builder->setCache(null);
            }
        } elseif ($this->defaultCache !== null) {
            $builder->setCache($this->defaultCache);
        }

        if (isset($config['event_dispatcher']) && $config['event_dispatcher'] instanceof EventDispatcherInterface) {
            $builder->setEventDispatcher($config['event_dispatcher']);
        } elseif ($this->defaultEventDispatcher !== null) {
            $builder->setEventDispatcher($this->defaultEventDispatcher);
        }

        if (!empty($config['trust_store_path'])) {
            $builder->setTrustStore(new FileTrustStore($config['trust_store_path']));
        }

        if (isset($config['trust_policy']) && $config['trust_policy'] !== null) {
            $builder->setTrustPolicy($this->resolveTrustPolicy($config['trust_policy']));
        }

        if (!empty($config['auto_accept'])) {
            $builder->autoAccept(true, $config['auto_accept_force'] ?? false);
        }

        if (isset($config['auto_detect_write_type']) && $config['auto_detect_write_type'] !== null) {
            $builder->setAutoDetectWriteType((bool) $config['auto_detect_write_type']);
        }

        if (isset($config['read_metadata_cache']) && $config['read_metadata_cache'] !== null) {
            $builder->setReadMetadataCache((bool) $config['read_metadata_cache']);
        }

        $this->applySessionOptions($builder, $config);
    }

    /**
     * Apply connection configuration to a ManagedClient for managed mode.
     *
     * @param ManagedClient $client
     * @param array $config
     * @return void
     */
    protected function configureManagedClient(ManagedClient $client, #[SensitiveParameter] array $config): void
    {
        if (!empty($config['security_policy'])) {
            $policy = SecurityPolicy::from(
                $this->resolveSecurityPolicyUri($config['security_policy'])
            );
            $client->setSecurityPolicy($policy);
        }

        if (!empty($config['security_mode'])) {
            $mode = $this->resolveSecurityMode($config['security_mode']);
            $client->setSecurityMode($mode);
        }

        if (!empty($config['username'])) {
            $client->setUserCredentials($config['username'], $config['password'] ?? '');
        }

        if (!empty($config['client_certificate']) && !empty($config['client_key'])) {
            $client->setClientCertificate(
                $config['client_certificate'],
                $config['client_key'],
                $config['ca_certificate'] ?? null,
            );
        }

        if (!empty($config['user_certificate']) && !empty($config['user_key'])) {
            $client->setUserCertificate(
                $config['user_certificate'],
                $config['user_key'],
            );
        }

        if (isset($config['timeout']) && $config['timeout'] !== null) {
            $client->setTimeout((float) $config['timeout']);
        }

        if (isset($config['auto_retry']) && $config['auto_retry'] !== null) {
            $client->setAutoRetry((int) $config['auto_retry']);
        }

        if (isset($config['batch_size']) && $config['batch_size'] !== null) {
            $client->setBatchSize((int) $config['batch_size']);
        }

        if (isset($config['browse_max_depth']) && $config['browse_max_depth'] !== null) {
            $client->setDefaultBrowseMaxDepth((int) $config['browse_max_depth']);
        }

        $logger = $this->resolveLogger($config);
        if ($logger !== null) {
            $client->setLogger($logger);
        }

        if (array_key_exists('cache', $config)) {
            if ($config['cache'] instanceof CacheInterface) {
                $client->setCache($config['cache']);
            } elseif ($config['cache'] === null) {
                $client->setCache(null);
            }
        } elseif ($this->defaultCache !== null) {
            $client->setCache($this->defaultCache);
        }

        if (isset($config['event_dispatcher']) && $config['event_dispatcher'] instanceof EventDispatcherInterface) {
            $client->setEventDispatcher($config['event_dispatcher']);
        } elseif ($this->defaultEventDispatcher !== null) {
            $client->setEventDispatcher($this->defaultEventDispatcher);
        }

        if (!empty($config['trust_store_path'])) {
            $client->setTrustStorePath($config['trust_store_path']);
        }

        if (isset($config['trust_policy']) && $config['trust_policy'] !== null) {
            $client->setTrustPolicy($this->resolveTrustPolicy($config['trust_policy']));
        }

        if (!empty($config['auto_accept'])) {
            $client->autoAccept(true, $config['auto_accept_force'] ?? false);
        }

        if (isset($config['auto_detect_write_type']) && $config['auto_detect_write_type'] !== null) {
            $client->setAutoDetectWriteType((bool) $config['auto_detect_write_type']);
        }

        if (isset($config['read_metadata_cache']) && $config['read_metadata_cache'] !== null) {
            $client->setReadMetadataCache((bool) $config['read_metadata_cache']);
        }

        $this->applySessionOptions($client, $config);
    }

    /**
     * Apply the options that ClientBuilder and ManagedClient share under the same names.
     *
     * @param ClientBuilderInterface|ManagedClient $target
     * @param array $config
     * @return void
     */
    private function applySessionOptions(ClientBuilderInterface|ManagedClient $target, #[SensitiveParameter] array $config): void
    {
        // An empty variable in .env means "not set", not 0.
        $config = array_filter($config, static fn (mixed $value): bool => $value !== null && $value !== '');

        if (isset($config['session_timeout'])) {
            $target->setSessionTimeout((float) $config['session_timeout']);
        }

        if (isset($config['verify_application_uri'])) {
            $target->verifyApplicationUri((bool) $config['verify_application_uri']);
        }

        if (isset($config['recreate_expired_session'])) {
            $target->setRecreateExpiredSession((bool) $config['recreate_expired_session']);
        }

        if (isset($config['renew_security_token'])) {
            $target->setRenewSecurityToken((bool) $config['renew_security_token']);
        }

        if (isset($config['reactivate_session'])) {
            $target->setReactivateSession((bool) $config['reactivate_session']);
        }

        if (isset($config['read_retries']) || isset($config['write_retries']) || isset($config['call_retries'])) {
            $target->setOperationRetries(
                isset($config['read_retries']) ? (int) $config['read_retries'] : null,
                isset($config['write_retries']) ? (int) $config['write_retries'] : null,
                isset($config['call_retries']) ? (int) $config['call_retries'] : null,
            );
        }

        if (isset($config['max_message_size'])) {
            $target->setMaxMessageSize((int) $config['max_message_size']);
        }

        if (isset($config['max_pages']) || isset($config['max_empty_pages'])) {
            $target->setMaxPages(
                (int) ($config['max_pages'] ?? ContinuationLimit::MAX_PAGES),
                (int) ($config['max_empty_pages'] ?? ContinuationLimit::MAX_EMPTY_PAGES),
            );
        }
    }

    /**
     * Resolve a security policy name or URI to the full URI.
     *
     * @param string $policy
     * @return string
     */
    protected function resolveSecurityPolicyUri(string $policy): string
    {
        $map = [
            'None' => SecurityPolicy::None->value,
            'Basic128Rsa15' => SecurityPolicy::Basic128Rsa15->value,
            'Basic256' => SecurityPolicy::Basic256->value,
            'Basic256Sha256' => SecurityPolicy::Basic256Sha256->value,
            'Aes128Sha256RsaOaep' => SecurityPolicy::Aes128Sha256RsaOaep->value,
            'Aes256Sha256RsaPss' => SecurityPolicy::Aes256Sha256RsaPss->value,
            'ECC_nistP256' => SecurityPolicy::EccNistP256->value,
            'ECC_nistP384' => SecurityPolicy::EccNistP384->value,
            'ECC_brainpoolP256r1' => SecurityPolicy::EccBrainpoolP256r1->value,
            'ECC_brainpoolP384r1' => SecurityPolicy::EccBrainpoolP384r1->value,
        ];

        return $map[$policy] ?? $policy;
    }

    /**
     * Resolve a security mode name or int to a SecurityMode enum.
     *
     * @param string|int $mode
     * @return SecurityMode
     */
    protected function resolveSecurityMode(string|int $mode): SecurityMode
    {
        if (is_int($mode)) {
            return SecurityMode::from($mode);
        }

        return match ($mode) {
            'None' => SecurityMode::None,
            'Sign' => SecurityMode::Sign,
            'SignAndEncrypt' => SecurityMode::SignAndEncrypt,
            default => SecurityMode::from((int) $mode),
        };
    }

    /**
     * Resolve a trust policy name to a TrustPolicy enum.
     *
     * @param string $policy
     * @return TrustPolicy
     */
    protected function resolveTrustPolicy(string $policy): TrustPolicy
    {
        return match ($policy) {
            'fingerprint' => TrustPolicy::Fingerprint,
            'fingerprint+expiry' => TrustPolicy::FingerprintAndExpiry,
            'full' => TrustPolicy::Full,
            default => TrustPolicy::from($policy),
        };
    }

    /**
     * Create a client for an arbitrary endpoint not defined in config.
     *
     * The client is created, configured, connected, and tracked internally
     * so it can be retrieved later by name or cleaned up with disconnectAll().
     *
     * @param string $endpointUrl  The OPC UA endpoint URL (e.g. opc.tcp://host:4840)
     * @param array  $config       Optional connection config (same keys as a connection entry)
     * @param string|null $as      Optional name to store the connection under for later retrieval
     * @return OpcUaClientInterface
     */
    public function connectTo(string $endpointUrl, #[SensitiveParameter] array $config = [], ?string $as = null): OpcUaClientInterface
    {
        $smConfig = $this->config['session_manager'] ?? [];
        $name = $as ?? 'ad-hoc:' . $endpointUrl;

        if ($this->shouldUseSessionManager($smConfig)) {
            $client = $this->createManagedClient($smConfig);
            $this->configureManagedClient($client, $config);
            $client->connect($endpointUrl);
            $this->connections[$name] = $client;
            $this->adHocEndpoints[$name] = $endpointUrl;
            return $client;
        }

        $builder = $this->createBuilder();
        $this->configureBuilder($builder, $config);
        $client = $builder->connect($endpointUrl);
        $this->connections[$name] = $client;
        return $client;
    }

    /**
     * Connect a named connection to its endpoint.
     *
     * Equivalent to connection(), except that a session the daemon has closed in the meantime is opened again.
     *
     * @param ?string $name
     * @return OpcUaClientInterface
     */
    public function connect(?string $name = null): OpcUaClientInterface
    {
        $name ??= $this->getDefaultConnection();
        $client = $this->connection($name);

        if ($client instanceof ManagedClient && !$this->hasLiveSession($client)) {
            $client->connect($this->adHocEndpoints[$name] ?? $this->config['connections'][$name]['endpoint']);
        }

        return $client;
    }

    /**
     * @param ManagedClient $client
     * @return bool False also when the daemon no longer knows the session.
     */
    private function hasLiveSession(ManagedClient $client): bool
    {
        try {
            return $client->isConnected();
        } catch (ConnectionException) {
            return false;
        }
    }

    /**
     * Disconnect a named connection.
     *
     * @param ?string $name
     * @return void
     */
    public function disconnect(?string $name = null): void
    {
        $name ??= $this->getDefaultConnection();

        if (isset($this->connections[$name])) {
            $client = $this->connections[$name];
            unset($this->connections[$name], $this->adHocEndpoints[$name]);
            $client->disconnect();
        }
    }

    /**
     * Disconnect all connections.
     *
     * Every connection is closed even if one of them fails. The first error is raised at the end.
     *
     * @return void
     */
    public function disconnectAll(): void
    {
        $firstError = null;

        foreach (array_keys($this->connections) as $name) {
            try {
                $this->disconnect((string) $name);
            } catch (\Throwable $e) {
                $firstError ??= $e;
            }
        }

        if ($firstError !== null) {
            throw $firstError;
        }
    }

    /**
     * Check if the session manager daemon is currently running.
     *
     * @return bool
     */
    public function isSessionManagerRunning(): bool
    {
        $endpoint = $this->config['session_manager']['socket_path'] ?? null;

        return $endpoint !== null && $this->isDaemonListening($endpoint);
    }

    /**
     * Dynamically proxy methods to the default connection.
     *
     * @param string $method
     * @param array $parameters
     * @return mixed
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->connection()->$method(...$parameters);
    }
}
