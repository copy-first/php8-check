<?php
declare(strict_types=1);

namespace CopyFirst\Php8Check;

/**
 * Looks for code that stops working, changes its result or gives notices on newer PHP.
 *
 * Levels
 *   error       fatal error, or the call fails every time
 *   changed     runs without a fatal error, but the result is different
 *   deprecated  still works, writes a notice
 */
final class Checker
{
    /** @var list<array<string, mixed>> */
    private array $found = [];
    /** @var array<string, string> name => code; tokens are made again in run(), keeping them all needs gigabytes */
    private array $files = [];
    /** @var array<string, true> lower-case full names of functions declared in the project */
    private array $functions = [];
    /** @var array<string, list<array<string, mixed>>> lower-case class name => declarations */
    private array $classes = [];
    /** @var array<string, true> constants declared in the project */
    private array $constants = [];
    /** @var array<string, true> variables the project assigns itself, such as $HTTP_GET_VARS */
    private array $assigned = [];
    /** @var array<string, list<array<string, mixed>>> */
    private array $byFunction = [];
    private ?string $charset = null;
    /** @var array<string, int> charset => number of files that name it */
    private array $charsets = [];
    /** @var array<string, true> words that appear once per project in a decisive place */
    private array $seen = [];
    private SourceFile $f;

    public function __construct(private readonly string $from = '5.2', private readonly string $to = '8.5')
    {
    }

    public function add(string $name, string $code): void
    {
        $f = new SourceFile($name, $code);
        $this->files[$name] = $code;
        foreach ($f->functions as $fn) {
            if ($fn['name'] !== null && $fn['class'] === null) {
                $full = strtolower(ltrim($fn['ns'] . '\\' . $fn['name'], '\\'));
                $this->functions[$full] = true;
                $this->byFunction[$full][] = $fn;
            }
        }
        foreach ($f->classes as $c) {
            if ($c['name'] !== null) {
                $this->classes[strtolower($c['name'])][] = $c;
            }
        }
        foreach ($f->t as $i => [$id, $s]) {
            if ($id === T_CONST) {
                for ($j = $i + 1; isset($f->t[$j]) && !$f->is($j, ';'); $j++) {
                    if ($f->is($j + 1, '=')) {
                        $this->constants[$f->text($j)] = true;
                    }
                }
            } elseif ($id === T_STRING && strtolower($s) === 'define' && $f->is($i + 1, '(') && ($v = $f->literal($i + 2)) !== null) {
                $this->constants[$v] = true;
                if (($args = $f->args($i + 1)) && isset($args[2]) && strtolower($f->text($args[2][0])) === 'true') {
                    $this->constants[strtolower($v)] = true;
                }
            } elseif ($id === T_VARIABLE && isset(Tables::VARIABLES[$s]) && $f->is($i + 1, '=')) {
                $this->assigned[$s] = true;
            } elseif ($id === T_STRING && in_array(strtolower($s), ['mysqli_report', 'attr_errmode', 'errmode_exception', 'report_mode'], true)) {
                $this->seen[strtolower($s)] = true;
            }
        }
        if (preg_match_all('/charset\s*=\s*["\']?\s*(utf-8|windows-125\d|cp125\d|koi8-[ru]|iso-8859-\d+|gb2312|big5|euc-(?:jp|kr)|shift_jis)/i', $code, $m)) {
            foreach (array_unique(array_map('strtolower', $m[1])) as $cs) {
                $this->charsets[$cs] = ($this->charsets[$cs] ?? 0) + 1;
            }
        }
    }

    /** @return list<array{file: string, line: int, level: string, rule: string, since: string, problem: string, fix: string, code: string, guarded: bool}> */
    public function run(): array
    {
        $this->found = [];
        arsort($this->charsets);
        $top = array_key_first($this->charsets);
        $this->charset = $top === 'utf-8' ? null : $top;        // one old readme in a UTF-8 project proves nothing
        foreach ($this->files as $name => $code) {
            $this->f = new SourceFile((string) $name, $code);
            $this->filesAndTags();
            $this->declarations();
            $this->classRules();
            $this->walk();
            $this->operators();
            $this->emptyStrings();
            $this->parseErrors();
        }
        usort($this->found, static fn ($a, $b) => [$a['file'], $a['line'], $a['rule']] <=> [$b['file'], $b['line'], $b['rule']]);
        return $this->found;
    }

    public function fileCount(): int
    {
        return count($this->files);
    }

    private function applies(string $since): bool
    {
        return version_compare($since, $this->from, '>') && version_compare($since, $this->to, '<=');
    }

    private function report(int $line, string $level, string $rule, string $since, string $problem, string $fix, bool $guarded = false): void
    {
        $code = trim($this->f->lines[$line - 1] ?? '');
        if (!$this->applies($since) || str_contains($code, 'php8-check-ignore')) {
            return;
        }
        $key = $this->f->name . ':' . $line . ':' . $rule . ':' . $problem;
        $this->found[$key] ??= [
            'file' => $this->f->name, 'line' => $line, 'level' => $level, 'rule' => $rule, 'since' => $since,
            'problem' => $problem, 'fix' => $fix, 'code' => mb_strimwidth(mb_scrub($code, 'UTF-8'), 0, 160, '...'), 'guarded' => $guarded,
        ];
    }

