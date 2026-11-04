<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


/**
 * @package dompdf
 * @link    https://github.com/dompdf/dompdf
 * @license http://www.gnu.org/copyleft/lesser.html GNU Lesser General Public License
 */
namespace TorqueHarborVendor\Dompdf\FrameReflower;

use TorqueHarborVendor\Dompdf\FrameDecorator\Block as BlockFrameDecorator;
use TorqueHarborVendor\Dompdf\FrameDecorator\ListBullet as ListBulletFrameDecorator;
/**
 * Reflows list bullets
 *
 * @package dompdf
 */
class ListBullet extends AbstractFrameReflower
{
    /**
     * ListBullet constructor.
     * @param ListBulletFrameDecorator $frame
     */
    function __construct(ListBulletFrameDecorator $frame)
    {
        parent::__construct($frame);
    }
    /**
     * @param BlockFrameDecorator|null $block
     */
    function reflow(?BlockFrameDecorator $block = null)
    {
        if ($block === null) {
            return;
        }
        /** @var ListBulletFrameDecorator */
        $frame = $this->_frame;
        $style = $frame->get_style();
        $style->set_used("width", $frame->get_width());
        $frame->position();
        if ($style->list_style_position === "inside") {
            $block->add_frame_to_line($frame);
        } else {
            $block->add_dangling_marker($frame);
        }
    }
}
