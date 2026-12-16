<?php
declare(strict_types=1);

final class OptimizerReport
{
    /** @param array<string, mixed> $config @param array<string, mixed> $benchmark @param array<string, mixed> $monitor @param array<string, mixed>|null $recommendation @return array<string, mixed> */
    public static function build(array $config, array $benchmark, array $monitor, ?array $recommendation): array
    {
        unset($config['generation']);
        $diagnostics = (new HostingDiagnostics())->collect(false, false, $monitor['scheduler'] ?? []);
        return [
            'schema' => 1, 'generated_at' => gmdate(DATE_ATOM), 'hosting_environment' => $diagnostics,
            'configuration' => $config, 'benchmark' => $benchmark, 'monitoring' => $monitor,
            'recommendation' => I18n::analysis($recommendation),
            'uncertainties' => ['account_quota', 'effective_web_wall_clock', 'long_term_host_throttling', 'account_concurrency'],
        ];
    }

    /** @param array<string, mixed> $report */
    public static function encode(array $report, string $format): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
        if ($format === 'json') {
            return json_encode($report, $flags | JSON_PRETTY_PRINT, 64) . "\n";
        }
        if ($format === 'md') {
            $content = '# ' . t('optimizer.report') . "\n\n";
            foreach ($report as $section => $value) {
                $content .= '## ' . $section . "\n\n```json\n" . json_encode($value, $flags | JSON_PRETTY_PRINT, 64) . "\n```\n\n";
            }
            return $content;
        }
        $content = t('optimizer.report') . "\n";
        self::text($report, '', $content, $flags);
        return $content;
    }

    /** @param array<string|int, mixed> $data */
    private static function text(array $data, string $prefix, string &$content, int $flags): void
    {
        foreach ($data as $key => $value) {
            $name = $prefix . $key;
            if (is_array($value) && $value !== []) {
                self::text($value, $name . '.', $content, $flags);
            } else {
                $content .= $name . ' = ' . json_encode($value, $flags) . "\n";
            }
        }
    }
}
