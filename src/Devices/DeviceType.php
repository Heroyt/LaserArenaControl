<?php

declare(strict_types=1);

namespace App\Devices;

/**
 * What kind of external device a registry entry is (ADR-P18). The registry is shared: the LaserMaxx PC agent (LAC-34)
 * is the first type, the kiosk and NFC tablets and the vest readers (LAC-37) join it without a schema change.
 */
enum DeviceType: string
{
    case AGENT = 'agent';
}
