<?php
declare(strict_types=1);

namespace CopyFirst\Php8Check;

final class Cli
{
    public const VERSION = '1.0.0';
    private const LEVELS = ['error' => 3, 'changed' => 2, 'deprecated' => 1];
    private const SKIP = ['.git', '.svn', '.hg', 'node_modules', 'vendor'];
    private const MAX_BYTES = 3_000_000;

    private const HELP = <<<'TXT'
        php8-check: what will break when this PHP code moves to PHP 8

        Usage: php8-check [options] <folder or file> ...

          --from=5.6         version the code runs on now; older changes are not shown (default 5.2)
          --to=8.3           version you move to (default 8.5)
          --level=LEVEL      lowest level to show: error, changed or deprecated (default deprecated)
          --fail-on=LEVEL    lowest level that gives exit code 1 (default error; none = never)
          --format=FORMAT    text, summary or json (default text)
          --ext=LIST         file endings to read (default php,inc,phtml,php3,php4,php5)
          --exclude=TEXT     skip paths that contain TEXT; may be repeated
          --vendor           also read vendor folders
          --guarded          also show calls behind function_exists() or a PHP version check
          --help, --version

        Exit code: 0 nothing at the --fail-on level, 1 something found, 2 wrong usage.
        Put the comment php8-check-ignore on a line to leave it out.
        TXT;

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $o = ['from' => '5.2', 'to' => '8.5', 'level' => 'deprecated', 'fail-on' => 'error', 'format' => 'text', 'ext' => 'php,inc,phtml,php3,php4,php5'];
        $exclude = [];
        $paths = [];
        $vendor = $guarded = false;
        foreach ($argv as $a) {
            if ($a === '--help' || $a === '-h') {
                echo self::HELP, "\n";
                return 0;
            }
            if ($a === '--version') {
                echo 'php8-check ', self::VERSION, "\n";
                return 0;
            }
            if ($a === '--vendor') {
                $vendor = true;
            } elseif ($a === '--guarded') {
                $guarded = true;
            } elseif (preg_match('/^--([a-z-]+)=(.*)$/s', $a, $m) && ($m[1] === 'exclude' || isset($o[$m[1]]))) {
                $m[1] === 'exclude' ? $exclude[] = $m[2] : $o[$m[1]] = $m[2];
            } elseif (str_starts_with($a, '-')) {
                return $this->fail("Unknown option $a. See --help.");
            } else {
                $paths[] = $a;
            }
        }
        if (!$paths) {
            return $this->fail("Give a folder or a file. See --help.");
        }
        foreach (['from', 'to'] as $k) {
            if (!preg_match('/^[5-8]\.\d+$/', $o[$k])) {
                return $this->fail("--$k must look like 8.3.");
            }
        }
        if (!isset(self::LEVELS[$o['level']]) || ($o['fail-on'] !== 'none' && !isset(self::LEVELS[$o['fail-on']]))) {
            return $this->fail('A level is one of: error, changed, deprecated.');
        }
        if (!in_array($o['format'], ['text', 'summary', 'json'], true)) {
            return $this->fail('--format is text, summary or json.');
        }