    /** Deprecated or removed, seen from the target version. */
    private function reportLife(int $line, string $rule, ?string $dep, ?string $rem, string $name, string $fix, bool $guarded = false): void
    {
        $fix = $fix[0] === '~' ? substr($fix, 1) : 'Use ' . $fix;       // "~" marks a whole sentence
        if ($rem !== null && version_compare($rem, $this->to, '<=')) {
            $this->report($line, 'error', $rule, $rem, "$name was removed in PHP $rem", $fix, $guarded);
        } elseif ($dep !== null) {
            $this->report($line, 'deprecated', $rule, $dep, "$name is deprecated since PHP $dep", $fix, $guarded);
        }
    }

    private function filesAndTags(): void
    {
        $f = $this->f;
        if ($f->shortTags) {
            $n = count($f->shortTags);
            $this->report(min($f->shortTags), 'changed', 'short-tag', '5.4', 'Short tag <? (' . $n . ' in this file): with short_open_tag=Off, the php.ini-development and -production value, the code is sent to the visitor', 'Write <?php, or <?= to print');
        }
        foreach ($f->hashComments as $line) {
            $this->report($line, 'error', 'hash-bracket', '8.0', 'A comment that starts with #[ is now read as an attribute', 'Put a space after #, or use //');
        }
        foreach ($f->t as [$id, $s, $line]) {
            if ($id === T_INLINE_HTML && preg_match('/<script\s+language\s*=\s*["\']?php["\']?\s*>/i', $s, $m, PREG_OFFSET_CAPTURE)) {
                $this->report($line + substr_count(substr($s, 0, $m[0][1]), "\n"), 'changed', 'script-tag', '7.0', '<script language="php"> is no longer PHP: the code is sent to the visitor', 'Write <?php ... ?>');
            }
            if ($id === T_INLINE_HTML && preg_match('/<%=?\s*(\$\w|echo\b)/', $s, $m, PREG_OFFSET_CAPTURE)) {
                $this->report($line + substr_count(substr($s, 0, $m[0][1]), "\n"), 'changed', 'asp-tag', '7.0', 'ASP tag <% is no longer PHP: the code is sent to the visitor', 'Write <?php ... ?>');
            }
        }
    }

    private function declarations(): void
    {
        $f = $this->f;
        foreach ($f->functions as $fn) {
            $line = $fn['line'];
            $name = $fn['name'] === null ? null : strtolower($fn['name']);
            if ($name !== null && $fn['class'] === null) {
                if ($name === '__autoload' && $fn['ns'] === '') {
                    $this->report($line, 'error', 'autoload', '8.0', 'function __autoload() is no longer allowed', 'Register it: spl_autoload_register(function ($class) { ... })');
                }
                if ($fn['ns'] === '' && isset(Tables::NEW_FUNCTIONS[$name]) && !$this->guarded($fn['at'], $name)) {
                    $v = Tables::NEW_FUNCTIONS[$name];
                    $this->report($line, 'error', 'function-taken', $v, "PHP $v has its own $name(): declaring it again is a fatal error", "Wrap it: if (!function_exists('$name')) { ... }, or rename it");
                }
                if (isset(Tables::RESERVED_FUNCTION[$name])) {
                    $this->report($line, 'error', 'reserved-word', Tables::RESERVED_FUNCTION[$name], "'$name' is a keyword and cannot be a function name", 'Rename the function');
                }
            }
            $names = [];
            $optional = null;
            foreach ($fn['params'] as $k => $p) {
                if ($p['name'] === null) {
                    continue;
                }
                if (isset($names[$p['name']])) {
                    $this->report($f->line($p['at']), 'error', 'duplicate-parameter', '7.0', "Two parameters are called {$p['name']}", 'Rename one of them');
                }
                $names[$p['name']] = true;
                if ($p['name'] === '$this') {
                    $this->report($f->line($p['at']), 'error', 'this-parameter', '7.1', '$this cannot be a parameter', 'Rename the parameter');
                }
                $implicitNull = $p['default'] === 'null' && $p['type'] && !in_array('null', $p['type'], true) && !in_array('?', $p['type'], true) && !in_array('mixed', $p['type'], true);
                if ($implicitNull) {
                    $this->report($f->line($p['at']), 'deprecated', 'implicit-null', '8.4', "Parameter {$p['name']} has a type and the default null, but the type does not allow null", 'Write ?' . implode('', $p['type']) . " {$p['name']} = null");
                }
                if ($p['default'] !== null && !$implicitNull) {
                    $optional ??= $p['name'];
                } elseif ($p['default'] === null && !$p['variadic'] && $optional !== null) {
                    $this->report($f->line($p['at']), 'deprecated', 'optional-first', '8.0', "Optional parameter $optional stands before the required {$p['name']}", "Move $optional to the end, or delete its default value");
                    $optional = null;
                }
            }
        }
    }

