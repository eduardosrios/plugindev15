<?php

namespace TorqueHarborCalendarVendor\Sabre\VObject\TimezoneGuesser;

use DateTimeZone;
use TorqueHarborCalendarVendor\Sabre\VObject\Component\VTimeZone;
interface TimezoneGuesser
{
    public function guess(VTimeZone $vtimezone, bool $failIfUncertain = \false): ?DateTimeZone;
}
