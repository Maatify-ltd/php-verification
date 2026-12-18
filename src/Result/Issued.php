<?php

declare(strict_types=1);

namespace Maatify\Verification\Result;

/**
 * `issue` started a flow and issued its code.
 */
final readonly class Issued implements IssueOutcome
{
    /**
     * @param IssuedCode $code The issued code, to be delivered by the host.
     */
    public function __construct(public IssuedCode $code) {}
}
