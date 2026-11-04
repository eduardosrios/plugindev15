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
 * `prep` font table.
 *
 * @package php-font-lib
 */
class prep extends Table
{
    private $rawData;
    protected function _parse()
    {
        $font = $this->getFont();
        $font->seek($this->entry->offset);
        $this->rawData = $font->read($this->entry->length);
    }
    function _encode()
    {
        return $this->getFont()->write($this->rawData, $this->entry->length);
    }
}
