<?php

declare (strict_types=1);
namespace TorqueHarborCalendarVendor\BaconQrCode\Renderer;

use TorqueHarborCalendarVendor\BaconQrCode\Encoder\QrCode;
interface RendererInterface
{
    public function render(QrCode $qrCode): string;
}
