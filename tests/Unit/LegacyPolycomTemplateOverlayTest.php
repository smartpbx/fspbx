<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class LegacyPolycomTemplateOverlayTest extends TestCase
{
    public function test_public_replace_keeps_fixed_day_enable_off_and_phone_mac_renders(): void
    {
        require_once __DIR__.'/run-legacy-polycom-overlay.php';
        legacy_polycom_overlay_checks();
        $this->assertTrue(true);
    }
}
