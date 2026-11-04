<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


namespace TorqueHarborVendor\Dompdf\Css\Content;

final class Attr extends ContentPart
{
    /**
     * @var string
     */
    public $attribute;
    public function __construct(string $attribute)
    {
        $this->attribute = $attribute;
    }
    public function equals(ContentPart $other): bool
    {
        return $other instanceof self && $other->attribute === $this->attribute;
    }
    public function __toString(): string
    {
        return "attr({$this->attribute})";
    }
}
