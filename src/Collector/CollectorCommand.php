<?php
/**
 * What each `bin/collector.php` command does (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use Throwable;

/**
 * Runs one parsed command against the built parts and returns the exit code.
 *
 * Exit codes: 0 = fine (a busy lock is fine); 1 = the command ran but something needs a person (lost lock, a part
 * that failed, a refused or failed request); 2 = bad command line; 3 = the collector refused to start (settings
 * missing or still the example placeholders, register unreadable, database unreachable).
 *
 * It prints counts and short codes only: never a secret, a body, an address with its query, or an exception
 * message (a message can quote data). Exceptions are reported by class name.
 */
final class CollectorCommand
{
    /**
     * Exit code: success.
     */
    public const EXIT_OK = 0;

    /**
     * Exit code: ran, but needs attention.
     */
    public const EXIT_PROBLEM = 1;

    /**
     * Exit code: bad command line.
     */
    public const EXIT_USAGE = 2;

    /**
     * Exit code: refused to start.
     */
    public const EXIT_REFUSED = 3;

    /**
     * Actor label written to the audit log when none is given.
     */
    private const DEFAULT_ACTOR = 'collector-cli';

    /**
     * Rows `dead-letters list` shows when `--limit` is not given.
     */
    private const LIST_DEFAULT_LIMIT = 50;

    /**
     * Longest error text `dead-letters list` prints, in characters.
     */
    private const LIST_ERROR_CHARS = 120;

    /**
     * @param CollectorServices $services The built parts.
     * @param resource          $out      Where normal output goes.
     * @param callable|null     $logger   Receives one text line for the PHP error log when a command fails (default: `error_log`).
     * @param Redactor|null     $redactor Hides secrets in the failure text before it is logged (default: a redactor with no known values).
     */
    public function __construct(
        private readonly CollectorServices $services, // parts
        private $out, // output stream
        private readonly mixed $logger = null, // failure log
        private readonly ?Redactor $redactor = null // secret hiding for the failure log
    ) {
    }

    /**
     * @param CollectorArguments $arguments The checked command line.
     * @return int The exit code.
     */
    public function execute(CollectorArguments $arguments): int
    {
        try {
            if ($arguments->command === 'run') {
                return $this->run($arguments);
            }
            if ($arguments->command === 'status') {
                return $this->status();
            }
            if ($arguments->command === 'enqueue') {
                return $this->enqueue($arguments);
            }
            if ($arguments->command === 'dead-letters') {
                return $this->deadLetters($arguments);
            }
            return $this->replay($arguments);
        } catch (Throwable $problem) {
            // Class name only: a message can hold data. The full text goes to the PHP error log, shortened.
            $parts = explode('\\', $problem::class);
            $this->line('FAILED: ' . $parts[count($parts) - 1]);
            // Secrets are hidden first, then the text is shortened, so a cut can never leave half a secret behind.
            $text = 'collector: ' . $problem::class . ': ' . mb_substr($this->scrub($problem->getMessage()), 0, 300, 'UTF-8');
            if (is_callable($this->logger)) {
                ($this->logger)($text);
            } else {
                error_log($text);
            }
            return self::EXIT_PROBLEM;
        }
    }

    /**
     * @param CollectorArguments $arguments The command line.
     * @return int Exit code.
     */
    private function run(CollectorArguments $arguments): int
    {
        $report = $this->services->worker->run($this->services->clock->nowMs());
        // --quiet keeps cron mail for real news: a run that did nothing wrong prints nothing.
        if (!$arguments->flag('quiet') || $report->needsAttention()) {
            $this->line($report->summary());
        }
        if ($report->lockLost || $report->notes !== []) {
            return self::EXIT_PROBLEM;
        }
        return self::EXIT_OK;
    }

