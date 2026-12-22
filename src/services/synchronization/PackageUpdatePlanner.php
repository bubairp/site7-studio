<?php

namespace site7\studio\services\synchronization;

use craft\base\Component;

/**
 * The three-way baseline/live/incoming file comparison LibraryUpdater uses
 * for Theme and Design updates. Read-only: it decides, LibraryUpdater acts.
 */
class PackageUpdatePlanner extends Component
{
    /** Baseline, live, and incoming all agree - nothing to do. */
    public const RESULT_UNCHANGED = 'unchanged';
    /** Live still matches baseline; incoming differs - safe to apply automatically. */
    public const RESULT_SAFE_UPDATE = 'safe_update';
    /** Live has drifted from baseline; incoming matches baseline - a local-only edit, never touched. */
    public const RESULT_LOCAL_MODIFICATION = 'local_modification';
    /** Live has drifted from baseline AND incoming differs from baseline - never auto-applied. */
    public const RESULT_CONFLICT = 'conflict';
    /** The live file no longer exists at all. */
    public const RESULT_LOCAL_DELETION = 'local_deletion';
    /** The incoming version no longer contains this file, and live still matches baseline - safe to remove. */
    public const RESULT_SAFE_REMOVAL = 'safe_removal';
    /** The incoming version no longer contains this file, but live has drifted from baseline - never auto-removed. */
    public const RESULT_REMOVAL_CONFLICT = 'removal_conflict';

    /**
     * The six-case decision table itself - pure string comparison, no Craft
     * dependency, public and stateless so it's unit-testable on its own.
     *
     * @param array{targetPath: string, resourceHandle: string, installedVersion: string, checksum: string, installedAt: string} $baseline
     */
    public function classify(array $baseline, ?string $liveChecksum, ?string $incomingChecksum): array
    {
        $a = $baseline['checksum'];
        $b = $liveChecksum;
        $c = $incomingChecksum;
        $path = $baseline['targetPath'];

        $base = [
            'targetPath' => $path,
            'resourceHandle' => $baseline['resourceHandle'],
            'baselineChecksum' => $a,
            'liveChecksum' => $b,
            'incomingChecksum' => $c,
        ];

        // Case 5 - locally deleted since install. Never auto-recreated here -
        // that would silently overwrite whatever the developer intended by
        // removing it, exactly the failure mode this whole system exists to
        // prevent.
        if ($b === null) {
            return $base + [
                'result' => self::RESULT_LOCAL_DELETION,
                'message' => "'{$path}' was installed by this package but no longer exists on disk - not recreated automatically.",
            ];
        }

        // Case 6 - the incoming version no longer contains this file.
        if ($c === null) {
            if ($b === $a) {
                return $base + [
                    'result' => self::RESULT_SAFE_REMOVAL,
                    'message' => "'{$path}' is no longer part of the incoming version and is unmodified - safe to remove.",
                ];
            }
            return $base + [
                'result' => self::RESULT_REMOVAL_CONFLICT,
                'message' => "'{$path}' is no longer part of the incoming version, but was locally modified - left in place.",
            ];
        }

        // Case 1
        if ($a === $b && $a === $c) {
            return $base + [
                'result' => self::RESULT_UNCHANGED,
                'message' => "'{$path}' is unchanged - no update needed.",
            ];
        }

        // Case 2
        if ($a === $b && $a !== $c) {
            return $base + [
                'result' => self::RESULT_SAFE_UPDATE,
                'message' => "'{$path}' was not locally modified - safe to update to the incoming version.",
            ];
        }

        // Case 3
        if ($a !== $b && $a === $c) {
            return $base + [
                'result' => self::RESULT_LOCAL_MODIFICATION,
                'message' => "'{$path}' was locally modified since install - left untouched.",
            ];
        }

        // Case 4 - $a !== $b && $a !== $c, regardless of whether $b === $c.
        return $base + [
            'result' => self::RESULT_CONFLICT,
            'message' => "'{$path}' was both locally modified and changed in the incoming version - requires manual resolution.",
        ];
    }
}
