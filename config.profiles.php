<?php
declare(strict_types=1);

$mib = 1024 * 1024;

return [
    'shared' => [
        'slice_seconds' => 15, 'continuous_seconds' => 300, 'chunk_bytes' => 32 * $mib,
        'checkpoint_bytes' => 8 * $mib, 'checkpoint_seconds' => 2,
        'stall_seconds' => 10, 'connect_seconds' => 6, 'max_workers' => 1, 'worker_budget_seconds' => 50,
    ],
    'low-resource' => [
        'slice_seconds' => 12, 'continuous_seconds' => 300, 'chunk_bytes' => 16 * $mib,
        'checkpoint_bytes' => 4 * $mib, 'checkpoint_seconds' => 2,
        'stall_seconds' => 10, 'connect_seconds' => 6, 'max_workers' => 1, 'worker_budget_seconds' => 45,
    ],
    'balanced' => [
        'slice_seconds' => 20, 'continuous_seconds' => 300, 'chunk_bytes' => 64 * $mib,
        'checkpoint_bytes' => 8 * $mib, 'checkpoint_seconds' => 2,
        'stall_seconds' => 10, 'connect_seconds' => 6, 'max_workers' => 2, 'worker_budget_seconds' => 45,
    ],
    'high-speed' => [
        'slice_seconds' => 40, 'continuous_seconds' => 900, 'chunk_bytes' => 128 * $mib,
        'checkpoint_bytes' => 16 * $mib, 'checkpoint_seconds' => 3,
        'stall_seconds' => 20, 'connect_seconds' => 8, 'max_workers' => 4, 'worker_budget_seconds' => 180,
    ],
];
