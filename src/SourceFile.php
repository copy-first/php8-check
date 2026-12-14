<?php
declare(strict_types=1);

namespace CopyFirst\Php8Check;

/**
 * One PHP file as a flat list of tokens without spaces and comments.
 * The file is only read and split into tokens. It is never included or executed.
 */
final class SourceFile
{
    /** @var list<array{int, string, int}> [token id (0 = single character), text, line] */
    public array $t = [];
    /** @var array<int, int> position of an opening bracket => position of the closing one, and the reverse */
    public array $pair = [];
    /** @var array<int, int> position of a token => position of the bracket it is in, -1 = none */
    public array $in = [];
    /** @var array<int, bool> tokens that are plain text interpolation: "$row[title]" */
    public array $plain = [];
    /** @var list<string> */
    public array $lines;
    /** @var list<int> lines that use the short tag <? */
    public array $shortTags = [];
    /** @var list<int> lines where a # comment starts with #[ and is now read as an attribute */
    public array $hashComments = [];
    public ?\ParseError $parseError = null;
    /** @var list<array<string, mixed>> */
    public array $classes = [];
    /** @var list<array<string, mixed>> */
    public array $functions = [];
    /** @var array<string, string> lower-case alias => full name, from "use function" */
    public array $useFunctions = [];
    /** @var array<int, string> position => namespace that starts there */
    private array $namespaces = [];

    public function __construct(public readonly string $name, string $code)
    {
        $this->lines = preg_split('/\r\n|\n|\r/', $code);
        $code = str_ireplace('<?xml', '<!xml', $code);   // with short_open_tag=On it would count as PHP
        $code = $this->expandShortTags($code);
        $code = $this->neutraliseHashComments($code);
        try {
            token_get_all($code, TOKEN_PARSE);          // parses, does not run
        } catch (\ParseError $e) {
            $this->parseError = $e;
        }
        $line = 1;
        foreach (@token_get_all($code) as $tok) {
            if (is_array($tok)) {
                $line = $tok[2];
                if (!in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $this->t[] = $tok;
                }
                $line += substr_count($tok[1], "\n");
            } else {
                $this->t[] = [0, $tok, $line];
            }
        }
        $this->matchBrackets();
        $this->readDeclarations();
    }

    /** `<?` works only with short_open_tag=On. Read such a file as PHP anyway, and remember the line. */
    private function expandShortTags(string $code): string
    {
        if (!preg_match('/<\?(?!php|=|xml)/i', $code)) {
            return $code;
        }
        for ($round = 0; $round < 5000; $round++) {
            $out = '';
            $changed = false;
            foreach (@token_get_all($code) as $tok) {
                $s = is_array($tok) ? $tok[1] : $tok;
                if (is_array($tok) && $tok[0] === T_OPEN_TAG && preg_match('/^<\?(?!php)/i', $s)) {
                    $this->shortTags[] = $tok[2];
                    $s = '<?php ' . substr($s, 2);
                    $changed = true;
                } elseif (!$changed && is_array($tok) && $tok[0] === T_INLINE_HTML
                    && preg_match('/<\?(?!php|=|xml)/i', $s, $m, PREG_OFFSET_CAPTURE)) {
                    $this->shortTags[] = $tok[2] + substr_count(substr($s, 0, $m[0][1]), "\n");
                    $s = substr($s, 0, $m[0][1]) . '<?php ' . substr($s, $m[0][1] + 2);
                    $changed = true;                    // what follows was html and is code now: start again
                }
                $out .= $s;
            }
            $code = $out;
            if (!$changed) {
                break;
            }
        }
        return $code;
    }

