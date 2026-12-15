<?php

namespace App\Services;

interface HostAgentReader
{
    /** @return array<string, mixed> */
    public function get(string $path): array;
}
