<?php
declare(strict_types=1);

// Put a copy in a private directory and point HOSTFILEFORGE_CONFIG to it in Web and CLI.
return [
    'username' => 'admin',
    'password_hash' => '',
    'download_dir' => '/home/account/public_html/dl',
    'download_url' => '/dl',
    // Missing folders and their parent directories are prepared automatically.
    'state_dir' => '/home/account/private/filmbaz-state',
    'legacy_meta_dir' => '/home/account/private/old-meta',
    // Set legacy_meta_dir to null to disable legacy metadata lookup.
    'require_https' => true,
    'profile' => 'balanced', // shared, low-resource, balanced, or high-speed.
    // Override individual values only after measuring the host.
    // 'worker_budget_seconds' => 45, // worker.php --budget takes precedence.
    // 'upload_max_file_bytes' => 64 * 1024 * 1024 * 1024,
    // 'upload_max_chunk_bytes' => 8 * 1024 * 1024,
    // 'upload_max_active_sessions' => 12,
    // 'upload_max_pending_bytes' => 96 * 1024 * 1024 * 1024,
    // 'upload_buffer_bytes' => 256 * 1024,
    // 'upload_interrupted_retention_seconds' => 0,
    // 'upload_staging_dir' => '/home/account/private/staging-on-download-volume',
    // 'file_copy_buffer_bytes' => 256 * 1024, // 4 KiB to 1 MiB.
    // 'file_copy_checkpoint_bytes' => 64 * 1024 * 1024, // 1 to 64 MiB.
    // 'file_copy_checkpoint_seconds' => 4, // 1 to 30 seconds, bounded by Worker.
    // Optional private base on the public destination volume, outside all web roots.
    // 'file_operation_staging_dir' => '/home/account/private/filmbaz-stage',
    // Archive admission limits. Worker deadlines and extraction ratio still apply.
    // 'archive_max_members' => 400,
    // 'archive_max_entry_bytes' => 64 * 1024 * 1024,
    // 'archive_max_total_bytes' => 192 * 1024 * 1024,
    // Set this in the private config when the app is installed below the actual web root.
    // Use the same private configuration for Web and CLI.
    // 'optimizer_document_root' => '/home/account/public_html',
    // 'optimizer_monitor' => false,
    // 'optimizer_runtime_enabled' => false,
    // 'optimizer_override_manual' => true, // Explicitly let the panel override manual performance values.
    // 'optimizer_cron_interval_seconds' => 60,
    // 'optimizer_max_workers' => 2,
    // 'optimizer_max_replay_bytes' => 8 * 1024 * 1024,
    // 'session_idle_seconds' => 4 * 3600,
    'source_ports' => [80, 443],
];