    /** "#[Something is commented out" is an attribute since 8.0 and swallows the code after it. */
    private function neutraliseHashComments(string $code): string
    {
        if (!str_contains($code, '#[')) {
            return $code;
        }
        for ($round = 0; $round < 200; $round++) {
            $tokens = @token_get_all($code);
            $offset = 0;
            $hit = null;
            foreach ($tokens as $i => $tok) {
                if (is_array($tok) && $tok[0] === T_ATTRIBUTE) {
                    $j = $i + 1;
                    while (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_WHITESPACE) {
                        $j++;
                    }
                    $next = $tokens[$j] ?? null;
                    $after = $tokens[$j + 1] ?? null;
                    $isName = is_array($next) && in_array($next[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true);
                    $isAttribute = $isName && (in_array($after, [']', '(', ','], true) || (is_array($after) && $after[0] === T_WHITESPACE
                        && in_array($tokens[$j + 2] ?? null, [']', '(', ','], true)));
                    if (!$isAttribute) {
                        $hit = [$offset, $tok[2]];
                        break;
                    }
                }
                $offset += strlen(is_array($tok) ? $tok[1] : $tok);
            }
            if ($hit === null) {
                break;
            }
            $this->hashComments[] = $hit[1];
            $code = substr_replace($code, '# ', $hit[0], 1);
        }
        return $code;
    }

    private function matchBrackets(): void
    {
        $stack = [];
        $string = [];                                   // what kind of string or code we are in
        foreach ($this->t as $i => [$id, $s]) {
            $this->in[$i] = $stack ? end($stack) : -1;
            $mode = $string ? end($string) : 'code';
            if ($mode !== 'code' && $id !== T_CURLY_OPEN && $id !== T_DOLLAR_OPEN_CURLY_BRACES) {
                $this->plain[$i] = true;
            }
            if ($id === 0 && ($s === '"' || $s === '`')) {
                $mode === $s ? array_pop($string) : $string[] = $s;
                continue;
            }
            if ($id === T_START_HEREDOC) {
                $string[] = 'heredoc';
            } elseif ($id === T_END_HEREDOC) {
                array_pop($string);
            }
            if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $string[] = 'code';
                $stack[] = $i;
            } elseif ($id === T_ATTRIBUTE || ($id === 0 && ($s === '(' || $s === '[' || $s === '{'))) {
                $stack[] = $i;
            } elseif ($id === 0 && ($s === ')' || $s === ']' || $s === '}') && $stack) {
                $open = array_pop($stack);
                $this->pair[$open] = $i;
                $this->pair[$i] = $open;
                $this->in[$i] = $stack ? end($stack) : -1;
                if (in_array($this->t[$open][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    array_pop($string);
                }
            }
        }
    }

    public function is(int $i, string ...$chars): bool
    {
        return isset($this->t[$i]) && $this->t[$i][0] === 0 && in_array($this->t[$i][1], $chars, true);
    }

    public function id(int $i): int
    {
        return $this->t[$i][0] ?? -1;
    }

    public function text(int $i): string
    {
        return $this->t[$i][1] ?? '';
    }

    public function line(int $i): int
    {
        return $this->t[$i][2] ?? 0;
    }

    public function isName(int $i): bool
    {
        return in_array($this->id($i), [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true);
    }

    public function namespaceAt(int $i): string
    {
        $ns = '';
        foreach ($this->namespaces as $pos => $name) {
            if ($pos > $i) {
                break;
            }
            $ns = $name;
        }
        return $ns;
    }

    /** @return array<string, mixed>|null the innermost class around the token */
    public function classAt(int $i): ?array
    {
        $best = null;
        foreach ($this->classes as $c) {
            if ($c['open'] < $i && $i < $c['close'] && ($best === null || $c['open'] > $best['open'])) {
                $best = $c;
            }
        }
        return $best;
    }

    /** @return array<string, mixed>|null the innermost named or anonymous function around the token */
    public function functionAt(int $i): ?array
    {
        $best = null;
        foreach ($this->functions as $f) {
            if ($f['open'] !== null && $f['open'] < $i && $i < $f['close'] && ($best === null || $f['open'] > $best['open'])) {
                $best = $f;
            }
        }
        return $best;
    }

    /**
     * Arguments of a call as [first token, last token] pairs.
     * @return list<array{int, int}>
     */
    public function args(int $open): array
    {
        $close = $this->pair[$open] ?? null;
        if ($close === null || $close === $open + 1) {
            return [];
        }
        $args = [];
        $from = $open + 1;
        for ($i = $open + 1; $i <= $close; $i++) {
            if ($i === $close || ($this->in[$i] === $open && $this->is($i, ','))) {
                if ($i > $from) {
                    $args[] = [$from, $i - 1];
                }
                $from = $i + 1;
            } elseif (isset($this->pair[$i]) && $this->pair[$i] > $i) {
                $i = $this->pair[$i];
            }
        }
        return $args;
    }

    /** The value of a plain string literal, or null when the token is something else. */
    public function literal(int $i): ?string
    {
        if ($this->id($i) !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        $s = $this->text($i);
        return str_replace(['\\\\', "\\'", '\\"'], ['\\', "'", '"'], substr(ltrim($s, 'bB'), 1, -1));
    }

    private function readDeclarations(): void
    {
        $n = count($this->t);
        for ($i = 0; $i < $n; $i++) {
            $id = $this->t[$i][0];
            if ($id === T_NAMESPACE && ($this->isName($i + 1) || $this->is($i + 1, '{'))) {
                $this->namespaces[$i] = $this->isName($i + 1) ? $this->text($i + 1) : '';
            } elseif ($id === T_USE && $this->id($i + 1) === T_FUNCTION) {
                for ($j = $i + 2; $j < $n && !$this->is($j, ';'); $j++) {
                    if ($this->isName($j) && !$this->is($j + 1, '{') && $this->id($j - 1) !== T_AS) {
                        $full = $this->text($j);
                        $alias = $this->id($j + 1) === T_AS ? $this->text($j + 2) : substr((string) strrchr('\\' . $full, '\\'), 1);
                        $this->useFunctions[strtolower($alias)] = strtolower($full);
                    }
                }
            } elseif (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true) && $this->id($i - 1) !== T_DOUBLE_COLON) {
                $this->readClass($i);
            } elseif ($id === T_FUNCTION || $id === T_FN) {
                $this->readFunction($i);
            }
        }
        foreach ($this->functions as $k => $f) {
            $c = $this->classAt($f['at']);
            $parent = $this->functionAt($f['at']);
            $isMethod = $c !== null && $f['name'] !== null && ($parent === null || $parent['open'] < $c['open']);
            $this->functions[$k]['class'] = $isMethod ? $c['key'] : null;
            if ($isMethod) {
                $this->classes[$c['key']]['methods'][strtolower($f['name'])] = $this->functions[$k];
            }
        }
    }

    private function readClass(int $i): void
    {
        $anonymous = $this->id($i - 1) === T_NEW || $this->is($i + 1, '(', '{') || $this->id($i + 1) === T_EXTENDS;
        $parent = null;
        $interfaces = [];
        $mode = '';
        for ($j = $i + 1; isset($this->t[$j]) && !$this->is($j, '{', ';'); $j++) {
            if ($this->is($j, '(')) {
                $j = $this->pair[$j] ?? $j;
            } elseif ($this->id($j) === T_EXTENDS || $this->id($j) === T_IMPLEMENTS) {
                $mode = $this->text($j);
            } elseif ($this->isName($j) && strtolower($mode) === 'extends' && $this->id($i) === T_CLASS) {
                $parent = $this->shortName($this->text($j));
            } elseif ($this->isName($j) && $mode !== '') {
                $interfaces[] = strtolower($this->shortName($this->text($j)));
            }
        }
        if (!$this->is($j, '{') || !isset($this->pair[$j])) {
            return;
        }
        $close = $this->pair[$j];
        $traits = false;
        $props = [];
        for ($k = $j + 1; $k < $close; $k++) {
            if ($this->is($k, '{', '(', '[') || $this->id($k) === T_ATTRIBUTE) {
                $k = $this->pair[$k] ?? $k;
            } elseif ($this->id($k) === T_USE) {
                $traits = true;
            } elseif ($this->id($k) === T_VARIABLE) {
                $props[substr($this->text($k), 1)] = true;
            }
        }
        $this->classes[] = [
            'key' => count($this->classes), 'kind' => $this->id($i), 'name' => $anonymous ? null : $this->text($i + 1), 'at' => $i,
            'ns' => $this->namespaceAt($i), 'parent' => $parent, 'interfaces' => $interfaces, 'open' => $j, 'close' => $close,
            'traits' => $traits, 'props' => $props, 'methods' => [], 'attributes' => $this->textBefore($i),
        ];
    }

    private function readFunction(int $i): void
    {
        $j = $i + 1;
        if ($this->text($j) === '&') {
            $j++;
        }
        $name = null;
        if (!$this->is($j, '(')) {
            $name = $this->text($j);
            $j++;
        }
        if (!$this->is($j, '(') || !isset($this->pair[$j])) {
            return;                                     // "use function ..." or broken code
        }
        $params = [];
        foreach ($this->args($j) as [$from, $to]) {
            $p = ['type' => [], 'name' => null, 'default' => null, 'variadic' => false, 'promoted' => false, 'at' => $from, 'ref' => false];
            for ($k = $from; $k <= $to; $k++) {
                if ($this->id($k) === T_ATTRIBUTE) {
                    $k = $this->pair[$k] ?? $k;
                } elseif (in_array($this->id($k), [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY], true)) {
                    $p['promoted'] = true;
                } elseif ($this->id($k) === T_ELLIPSIS) {
                    $p['variadic'] = true;
                } elseif ($this->id($k) === T_VARIABLE) {
                    $p['name'] = $this->text($k);
                    if ($this->is($k + 1, '=') && $k + 1 <= $to) {
                        $p['default'] = strtolower(implode('', array_map(fn ($x) => $x[1], array_slice($this->t, $k + 2, $to - $k - 1))));
                    }
                    break;
                } elseif ($this->text($k) === '&' && $this->id($k + 1) === T_VARIABLE) {
                    $p['ref'] = true;
                } else {
                    $p['type'][] = strtolower($this->text($k));
                }
            }
            $params[] = $p;
        }
        $after = $this->pair[$j] + 1;
        if ($this->id($after) === T_USE && $this->is($after + 1, '(')) {
            $after = ($this->pair[$after + 1] ?? $after + 1) + 1;
        }
        $typed = $this->is($after, ':');
        while (isset($this->t[$after]) && !$this->is($after, '{', ';') && $this->id($after) !== T_DOUBLE_ARROW) {
            $after++;
        }
        $open = $this->is($after, '{') && $this->id($i) === T_FUNCTION ? $after : null;
        $static = false;
        for ($k = $i - 1; $k >= 0 && in_array($this->id($k), [T_STATIC, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_ABSTRACT, T_FINAL], true); $k--) {
            $static = $static || $this->id($k) === T_STATIC;
        }
        $this->functions[] = [
            'name' => $name, 'at' => $i, 'line' => $this->line($i), 'params' => $params, 'open' => $open, 'close' => $open === null ? null : ($this->pair[$open] ?? PHP_INT_MAX),
            'static' => $static, 'typed' => $typed, 'ns' => $this->namespaceAt($i), 'attributes' => $this->textBefore($i), 'class' => null,
        ];
    }

    public function shortName(string $name): string
    {
        return substr((string) strrchr('\\' . $name, '\\'), 1);
    }

    /** Attributes and modifiers in front of a declaration, as text. */
    private function textBefore(int $i): string
    {
        $s = '';
        for ($k = $i - 1; $k >= 0; $k--) {
            if ($this->is($k, ']') && isset($this->pair[$k]) && $this->id($this->pair[$k]) === T_ATTRIBUTE) {
                for ($m = $this->pair[$k]; $m < $k; $m++) {
                    $s .= $this->text($m);
                }
                $k = $this->pair[$k];
            } elseif (!in_array($this->id($k), [T_STATIC, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_ABSTRACT, T_FINAL, T_READONLY], true)) {
                break;
            }
        }
        return strtolower($s);
    }
}
