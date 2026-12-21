<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

/**
 * Closed set of results of `startFlow`: {@see StartedDTO}, {@see CooldownActiveDTO} or {@see AlreadyActiveDTO}.
 *
 * A refusal is a result, not an exception, so a caller that must not reveal why a flow did not start can treat
 * the two refusals uniformly. Implemented only by the classes of this library.
 */
interface StartOutcomeInterface {}
