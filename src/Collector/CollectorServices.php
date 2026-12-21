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
 * A plain bag of the built parts. It holds no secret: the credential source stays inside the HTTP client.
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
     */
    public function __construct(
        public DatabaseGateway $gateway, // database
        public Worker $worker, // worker
        public JobQueue $queue, // queue
        public ProviderCatalog $catalog, // providers
        public AllowedSources $allowed, // allowed providers
        public Replayer $replayer, // replayer
        public MilliClock $clock // time
    ) {
    }
}