        $checker = new Checker($o['from'], $o['to']);
        $skipped = [];
        $exts = array_map('strtolower', array_filter(explode(',', $o['ext'])));
        foreach ($paths as $p) {
            if (!file_exists($p)) {
                return $this->fail("Not found: $p");
            }
            foreach ($this->files($p, $exts, $exclude, $vendor, $skipped) as $name => $file) {
                $code = @file_get_contents($file);
                if ($code === false) {
                    $skipped[] = "$name (cannot be read)";
                } elseif (strlen($code) > self::MAX_BYTES) {
                    $skipped[] = "$name (larger than 3 MB)";
                } else {
                    $checker->add($name, $code);
                }
            }
        }
        $all = $checker->run();
        $min = self::LEVELS[$o['level']];
        $behind = count(array_filter($all, static fn ($x) => $x['guarded']));
        $show = array_values(array_filter($all, static fn ($x) => self::LEVELS[$x['level']] >= $min && ($guarded || !$x['guarded'])));
        $count = ['error' => 0, 'changed' => 0, 'deprecated' => 0];
        $fail = false;
        foreach ($all as $x) {
            if (!$x['guarded']) {
                $count[$x['level']]++;
                $fail = $fail || ($o['fail-on'] !== 'none' && self::LEVELS[$x['level']] >= self::LEVELS[$o['fail-on']]);
            }
        }
        $result = ['files' => $checker->fileCount(), 'from' => $o['from'], 'to' => $o['to'], 'count' => $count, 'guarded' => $behind, 'skipped' => $skipped];
        match ($o['format']) {
            'json' => print(json_encode(['tool' => 'php8-check ' . self::VERSION, 'php' => PHP_VERSION] + $result + ['findings' => $show], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n"),
            'summary' => $this->summary($show, $result),
            default => $this->text($show, $result),
        };
        return $fail ? 1 : 0;
    }

    private function fail(string $message): int
    {
        fwrite(STDERR, "php8-check: $message\n");
        return 2;
    }

    /**
     * @param list<string> $exts
     * @param list<string> $exclude
     * @param list<string> $skipped
     * @return array<string, string> name to show => path
     */
    private function files(string $path, array $exts, array $exclude, bool $vendor, array &$skipped): array
    {
        if (is_file($path)) {
            return [$path => $path];
        }
        $root = rtrim($path, '/\\');
        $skip = $vendor ? array_diff(self::SKIP, ['vendor']) : self::SKIP;
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static function (\SplFileInfo $x) use ($skip, $exclude, $root, &$skipped): bool {
                $rel = str_replace('\\', '/', substr($x->getPathname(), strlen($root) + 1));
                foreach ($exclude as $e) {
                    if ($e !== '' && str_contains($rel, $e)) {
                        return false;
                    }
                }
                if ($x->isDir() && in_array($x->getFilename(), $skip, true)) {
                    if ($x->getFilename() === 'vendor') {
                        $skipped[] = "$rel/ (add --vendor to read it)";
                    }
                    return false;
                }
                return true;
            }
        );
        $out = [];
        foreach (new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $x) {
            if ($x->isFile() && in_array(strtolower($x->getExtension()), $exts, true)) {
                $out[str_replace('\\', '/', substr($x->getPathname(), strlen($root) + 1))] = $x->getPathname();
            }
        }
        ksort($out);
        return $out;
    }

    /** @param list<array<string, mixed>> $show */
    private function text(array $show, array $r): void
    {
        $file = null;
        foreach ($show as $x) {
            if ($x['file'] !== $file) {
                echo $file === null ? '' : "\n", $x['file'], "\n";
                $file = $x['file'];
            }
            printf("  %5d  %-10s %s%s\n         %-10s %s\n", $x['line'], strtoupper($x['level']), $x['problem'], $x['guarded'] ? ' [behind a check]' : '', '', 'Fix: ' . $x['fix']);
        }
        echo $show ? "\n" : '';
        $this->totals($r);
    }

    /** @param list<array<string, mixed>> $show */
    private function summary(array $show, array $r): void
    {
        $g = [];
        foreach ($show as $x) {
            $k = $x['level'] . "\0" . $x['rule'];
            $g[$k] ??= ['level' => $x['level'], 'rule' => $x['rule'], 'n' => 0, 'files' => [], 'fix' => $x['fix'], 'problem' => $x['problem']];
            $g[$k]['n']++;
            $g[$k]['files'][$x['file']] = true;
        }
        usort($g, static fn ($a, $b) => [self::LEVELS[$b['level']], $b['n']] <=> [self::LEVELS[$a['level']], $a['n']]);
        foreach ($g as $x) {
            printf("%-10s %5d in %3d files  %-20s e.g. %s\n", strtoupper($x['level']), $x['n'], count($x['files']), $x['rule'], $x['problem']);
        }
        echo $g ? "\n" : '';
        $this->totals($r);
    }

    private function totals(array $r): void
    {
        printf("%d files read, PHP %s to %s: %d error, %d changed, %d deprecated\n", $r['files'], $r['from'], $r['to'], ...array_values($r['count']));
        if ($r['guarded']) {
            printf("%d more behind function_exists() or a version check (show them with --guarded)\n", $r['guarded']);
        }
        foreach ($r['skipped'] as $s) {
            echo "Skipped: $s\n";
        }
        if ($r['files'] === 0) {
            echo "No PHP files found. Check the folder and --ext.\n";
        }
    }
}
