<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


declare (strict_types=1);
namespace TorqueHarborVendor\Sabberworm\CSS\Comment;

use TorqueHarborVendor\Sabberworm\CSS\OutputFormat;
use TorqueHarborVendor\Sabberworm\CSS\Position\Position;
use TorqueHarborVendor\Sabberworm\CSS\Position\Positionable;
use TorqueHarborVendor\Sabberworm\CSS\Renderable;
use TorqueHarborVendor\Sabberworm\CSS\ShortClassNameProvider;
class Comment implements Positionable, Renderable
{
    use Position;
    use ShortClassNameProvider;
    /**
     * @var string
     *
     * @internal since 8.8.0
     */
    protected $commentText;
    /**
     * @param int<1, max>|null $lineNumber
     */
    public function __construct(string $commentText = '', ?int $lineNumber = null)
    {
        $this->commentText = $commentText;
        $this->setPosition($lineNumber);
    }
    public function getComment(): string
    {
        return $this->commentText;
    }
    public function setComment(string $commentText): void
    {
        $this->commentText = $commentText;
    }
    /**
     * @return non-empty-string
     */
    public function render(OutputFormat $outputFormat): string
    {
        return '/*' . $this->commentText . '*/';
    }
    /**
     * @return array<string, bool|int|float|string|array<mixed>|null>
     *
     * @internal
     */
    public function getArrayRepresentation(): array
    {
        return [
            'class' => $this->getShortClassName(),
            // "contents" is the term used in the W3C specs:
            // https://www.w3.org/TR/CSS22/syndata.html#comments
            'contents' => $this->commentText,
        ];
    }
}
