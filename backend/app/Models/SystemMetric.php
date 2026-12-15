<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemMetric extends Model
{
    protected $fillable = [
        'cpu_usage',
        'memory_used',
        'memory_total',
        'disk_used',
        'disk_total',
        'network_rx',
        'network_tx',
        'load_1',
        'load_5',
        'load_15',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
