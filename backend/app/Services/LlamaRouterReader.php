<?php

namespace App\Services;

interface LlamaRouterReader
{
    /** @return array<int, array<string, mixed>> */
    public function snapshot(): array;
}
