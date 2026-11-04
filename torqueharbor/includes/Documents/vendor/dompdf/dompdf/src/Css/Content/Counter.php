<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


namespace TorqueHarborVendor\Dompdf\Css\Content;

final class Counter extends ContentPart
{
    /**
     * @var string
     */
    public $name;
    /**
     * @var string
     */
    public $style;
    public function __construct(string $name, string $style)
    {
        $this->name = $name;
        $this->style = $style;
    }
    public function equals(ContentPart $other): bool
    {
        return $other instanceof self && $other->name === $this->name && $other->style === $this->style;
    }
    public function __toString(): string
    {
        return "counter({$this->name}, {$this->style})";
    }
}
