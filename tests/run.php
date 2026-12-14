<?php
declare(strict_types=1);
/*
 * Plain test runner, no packages needed: php tests/run.php
 *
 * Each case is a piece of code with the rules that must be found, written as "line:rule".
 * An empty list means: nothing may be found. Those cases are as important as the others.
 */
use CopyFirst\Php8Check\{Checker, Cli, Tables};

require __DIR__ . '/../src/Tables.php';
require __DIR__ . '/../src/SourceFile.php';
require __DIR__ . '/../src/Checker.php';
require __DIR__ . '/../src/Cli.php';

$cases = [
    // removed functions
    'mysql' => ['<?php $r = mysql_query("x");', ['1:removed-function']],
    'ereg with namespace slash' => ['<?php \eregi("a", $b);', ['1:removed-function']],
    'each' => ["<?php\nwhile (list(\$k, \$v) = each(\$a)) {}", ['2:removed-function']],
    'method with the same name' => ['<?php $db->each($a); Db::split($a); $x->mysql_query();', []],
    'own function with the same name' => ['<?php function split($a) {} split($b);', []],
    'own function in a namespace' => ['<?php namespace App; function each($a) {} each($b);', []],
    'use function' => ['<?php namespace App; use function Lib\each; each($b);', []],
    'declaration is not a call' => ['<?php class A { function each($x) {} function &split() {} }', []],
    'name in a string is not a call' => ['<?php echo "mysql_query()"; // mysql_query()', []],
    'name passed as a callback' => ['<?php $x = array_map("mysql_real_escape_string", $a);', ['1:removed-function']],
    'behind function_exists' => ['<?php if (function_exists("get_magic_quotes_gpc") && get_magic_quotes_gpc()) { $a = 1; }', []],
    'behind function_exists, block' => ['<?php if (!function_exists("str_contains")) { function str_contains($a, $b) { return true; } }', []],
    'behind a version check' => ['<?php if (PHP_VERSION_ID < 50400) { set_magic_quotes_runtime(0); }', []],
    'behind another function name' => ['<?php if (function_exists("iconv")) { each($a); }', ['1:removed-function']],
    'deprecated function' => ['<?php echo strftime("%Y"), utf8_encode($a);', ['1:removed-function', '1:removed-function']],
    'extension moved to PECL' => ['<?php $m = imap_open($a, $b, $c);', ['1:moved-extension']],
    // syntax
    'curly offset' => ["<?php\necho \$s{0};\necho \$a['x']{1}, \$o->p{2};", ['2:curly-offset', '3:curly-offset']],
    'curly offset inside a string' => ['<?php echo "{$s{0}}";', ['1:curly-offset']],
    'braces that are not an offset' => ['<?php if ($a) { } foreach ($a as $b) { $c = 1; } echo "$s{0} {$a[1]}"; switch ($x) { case 1: }', []],
    'property hook' => ['<?php class A { public string $x { get => 1; } }', [], '8.4'],
    'bare key' => ['<?php echo $row[title];', ['1:bare-key']],
    'bare key in a string is legal' => ['<?php echo "$row[title] text"; echo <<<E' . "\n\$row[title]\nE;\n", []],
    'bare key in braces in a string' => ['<?php echo "{$row[title]}";', ['1:bare-key']],
    'constant keys' => ['<?php const Width = 1; define("Height", 2); echo $a[Width], $a[Height], $a[UNKNOWN], $a[PHP_EOL], $a[$b], $a[self::X], $a[true];', []],
    'array with one constant' => ['<?php $x = [Width]; f([Foo]);', []],
    'nested ternary' => ['<?php $x = $a ? 1 : $b ? 2 : 3;', ['1:nested-ternary']],
    'nested ternary with brackets' => ['<?php $x = $a ? 1 : ($b ? 2 : 3); $y = $a ? ($b ? 1 : 2) : 3; $z = $a ? $b ? 1 : 2 : 3;', []],
    'short ternary chain' => ['<?php $x = $a ?: $b ?: $c;', []],
    'two ternaries' => ['<?php $x = [$a ? 1 : 2, $b ? 1 : 2]; f($a ? 1 : 2, $b ? 1 : 2); $y = $a ? 1 : 2; $z = $b ? 1 : 2; echo $a ? 1 : 2, $b ? 1 : 2;', []],
    'nullable types are not ternaries' => ['<?php function f(?int $a, ?int $b): ?int { switch ($a) { case 1: return $b ? 1 : 2; default: return $b ? 3 : 4; } }', []],
    'match and named arguments' => ['<?php $x = match(true) { $a => $b ? 1 : 2, default => $c ? 1 : 2 }; f(a: $x ? 1 : 2, b: $y ? 3 : 4);', []],
    'casts' => ['<?php $a = (real) $b; $c = (unset) $d; $e = (integer) $f; $g = (int) $h;', ['1:cast', '1:cast', '1:cast']],
    'new by reference' => ['<?php $a =& new Foo; $b = new Foo; $c = &$b;', ['1:new-by-reference']],
    'call by reference' => ['<?php f(&$x); g($a, &$b);', ['1:call-by-reference', '1:call-by-reference']],
    'legal references' => ['<?php function f(&$x, array &$y) {} $c = function () use (&$x) {}; $d = [&$x]; $e = array(&$x); $g = $a & $b; class K { function &m(&$z) {} } if (f($a) & $b) {}', []],
    'comment that became an attribute' => ["<?php\n#[todo] remove this line = 1\n\$a = 1;", ['2:parse-error']],
    'comment that became an attribute 2' => ["<?php\n#['old' => 1]\n\$a = mysql_error();", ['2:hash-bracket', '3:removed-function']],
    'real attribute' => ["<?php\n#[Foo(1)]\n#[\\Bar\\Baz, Qux]\nclass A {}", []],
    'short tag' => ["<html>\n<? echo \$a{0}; ?>\n<?= \$b ?>", ['2:curly-offset', '2:short-tag']],
    'xml header is not a short tag' => ['<?xml version="1.0"?><a/>', []],
    'script tag' => ["\n<script language=\"php\">echo 1;</script>", ['2:script-tag']],
    'backtick' => ['<?php $a = `ls $dir`;', ['1:backtick']],
    'dollar brace' => ['<?php $a = "x ${name} y {$name}";', ['1:dollar-brace']],
    'case semicolon' => ["<?php switch (\$a) {\ncase 1;\necho 1;\ncase 2:\ncase \$b ? 1 : 2:\necho 2; }", ['2:case-semicolon']],
    'enum cases' => ['<?php enum A: string { case X = "x"; case Y = "y"; }', []],
    'unreadable file' => ["<?php\nif (\$a) {\necho 1;", ['3:parse-error']],
    // declarations
    'old constructor' => ['<?php class Page { function Page() {} }', ['1:old-constructor']],
    'both constructors' => ['<?php class Page { function __construct() {} function Page() {} }', []],
    'old constructor in a namespace never worked' => ['<?php namespace A; class Page { function Page() {} }', []],
    'reserved class names' => ['<?php class String {} interface Mixed {} class Strings {}', ['1:reserved-word', '1:reserved-word']],
    'function called match' => ['<?php function match($a) {}', ['1:reserved-word']],
    'method called match' => ['<?php class A { function match($a) {} }', []],
    'own class Error' => ['<?php class Error {}', ['1:class-taken']],
    'own class Error in a namespace' => ['<?php namespace A; class Error {}', []],
    'own str_contains' => ['<?php function str_contains($a, $b) {}', ['1:function-taken']],
    'autoload' => ['<?php function __autoload($c) {}', ['1:autoload']],
    'optional before required' => ['<?php function f($a = 1, $b) {}', ['1:optional-first']],
    'null default before required' => ['<?php function f(?Foo $a = null, $b = 1, ...$c) {}', []],
    'implicit null' => ['<?php function f(Foo $a = null) {}', ['1:implicit-null']],
    'explicit null' => ['<?php function f(?Foo $a = null, Foo|null $b = null, $c = null, mixed $d = null) {}', []],
    'duplicate parameter' => ['<?php function f($a, $a) {}', ['1:duplicate-parameter']],
    'dynamic property' => ["<?php class A {\npublic \$b;\nfunction f() { \$this->b = 1;\n\$this->c = 2; \$this->c = 3; } }", ['4:dynamic-property']],
    'declared, inherited, promoted' => ['<?php class P { protected $x; } class A extends P { function __construct(private int $y) { $this->x = 1; $this->y = 2; } }', []],
    'unknown parent' => ['<?php class A extends Lib { function f() { $this->x = 1; } }', []],
    'class with __set or a trait' => ['<?php class A { function __set($a, $b) {} function f() { $this->x = 1; } } class B { use T; function f() { $this->x = 1; } }', []],
    'return type of an interface method' => ["<?php class A implements Countable {\nfunction count() { return 1; } }", ['2:return-type']],
    'return type present' => ['<?php class A implements Countable { function count(): int { return 1; } } class B implements \Countable { #[\ReturnTypeWillChange] function count() { return 1; } }', []],
    // calls
    'static call' => ['<?php class A { function m() {} static function s() {} } A::m(); A::s();', ['1:static-call']],
    'parent method' => ['<?php class P { function m() {} } class A extends P { function m() { P::m(); parent::m(); } }', []],
    'eval modifier' => ['<?php preg_replace("/a/e", "b", $c); preg_replace("#a#ise", "b", $c); preg_replace("/x" . $y . "/e", "b", $c); preg_replace(array("/a/e", "/b/"), "b", $c);', ['1:eval-modifier', '1:eval-modifier', '1:eval-modifier', '1:eval-modifier'], null, true],
    'pattern that ends in e' => ['<?php preg_replace("/one/", "e", $c); preg_replace("/some/i", "b", $c); preg_replace($p, "/e", $c); preg_replace("/(a)/u", f("/b/e"), $c);', []],
    'implode order' => ['<?php implode($a, ","); implode(",", $a); implode($a); join($a["x"], "-"); implode("a" . $b, $c);', ['1:implode-order', '1:implode-order'], null, true],
    'parse_str' => ['<?php parse_str($a); parse_str($a, $b);', ['1:missing-argument']],
    'mktime' => ['<?php mktime(); mktime(1, 2, 3); mktime(0, 0, 0, 1, 1, 2000, 0);', ['1:extra-argument', '1:missing-argument']],
    'define' => ['<?php define("A", 1, true); define("B", 2);', ['1:constant-case']],
    'assert' => ['<?php assert("$a > 1"); assert(\'$a > 1\'); assert($a > 1);', ['1:assert-string']],
    'csv' => ['<?php fgetcsv($h, 0, ";"); fgetcsv($h, 0, ";", "\"", ""); fputcsv($h, $r, escape: ""); str_getcsv(...$x);', ['1:csv-escape']],
    'error handler' => ['<?php function h($a, $b, $c, $d, $e) {} set_error_handler("h"); function k($a, $b, $c, $d, $e = null) {} set_error_handler("k");', ['1:error-handler']],
    'removed variable' => ['<?php echo $HTTP_GET_VARS["a"];', ['1:removed-variable']],
    'removed variable filled by the project' => ['<?php $HTTP_GET_VARS = &$_GET; echo $HTTP_GET_VARS["a"];', []],
    'removed constant' => ['<?php f(MYSQL_ASSOC); A::MYSQL_ASSOC;', ['1:removed-constant']],
    'charset' => ["<?php header('Content-Type: text/html; charset=windows-1251');\necho htmlspecialchars(\$a), htmlspecialchars(\$a, ENT_QUOTES, 'cp1251');", ['2:charset']],
    'utf-8 project' => ["<?php header('Content-Type: text/html; charset=utf-8');\necho htmlspecialchars(\$a);", []],
    // results that change
    'concat before plus' => ['<?php echo "Sum: " . $a + $b;', ['1:concat-order']],
    'plus before concat, brackets, negative' => ['<?php echo $a + $b . "x"; echo "Sum: " . ($a + $b); echo "a" . -1; f("a" . $b, $c + 1); $x = "a" . $b; $y = $c + 1; if ("a" . $b == $c + 1) {}', []],
    'order of variable variables' => ['<?php echo $obj->$name["x"]; echo ${$name}["x"], $obj->{$name}["x"], $obj->name["x"];', ['1:variable-order']],
    'empty string used as an array' => ["<?php \$a = '';\n\$a[] = 1;", ['2:empty-string-array']],
    'empty string used as a sum' => ["<?php function f(\$r) { \$s = '';\nforeach (\$r as \$x) { \$s += \$x; } }", ['2:empty-string-sum']],
    'empty string that got another value' => ["<?php \$a = ''; if (\$b) { \$a = []; } \$a[] = 1; if (\$c) \$d = 0; else \$d = ''; \$d += 1; if (\$e) { \$f = ''; } \$f[] = 1; \$g = ''; preg_match('/a/', \$b, \$g); \$g[] = 1;", []],
    // options
    'ignore comment' => ['<?php mysql_error(); // php8-check-ignore', []],
];