    private function classRules(): void
    {
        $f = $this->f;
        foreach ($f->classes as $c) {
            $line = $f->line($c['at']);
            $name = $c['name'] === null ? null : strtolower($c['name']);
            if ($name !== null && isset(Tables::RESERVED_CLASS[$name])) {
                $this->report($line, 'error', 'reserved-word', Tables::RESERVED_CLASS[$name], "'{$c['name']}' is reserved and cannot be a class name", 'Rename the class');
            }
            if ($name !== null && $c['ns'] === '' && isset(Tables::NEW_CLASSES[$name]) && !$this->guarded($c['at'], $name) && !preg_match('/^\s*(if|return)\b/', $f->text($c['at'] - 1))) {
                $v = Tables::NEW_CLASSES[$name];
                $this->report($line, 'error', 'class-taken', $v, "PHP $v has its own class {$c['name']}: declaring it again is a fatal error", 'Rename the class or put it in a namespace');
            }
            // PHP 4 constructors never worked inside a namespace, so there nothing changes
            if ($name !== null && $c['kind'] === T_CLASS && $c['ns'] === '' && isset($c['methods'][$name]) && !isset($c['methods']['__construct']) && !$c['methods'][$name]['static']) {
                $this->report($c['methods'][$name]['line'], 'changed', 'old-constructor', '8.0', "{$c['name']}() is no longer the constructor: new {$c['name']} runs without it", 'Rename the method to __construct()');
            }
            if ($c['kind'] === T_CLASS || $c['kind'] === T_ENUM) {
                foreach ($c['interfaces'] as $if) {
                    foreach (Tables::TYPED_METHODS[$if] ?? [] as $m => $type) {
                        $fn = $c['methods'][$m] ?? null;
                        if ($fn && !$fn['typed'] && !str_contains($fn['attributes'], 'returntypewillchange')) {
                            $this->report($fn['line'], 'deprecated', 'return-type', '8.1', "{$fn['name']}() implements a built-in interface without its return type", "Add : $type, or the line #[\\ReturnTypeWillChange] above it");
                        }
                    }
                }
                if (in_array('serializable', $c['interfaces'], true) && !isset($c['methods']['__serialize'])) {
                    $this->report($line, 'deprecated', 'serializable', '8.1', 'Serializable without __serialize() and __unserialize()', 'Add both methods');
                }
            }
            $this->dynamicProperties($c);
        }
    }

    /** @param array<string, mixed> $c */
    private function dynamicProperties(array $c): void
    {
        if ($c['kind'] !== T_CLASS || $c['traits'] || str_contains($c['attributes'], 'allowdynamicproperties')) {
            return;
        }
        $known = [];
        foreach ($this->chain($c) as $k) {
            if ($k === null || $k['traits'] || isset($k['methods']['__set']) || str_contains($k['attributes'], 'allowdynamicproperties')) {
                return;                                 // a parent we cannot see, or the class handles it itself
            }
            $known += $k['props'];
            foreach ($k['methods']['__construct']['params'] ?? [] as $p) {
                if ($p['promoted']) {
                    $known[substr((string) $p['name'], 1)] = true;
                }
            }
        }
        $f = $this->f;
        for ($i = $c['open'] + 1; $i < $c['close']; $i++) {
            if ($f->id($i) === T_VARIABLE && $f->text($i) === '$this' && $f->id($i + 1) === T_OBJECT_OPERATOR && $f->id($i + 2) === T_STRING
                && $f->is($i + 3, '=') && !isset($known[$f->text($i + 2)])
                && ($f->classAt($i)['key'] ?? null) === $c['key']
                && ($f->functionAt($i)['name'] ?? null) !== null) {    // a closure may be bound to another object
                $p = $f->text($i + 2);
                $known[$p] = true;
                $this->report($f->line($i), 'deprecated', 'dynamic-property', '8.2', "Property \$$p is created without being declared in class " . ($c['name'] ?? 'class@anonymous'), "Declare it in the class: public \$$p;");
            }
        }
    }

    /** @return list<array<string, mixed>|null> the class and its parents; null = a parent that is not in the project */
    private function chain(array $c): array
    {
        $out = [$c];
        $seen = [];
        while ($c['parent'] !== null) {
            $p = strtolower($c['parent']);
            if (isset($seen[$p]) || !isset($this->classes[$p]) || count($this->classes[$p]) > 1) {
                $out[] = $p === 'stdclass' ? $c : null;
                break;
            }
            $seen[$p] = true;
            $out[] = $c = $this->classes[$p][0];
        }
        return $out;
    }

