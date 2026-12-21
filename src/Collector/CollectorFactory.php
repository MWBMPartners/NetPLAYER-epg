<?php
/**
 * Builds the whole collector from the settings file, the source register and the database
 * (collector design section 2, "bin/collector.php").
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Database\SourceRepository;
use NetPlayerEpg\Epg\AiringRepository;
use NetPlayerEpg\Epg\ChannelPriorityRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Epg\MergeEngine;
use NetPlayerEpg\Epg\ResolvedAiringRepository;
use NetPlayerEpg\Epg\SourceOrder;
use NetPlayerEpg\Providers\RadioDns\RadioDnsProvider;
use Random\Engine\Secure;
use Random\Randomizer;
use RuntimeException;

/**
 * Wiring only; no behaviour of its own. Every outside effect (network, DNS, clock, sleeping, randomness, credentials,
 * alerts, the guide writer and the adapter list) can be replaced, which is how the tests run a whole collector on
 * fakes.
 *
 * Settings (`config/collector.php`, see `config/collector.example.php`):
 * - `contact_url`, `contact_mailbox`: required; the User-Agent refuses the example placeholders.
 * - `register_path`: the source register (default `config/sources/register.json`).
 * - `snapshot_root`: where stored replies go (default `storage/snapshots`, outside `public_html`).
 * - `disabled_providers_file`: the file switch (default `config/disabled-providers.txt`).
 */
