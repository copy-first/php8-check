# php8-check

Reads an old PHP site and lists what breaks on PHP 8: the file, the line, the reason and the fix.

- One command, no packages to install. Needs PHP 8.1 or newer with `tokenizer` and `mbstring`.
- Your code is only read and split into tokens. It is never included or executed.
- Covers 378 removed or deprecated functions and about 40 other kinds of change, from PHP 5.3 to 8.6, taken from the `UPGRADING` notes in the PHP source.

## Quick start

```
git clone https://github.com/copy-first/php8-check
php php8-check/bin/php8-check /path/to/site
```

Only what matters for your move, as a short table:

```
php php8-check/bin/php8-check --from=5.6 --to=8.3 --format=summary /path/to/site
```

## What it prints

This is a real run on the small site in `tests/fixtures/old-site`:

```
db.php
      4  CHANGED    Page() is no longer the constructor: new Page runs without it
                    Fix: Rename the method to __construct()
      6  DEPRECATED Property $title is created without being declared in class Page
                    Fix: Declare it in the class: public $title;

index.php
      4  ERROR      mysql_query() was removed in PHP 7.0
                    Fix: Use mysqli or PDO with prepared statements
      4  ERROR      mysql_real_escape_string() was removed in PHP 7.0
                    Fix: Use mysqli or PDO with prepared statements
      5  ERROR      mysql_fetch_assoc() was removed in PHP 7.0
                    Fix: Use mysqli or PDO with prepared statements
      6  ERROR      $total was set to '' on line 3; += stops with a TypeError
                    Fix: Start with $total = 0;
      7  ERROR      Array key [title] without quotes: undefined constant stops the page
                    Fix: Write ['title']
      7  ERROR      Offset in curly braces is a fatal error
                    Fix: Use square brackets: [ ]
      9  CHANGED    'a' . $b + $c now counts $b + $c first; before it joined 'a' . $b first
                    Fix: Put brackets around the part that belongs together
     10  ERROR      implode() with the array first stops with a TypeError
                    Fix: Separator first: implode(', ', ...)

list.inc
      2  CHANGED    Short tag <? (2 in this file): with short_open_tag=Off, the php.ini-development and -production value, the code is sent to the visitor
                    Fix: Write <?php, or <?= to print

3 files read, PHP 5.2 to 8.5: 7 error, 3 changed, 1 deprecated
1 more behind function_exists() or a version check (show them with --guarded)
Skipped: vendor/ (add --vendor to read it)
```

`--format=summary` groups the same list by kind. This is phpBB 2.0.23 from 2008:

```
ERROR        240 in  46 files  removed-function     e.g. eregi() was removed in PHP 7.0
ERROR          6 in   2 files  curly-offset         e.g. Offset in curly braces is a fatal error
ERROR          3 in   1 files  implode-order        e.g. implode() with the array first stops with a TypeError
ERROR          3 in   2 files  eval-modifier        e.g. preg_replace() with the /e modifier returns NULL: the text disappears
ERROR          2 in   1 files  removed-constant     e.g. MYSQL_ASSOC was removed in PHP 7.0
ERROR          1 in   1 files  bare-key             e.g. Array key [counted] without quotes: undefined constant stops the page
ERROR          1 in   1 files  duplicate-parameter  e.g. Two parameters are called $email
CHANGED      108 in  24 files  charset              e.g. htmlspecialchars() expects UTF-8 now, but a page of this project is in iso-8859-1: text with letters outside a-z is lost
CHANGED        9 in   9 files  old-constructor      e.g. sql_db() is no longer the constructor: new sql_db runs without it
CHANGED        5 in   3 files  variable-order       e.g. $$check_var_length[...] now means ${$check_var_length}[...]; PHP 5 read ${$check_var_length[...]}
CHANGED        1 in   1 files  short-tag            e.g. Short tag <? (2 in this file): with short_open_tag=Off, the php.ini-development and -production value, the code is sent to the visitor
DEPRECATED    38 in   8 files  dynamic-property     e.g. Property $persistency is created without being declared in class sql_db
DEPRECATED     9 in   2 files  removed-function     e.g. pg_result() is deprecated since PHP 8.0
DEPRECATED     3 in   3 files  cast                 e.g. The (double) cast is deprecated
DEPRECATED     2 in   2 files  case-semicolon       e.g. case ends with a semicolon
DEPRECATED     2 in   2 files  optional-first       e.g. Optional parameter $row stands before the required $query_id

90 files read, PHP 5.2 to 8.5: 256 error, 123 changed, 54 deprecated
```

## Levels

| Level | Meaning |
|---|---|
| `error` | Fatal error, or the call fails every time |
| `changed` | Runs, but the result is different. These are the ones you do not see in the error log |
| `deprecated` | Still works and writes a notice |

The exit code is 1 when something at the `--fail-on` level is found (default `error`), 0 when not, 2 for wrong usage, so it can run in CI. All options: `--help`. For other tools use `--format=json`.

To accept a line as it is, put the comment `php8-check-ignore` on it.

## What it looks for

Removed functions, constants and predefined variables. Offsets in curly braces. Array keys without quotes. Constructors named like the class. Static calls of normal methods. `preg_replace()` with `/e`. `implode()` with the arguments reversed. Nested `?:` without brackets. `.` before `+` without brackets. A variable set to `''` and then used as an array or a sum. Class and function names that PHP has taken. Missing arguments. Short, ASP and script tags. `htmlspecialchars()` in a project that is not in UTF-8. New error behaviour of PDO and mysqli. Optional parameters before required ones. Properties that are not declared. And more: see `src/Checker.php`.

Calls behind `function_exists()` or a PHP version check are counted, but shown only with `--guarded`.

## What it cannot see

The tool reads code, it does not know the values. It will not find:

- `count()`, `strlen()` and similar calls that get `null` or the wrong type
- comparisons such as `0 == "text"`, which changed in PHP 8.0
- undefined variables and array keys, which are warnings now
- methods that override a built-in class with other parameters (`php -l` finds most of those)
- function names that are built at run time

So a clean report does not mean a working site. Make a copy, run the site on PHP 8 with `error_reporting(E_ALL)` and the log on, and open every page.

Known false alarm: a polyfill file that declares, for example, `random_int()` and is protected in the file that includes it.

## How it was checked

Run on PHP 8.3.6 with version 1.0.0 in December 2026:

| Project | Files | error | changed | deprecated |
|---|---|---|---|---|
| phpBB 2.0.23 | 90 | 256 | 123 | 54 |
| WordPress 2.0 | 140 | 90 | 39 | 35 |
| PunBB, master | 122 | 75 | 3 | 18 |
| osCommerce 2, master | 436 | 10 | 20 | 121 |
| Monolog, main | 125 | 0 | 0 | 0 |
| Symfony 7.4 | 5,775 | 0 | 0 | 4 |
| WordPress, master | 2,072 | 0 | 2 | 22 |

The three current projects at the bottom are the test for false alarms. They should have no errors, and have none. In the four old projects PHP itself refuses 19 files; 17 of them have an `error` in the report. Of the other two, one uses the short tag `<?` and is reported as `changed`, and one overrides `PDO::query()` with other parameters, which the tool does not see.

Function and class tables are compared with the running PHP in `tests/run.php`. The tool was developed on PHP 8.3; the other versions run in CI.

## Tests

```
php tests/run.php
```

## Licence

MIT
