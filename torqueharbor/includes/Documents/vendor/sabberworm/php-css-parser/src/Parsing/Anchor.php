<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


declare (strict_types=1);
namespace TorqueHarborVendor\Sabberworm\CSS\Parsing;

/**
 * @internal since 8.7.0
 */
class Anchor
{
    /**
     * @var int<0, max>
     */
    private $position;
    /**
     * @var ParserState
     */
    private $parserState;
    /**
     * @param int<0, max> $position
     */
    public function __construct(int $position, ParserState $parserState)
    {
        $this->position = $position;
        $this->parserState = $parserState;
    }
    public function backtrack(): void
    {
        $this->parserState->setPosition($this->position);
    }
}