$ok = 0;
$bad = [];
$check = static function (string $name, bool $pass, string $info = '') use (&$ok, &$bad): void {
    $pass ? $ok++ : $bad[] = $name . ($info === '' ? '' : "\n     $info");
};
$find = static function (string $code, string $from = '5.2', string $to = '8.5'): array {
    $c = new Checker($from, $to);
    $c->add('a.php', $code);
    $out = [];
    foreach ($c->run() as $x) {
        if (!$x['guarded']) {
            $out[] = $x['line'] . ':' . $x['rule'];
        }
    }
    sort($out);
    return $out;
};

foreach ($cases as $name => $case) {
    [$code, $want] = $case;
    if (isset($case[2]) && version_compare(PHP_VERSION, $case[2], '<')) {
        continue;                                       // the syntax is newer than this PHP
    }
    $got = $find($code);
    if ($case[3] ?? false) {                            // several finds of one kind on one line count once
        $want = array_values(array_unique($want));
        $got = array_values(array_unique($got));
    }
    sort($want);
    $check($name, $got === $want, 'want ' . json_encode($want) . ' got ' . json_encode($got));
}

// versions
$check('--from hides older changes', $find('<?php mysql_error(); each($a);', '7.4') === ['1:removed-function']);
$check('--to hides newer changes', $find('<?php curl_close($a); utf8_encode($b);', '5.2', '8.3') === ['1:removed-function']);
$check('8.6 only when asked for', $find('<?php is_integer($a);') === [] && $find('<?php is_integer($a);', '5.2', '8.6') === ['1:removed-function']);
$c = new Checker('5.2', '7.4');
$c->add('a.php', '<?php each($a);');
$check('not removed yet: only deprecated', $c->run()[0]['level'] === 'deprecated');
$c = new Checker();
$c->add('lib.php', '<?php class Db { function get() {} } function helper() {}');
$c->add('page.php', '<?php Db::get();');
$check('classes are known across files', count($c->run()) === 1);
$c = new Checker();
$c->add('a.php', '<?php if (function_exists("each")) { each($a); }');
$check('guarded calls are kept and marked', $c->run()[0]['guarded'] === true);

