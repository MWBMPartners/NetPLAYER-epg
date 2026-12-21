<?php
/**
 * Works out which sources win for one channel and one field group (docs/DATABASE-DESIGN.md section 2, "Source
 * order"; D-005; step 9).
 *
 * The rule: `manual` first, always; then that group's `channel_priorities` rows; else the `*` rows; else the
 * channel's own `channel_source_map.rank`; else `sources.default_rank`; `legacy` last, always. Ties go to the lower
 * `sources.id`. Only enabled sources are listed.
 *
 * Choices where the design is open (recorded on issue #27):
 *  - The priority rows (the group's, else `*`) put their sources first, in rank order. An enabled source they do not
 *    name is not dropped (its values may still fill gaps): it follows them, ordered by channel rank, else default rank.
 *  - A source named in a priority row but disabled is left out, like any disabled source.
 *  - `channel_source_map.is_enabled` does not exclude a source here; only `sources.is_enabled` does.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Database\SourceRepository;

/**
 * Source order lookup. Reads only through the repositories.
 */
final class SourceOrder
{
    /** The kind of the source that always comes first. */
    private const FIRST_KIND = 'manual';

    /** The kind of the source that always comes last. */
    private const LAST_KIND = 'legacy';

    /**
     * @param SourceRepository            $sources    Enabled sources.
     * @param ChannelPriorityRepository   $priorities Per-group orders.
     * @param ChannelSourceMapRepository  $maps       Per-channel ranks.
     * @param FieldCatalog                $catalog    Tells which group names are real.
     */
    public function __construct(
        private readonly SourceRepository $sources,
        private readonly ChannelPriorityRepository $priorities,
        private readonly ChannelSourceMapRepository $maps,
        private readonly FieldCatalog $catalog,
    ) {
    }

    /**
     * @param int    $channelId Channel id.
     * @param string $group     A field group (not `*`: that mark is only for storing a default order).
     * @return list<int> Source ids, best first.
     * @throws InvalidArgumentException When the group is not a catalogue group.
     */
    public function orderFor(int $channelId, string $group): array
    {
        if (!$this->catalog->isGroup($group)) {
            throw new InvalidArgumentException('Unknown field group.');
        }
        $first = []; // manual sources, always first
        $last = []; // legacy sources, always last
        $effective = []; // id => rank for every other enabled source: channel rank, else default rank
        foreach ($this->sources->listEnabled() as $source) {
            $id = (int) $source['id']; // this source's id
            if ($source['kind'] === self::FIRST_KIND) {
                $first[] = $id;
            } elseif ($source['kind'] === self::LAST_KIND) {
                $last[] = $id;
            } else {
                $effective[$id] = (int) $source['default_rank']; // default until a channel rank overrides it
            }
        }
        // A channel rank, where the mapping has one, replaces the source's default rank.
        foreach ($this->maps->listForChannel($channelId) as $map) {
            $id = (int) $map['source_id'];
            if ($map['rank'] !== null && array_key_exists($id, $effective)) {
                $effective[$id] = (int) $map['rank'];
            }
        }
        // The winning priority set: this group's rows, else the `*` rows, else none.
        $rows = $this->priorities->readOrder($channelId, $group);
        if ($rows === []) {
            $rows = $this->priorities->readOrder($channelId, FieldCatalog::ALL_GROUPS);
        }
        $listed = []; // ids named by the priority rows, in order (rows are already rank then id)
        foreach ($rows as $row) {
            // Only an enabled, ordinary source counts: manual and legacy keep their fixed places.
            if (array_key_exists($row['source_id'], $effective)) {
                $listed[] = $row['source_id'];
            }
        }
        // The others follow, by effective rank then id.
        $rest = []; // id => effective rank
        foreach ($effective as $id => $rank) {
            if (!in_array($id, $listed, true)) {
                $rest[$id] = $rank;
            }
        }
        $ids = array_keys($rest); // ids to sort
        usort($ids, static function (int $a, int $b) use ($rest): int {
            // Lower rank first; equal ranks go to the lower id.
            return [$rest[$a], $a] <=> [$rest[$b], $b];
        });
        sort($first); // several manual sources: lower id first
        sort($last); // several legacy sources: lower id first
        return array_merge($first, $listed, $ids, $last);
    }
}
