<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Exceptions;

use RuntimeException;

/**
 * A state transition was requested against a debrief that is no longer OPEN
 * (Debrief::OPEN_STATUSES — draft or in_progress). Client-correctable: the row
 * has already reached a terminal status, so the transition is meaningless
 * rather than a server fault. Controllers answer it 422.
 *
 * SHARED ON PURPOSE: introduced here for DebriefService::cancel(), and the
 * complete() transition reuses this same type rather than minting a parallel
 * one — both refuse for the identical reason (the from-state guard failed).
 *
 * Extends RuntimeException so any caller written against the broader type
 * still catches it, but is deliberately its OWN type: a bare
 * `catch (RuntimeException)` in a controller would also swallow
 * Illuminate\Database\QueryException — which extends PDOException extends
 * RuntimeException — and answer a DB failure with a 422 carrying raw SQL.
 */
class DebriefNotOpenException extends RuntimeException {}
