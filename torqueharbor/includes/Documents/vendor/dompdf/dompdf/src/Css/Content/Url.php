<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


namespace TorqueHarborVendor\Dompdf\Css\Content;

final class Url extends ContentPart
{
    /**
     * @var string
     */
    public $url;
    public function __construct(string $url)
    {
        $this->url = $url;
    }
    public function equals(ContentPart $other): bool
    {
        return $other instanceof self && $other->url === $this->url;
    }
    public function __toString(): string
    {
        return "url(\"" . str_replace("\"", "\\\"", $this->url) . "\")";
    }
}
