<?php
/**
 * Everything the command-line tool needs, built once by CollectorFactory.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\DatabaseGateway;

/**
 * A plain bag of the built parts. It holds no secret value in the open: the credential source stays inside the HTTP client, and the redactor only replaces values with a mask.
 */
final readonly class CollectorServices
{
    /**
     * @param DatabaseGateway $gateway  The database.
     * @param Worker          $worker   The time-boxed worker.
     * @param JobQueue        $queue    The job queue.
     * @param ProviderCatalog $catalog  Usable providers (with the reasons for the others).
     * @param AllowedSources  $allowed  Which providers may be worked for now.
     * @param Replayer        $replayer Re-processes stored replies.
     * @param MilliClock      $clock    Time.
     * @param Redactor|null   $redactor The secret hider the factory built (it knows every credential value), so the
     *                                  command-line tool hides the same values the worker does.
     */
    public function __construct(
        public DatabaseGateway $gateway, // database
        public Worker $worker, // worker
        public JobQueue $queue, // queue
        public ProviderCatalog $catalog, // providers
        public AllowedSources $allowed, // allowed providers
        public Replayer $replayer, // replayer
        public MilliClock $clock, // time
        public ?Redactor $redactor = null // secret hiding
    ) {
    }
}