final class CollectorFactory
{
    /**
     * @param DatabaseGateway     $gateway     The database.
     * @param array<array-key, mixed> $config  The decoded `config/collector.php`.
     * @param string              $root        The repository root (for the default paths).
     * @param HttpTransport|null  $transport   Replaces the real HTTP transport (tests).
     * @param Resolver|null       $resolver    Replaces the real DNS lookup (tests).
     * @param MilliClock|null     $clock       Replaces the real clock (tests).
     * @param Sleeper|null        $sleeper     Replaces the real sleeper (tests).
     * @param Randomizer|null     $random      Replaces the secure randomness (tests).
     * @param CredentialSource|null $credentials Replaces the empty credential source.
     * @param AlertSink|null      $alerts      Replaces the audit-only alert sink.
     * @param GuideWriter|null    $writer      Replaces the merge engine (tests).
     * @param list<Provider>|null $providers   Replaces the built-in adapter list (tests).
     * @param int|null            $jitterMaxMs Replaces the start-up wait (0 turns it off).
     * @param string|null         $workerId    Replaces the generated worker id.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly array $config, // settings file
        private readonly string $root, // repository root
        private readonly ?HttpTransport $transport = null, // HTTP
        private readonly ?Resolver $resolver = null, // DNS
        private readonly ?MilliClock $clock = null, // time
        private readonly ?Sleeper $sleeper = null, // waiting
        private readonly ?Randomizer $random = null, // randomness
        private readonly ?CredentialSource $credentials = null, // secrets
        private readonly ?AlertSink $alerts = null, // alerts
        private readonly ?GuideWriter $writer = null, // guide writer
        private readonly ?array $providers = null, // adapters
        private readonly ?int $jitterMaxMs = null, // start-up wait
        private readonly ?string $workerId = null // worker id
    ) {
    }

    /**
     * @return CollectorServices The built parts.
     * @throws InvalidArgumentException When the settings are missing, or hold the example placeholders.
     * @throws RuntimeException         When the register cannot be read.
     */
    public function build(): CollectorServices
    {
        $clock = $this->clock;
        if ($clock === null) {
            $clock = new SystemMilliClock();
        }
        $sleeper = $this->sleeper;
        if ($sleeper === null) {
            $sleeper = new SystemSleeper();
        }
        $random = $this->random;
        if ($random === null) {
            $random = new Randomizer(new Secure());
        }
        $alerts = $this->alerts;
        if ($alerts === null) {
            $alerts = new NullAlertSink();
        }
        $credentials = $this->credentials;
        if ($credentials === null) {
            $credentials = new NoCredentials();
        }
        $transport = $this->transport;
        if ($transport === null) {
            $transport = new CurlTransport();
        }
        $resolver = $this->resolver;
        if ($resolver === null) {
            $resolver = new SystemResolver();
        }
        // The User-Agent refuses placeholders and personal addresses, so a half-set-up install cannot send a request.
        $userAgent = new UserAgent($this->text('contact_url'), $this->text('contact_mailbox'));
        $register = $this->readRegister();
        $settings = new SettingsRepository($this->gateway, $clock);
        // Every credential value the source holds is hidden wherever it appears in stored or logged text (#103).
        // With the empty source (until the secrets store exists, #22 and #61) the list is empty.
        $redactor = new Redactor();
        foreach ($credentials->knownSecretValues() as $secretValue) {
            $redactor->addSecret($secretValue);
        }
        // Providers and the gates they must pass.
        $providers = $this->providers;
        if ($providers === null) {
            $providers = [new RadioDnsProvider($this->registeredHosts($register, 'radioplayer-radiodns'))];
        }
        $registry = new ProviderRegistry($providers);
        $catalog = ProviderCatalog::fromRegister($register, $this->sourceIds(), $registry->codes());
        // The politeness machinery (design section 1).
        $state = new SourceStateStore($this->gateway, $clock);
        $bucket = new TokenBucket($this->gateway, $state);
        $breaker = new CircuitBreaker($this->gateway, $state, $clock);
        $throttle = new SourceThrottle($state, $bucket);
        $cache = new HttpCache($this->gateway);
        $switch = new ProviderSwitch($this->gateway, $this->switchFile(), $catalog->signedOffCodes());
        $fetcher = new PoliteFetcher(
            new SafeHttpClient($transport, $resolver, $clock, $userAgent, $redactor, $credentials),
            $clock,
            $sleeper,
            $redactor,
            $settings,
            $switch,
            $breaker,
            $throttle,
            $bucket,
            new Pacer($this->gateway, $clock, $random),
            new RobotsPolicy($this->gateway, $settings, $clock),
            $cache,
            new ProviderIncidents($this->gateway, $clock, $alerts)
        );
        // Storage, queue, guide.
        $store = new SnapshotStore($this->gateway, $clock, $settings, $redactor, $this->snapshotRoot());
        $queue = new JobQueue($this->gateway, $settings);
        $catalogOfFields = new FieldCatalog();
        $writer = $this->writer;
        if ($writer === null) {
            $writer = $this->mergeEngine($clock, $settings, $catalogOfFields);
        }
        $mappings = new ChannelMappingLookup($this->gateway);
        $ingestor = new DayIngestor(new ParsedDayValidator($catalogOfFields), $writer, $this->gateway, $settings, $redactor);
        $runner = new StepRunner($fetcher, $store, $cache, $clock);
        $fetchState = new FetchStateStore($this->gateway);
        $finder = new GapFinder($this->gateway, $queue, $settings, $registry, new ResolvedAiringRepository($this->gateway, $clock));
        $handlers = [
            JobSpec::KIND_FETCH_DAY => new DayFetchHandler($catalog, $registry, $mappings, $runner, $ingestor, $store, $fetchState, $breaker, $clock, $redactor),
            JobSpec::KIND_DISCOVER => new DiscoveryHandler($catalog, $registry, $mappings, $runner, new ChannelSourceMapRepository($this->gateway, $clock), $this->gateway, $store, $breaker, $clock, $redactor),
            JobSpec::KIND_GAP_SCAN => new GapScanHandler($finder, $clock),
        ];
        $allowed = new AllowedSources($this->gateway, $catalog, $switch, $breaker, $throttle);
        $lock = new WorkerLock($this->gateway);
        $planner = new RefreshPlanner($this->gateway, $queue, $settings, $registry, $catalog, $fetchState, $lock, $random);
        $jitter = $this->jitterMaxMs;
        if ($jitter === null) {
            $jitter = Worker::JITTER_MAX_MS;
        }
        $worker = new Worker($queue, $lock, $allowed, $planner, $store, $settings, $clock, $sleeper, $random, $redactor, $handlers, $this->workerId(), $jitter);
        $replayer = new Replayer($store, new DaySnapshotIngester($this->gateway, $store, $registry, $mappings, $ingestor));
        return new CollectorServices($this->gateway, $worker, $queue, $catalog, $allowed, $replayer, $clock, $redactor);
    }