// the checked code must never run
$flag = sys_get_temp_dir() . '/php8-check-' . getmypid();
$find('<?php file_put_contents(' . var_export($flag, true) . ', "x"); exit(1);');
$check('checked code is not executed', !file_exists($flag));

// tables against the PHP that runs the test
$v = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
foreach (Tables::functions() as $fn => [$dep, $rem, $fix]) {
    if (!function_exists($fn)) {
        continue;                                       // removed, or its extension is not installed here
    }
    $r = new ReflectionFunction($fn);
    if ($rem !== null && version_compare($rem, $v, '<=') && !preg_match('/PECL/', $fix)) {
        $check("$fn() still exists in $v", false);
    } elseif ($rem === null && version_compare($v, '8.5', '<=')) {
        $check("$fn() deprecated since $dep", $r->isDeprecated() === version_compare($dep, $v, '<='));
    }
}
foreach (get_defined_functions()['internal'] as $fn) {
    if ((new ReflectionFunction($fn))->isDeprecated() && version_compare($v, '8.5', '<=')) {
        $check("$fn() is deprecated in $v and is in the table", isset(Tables::functions()[$fn]) || preg_match('/^(imap|oci|pspell)_|^oci/', $fn));
    }
}
foreach (Tables::NEW_FUNCTIONS as $fn => $since) {
    if (version_compare($since, $v, '<=') && (!str_starts_with($fn, 'mb_') || extension_loaded('mbstring')) && !str_starts_with($fn, 'session_')) {
        $check("$fn() exists in $v", function_exists($fn) || $fn === 'net_get_interfaces');
    }
}
foreach (Tables::NEW_CLASSES as $cl => $since) {
    $check("class $cl since $since", (class_exists($cl, false) || interface_exists($cl, false)) === version_compare($since, $v, '<='));
}

// command line
$run = static function (string $args) use (&$code): string {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/php8-check') . " $args 2>&1", $out, $code);
    return implode("\n", $out);
};
$site = escapeshellarg(__DIR__ . '/fixtures/old-site');
$out = $run($site);
$check('exit code 1 when errors are found', $code === 1);
$check('vendor is skipped and said so', str_contains($out, 'Skipped: vendor/') && !str_contains($out, 'vendor/lib.php'), $out);
$run("--fail-on=none $site");
$check('--fail-on=none', $code === 0);
$run('--nonsense .');
$check('unknown option gives 2', $code === 2);
$run('/no/such/folder');
$check('missing folder gives 2', $code === 2);
$j = json_decode($run("--format=json --level=error $site"), true);
$check('json can be read', is_array($j) && $j['files'] === 3 && count(array_unique(array_column($j['findings'], 'level'))) === 1);

foreach ($bad as $b) {
    echo "FAIL $b\n";
}
printf("PHP %s: %d passed, %d failed\n", PHP_VERSION, $ok, count($bad));
exit($bad ? 1 : 0);
