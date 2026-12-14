<?php

namespace ledgehq\craftledge\variables;

use ledgehq\craftledge\Ledge;

/**
 * `craft.ledge` in Twig.
 */
class LedgeVariable
{
    /**
     * Whether this request runs in a Ledge sandbox: `{% if not craft.ledge.isSandbox %}`
     * keeps analytics, chat widgets and tracking pixels off preview pages.
     */
    public function isSandbox(): bool
    {
        return Ledge::isSandbox();
    }
}
