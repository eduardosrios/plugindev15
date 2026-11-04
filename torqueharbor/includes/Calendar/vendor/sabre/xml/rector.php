<?php

declare (strict_types=1);
namespace TorqueHarborCalendarVendor;

use TorqueHarborCalendarVendor\Rector\Config\RectorConfig;
return RectorConfig::configure()->withPaths([__DIR__ . '/lib', __DIR__ . '/tests'])->withPhpSets(\false, \true)->withTypeCoverageLevel(0)->withDeadCodeLevel(0)->withCodeQualityLevel(0);
