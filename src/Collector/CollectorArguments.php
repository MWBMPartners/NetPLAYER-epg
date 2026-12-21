<?php
/**
 * The command line of `bin/collector.php`, checked (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Parses the words after the script name. Nothing here reads a file or a secret.
 *
 * Commands:
 * - `run [--quiet] [--no-jitter]`: one time-boxed worker run (this is what cron calls).
 * - `status`: providers, queue and dead letters.
 * - `enqueue --source=CODE [--kind=fetch_day|discover|gap_scan] [--channel=CODE] [--day=YYYY-MM-DD] [--by=LABEL]`:
 *   "run now": queues one job at the top priority. It obeys the same pacing as everything else.
 * - `replay --snapshot=ID`: re-process one stored reply, with no network.
 * Every command also accepts `--config=PATH` and `--db-config=PATH` (settings files other than the defaults).
 */
final readonly class CollectorArguments
{
    /**
     * @param string               $command The command word.
     * @param array<string, string> $options Options that have a value, by name (without the dashes).
     * @param array<string, bool>  $flags   Options without a value, by name.
     */
    private function __construct(
        public string $command, // command
        public array $options, // valued options
        public array $flags // flags
    ) {
    }

    /**
     * @param list<string> $words The words after the script name.
     * @return self The checked arguments.
     * @throws InvalidArgumentException When the words are not a valid command line.
     */
    public static function parse(array $words): self
    {
        $allowed = [
            'run' => ['values' => ['config', 'db-config'], 'flags' => ['quiet', 'no-jitter']],
            'status' => ['values' => ['config', 'db-config'], 'flags' => []],
            'enqueue' => ['values' => ['config', 'db-config', 'source', 'kind', 'channel', 'day', 'by'], 'flags' => []],
            'replay' => ['values' => ['config', 'db-config', 'snapshot'], 'flags' => []],
        ];
        if ($words === [] || !array_key_exists($words[0], $allowed)) {
            throw new InvalidArgumentException('Unknown or missing command.');
        }
        $command = $words[0];
        $options = [];
        $flags = [];
        foreach (array_slice($words, 1) as $word) {
            if (!str_starts_with($word, '--')) {
                throw new InvalidArgumentException('Unexpected argument.');
            }
            $body = substr($word, 2);
            $equals = strpos($body, '=');
            if ($equals === false) {
                if (!in_array($body, $allowed[$command]['flags'], true)) {
                    throw new InvalidArgumentException('Unknown option for this command.');
                }
                $flags[$body] = true;
                continue;
            }
            $name = substr($body, 0, $equals);
            $value = substr($body, $equals + 1);
            if (!in_array($name, $allowed[$command]['values'], true) || $value === '') {
                throw new InvalidArgumentException('Unknown option for this command, or it has no value.');
            }
            $options[$name] = $value;
        }
        self::checkRequired($command, $options);
        return new self($command, $options, $flags);
    }

    /**
     * @param string $name An option name.
     * @return string|null Its value, or null when it was not given.
     */
    public function option(string $name): ?string
    {
        if (!array_key_exists($name, $this->options)) {
            return null;
        }
        return $this->options[$name];
    }

    /**
     * @param string $name A flag name.
     * @return bool Whether it was given.
     */
    public function flag(string $name): bool
    {
        return array_key_exists($name, $this->flags);
    }

    /**
     * @param string                $command The command.
     * @param array<string, string> $options The valued options.
     * @throws InvalidArgumentException When a required option is missing or malformed.
     */
    private static function checkRequired(string $command, array $options): void
    {
        if ($command === 'enqueue') {
            if (!array_key_exists('source', $options)) {
                throw new InvalidArgumentException('enqueue needs --source=CODE.');
            }
            if (array_key_exists('kind', $options) && !in_array($options['kind'], [JobSpec::KIND_FETCH_DAY, JobSpec::KIND_DISCOVER, JobSpec::KIND_GAP_SCAN], true)) {
                throw new InvalidArgumentException('--kind must be fetch_day, discover or gap_scan.');
            }
            if (array_key_exists('day', $options) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $options['day']) !== 1) {
                throw new InvalidArgumentException('--day must be written YYYY-MM-DD.');
            }
            // The handlers bury a job that lacks what it needs, so it is better refused here.
            $kind = JobSpec::KIND_FETCH_DAY;
            if (array_key_exists('kind', $options)) {
                $kind = $options['kind'];
            }
            if (($kind === JobSpec::KIND_FETCH_DAY || $kind === JobSpec::KIND_DISCOVER) && !array_key_exists('channel', $options)) {
                throw new InvalidArgumentException('A fetch_day or discover job needs --channel=CODE.');
            }
            if ($kind === JobSpec::KIND_FETCH_DAY && !array_key_exists('day', $options)) {
                throw new InvalidArgumentException('A fetch_day job needs --day=YYYY-MM-DD.');
            }
        }
        if ($command === 'replay') {
            if (!array_key_exists('snapshot', $options) || preg_match('/^[1-9]\d{0,17}$/D', $options['snapshot']) !== 1) {
                throw new InvalidArgumentException('replay needs --snapshot=ID (a whole number).');
            }
        }
    }
}
