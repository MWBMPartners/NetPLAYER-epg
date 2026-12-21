<?php
/**
 * Decides whether a provider may be asked at all: sign-off, the file switch, the admin switch and the legal hold (collector design section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Checked before every request, never cached, so a switch works within seconds even in the middle of a run.
 * Any one of these stops a provider: it is not signed off in the register; `config/disabled-providers.txt` names it
 * (or `*`), or exists but cannot be read; `sources.is_enabled` is off; or its legal hold is set.
 */
final class ProviderSwitch
{
    /**
     * @param DatabaseGateway $gateway The database.
     * @param string $filePath The file switch (`config/disabled-providers.txt`). A missing file switches nothing off.
     * @param list<string> $signedOffCodes Codes of providers the register shows as signed off.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly string $filePath, // file switch
        private readonly array $signedOffCodes // signed-off codes
    ) {
    }

    /**
     * @param string $code The provider's `sources.code`.
     * @return bool True when requests may go to it right now.
     */
    public function allows(string $code): bool
    {
        // No reason to stop means allowed.
        return $this->blockReason($code) === null;
    }

    /**
     * @param string $code The provider's `sources.code`.
     * @return string|null Why it is off (not_signed_off, file_switch, unknown_source, admin_switch or legal_hold), or null when it is on.
     */
    public function blockReason(string $code): ?string
    {
        // A missing sign-off counts as off.
        if (!in_array($code, $this->signedOffCodes, true)) {
            return 'not_signed_off';
        }
        // The file switch works even when the database is down, so it is looked at before the database.
        if ($this->fileSwitchedOff($code)) {
            return 'file_switch';
        }
        // The admin flag and the legal hold.
        $row = $this->gateway->fetchOne(
            'SELECT s.`is_enabled` AS `is_enabled`, st.`legal_hold` AS `legal_hold` FROM `sources` s LEFT JOIN `source_state` st ON st.`source_id` = s.`id` WHERE s.`code` = ?',
            [$code]
        );
        // A provider the database does not know cannot be fetched from.
        if ($row === null) {
            return 'unknown_source';
        }
        // Switched off by an admin or by a block.
        if ((int) $row['is_enabled'] !== 1) {
            return 'admin_switch';
        }
        // A legal hold (set by a 451) keeps it off until the owner clears it.
        if ($row['legal_hold'] !== null && (int) $row['legal_hold'] === 1) {
            return 'legal_hold';
        }
        // On.
        return null;
    }

    /**
     * @param string $code The provider's code.
     * @return bool True when the file switch names it (or "*"), or the file exists but cannot be read.
     */
    private function fileSwitchedOff(string $code): bool
    {
        // The file may have changed since the last look.
        clearstatcache(true, $this->filePath);
        // No file: nothing is switched off this way.
        if (!file_exists($this->filePath)) {
            return false;
        }
        // Read it. Docs: https://www.php.net/manual/en/function.file.php
        $lines = @file($this->filePath, FILE_IGNORE_NEW_LINES);
        // A file that is there but unreadable switches everything off.
        if ($lines === false) {
            return true;
        }
        // One code per line; "#" starts a comment; "*" means all.
        foreach ($lines as $line) {
            // Cut a comment off.
            $hash = strpos($line, '#');
            if ($hash !== false) {
                $line = substr($line, 0, $hash);
            }
            // Compare the trimmed text.
            $entry = trim($line);
            if ($entry === '*' || $entry === $code) {
                return true;
            }
        }
        // Not named.
        return false;
    }
}
