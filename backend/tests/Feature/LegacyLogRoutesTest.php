<?php

namespace Tests\Feature;

use Tests\TestCase;

class LegacyLogRoutesTest extends TestCase
{
    public function test_unredacted_legacy_log_endpoints_are_not_exposed(): void
    {
        $this->getJson('/api/logs')->assertNotFound();
        $this->getJson('/api/logs/error')->assertNotFound();
    }
}