    private function walk(): void
    {
        $f = $this->f;
        foreach ($f->t as $i => [$id, $s, $line]) {
            if ($id === T_STRING_CAST || $id === T_INT_CAST || $id === T_BOOL_CAST || $id === T_DOUBLE_CAST || $id === T_UNSET_CAST) {
                $this->casts($i);
            }
            if ($id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $simple = $f->id($i + 1) === T_STRING_VARNAME;
                $this->report($line, 'deprecated', 'dollar-brace', '8.2', '"${name}" inside a string is deprecated', $simple ? 'Write {$' . $f->text($i + 1) . '...}' : 'Write {${expression}}');
            }
            if (isset($f->plain[$i])) {
                if ($id === T_VARIABLE) {
                    $this->variable($i);
                }
                continue;
            }
            if ($id === T_VARIABLE) {
                $this->variable($i);
            }
            if ($f->is($i, '{')) {
                $this->curlyOffset($i);
            }
            if ($f->is($i, '[') && $f->id($i + 1) === T_STRING && $f->is($i + 2, ']')) {
                $this->bareKey($i);
            }
            if ($f->is($i, '`') && !isset($f->plain[$i - 1]) && ($i === 0 || !isset($f->plain[$i]))) {
                $this->report($line, 'deprecated', 'backtick', '8.5', 'The backtick operator is deprecated', 'Use shell_exec()');
            }
            if ($id === T_NEW && $f->text($i - 1) === '&' && $f->is($i - 2, '=')) {
                $this->report($line, 'error', 'new-by-reference', '7.0', '=& new is a parse error', 'Write = new');
            }
            if ($s === '&' && $f->id($i + 1) === T_VARIABLE && $f->is($i - 1, '(', ',') && ($open = $f->in[$i]) > 0 && $f->is($open, '(') && $f->isName($open - 1)
                && !in_array($f->id($open - 2), [T_FUNCTION, T_FN], true) && !($f->text($open - 2) === '&' && $f->id($open - 3) === T_FUNCTION)) {
                $this->report($line, 'error', 'call-by-reference', '5.4', 'A call with &' . $f->text($i + 1) . ' is a parse error', 'Delete the &; the function itself declares the reference');
            }
            if ($id === T_DOUBLE_COLON) {
                $this->staticCall($i);
            }
            if ($id === T_CASE && ($f->classAt($i)['kind'] ?? 0) !== T_ENUM) {
                for ($j = $i + 1; isset($f->t[$j]) && !$f->is($j, ':', ';'); $j++) {
                    if (isset($f->pair[$j]) && $f->pair[$j] > $j) {
                        $j = $f->pair[$j];
                    } elseif ($f->is($j, '?')) {
                        break;
                    }
                }
                if ($f->is($j, ';')) {
                    $this->report($f->line($j), 'deprecated', 'case-semicolon', '8.5', 'case ends with a semicolon', 'End it with a colon');
                }
            }
            if ($f->isName($i)) {
                $f->is($i + 1, '(') ? $this->call($i) : $this->constant($i);
            }
        }
    }

    private function casts(int $i): void
    {
        $word = strtolower(preg_replace('/[^a-z]/i', '', $this->f->text($i)));
        $line = $this->f->line($i);
        if ($word === 'real') {
            $this->report($line, 'error', 'cast', '8.0', 'The (real) cast is a parse error', 'Use (float)');
        } elseif ($word === 'unset') {
            $this->report($line, 'error', 'cast', '8.0', 'The (unset) cast is a parse error', 'Assign null');
        } elseif (isset(['integer' => 1, 'boolean' => 1, 'double' => 1, 'binary' => 1][$word])) {
            $short = ['integer' => 'int', 'boolean' => 'bool', 'double' => 'float', 'binary' => 'string'][$word];
            $this->report($line, 'deprecated', 'cast', '8.5', "The ($word) cast is deprecated", "Use ($short)");
        }
    }

    private function variable(int $i): void
    {
        $f = $this->f;
        $s = $f->text($i);
        if (isset(Tables::VARIABLES[$s]) && !isset($this->assigned[$s])) {
            [$since, $fix] = Tables::VARIABLES[$s];
            $this->report($f->line($i), 'changed', 'removed-variable', $since, "$s is no longer filled by PHP, it is empty", 'Use ' . $fix, $this->guarded($i, null));
        }
        if ($s === '$GLOBALS' && !isset($f->plain[$i]) && !$f->is($i + 1, '[') && ($f->text($i - 1) === '&' || $f->is($i + 1, '='))) {
            $this->report($f->line($i), 'error', 'globals', '8.1', '$GLOBALS can no longer be assigned or taken by reference as a whole', "Work with single entries: \$GLOBALS['name']");
        }
        if (!isset($f->plain[$i]) && $f->is($i + 1, '[')) {
            if ($f->id($i - 1) === T_OBJECT_OPERATOR && !$f->is($i - 2, '{')) {
                $this->report($f->line($i), 'changed', 'variable-order', '7.0', "->{$s}[...] now means ->{{$s}}[...]; PHP 5 read ->{{$s}[...]}", 'Write the braces you mean');
            } elseif ($f->is($i - 1, '$')) {
                $this->report($f->line($i), 'changed', 'variable-order', '7.0', "\${$s}[...] now means \${{$s}}[...]; PHP 5 read \${{$s}[...]}", 'Write the braces you mean');
            }
        }
    }

