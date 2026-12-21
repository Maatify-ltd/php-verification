<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * What `startFlow` and `issue` do when a live flow already exists for the same actor and purpose.
 */
enum IssueModeEnum: string
{
    /** Start a new flow and supersede the oldest live flow that is not `consuming`. This is the default. */
    case ReplaceActive = 'replace_active';

    /** Refuse to start while any live flow exists (`open`, `active` or `consuming`), and report `AlreadyActiveDTO`. */
    case OnlyIfNoActive = 'only_if_no_active';
}
