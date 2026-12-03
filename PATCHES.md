# Patches on the `citycouriers` branch

This branch is `pestphp/pest-plugin-mutate` v5.0.2 with fixes for mutants scored
killed, timed out or skipped without a test deciding it (Windows, `--parallel`,
filters, coverage gaps). Each fix is a separate commit on top of the `v5.0.2` tag,
so `git log v5.0.2..citycouriers` lists them and each one can be sent upstream on
its own.

## Imported from UAMS-Web/patches-pest-plugin-mutate

Source: <https://github.com/UAMS-Web/patches-pest-plugin-mutate> at `e15b59d`,
applied in the package's own order. Commit messages keep the package's patch
descriptions; each commit body names its patch file.

| Patch file | Fix |
| --- | --- |
| `pest-plugin-mutate-mutant-process-launch.patch` | launch each mutant child process |
| `pest-plugin-mutate-annotation-parsing.patch` | `@pest-mutate-ignore` parsing defects |
| `pest-plugin-mutate-windows-mutant-child.patch` | Windows: child filter quoting and stream locks |
| `pest-plugin-mutate-drop-run-filter.patch` | drop the run's own `--filter` from each child |
| `pest-plugin-mutate-windows-filter-length.patch` | widen or refuse a filter PCRE or `cmd.exe` cannot take |
| `pest-plugin-mutate-write-mutated-source.patch` | fail on a mutated source that cannot be written |
| `pest-plugin-mutate-drop-parallel-runner-options.patch` | drop `--processes` and other runner options from each child |
| `pest-plugin-mutate-function-defaults.patch` | select tests for a mutated scalar function default |
| `pest-plugin-mutate-isolated-processes.patch` | isolated processes; reject a report that ran no tests |
| `pest-plugin-mutate-class-constant-coverage.patch` | map class constant mutants to their class's tests |
| `pest-plugin-mutate-ignore-annotated-statement.patch` | honor an ignore marker on the node's own comment |
| `pest-plugin-mutate-mutant-timeout.patch` | size the child time limit from the serial work |

These patches are distributed under the following license:

```text
MIT License

Copyright (c) 2026 UAMS-Web

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

## From open upstream pull requests

Cherry-picked with `-x`, so each commit names its original:

- pestphp/pest-plugin-mutate#48: generate mutations of mutators requested outside the default sets
- pestphp/pest-plugin-mutate#49: restore coverage paths when the covered files share only the root directory
- pestphp/pest-plugin-mutate#50: mutate the enums given to `mutates()` or `--class`

## Fixes made on this branch

- A mutant whose child fails before any test (it breaks loading a test file) is
  scored killed and listed as `KILLED BEFORE TESTS`, instead of aborting the run.
- The stream wrapper keeps a child process's `['file', ...]` descriptor working:
  no `fseek()` warning on `NUL`, and no descriptor closed under the child.
- The unwrap mutators replace a partial application whose first argument is a
  placeholder (`chop(?)`, `chop(?, 'x')`; nikic/php-parser 5.9 and later) with the
  identity closure, as they do a first-class callable, instead of failing with a
  `TypeError`. A partial application with a bound first argument (`chop($s, ?)`)
  unwraps to that argument, as any other call does. `RemoveEarlyReturn`
  stops walking up at a parent attribute that is not a node. Both keep PHPStan
  green with the latest dependencies.

## Additions made on this branch

- A mutation journal, for a caller that has to account for every mutant by its
  id. When `PEST_MUTATION_JOURNAL` names a file, the run appends one JSON line per
  mutant it generates and one per result it scores:
  - `"event": "generated"`: `id`, `file` (real path), `mutator`, `start_line` and
    `end_line` (the lines whose tests are run: the whole class or function for a
    mutated constant or parameter default);
  - `"event": "result"`: `id`, `status`, `exit_code` (null without a child that
    exited), `patterns` (covering tests in the child's filter), `filter` (`tests`,
    `classes` when widened to the covering test classes, `none` without a child),
    `duration` (seconds), `failed_tests` (the `failure` and `error` elements in the
    child's JUnit report; null without a report that lists a test), `summary` (the
    last `Tests:` line of the child's standard output; null when it printed none).

  A mutant with a `generated` line and no `result` line was not scored: the run
  stopped early or refused it. A line that cannot be appended, or an entry that
  cannot be encoded as JSON, stops the run. `status` is the plugin's own score:
  `tested` means the child failed, not that a test failed on the mutant;
  `failed_tests` tells the two apart. `summary` is for display only: output that
  a hook, a shutdown function or a test prints after Pest's summary takes its
  place.

  The run only appends, so give each run a new or empty file. Two mutants whose
  mutated sources are the same (`!!$x` with one `!` or the other removed) share
  the plugin's id, and so do the mutants of a file the paths name twice: a caller
  should refuse an id it reads twice. Mutant children inherit the variable; a test
  suite that runs mutations of its own writes their lines to the same file.

## Tests

`composer test:unit` fails the same 7 tests on Windows on the clean `v5.0.2` tag
(path separators in snapshots and expectations); this branch adds no new failure.
`MutationGeneratorTest` removes the temporary files it writes; on `v5.0.2` each
run leaves them behind.