    private function curlyOffset(int $i): void
    {
        $f = $this->f;
        $close = $f->pair[$i] ?? null;
        if ($close === null || $close === $i + 1) {
            return;
        }
        $isVar = $f->id($i - 1) === T_VARIABLE;
        $isProp = $f->id($i - 1) === T_STRING && in_array($f->id($i - 2), [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
        $isElement = $f->is($i - 1, ']') && isset($f->pair[$i - 1]) && $f->id($f->pair[$i - 1]) !== T_ATTRIBUTE;
        if (!$isVar && !$isProp && !$isElement) {
            return;
        }
        if ($isVar && (in_array($f->id($i - 2), [T_STRING, T_ARRAY, T_CALLABLE, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_READONLY, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true))) {
            return;                                     // property hooks of PHP 8.4: public string $name { get => ... }
        }
        for ($j = $i + 1; $j < $close; $j++) {
            if ($f->is($j, ';')) {
                return;                                 // a block of code, not an offset
            }
        }
        $this->report($f->line($i), 'error', 'curly-offset', '8.0', 'Offset in curly braces is a fatal error', 'Use square brackets: [ ]');
    }

    private function bareKey(int $i): void
    {
        $f = $this->f;
        $key = $f->text($i + 1);
        if (!in_array($f->id($i - 1), [T_VARIABLE, T_STRING], true) && !$f->is($i - 1, ']', ')', '}')) {
            return;                                     // [FOO] as an array, not $x[FOO]
        }
        if ($f->id($i - 1) === T_STRING && $f->id($i - 2) !== T_OBJECT_OPERATOR) {
            return;
        }
        // an unknown name in capitals is usually a constant from a library that was not scanned
        if (strtoupper($key) === $key || isset($this->constants[$key]) || isset($this->constants[strtolower($key)]) || defined($key)) {
            return;
        }
        $this->report($f->line($i), 'error', 'bare-key', '8.0', "Array key [$key] without quotes: undefined constant stops the page", "Write ['$key']");
    }

    private function constant(int $i): void
    {
        $f = $this->f;
        $name = ltrim($f->text($i), '\\');
        if (!isset(Tables::CONSTANTS[$name]) || isset($this->constants[$name]) || in_array($f->id($i - 1), [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST, T_FUNCTION, T_CLASS, T_NULLSAFE_OBJECT_OPERATOR], true)
            || $f->id($i + 1) === T_DOUBLE_COLON || $f->id($i + 1) === T_VARIABLE) {
            return;
        }
        [$dep, $rem, $fix] = Tables::CONSTANTS[$name];
        $this->reportLife($f->line($i), 'removed-constant', $dep, $rem, $name, $fix, $this->guarded($i, $name));
    }

    private function staticCall(int $i): void
    {
        $f = $this->f;
        if (!$f->isName($i - 1) || $f->id($i + 1) !== T_STRING || !$f->is($i + 2, '(')) {
            return;
        }
        $class = strtolower($f->shortName($f->text($i - 1)));
        $method = strtolower($f->text($i + 1));
        if (isset(['self' => 1, 'parent' => 1, 'static' => 1][$class]) || !isset($this->classes[$class]) || count($this->classes[$class]) > 1) {
            return;
        }
        $target = null;
        foreach ($this->chain($this->classes[$class][0]) as $c) {
            if ($c === null || $c['traits'] || isset($c['methods']['__callstatic'])) {
                return;
            }
            $target ??= $c['methods'][$method] ?? null;
        }
        if ($target === null || $target['static']) {
            return;
        }
        $inside = $f->classAt($i);
        $caller = $f->functionAt($i);
        if ($inside !== null && ($caller === null || !$caller['static'])) {
            foreach ($this->chain($inside) as $c) {
                if ($c === null || strtolower((string) $c['name']) === $class) {
                    return;                             // Parent::method() on the same object is fine
                }
            }
        }
        $this->report($f->line($i), 'error', 'static-call', '8.0', $f->text($i - 1) . '::' . $f->text($i + 1) . '() is called as static, but the method is not static', 'Create the object first, or declare the method static if it does not use $this');
    }

    private function call(int $i): void
    {
        $f = $this->f;
        $prev = $f->id($i - 1);
        if (in_array($prev, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true) || ($f->text($i - 1) === '&' && $f->id($i - 2) === T_FUNCTION)) {
            return;
        }
        $raw = $f->text($i);
        $line = $f->line($i);
        $name = strtolower(ltrim($raw, '\\'));
        if ($prev === T_NEW) {
            if ($name === 'pdo' && !isset($this->seen['attr_errmode']) && !isset($this->seen['pdo-told'])) {
                $this->seen['pdo-told'] = true;
                $this->report($line, 'changed', 'pdo-errors', '8.0', 'PDO now throws an exception on a failed query; the project never sets PDO::ATTR_ERRMODE (reported once)', 'Check how errors are handled, or set ATTR_ERRMODE yourself');
            }
            if ($name === 'mysqli') {
                $this->mysqliErrors($line);
            }
            return;
        }
        if (str_contains($name, '\\') || $f->id($i) === T_NAME_RELATIVE || isset($f->useFunctions[$name])) {
            return;
        }
        $ns = strtolower($f->namespaceAt($i));
        if (isset($this->functions[$name]) || ($f->id($i) !== T_NAME_FULLY_QUALIFIED && $ns !== '' && isset($this->functions["$ns\\$name"]))) {
            return;                                     // the project has its own function with this name
        }
        $args = $f->args($i + 1);
        $n = count($args);
        $spread = false;
        $named = [];
        foreach ($args as [$a, $b]) {
            $spread = $spread || $f->id($a) === T_ELLIPSIS;
            if ($f->id($a) === T_STRING && $f->is($a + 1, ':')) {
                $named[$f->text($a)] = true;
            }
        }
        $table = Tables::functions();
        if (isset($table[$name])) {
            $this->reportLife($line, 'removed-function', $table[$name][0], $table[$name][1], "$name()", $table[$name][2], $this->guarded($i, $name));
            return;
        }
        foreach (Tables::MOVED as $prefix => [$since, $ext]) {
            if (str_starts_with($name, $prefix)) {
                $this->report($line, 'changed', 'moved-extension', $since, "$name(): the $ext extension is no longer part of PHP $since", "Check that the new server has $ext from PECL, or move to a library", $this->guarded($i, $name));
                return;
            }
        }
        if ($spread) {
            return;
        }
        $first = $args[0][0] ?? -1;
        $single = $n > 0 && $args[0][0] === $args[0][1];
        switch ($name) {
            case 'preg_replace':
            case 'preg_filter':
                $this->evalModifier($args, $line);
                break;
            case 'implode':
            case 'join':
                if ($n === 2 && $args[1][0] === $args[1][1] && $f->literal($args[1][0]) !== null && $f->literal($first) === null && !$f->is($args[0][1], '"')) {
                    $this->report($line, 'error', 'implode-order', '8.0', "$name() with the array first stops with a TypeError", "Separator first: $name(" . $f->text($args[1][0]) . ', ...)');
                }
                break;
            case 'parse_str':
            case 'mb_parse_str':
                if ($n === 1) {
                    $this->report($line, 'error', 'missing-argument', '8.0', "$name() needs the second argument", "$name(\$text, \$result) and read \$result");
                }
                break;
            case 'mktime':
            case 'gmmktime':
                if ($n === 0) {
                    $this->report($line, 'error', 'missing-argument', '8.0', "$name() without arguments stops with an error", 'Use time()');
                } elseif ($n > 6) {
                    $this->report($line, 'error', 'extra-argument', '8.0', "$name() no longer takes the seventh argument \$is_dst", 'Delete the argument');
                }
                break;
            case 'crypt':
                if ($n === 1) {
                    $this->report($line, 'error', 'missing-argument', '8.0', 'crypt() needs a salt', 'Use password_hash() and password_verify()');
                }
                break;
            case 'define':
                if ($n === 3 && strtolower($f->text($args[2][0])) === 'true') {
                    $this->report($line, 'changed', 'constant-case', '8.0', 'define() with true: the constant is case-sensitive now', 'Delete the third argument and use one spelling everywhere');
                }
                break;
            case 'assert':
                if ($single && $f->literal($first) !== null) {
                    $this->report($line, 'changed', 'assert-string', '8.0', 'assert() no longer runs a string as code, the check always passes', 'Write the condition without quotes');
                }
                break;
            case 'setlocale':
                if ($n > 0 && str_starts_with((string) $f->literal($first), 'LC_')) {
                    $this->report($line, 'error', 'setlocale-string', '8.0', 'setlocale() no longer takes the category as a string', 'Use the constant: ' . $f->literal($first));
                }
                break;
            case 'get_class':
            case 'get_parent_class':
                if ($n === 0) {
                    $this->report($line, 'deprecated', 'missing-argument', '8.3', "$name() without an argument is deprecated", $name === 'get_class' ? 'Use self::class or __CLASS__' : 'Use parent::class');
                }
                break;
            case 'trigger_error':
            case 'user_error':
                if ($n === 2 && $f->text($args[1][0]) === 'E_USER_ERROR') {
                    $this->report($line, 'deprecated', 'user-error', '8.4', 'E_USER_ERROR in trigger_error() is deprecated', 'Throw an exception or call exit()');
                }
                break;
            case 'session_set_save_handler':
                if ($n > 2) {
                    $this->report($line, 'deprecated', 'session-handler', '8.4', 'session_set_save_handler() with separate functions is deprecated', 'Pass one object that implements SessionHandlerInterface');
                }
                break;
            case 'fputcsv':
            case 'fgetcsv':
            case 'str_getcsv':
                if ($n > 0 && $n < ($name === 'str_getcsv' ? 4 : 5) && !isset($named['escape'])) {
                    $this->report($line, 'deprecated', 'csv-escape', '8.4', "$name() without the \$escape argument is deprecated", 'Pass it: escape: "\\\\" keeps the old result, escape: "" is standard CSV');
                }
                break;
            case 'set_error_handler':
                $this->errorHandler($args, $line);
                break;
            case 'ini_set':
            case 'ini_alter':
                $key = strtolower((string) $f->literal($first));
                if (isset(Tables::INI[$key])) {
                    $this->report($line, 'changed', 'removed-setting', Tables::INI[$key], "The setting $key no longer exists, ini_set() returns false", 'Delete the line and check the code that relied on it', $this->guarded($i, null));
                }
                break;
            case 'mysqli_connect':
            case 'mysqli_init':
                $this->mysqliErrors($line);
                break;
            case 'htmlspecialchars':
            case 'htmlentities':
            case 'html_entity_decode':
                if ($this->charset !== null && $n < 3 && !isset($named['encoding'])) {
                    $this->report($line, 'changed', 'charset', '5.4', "$name() expects UTF-8 now, but a page of this project is in {$this->charset}: text with letters outside a-z is lost", "Pass the charset as the third argument, or convert the project to UTF-8");
                }
                break;
        }
        if (in_array($name, Tables::CALLBACK_TAKERS, true) && $name !== 'is_callable') {
            foreach ($args as [$a, $b]) {
                $cb = $a === $b ? strtolower((string) $f->literal($a)) : '';
                if (isset($table[$cb]) && !isset($this->functions[$cb])) {
                    $this->reportLife($f->line($a), 'removed-function', $table[$cb][0], $table[$cb][1], "$cb() (passed by name)", $table[$cb][2], $this->guarded($i, $cb));
                }
            }
        }
    }

    private function mysqliErrors(int $line): void
    {
        if (!isset($this->seen['mysqli_report']) && !isset($this->seen['report_mode']) && !isset($this->seen['mysqli-told'])) {
            $this->seen['mysqli-told'] = true;
            $this->report($line, 'changed', 'mysqli-errors', '8.1', 'mysqli now throws an exception on a failed query; the project never calls mysqli_report() (reported once)', 'Check how errors are handled; mysqli_report(MYSQLI_REPORT_OFF) brings the old way back');
        }
    }

    /** @param list<array{int, int}> $args */
    private function errorHandler(array $args, int $line): void
    {
        $f = $this->f;
        if (!$args) {
            return;
        }
        $fn = null;
        $name = $f->literal($args[0][0]);
        if ($name !== null && $args[0][0] === $args[0][1]) {
            $fn = $this->byFunction[strtolower(ltrim($name, '\\'))][0] ?? null;
        } elseif ($f->id($args[0][0]) === T_FUNCTION) {
            foreach ($f->functions as $x) {
                $fn = $x['at'] === $args[0][0] ? $x : $fn;
            }
        }
        $p = $fn['params'][4] ?? null;
        if ($p && $p['default'] === null && !$p['variadic']) {
            $this->report($line, 'error', 'error-handler', '8.0', 'The error handler needs five arguments, PHP passes four ($errcontext is gone)', "Delete {$p['name']} from the handler");
        }
    }

    /** @param list<array{int, int}> $args */
    private function evalModifier(array $args, int $line): void
    {
        $f = $this->f;
        if (!$args) {
            return;
        }
        [$a, $b] = $args[0];
        for ($i = $a; $i <= $b; $i++) {
            if ($f->is($i, '[', '(') && $i > $a + 1) {
                return;                                 // a call or an index: the pattern is not written here
            }
            // only a complete literal; the last piece of a concatenation also holds the modifiers
            $last = $i === $b || $f->is($i + 1, ',', ')', ']');
            $s = $f->literal($i);
            if ($s === null || !$last || $s === '') {
                continue;
            }
            $start = $i;
            while ($start > $a && $f->is($start - 1, '.')) {
                $start -= 2;
            }
            $head = $f->literal($start);
            if ($head === null || ltrim($head) === '') {
                continue;
            }
            $open = ltrim($head)[0];
            $close = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$open] ?? $open;
            if (ctype_alnum($open) || $open === '\\') {
                continue;
            }
            $pos = strrpos($s, $close);
            if ($pos === false || ($start === $i && $pos === 0)) {
                continue;
            }
            $mods = substr($s, $pos + 1);
            if (preg_match('/^[a-zA-Z\s]*$/', $mods) && str_contains($mods, 'e')) {
                $this->report($f->line($i), 'error', 'eval-modifier', '7.0', 'preg_replace() with the /e modifier returns NULL: the text disappears', 'Use preg_replace_callback()');
            }
        }
    }

    /** Nested ?: without brackets, and + or - after a dot. */
    private function operators(): void
    {
        $f = $this->f;
        $new = ['open' => [], 'done' => false, 'allShort' => true, 'dot' => false];
        $state = [];
        foreach ($f->t as $i => [$id, $s, $line]) {
            if (isset($f->plain[$i])) {
                continue;
            }
            $depth = $f->in[$i];
            if (isset($f->pair[$i]) && $f->pair[$i] > $i) {
                $state[$i] = $new;
                if ($f->is($i, '{')) {
                    $state[$depth] = $new;
                }
                continue;
            }
            $state[$depth] ??= $new;
            $x = &$state[$depth];
            if ($f->is($i, ';', ',', '=') || in_array($id, [T_DOUBLE_ARROW, T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR, T_RETURN, T_ECHO, T_PRINT, T_OPEN_TAG, T_CLOSE_TAG, T_CASE, T_CONCAT_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_COALESCE_EQUAL, T_OPEN_TAG_WITH_ECHO, T_FN, T_THROW, T_INCLUDE, T_REQUIRE, T_INCLUDE_ONCE, T_REQUIRE_ONCE], true) || $f->is($i, '}')) {
                $x = $new;
                unset($x);
                continue;
            }
            if ($f->is($i, '?') && $this->operand($i - 1)) {
                $short = $f->is($i + 1, ':');
                if ($x['done'] && !$x['open'] && !($short && $x['allShort'])) {
                    $this->report($line, 'error', 'nested-ternary', '8.0', 'Nested a ? b : c ? d : e without brackets is a fatal error', 'PHP 5 and 7 read it as (a ? b : c) ? d : e; add the brackets you mean');
                }
                $x['open'][] = $short;
                $x['dot'] = false;
            } elseif ($f->is($i, ':') && $x['open']) {
                $x['allShort'] = array_pop($x['open']) && $x['allShort'];
                $x['done'] = !$x['open'];
                $x['dot'] = false;
            } elseif ($f->is($i, '.')) {
                $x['dot'] = true;
            } elseif ($f->is($i, '+', '-') && $x['dot'] && $this->operand($i - 1)) {
                $this->report($line, 'changed', 'concat-order', '8.0', "'a' . \$b $s \$c now counts \$b $s \$c first; before it joined 'a' . \$b first", 'Put brackets around the part that belongs together');
                $x['dot'] = false;
            } elseif (in_array($id, [T_BOOLEAN_AND, T_BOOLEAN_OR, T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_SPACESHIP, T_COALESCE], true) || $f->is($i, '<', '>')) {
                $x['dot'] = false;
            }
            unset($x);
        }
    }

    /** Does a value end at this token? Tells a binary minus from a negative number, and ?: from ?type. */
    private function operand(int $i): bool
    {
        $f = $this->f;
        return in_array($f->id($i), [T_VARIABLE, T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING, T_STRING, T_INC, T_DEC, T_END_HEREDOC, T_LINE, T_FILE, T_DIR, T_CLASS_C, T_FUNC_C, T_METHOD_C, T_NS_C, T_CLASS, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            || $f->is($i, ')', ']', '}', '"', '`');
    }

    /** $x = ''; and later $x[] = or $x += in the same function, with nothing else assigned in between. */
    private function emptyStrings(): void
    {
        $f = $this->f;
        $empty = [];
        $scopeOf = fn (int $i): int => $f->functionAt($i)['open'] ?? -1;
        foreach ($f->t as $i => [$id, $s, $line]) {
            if ($id !== T_VARIABLE || isset($f->plain[$i]) || in_array($f->id($i - 1), [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true) || $f->is($i - 1, '$')) {
                continue;
            }
            $isEmpty = $f->is($i + 1, '=') && $f->literal($i + 2) === '' && $f->is($i + 3, ';')
                && ($f->is($i - 1, ';', '{', '}') || $f->id($i - 1) === T_OPEN_TAG);     // not "else $x = '';"
            if (!$isEmpty && !$empty) {
                continue;
            }
            $key = $scopeOf($i) . $s;
            if ($isEmpty) {
                $empty[$key] = [$line, $f->pair[$f->in[$i]] ?? PHP_INT_MAX];
                continue;
            }
            if (!isset($empty[$key])) {
                continue;
            }
            if ($i > $empty[$key][1]) {                 // set inside an if block that is over: not certain any more
                unset($empty[$key]);
                continue;
            }
            if ($f->is($i + 1, '[') && $f->is($i + 2, ']') && $f->is($i + 3, '=')) {
                $this->report($line, 'error', 'empty-string-array', '7.1', "$s was set to '' on line {$empty[$key][0]}; {$s}[] = stops with an error", "Start with $s = [];");
            } elseif (in_array($f->id($i + 1), [T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL], true)) {
                $this->report($line, 'error', 'empty-string-sum', '8.0', "$s was set to '' on line {$empty[$key][0]}; {$f->text($i + 1)} stops with a TypeError", "Start with $s = 0;");
            } elseif (($f->is($i + 1, '=', '[') || str_ends_with($f->text($i + 1), '=') || $f->text($i - 1) === '&' || ($f->is($i - 1, '(', ',') && $f->is($i + 1, ')', ',')) || $f->id($i - 1) === T_AS || $f->id($i - 1) === T_DOUBLE_ARROW) === false) {
                continue;                               // only read
            }
            unset($empty[$key]);                        // got another value, or may have
        }
    }

    private function parseErrors(): void
    {
        $e = $this->f->parseError;
        if ($e === null) {
            return;
        }
        $line = $e->getLine();
        foreach ($this->found as $x) {
            if ($x['file'] === $this->f->name && $x['level'] === 'error' && abs($x['line'] - $line) <= 1) {
                return;                                 // already explained by a rule
            }
        }
        $this->report($line, 'error', 'parse-error', '8.0', 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ' cannot read the file: ' . $e->getMessage(), 'Fix the syntax; PHP shows one such error per file, so run the check again after it');
    }

    /**
     * Is the code inside a check such as if (function_exists('each')) or if (PHP_VERSION_ID < 70000)?
     * Such calls are probably never reached on new PHP. They are counted and shown with --guarded.
     */
    private function guarded(int $i, ?string $name): bool
    {
        $f = $this->f;
        $from = $i;
        while ($from > 0 && !$f->is($from - 1, ';', '{', '}') && $f->id($from - 1) !== T_OPEN_TAG) {
            $from--;
        }
        if ($this->hasGuard($from, $i, $name)) {
            return true;
        }
        for ($open = $f->in[$i]; $open > 0; $open = $f->in[$open]) {
            if (!$f->is($open, '{')) {
                continue;
            }
            $a = $open;
            while ($a > 0 && !$f->is($a - 1, ';', '{', '}') && $f->id($a - 1) !== T_OPEN_TAG) {
                $a--;
            }
            if ($this->hasGuard($a, $open, $name)) {
                return true;
            }
        }
        return false;
    }

    private function hasGuard(int $a, int $b, ?string $name): bool
    {
        $f = $this->f;
        for ($k = $a; $k < $b; $k++) {
            $s = ltrim(strtolower($f->text($k)), '\\');
            if ($name !== null && in_array($s, ['function_exists', 'is_callable', 'defined', 'class_exists'], true) && strtolower((string) $f->literal($k + 2)) === strtolower($name)) {
                return true;
            }
            if (in_array($s, ['php_version', 'php_version_id', 'php_major_version', 'phpversion', 'version_compare', 'extension_loaded', 'libxml_version'], true)) {
                return true;
            }
        }
        return false;
    }
}
