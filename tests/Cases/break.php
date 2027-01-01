<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// composer test:cases:break -- [<set>...]
//
// Breaks the library on purpose, one point at a time, in a copy, and says which
// cases notice. With no set, it goes through all of them. A break that no test
// sees makes the command end with 1, and so does one that a case named in its
// 'by' does not see. It takes minutes, so it is not in the CI.
// Three copies run at the same time, each with a database and a folder for files
// of its own in the same WordPress. JOBS says another number.

$root = dirname(__DIR__, 2);
$folderOf = static fn (string $set): string => str_replace('-', '', ucwords($set, '-'));
$all = array_map(static fn (SimpleXMLElement $suite): string => (string) $suite['name'], simplexml_load_file(__DIR__ . '/phpunit.xml')->xpath('//testsuite[directory]'));
$sets = array_slice($argv, 1) ?: $all;

if (array_diff($sets, $all) !== []) {
    fwrite(STDERR, 'The sets are: ' . implode(', ', $all) . "\n");

    exit(2);
}

$work = sys_get_temp_dir() . '/middag-breaks-' . bin2hex(random_bytes(4));
mkdir($work);
register_shutdown_function(static fn (): false|string => exec('rm -rf ' . escapeshellarg($work)));

$start = static function (string $folder, string $set, string $log) {
    return proc_open([PHP_BINARY, '-d', 'disable_functions=gethostbyname', 'vendor/bin/phpunit', '--configuration=tests/Cases/phpunit.xml', '--testsuite', $set, '--log-junit', $log], [1 => ['file', "{$log}.out", 'w'], 2 => ['file', "{$log}.out", 'a']], $pipes, $folder);
};
$failing = static function ($process, string $log): array {
    proc_close($process);

    if (!is_file($log)) {
        fwrite(STDERR, (string) file_get_contents("{$log}.out"));

        exit(2);
    }

    $names = [];

    foreach (simplexml_load_file($log)->xpath('//testcase[failure or error]') as $test) {
        preg_match('/data set "([^"]+)"/', (string) $test['name'], $match);
        $names[] = $match[1] ?? (string) $test['name'];
    }

    return $names;
};

$jobs = max(1, (int) (getenv('JOBS') ?: 3));
$unseen = 0;
$copies = 0;

foreach ($sets as $set) {
    $breaks = __DIR__ . "/{$folderOf($set)}/breaks.php";

    if (!is_file($breaks)) {
        echo "{$set}: no breaks\n";

        continue;
    }

    echo "{$set}\n";
    $before = $failing($start($root, $set, "{$work}/{$set}.xml"), "{$work}/{$set}.xml");

    if ($before !== []) {
        fwrite(STDERR, 'The whole library does not pass, so there is nothing to compare: ' . implode(', ', $before) . "\n");

        exit(2);
    }

    // Each break is a list of changes: a rule with two barriers falls only when both do.
    // 'by' has the cases that have to notice, for a case that another one could hide.
    foreach (array_chunk(require $breaks, $jobs, true) as $group) {
        $running = [];

        foreach ($group as $name => $changes) {
            $by = $changes['by'] ?? [];
            unset($changes['by']);
            $folder = $work . '/' . ++$copies;
            mkdir($folder);
            exec(sprintf('cd %s && cp -R composer.json src tests vendor %s', escapeshellarg($root), escapeshellarg($folder)), $output, $code);

            foreach ($changes as [$path, $from, $to]) {
                $source = (string) file_get_contents("{$folder}/{$path}");

                if ($code !== 0 || substr_count($source, $from) !== 1) {
                    fwrite(STDERR, "The break does not apply: {$name}\n");

                    exit(2);
                }

                file_put_contents("{$folder}/{$path}", str_replace($from, $to, $source));
            }

            $running[$name] = [$folder, $start($folder, $set, "{$folder}.xml"), "{$folder}.xml", $by];
        }

        foreach ($running as $name => [$folder, $process, $log, $by]) {
            $noticed = $failing($process, $log);
            // With a path, a case has the path after its code.
            $blind = array_filter($by, static fn (string $id): bool => array_filter($noticed, static fn (string $case): bool => $case === $id || str_starts_with($case, "{$id} ")) === []);
            $unseen += $noticed === [] || $blind !== [] ? 1 : 0;
            echo match (true) {
                $noticed === [] => "  NOBODY SAW: {$name}\n",
                $blind !== [] => '  NOT SEEN BY ' . implode(', ', $blind) . ": {$name} -> " . implode(', ', $noticed) . "\n",
                default => "  seen: {$name} -> " . implode(', ', $noticed) . "\n",
            };
            exec('rm -rf ' . escapeshellarg($folder));
        }
    }
}

exit($unseen === 0 ? 0 : 1);
