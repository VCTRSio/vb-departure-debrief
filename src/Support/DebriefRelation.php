<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Support;

/**
 * Plugin-local relation vocabulary, following the RecallRelation /
 * OemCertRelation precedent. App\Support\EntityRelation has no fitting
 * constant today and EntityReferenceService::link() does not validate against
 * the registry, so a local const is correct. 'debriefs' is a candidate for
 * promotion into core EntityRelation in a later round.
 */
final class DebriefRelation
{
    /** A debrief debriefs a staff employee (source=debrief, target=staff.employee). */
    public const DEBRIEFS = 'debriefs';

    /** Stable source_type token for departure-debrief edges. */
    public const DEBRIEF_SOURCE_TYPE = 'vb-departure-debrief.debrief';

    /** Target token uses the OWNING domain's namespace, not our slug. */
    public const STAFF_TARGET_TYPE = 'staff.employee';
}
