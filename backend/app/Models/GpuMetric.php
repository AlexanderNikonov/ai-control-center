<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GpuMetric extends Model
{
    protected $fillable = [
        'gpu_index',
        'gpu_name',
        'gpu_uuid',
        'pci_bus_id',
        'driver_version',
        'compute_capability',
        'temperature',
        'power_usage',
        'power_limit',
        'memory_total',
        'memory_used',
        'memory_free',
        'gpu_utilization',
        'pstate',
        'fan_speed',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
