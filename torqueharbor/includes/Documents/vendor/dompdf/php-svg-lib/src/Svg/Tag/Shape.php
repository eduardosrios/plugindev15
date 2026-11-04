<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


/**
 * @package php-svg-lib
 * @link    http://github.com/dompdf/php-svg-lib
 * @license GNU LGPLv3+ http://www.gnu.org/copyleft/lesser.html
 */
namespace TorqueHarborVendor\Svg\Tag;

use TorqueHarborVendor\Svg\Style;
class Shape extends AbstractTag
{
    protected function before($attributes)
    {
        $surface = $this->document->getSurface();
        $surface->save();
        $style = $this->makeStyle($attributes);
        $this->setStyle($style);
        $surface->setStyle($style);
        $this->applyTransform($attributes);
    }
    protected function after()
    {
        $surface = $this->document->getSurface();
        if ($this->hasShape) {
            $style = $surface->getStyle();
            $fill = $style->fill && is_array($style->fill);
            $stroke = $style->stroke && is_array($style->stroke);
            if ($fill) {
                if ($stroke) {
                    $surface->fillStroke(\false);
                } else {
                    //                    if (is_string($style->fill)) {
                    //                        /** @var LinearGradient|RadialGradient $gradient */
                    //                        $gradient = $this->getDocument()->getDef($style->fill);
                    //
                    //                        var_dump($gradient->getStops());
                    //                    }
                    $surface->fill();
                }
            } elseif ($stroke) {
                $surface->stroke(\false);
            } else {
                $surface->endPath();
            }
        }
        $surface->restore();
    }
}
