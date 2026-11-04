<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


/**
 * @package php-svg-lib
 * @link    http://github.com/dompdf/php-svg-lib
 * @license GNU LGPLv3+ http://www.gnu.org/copyleft/lesser.html
 */
namespace TorqueHarborVendor\Svg\Tag;

use TorqueHarborVendor\Svg\Style;
class Text extends Shape
{
    protected $x = 0;
    protected $y = 0;
    protected $text = "";
    public function start($attributes)
    {
        $height = $this->document->getHeight();
        $this->y = $height;
        if (isset($attributes['x'])) {
            $width = $this->document->getWidth();
            $this->x = $this->convertSize($attributes['x'], $width);
        }
        if (isset($attributes['y'])) {
            $this->y = $height - $this->convertSize($attributes['y'], $height);
        }
        $this->document->getSurface()->transform(1, 0, 0, -1, 0, $height);
    }
    public function end()
    {
        $surface = $this->document->getSurface();
        $x = $this->x;
        $y = $this->y;
        $style = $surface->getStyle();
        $surface->setFont($style->fontFamily, $style->fontStyle, $style->fontWeight);
        switch ($style->textAnchor) {
            case "middle":
                $width = $surface->measureText($this->text);
                $x -= $width / 2;
                break;
            case "end":
                $width = $surface->measureText($this->text);
                $x -= $width;
                break;
        }
        $surface->fillText($this->getText(), $x, $y);
    }
    protected function after()
    {
        $this->document->getSurface()->restore();
    }
    public function appendText($text)
    {
        $this->text .= $text;
    }
    public function getText()
    {
        return trim($this->text);
    }
}
