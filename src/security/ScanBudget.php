<?php

declare(strict_types=1);

namespace ledgehq\craftledge\security;

use Closure;

/**
 * The time a security report may take, shared by every section, so a slow
 * disk cuts the report short instead of the request timing out.
 */
final class ScanBudget
{
    private Closure $clock;

    private float $deadline;

    /**
     * @param (callable(): float)|null $clock seconds, for tests; microtime(true) by default
     */
    public function __construct(float $seconds, ?callable $clock = null)
    {
        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static function(): float {
                return microtime(true);
            };
        $this->deadline = ($this->clock)() + $seconds;
    }

    public function expired(): bool
    {
        return ($this->clock)() >= $this->deadline;
    }
}
