<?php

declare(strict_types=1);

namespace Fleet;

use Exception;

/** A node did not answer at all, so nothing was done there. */
final class Away extends Exception
{
    public function __construct(public readonly int $node)
    {
        parent::__construct("Node $node does not answer");
    }
}
