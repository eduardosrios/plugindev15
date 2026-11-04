<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


/**
 * @package php-font-lib
 * @link    https://github.com/dompdf/php-font-lib
 * @license http://www.gnu.org/copyleft/lesser.html GNU Lesser General Public License
 */
namespace TorqueHarborVendor\FontLib\WOFF;

use TorqueHarborVendor\FontLib\Table\DirectoryEntry;
/**
 * WOFF font file table directory entry.
 *
 * @package php-font-lib
 */
class TableDirectoryEntry extends DirectoryEntry
{
    public $origLength;
    function __construct(File $font)
    {
        parent::__construct($font);
    }
    function parse()
    {
        parent::parse();
        $font = $this->font;
        $this->offset = $font->readUInt32();
        $this->length = $font->readUInt32();
        $this->origLength = $font->readUInt32();
        $this->checksum = $font->readUInt32();
    }
}
