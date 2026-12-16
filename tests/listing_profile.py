"""Profile validated File Manager listings against deterministic local fixtures."""

import argparse
import json
from pathlib import Path
import subprocess
import tempfile
import unittest

import transfer


DRIVER = r"""
require 'bootstrap.php';
define('DOWNLOAD_DIR', StorageInitializer::ensureRole('download'));
require 'downloadFileManager/lib/functions.php';
require 'downloadFileManager/lib/Browse.php';
require 'downloadFileManager/lib/list.php';
require 'lib/ApplicationShell.php';
$cases = [
    'first' => [], 'later' => ['page' => '3'], 'name' => ['q' => 'sample-00049.srt', 'match' => 'exact'],
    'extension' => ['ext' => 'mkv'], 'size' => ['sort' => 'size', 'order' => 'desc'],
    'date' => ['sort' => 'mtime', 'order' => 'desc'], 'tree' => ['scope' => 'tree', 'q' => 'child-sample'],
    'mixed' => ['q' => $argv[2]], 'long' => ['q' => 'long-filename'],
];
$reply = [];
foreach ($cases as $case => $query) {
    $options = FileManagerBrowse::options($query);
    $last = null;
    for ($i = 0; $i < (int)$argv[1]; $i++) {
        $started = hrtime(true);
        memory_reset_peak_usage();
        $result = FileManagerBrowse::page('benchmark', $options);
        $listed = hrtime(true);
        ob_start();
        renderFileView($result, 'benchmark', $options, str_repeat('0', 64));
        $rendered = ob_get_clean();
        $renderEnd = hrtime(true);
        $json = json_encode(['html'=>$rendered,'path'=>'benchmark','page'=>$result['page']], JSON_THROW_ON_ERROR);
        $end = hrtime(true);
        $summary = array_diff_key($result, ['items'=>true]);
        $summary['paths'] = array_column($result['items'], 'relative');
        if ($last !== null && $last !== $summary && !$last['truncated'] && !$summary['truncated']) {
            throw new RuntimeException('An unchanged fixture returned different rows');
        }
        $last = $summary;
        $reply[$case]['outcome'] = $summary;
        $reply[$case]['runs'][] = ['browse_ms'=>($listed-$started)/1e6,
            'render_ms'=>($renderEnd-$listed)/1e6,'json_ms'=>($end-$renderEnd)/1e6,
            'php_peak_bytes'=>memory_get_peak_usage(true),'response_bytes'=>strlen($json),
            'visited'=>$result['visited'],'truncated'=>$result['truncated']];
    }
}
if ($argv[3] === '10000') {
    // Primitive timings describe independent loops, not an additive breakdown of one request.
    $time = static function (string $name, Closure $work) use (&$reply): void {
        $start = hrtime(true);
        $result = $work();
        $reply['primitives'][$name] = ['ms'=>(hrtime(true)-$start)/1e6,'count'=>count($result)];
    };
    $directory = fullPathFromRelative('benchmark');
    $names = $stats = [];
    $time('enumeration', static function () use (&$names, $directory): array {
        $names = array_values(array_diff(scandir($directory, SCANDIR_SORT_NONE), ['.', '..']));
        return $names;
    });
    $time('valid_names', static fn(): array => array_filter($names, valid_component(...)));
    $time('media_policy', static fn(): array => array_filter($names, valid_media_name(...)));
    $time('relative_path', static fn(): array => array_map(static fn(string $name): string => fullPathFromRelative('benchmark/' . $name), $names));
    $time('lstat', static function () use (&$stats, $names, $directory): array {
        $stats = array_values(array_filter(array_map(static fn(string $name): ?array => FileManagerState::stat($directory . '/' . $name), $names)));
        return $stats;
    });
    $time('canonical', static fn(): array => array_filter($names, static fn(string $name): bool => managerCanonical($directory . '/' . $name)));
    $time('identity', static fn(): array => array_map(FileManagerState::identity(...), $stats));
    $time('natural_sort', static function () use ($names): array { usort($names, strnatcasecmp(...)); return $names; });
}
echo json_encode($reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "
";
"""


class ListingProfile(unittest.TestCase):
    def runTest(self):
        harness = transfer.Harness()
        self.addCleanup(harness.close)
        directory = harness.downloads / 'benchmark'
        directory.mkdir(parents=True)
        roots = {'candidate': transfer.ROOT}
        if OPTIONS.against:
            roots = {'baseline': OPTIONS.against.resolve(), **roots}
        report = {}
        default_sizes = (0, 50, 200, 1000, 4096, 10000)
        sizes = sorted(set(OPTIONS.sizes)) if OPTIONS.sizes else default_sizes + ((25000, 50000) if OPTIONS.large else ())
        prior = 0
        for count in sizes:
            if count and not prior:
                (directory / 'nested').mkdir()
                (directory / 'nested' / 'child-sample.srt').touch()
                (directory / ('long-filename-' + 'e' * 170 + '.mkv')).touch()
                (directory / '\u06af\u0632\u0627\u0631\u0634-folio.srt').touch()
            for index in range(max(prior - 3, 0), max(count - 3, 0)):
                extension = 'srt' if index % 3 else 'mkv'
                entry = directory / f'sample-{index:05}.{extension}'
                if index % 101 == 0:
                    entry.write_bytes(b's' * (index % 127 + 1))
                else:
                    entry.touch()
            prior = count
            for label, root in roots.items():
                sample = subprocess.run([transfer.PHP, '-d', 'memory_limit=128M', '-r', DRIVER, '--',
                                         str(1 if count > 10000 else OPTIONS.repeats), '\u06af\u0632\u0627\u0631\u0634', str(count)],
                                        cwd=root, env=harness.env, capture_output=True, timeout=240)
                self.assertEqual(sample.returncode, 0, sample.stderr.decode(errors='replace'))
                report.setdefault(label, {})[count] = json.loads(sample.stdout)
                first = report[label][count]['first']['outcome']
                self.assertEqual(len(first['paths']), min(50, count))
                if count <= 10000 and not first['truncated']:
                    self.assertEqual(first['total'], count)
                if count > 12000:
                    self.assertTrue(first['truncated'])
                print(f'{label}: {count} entries, examined {first["visited"]}, truncated {first["truncated"]}', flush=True)
            if 'baseline' in report and count <= 10000:
                for key in ('first','later','name','extension','size','date','tree','mixed','long'):
                    before = report['baseline'][count][key]['outcome']
                    after = report['candidate'][count][key]['outcome']
                    if not before['truncated'] and not after['truncated']:
                        self.assertEqual(before, after, key)
            OPTIONS.output.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding='utf-8')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--against', type=Path)
    parser.add_argument('--large', action='store_true')
    parser.add_argument('--sizes', type=int, nargs='+', choices=(0, 50, 200, 1000, 4096, 10000, 25000, 50000))
    parser.add_argument('--repeats', type=int, default=3, choices=(1, 2, 3, 5))
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    OPTIONS = transfer.OPTIONS = parser.parse_args()
    unittest.main(argv=[__file__], verbosity=2)
