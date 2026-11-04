<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


/**
 * @package php-font-lib
 * @link    https://github.com/dompdf/php-font-lib
 * @license http://www.gnu.org/copyleft/lesser.html GNU Lesser General Public License
 */
namespace TorqueHarborVendor\FontLib\Table\Type;

use TorqueHarborVendor\FontLib\Table\Table;
/**
 * `hhea` font table.
 *
 * @package php-font-lib
 */
class hhea extends Table
{
    protected $def = array("version" => self::Fixed, "ascent" => self::FWord, "descent" => self::FWord, "lineGap" => self::FWord, "advanceWidthMax" => self::uFWord, "minLeftSideBearing" => self::FWord, "minRightSideBearing" => self::FWord, "xMaxExtent" => self::FWord, "caretSlopeRise" => self::int16, "caretSlopeRun" => self::int16, "caretOffset" => self::FWord, self::int16, self::int16, self::int16, self::int16, "metricDataFormat" => self::int16, "numOfLongHorMetrics" => self::uint16);
    function _encode()
    {
        $font = $this->getFont();
        $this->data["numOfLongHorMetrics"] = count($font->getSubset());
        return parent::_encode();
    }
}
