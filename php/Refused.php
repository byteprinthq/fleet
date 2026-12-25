<?php

declare(strict_types=1);

namespace Fleet;

use Pterodactyl\Exceptions\DisplayException;

/** A "no" with a reason, in the language of whoever asked. */
final class Refused extends DisplayException
{
    /** @param array<string, string|int> $names */
    public function __construct(public readonly string $word, array $names = [])
    {
        parent::__construct((string) trans("ext-fleet::ui.no.$word", $names));
    }

    /** Nothing more to report: a refusal is no failure of the extension. */
    public function report(): bool
    {
        return true;
    }
}
