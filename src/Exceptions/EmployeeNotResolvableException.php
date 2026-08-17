<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Exceptions;

use RuntimeException;

/**
 * The staff seam cannot resolve the employee as ACTIVE, so no debrief can be
 * opened for them. Client-correctable (pick a different employee, or accept
 * that this one has already left) — never a server fault.
 *
 * Extends RuntimeException so any caller written against the broader type
 * still catches it, but is deliberately its OWN type: a bare
 * `catch (RuntimeException)` in a controller would also swallow
 * Illuminate\Database\QueryException — which extends PDOException extends
 * RuntimeException — and answer a DB failure with a 422 carrying raw SQL.
 */
class EmployeeNotResolvableException extends RuntimeException {}