    /**
     * @return int Exit code.
     */
    private function status(): int
    {
        $now = $this->services->clock->now();
        $gateway = $this->services->gateway;
        $this->line('Providers that may run:');
        foreach ($this->services->catalog->all() as $ref) {
            $reason = $this->services->allowed->blockReasonFor($ref, $now);
            $state = 'ready';
            if ($reason !== null) {
                $state = 'waiting (' . $reason . ')';
            }
            $this->line('  ' . $ref->code . ': ' . $state);
        }
        $this->line('Providers that may not run:');
        $skipped = $this->services->catalog->skipped();
        ksort($skipped);
        foreach ($skipped as $code => $why) {
            $this->line('  ' . $code . ': ' . $why);
        }
        $this->line('Jobs:');
        foreach ([JobQueue::STATUS_QUEUED, JobQueue::STATUS_RUNNING, JobQueue::STATUS_DONE, JobQueue::STATUS_DEAD] as $status) {
            $count = (int) $gateway->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `status` = ?', [$status]);
            $this->line('  ' . $status . ': ' . $count);
        }
        $open = (int) $gateway->fetchValue('SELECT COUNT(*) FROM `dead_letters` WHERE `resolved_at` IS NULL');
        $this->line('Dead letters waiting for a person: ' . $open);
        return self::EXIT_OK;
    }

    /**
     * @param CollectorArguments $arguments The command line.
     * @return int Exit code.
     */
    private function enqueue(CollectorArguments $arguments): int
    {
        $gateway = $this->services->gateway;
        $kind = $arguments->option('kind');
        if ($kind === null) {
            $kind = JobSpec::KIND_FETCH_DAY;
        }
        $code = (string) $arguments->option('source');
        $sourceId = $gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', [$code]);
        if ($sourceId === null) {
            $this->line('REFUSED: unknown provider code.');
            return self::EXIT_PROBLEM;
        }
        $channelId = null;
        $channelCode = $arguments->option('channel');
        if ($channelCode !== null) {
            $found = $gateway->fetchValue('SELECT `id` FROM `channels` WHERE `code` = ?', [$channelCode]);
            if ($found === null) {
                $this->line('REFUSED: unknown channel code.');
                return self::EXIT_PROBLEM;
            }
            $channelId = (int) $found;
        }
        $actor = $arguments->option('by');
        if ($actor === null) {
            $actor = self::DEFAULT_ACTOR;
        }
        try {
            $spec = new JobSpec($kind, (int) $sourceId, $channelId, $arguments->option('day'), JobSpec::PRIORITY_RUN_NOW, null);
            $result = $this->services->queue->enqueueRunNow($spec, $actor, $this->services->clock->now());
        } catch (InvalidArgumentException) {
            $this->line('REFUSED: the job is not valid.');
            return self::EXIT_USAGE;
        }
        if ($result->outcome === EnqueueOutcome::Refused) {
            $this->line('REFUSED: ' . $result->reason);
            return self::EXIT_PROBLEM;
        }
        $this->line($result->outcome->value . ': job ' . (string) $result->jobId);
        // A job for a provider that may not run now simply waits; say so, so nobody wonders.
        $ref = $this->services->catalog->byCode($code);
        if ($ref === null) {
            $this->line('Note: this provider may not run (see "status"); the job will wait.');
        } else {
            $reason = $this->services->allowed->blockReasonFor($ref, $this->services->clock->now());
            if ($reason !== null) {
                $this->line('Note: this provider is waiting (' . $reason . '); the job will wait.');
            }
        }
        return self::EXIT_OK;
    }

    /**
     * `dead-letters list`, `requeue ID` and `discard ID` (issue #100). Output is counts, ids and a short redacted
     * error text, never a stored body or a full address.
     *
     * @param CollectorArguments $arguments The command line.
     * @return int Exit code.
     */
    private function deadLetters(CollectorArguments $arguments): int
    {
        $repository = new DeadLetterRepository($this->services->gateway, $this->services->queue);
        if ($arguments->subcommand === 'list') {
            return $this->listDeadLetters($repository, $arguments);
        }
        $id = (int) $arguments->targetId;
        $actor = $arguments->option('by');
        if ($actor === null) {
            $actor = self::DEFAULT_ACTOR;
        }
        $now = $this->services->clock->now();
        try {
            if ($arguments->subcommand === 'requeue') {
                $jobId = $repository->requeue($id, $actor, $now);
                $this->line('requeued: dead letter ' . $id . ' is now job ' . $jobId);
                return self::EXIT_OK;
            }
            $repository->discard($id, $actor, $now);
            $this->line('discarded: dead letter ' . $id);
            return self::EXIT_OK;
        } catch (DeadLetterNotOpen) {
            $this->line('REFUSED: dead letter ' . $id . ' does not exist or is already resolved.');
            return self::EXIT_PROBLEM;
        } catch (RequeueRefused $refused) {
            // The reason is one of our own short codes (queue_cap), never data.
            $this->line('REFUSED: the job could not be queued again (' . $refused->reason() . '); the dead letter stays open.');
            return self::EXIT_PROBLEM;
        } catch (InvalidArgumentException) {
            $this->line('REFUSED: --by must be 1 to 100 characters.');
            return self::EXIT_USAGE;
        }
    }

