<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


namespace TorqueHarborVendor\Dompdf\Css\Content;

final class StringPart extends ContentPart
{
    /**
     * @var string
     */
    public $string;
    public function __construct(string $string)
    {
        $this->string = $string;
    }
    public function equals(ContentPart $other): bool
    {
        return $other instanceof self && $other->string === $this->string;
    }
    public function __toString(): string
    {
        return '"' . $this->string . '"';
    }
}