    /**
     * @param MilliClock         $clock    Time.
     * @param SettingsRepository $settings Settings.
     * @param FieldCatalog       $fields   The field catalog.
     * @return GuideWriter The merge engine.
     */
    private function mergeEngine(MilliClock $clock, SettingsRepository $settings, FieldCatalog $fields): GuideWriter
    {
        $sources = new SourceRepository($this->gateway);
        $order = new SourceOrder(
            $sources,
            new ChannelPriorityRepository($this->gateway, $clock, $fields),
            new ChannelSourceMapRepository($this->gateway, $clock),
            $fields
        );
        return new MergeEngine(
            $this->gateway,
            $clock,
            new AiringRepository($this->gateway, $clock, $fields),
            new ResolvedAiringRepository($this->gateway, $clock),
            $order,
            $sources,
            $settings,
            $fields
        );
    }

    /**
     * @param string $key A required text setting.
     * @return string Its value.
     * @throws InvalidArgumentException When it is missing or not text.
     */
    private function text(string $key): string
    {
        if (!isset($this->config[$key]) || !is_string($this->config[$key]) || $this->config[$key] === '') {
            throw new InvalidArgumentException('The collector setting "' . $key . '" is missing.');
        }
        return $this->config[$key];
    }

    /**
     * @param string $key     An optional text setting.
     * @param string $default Used when it is not set.
     * @return string The value.
     */
    private function optionalText(string $key, string $default): string
    {
        if (isset($this->config[$key]) && is_string($this->config[$key]) && $this->config[$key] !== '') {
            return $this->config[$key];
        }
        return $default;
    }

    /**
     * @return mixed The decoded register.
     * @throws RuntimeException When the file cannot be read or is not JSON.
     */
    private function readRegister(): mixed
    {
        $default = $this->root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'sources' . DIRECTORY_SEPARATOR . 'register.json';
        $path = $this->optionalText('register_path', $default);
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new RuntimeException('The source register cannot be read.');
        }
        $decoded = json_decode($text, true);
        if ($decoded === null) {
            throw new RuntimeException('The source register is not valid JSON.');
        }
        return $decoded;
    }

    /**
     * @param mixed  $register The decoded register.
     * @param string $code     A provider code.
     * @return list<string> The hosts that provider lists.
     */
    private function registeredHosts(mixed $register, string $code): array
    {
        if (!is_array($register) || !isset($register['sources']) || !is_array($register['sources'])) {
            return [];
        }
        foreach ($register['sources'] as $entry) {
            if (is_array($entry) && isset($entry['id']) && $entry['id'] === $code && isset($entry['hosts']) && is_array($entry['hosts'])) {
                $hosts = [];
                foreach ($entry['hosts'] as $host) {
                    if (is_string($host)) {
                        $hosts[] = $host;
                    }
                }
                return $hosts;
            }
        }
        return [];
    }

    /**
     * @return array<string, int> `sources.code` => `sources.id`.
     */
    private function sourceIds(): array
    {
        $ids = [];
        foreach ($this->gateway->fetchAll('SELECT `id`, `code` FROM `sources`') as $row) {
            $ids[(string) $row['code']] = (int) $row['id'];
        }
        return $ids;
    }

    /**
     * @return string The snapshot folder (kept outside `public_html`, rule A20).
     */
    private function snapshotRoot(): string
    {
        return $this->optionalText('snapshot_root', $this->root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'snapshots');
    }

    /**
     * @return string The file switch path.
     */
    private function switchFile(): string
    {
        return $this->optionalText('disabled_providers_file', $this->root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'disabled-providers.txt');
    }

    /**
     * @return string A worker id of 1 to 64 printable characters: the host, the process id and a random suffix.
     */
    private function workerId(): string
    {
        if ($this->workerId !== null) {
            return $this->workerId;
        }
        $host = gethostname();
        if ($host === false) {
            $host = 'host';
        }
        $host = preg_replace('/[^A-Za-z0-9.-]/', '-', $host);
        if ($host === null || $host === '') {
            $host = 'host';
        }
        $host = substr($host, 0, 40);
        return $host . '-' . getmypid() . '-' . bin2hex(random_bytes(3));
    }
}