    /**
     * @param DeadLetterRepository $repository The dead letters.
     * @param CollectorArguments   $arguments  The command line (`--limit`, `--after`).
     * @return int Exit code.
     */
    private function listDeadLetters(DeadLetterRepository $repository, CollectorArguments $arguments): int
    {
        $limit = self::LIST_DEFAULT_LIMIT;
        if ($arguments->option('limit') !== null) {
            $limit = (int) $arguments->option('limit');
        }
        $after = 0;
        if ($arguments->option('after') !== null) {
            $after = (int) $arguments->option('after');
        }
        $letters = $repository->listOpen($limit, $after);
        if ($letters === []) {
            $this->line('No dead letters are waiting.');
            return self::EXIT_OK;
        }
        $this->line('Dead letters waiting for a person (id | kind | provider id | channel id | day | attempts | failed at | error):');
        $lastId = 0;
        foreach ($letters as $letter) {
            $channel = '-';
            if ($letter->channelId !== null) {
                $channel = (string) $letter->channelId;
            }
            $day = '-';
            if ($letter->targetDay !== null) {
                $day = $letter->targetDay;
            }
            $this->line(
                '  ' . $letter->id . ' | ' . $letter->kind . ' | ' . $letter->sourceId . ' | ' . $channel . ' | ' . $day
                . ' | ' . $letter->attempts . ' | ' . gmdate('Y-m-d H:i:s', $letter->failedAt) . 'Z | ' . $this->shortError($letter->lastError)
            );
            $lastId = $letter->id;
        }
        if (count($letters) === $limit) {
            $this->line('More may follow: use --after=' . $lastId . ' for the next page.');
        }
        return self::EXIT_OK;
    }

    /**
     * Stored error text made safe to print: secrets and address queries hidden (it was redacted when stored, and is
     * again here in case an older row predates a rule), control characters removed, and shortened.
     *
     * @param string $text The stored error text.
     * @return string At most 120 characters on one line.
     */
    private function shortError(string $text): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]/', ' ', $this->activeRedactor()->message($text));
        if ($clean === null) {
            return Redactor::MASK;
        }
        return mb_substr($clean, 0, self::LIST_ERROR_CHARS, 'UTF-8');
    }

    /**
     * @param CollectorArguments $arguments The command line.
     * @return int Exit code.
     */
    private function replay(CollectorArguments $arguments): int
    {
        $report = $this->services->replayer->replay((int) $arguments->option('snapshot'));
        $this->line('replayed: inserted=' . $report->inserted . ' updated=' . $report->updated . ' unchanged=' . $report->unchanged . ' withdrawn=' . $report->withdrawn);
        return self::EXIT_OK;
    }

    /**
     * Hides secrets in an exception message before it is logged. Docs: Redactor::message().
     *
     * @param string $message The raw exception message.
     * @return string The message that is safe to log.
     */
    private function scrub(string $message): string
    {
        return $this->activeRedactor()->message($message);
    }

    /**
     * @return Redactor The redactor given to the command, else the one the factory built (it knows the credential
     *                  values), else an empty one.
     */
    private function activeRedactor(): Redactor
    {
        if ($this->redactor !== null) {
            return $this->redactor;
        }
        if ($this->services->redactor !== null) {
            return $this->services->redactor;
        }
        return new Redactor();
    }

    /**
     * @param string $text One line of output.
     */
    private function line(string $text): void
    {
        fwrite($this->out, $text . "\n");
    }
}
