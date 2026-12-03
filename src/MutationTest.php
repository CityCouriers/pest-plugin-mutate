<?php

declare(strict_types=1);

namespace Pest\Mutate;

use DOMDocument;
use ParaTest\Options;
use Pest\Mutate\Event\Facade;
use Pest\Mutate\Plugins\Mutate;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Support\MutationJournal;
use Pest\Mutate\Support\MutationTestResult;
use Pest\Support\Container;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class MutationTest
{
    /**
     * The longest command line cmd.exe accepts. On Windows every Symfony Process runs as
     * `cmd.exe /V:ON /E:ON /D /C (...)`, whatever the executable, so this bounds every mutant child.
     */
    private const int WINDOWS_COMMAND_LINE_LIMIT = 8191;

    /**
     * Room left for what is added around the arguments: the cmd.exe path and switches, the
     * stdout/stderr redirections to temporary files, and the batch launcher re-issuing its own
     * command line. Deliberately generous, because over-estimating only widens a filter.
     */
    private const int WINDOWS_COMMAND_LINE_HEADROOM = 1024;

    private MutationTestResult $result = MutationTestResult::None;

    private ?float $start = null;

    private ?float $finish = null;

    private Process $process;

    private string $reportPath;

    private ?string $failureBeforeTests = null;

    /**
     * The number of covering-test patterns the child's filter was built from. start() sets it
     * before anything is journaled.
     */
    private int $patterns;

    /**
     * What the child's filter names, for the journal: `tests` (one pattern per covering test),
     * `classes` (widened to the covering test classes by childFilter()), or `none` (no child).
     */
    private string $filterScope = 'none';

    public function __construct(public readonly Mutation $mutation)
    {
        MutationJournal::write([
            'event' => 'generated',
            'id' => $mutation->id,
            'file' => (string) $mutation->file->getRealPath(),
            'mutator' => $mutation->mutator,
            'start_line' => $mutation->startLine,
            'end_line' => $mutation->endLine,
        ]);
    }

    public function __destruct()
    {
        if (isset($this->process)) {
            $this->process->stop(0);
        }

        if (isset($this->reportPath) && file_exists($this->reportPath)) {
            unlink($this->reportPath);
        }
    }

    public function getId(): string
    {
        return $this->mutation->id;
    }

    public function result(): MutationTestResult
    {
        return $this->result;
    }

    public function updateResult(MutationTestResult $result): void
    {
        $this->result = $result;
    }

    /**
     * The first line of a child that failed before running any test, or null.
     */
    public function failureBeforeTests(): ?string
    {
        return $this->failureBeforeTests;
    }

    /**
     * @param  array<string, array<int, array<int, string>>>  $coveredLines
     * @param  array<int, string>  $originalArguments
     */
    public function start(array $coveredLines, Configuration $configuration, array $originalArguments, ?int $processId = null): bool
    {
        // TODO: we should pass the tests to run in another way, maybe via cache, mutation or env variable
        $filters = [];
        foreach (range($this->mutation->startLine, $this->mutation->endLine) as $lineNumber) {
            foreach ($coveredLines[$this->mutation->file->getRealPath()][$lineNumber] ?? [] as $test) {
                if (preg_match('/\\\\([a-zA-Z0-9]*)::(__pest_evaluable_)?([^#]*)"?/', $test, $matches) !== 1) {
                    continue;
                }

                if ($matches[2] === '__pest_evaluable_') {
                    $filters[] = $matches[1].'::(.*)'.str_replace(['__', '_'], ['.{1,2}', '.'], $matches[3]);
                } else {
                    $filters[] = $matches[1].'::(.*)'.$matches[3];
                }
            }
        }
        $filters = array_unique($filters);
        $this->patterns = count($filters);

        if ($filters === []) {
            $this->updateResult(MutationTestResult::Uncovered);

            Facade::instance()->emitter()->mutationUncovered($this);

            $this->record(null, null, null);

            return false;
        }

        $envs = [
            Mutate::ENV_MUTATION_TESTING => $this->mutation->file->getRealPath(),
            Mutate::ENV_MUTATION_FILE => $this->mutation->modifiedSourcePath,
        ];

        if ($processId !== null) {
            $envs['PARATEST'] = '1';
            $envs[Options::ENV_KEY_TOKEN] = (string) $processId;
            $envs[Options::ENV_KEY_UNIQUE_TOKEN] = uniqid($processId.'_');
            $envs['LARAVEL_PARALLEL_TESTING'] = '1';
        }

        // remove coverage arguments from the original arguments
        $filteredArguments = array_filter($originalArguments, fn (string $argument): bool => ! str_starts_with($argument, '--coverage'));

        // Drop the run's own --filter as well. The child gets its own --filter below, and PHPUnit
        // warns "Option --filter cannot be used more than once" and exits 1 even when every test
        // passes, so hasFinished() scored every mutant of a `--filter` run killed. The covering
        // tests were collected from the filtered run, so they are already inside that selection.
        // See uams-statamic#2570.
        $withoutRunFilter = [];
        $skipValue = false;
        foreach ($filteredArguments as $argument) {
            if ($skipValue) {
                $skipValue = false;

                continue;
            }

            if ($argument === '--filter') {
                $skipValue = true;

                continue;
            }

            if (str_starts_with($argument, '--filter=')) {
                continue;
            }

            $withoutRunFilter[] = $argument;
        }
        $filteredArguments = $withoutRunFilter;

        // Drop the options only the parallel runner understands. The runner hands their values
        // to its workers; a mutant child is a plain run that rejects each one ("Unknown option")
        // and exits 2, and hasFinished() scored that exit as a kill for every mutant. A child
        // never collects coverage or spawns workers, so it needs nothing these options carry.
        // Measured with pest-plugin-mutate v5.0.2: each of these exits 2 in a plain run, while
        // -p, -v and --shard do not. See uams-statamic#2926 and #2947.
        $parallelRunnerValueOptions = [
            '--max-batch-size',
            '--max-processes',
            '--passthru-php',
            '--processes',
            '--runner',
            '--shard-test-distribution',
            '--shard-test-distribution-seed',
            '--tmp-dir',
        ];
        $parallelRunnerFlags = ['--functional', '--no-test-tokens', '--verbose'];
        $withoutParallelRunnerOptions = [];
        $skipOptionValue = false;
        foreach ($filteredArguments as $argument) {
            if ($skipOptionValue) {
                $skipOptionValue = false;

                continue;
            }

            if (in_array($argument, $parallelRunnerFlags, true)) {
                continue;
            }

            // `--option value` and `-m value` carry their value in the next argument.
            if ($argument === '-m' || in_array($argument, $parallelRunnerValueOptions, true)) {
                $skipOptionValue = true;

                continue;
            }

            // `--option=value` and `-m<value>` are one argument.
            if (preg_match('/^-m\S/', $argument) === 1) {
                continue;
            }

            foreach ($parallelRunnerValueOptions as $option) {
                if (str_starts_with($argument, $option.'=')) {
                    continue 2;
                }
            }

            $withoutParallelRunnerOptions[] = $argument;
        }
        $filteredArguments = $withoutParallelRunnerOptions;

        $reportPath = tempnam(sys_get_temp_dir(), 'pest-mutate-');
        if ($reportPath === false) {
            throw new RuntimeException('Cannot create mutation test report');
        }
        $this->reportPath = $reportPath;

        // TODO: filter arguments to remove unnecessary stuff (Teamcity, Coverage, etc.)
        $process = new Process(
            command: [
                ...$filteredArguments,
                '--bail',
                // No literal quotes: this element is passed as one argv entry, so quoting it is
                // the Process's job. On POSIX the quotes reached PHPUnit, which happened to read
                // a value starting with `"` as a `"`-delimited regex. On Windows argv[0] is a
                // batch launcher, and cmd.exe's re-parse leaves the `|` between two or more test
                // names bare -- it pipes, the child exits without running a test, and
                // hasFinished() scores it killed. See uams-statamic#2524. The filter is kept in
                // $filter so the time limit below can tell whether it was widened (#3202).
                '--filter='.($filter = self::childFilter($filters, [...$filteredArguments, '--bail'], DIRECTORY_SEPARATOR === '\\', $this->mutation->file->getRealPath().':'.$this->mutation->startLine)),
                '--log-junit='.$this->reportPath,
            ],
            env: $envs,
            timeout: self::childTimeout(self::serialBasis($this->initialTestSuiteDuration(), $configuration->processes), $filter !== implode('|', $filters)),
        );

        $this->filterScope = $filter === implode('|', $filters) ? 'tests' : 'classes';

        $this->start = microtime(true);

        $process->start();

        $this->process = $process;

        return true;
    }

    /**
     * The --filter value for a mutant child, kept short enough to launch and to compile.
     *
     * The filter names every covering test, so a heavily covered mutant can break it in two
     * ways, and each ends in a mutant scored killed without running a test:
     *
     * - On Windows, the child's command line passes cmd.exe's limit. That child exits 1 without
     *   running a test. See uams-statamic#2578.
     * - On every platform, the joined pattern passes PCRE's compiled-size limit. PHPUnit wraps
     *   the filter as `{<filter>}i` (CompiledNameFilter::from()) and matches with `@preg_match`,
     *   so a pattern that does not compile matches no test name: the child prints "No tests
     *   found." and exits 1. See uams-statamic#3114.
     *
     * hasFinished() reads any non-zero exit as a kill. So a filter that does not fit or does not
     * compile is widened to the covering test CLASSES, which only adds tests that exercise the
     * same code, so a kill they score is still real. If even that does not fit or compile, the
     * run refuses rather than score a mutant it cannot test.
     *
     * @param  array<int, string>  $filters  One pattern per covering test, `Class::(.*)name`
     * @param  array<int, string>  $command  The child's arguments before --filter
     *
     * @throws RuntimeException When even the class-level filter cannot launch or compile
     */
    public static function childFilter(array $filters, array $command, bool $windows, string $mutant = ''): string
    {
        $filter = implode('|', $filters);

        $budget = self::WINDOWS_COMMAND_LINE_LIMIT - self::WINDOWS_COMMAND_LINE_HEADROOM;

        // Every argument is counted as if quoted and space-separated, which is at least as long
        // as what Symfony Process builds from it.
        $length = static fn (string $candidate): int => array_sum(array_map(
            static fn (string $argument): int => strlen($argument) + 3,
            [...$command, '--filter='.$candidate],
        ));

        // Compiled the way PHPUnit's CompiledNameFilter wraps a filter it is given. The compile
        // warning is swallowed by a handler of its own rather than `@`, because a test runner's
        // handler still records a warning `@` suppressed.
        $compiles = static function (string $candidate): bool {
            set_error_handler(static fn (): bool => true);

            try {
                return preg_match('{'.$candidate.'}i', '') !== false;
            } finally {
                restore_error_handler();
            }
        };

        $fits = static fn (string $candidate): bool => ! $windows || $length($candidate) <= $budget;

        if ($fits($filter) && $compiles($filter)) {
            return $filter;
        }

        $classes = implode('|', array_values(array_unique(array_map(
            static fn (string $pattern): string => explode('::', $pattern, 2)[0].'::',
            $filters,
        ))));

        if (! $fits($classes)) {
            throw new RuntimeException(sprintf(
                'Cannot test the mutant at %s on Windows: its %d covering tests, even named by class, make a '
                .'command line of about %d characters, and cmd.exe accepts at most %d. Scoring it would '
                .'report a kill without running a test. See uams-statamic#2578.',
                $mutant,
                count($filters),
                $length($classes),
                self::WINDOWS_COMMAND_LINE_LIMIT,
            ));
        }

        if (! $compiles($classes)) {
            throw new RuntimeException(sprintf(
                'Cannot test the mutant at %s: its %d covering tests, even named by class, make a filter '
                .'of %d characters that PCRE cannot compile. Scoring it would report a kill without '
                .'running a test. See uams-statamic#3114.',
                $mutant,
                count($filters),
                strlen($classes),
            ));
        }

        return $classes;
    }

    /**
     * The time limit for a mutant child, in seconds.
     *
     * The plugin's own limit is the initial run plus max(5 s, 20%), which fits a child running
     * only the tests that cover its mutant. A child whose filter childFilter() widened to whole
     * test classes can run many more tests than that, and overrun the limit; the plugin then
     * scores the timeout as caught, so a mutant no test observes counts as killed. A widened
     * child therefore gets at least three times the initial run. A child that was not widened
     * keeps the plugin's limit, so a mutant that really loops still times out as before.
     * See uams-statamic#3202 and UAMS-Web/uamswp-migration-api#447.
     */
    public static function childTimeout(float $initialTestSuiteDuration, bool $widened): int
    {
        $limit = (int) ($initialTestSuiteDuration + max(5, $initialTestSuiteDuration * 0.2));

        return $widened ? max($limit, (int) ($initialTestSuiteDuration * 3)) : $limit;
    }

    /**
     * The initial suite duration restated as the serial work it stands for.
     *
     * A `--parallel` run times the initial suite across N workers, so it reads about 1/N of
     * the time one mutant child needs to run its covering tests serially, while up to N
     * children run at once and contend for the same cores. The limit is sized from this
     * figure, so a child that does nothing wrong exceeded it and was scored a timeout, which
     * the run reports as unverified and which keeps `--min=100` out of reach. N is the run's
     * process count, 1 when the run is not parallel, so a serial run keeps the plugin's limit
     * unchanged. See UAMS-Web/patches-pest-plugin-mutate#2 and aether-multisite-forms#234.
     */
    public static function serialBasis(float $initialTestSuiteDuration, int $processes): float
    {
        return $initialTestSuiteDuration * max(1, $processes);
    }

    private function initialTestSuiteDuration(): float
    {
        /** @var TelemetryRepository $telemetryRepository */
        $telemetryRepository = Container::getInstance()->get(TelemetryRepository::class);

        return $telemetryRepository->getInitialTestSuiteDuration();
    }

    public function hasFinished(): bool
    {
        try {
            if ($this->process->isRunning()) {
                $this->process->checkTimeout();

                return false;
            }
        } catch (ProcessTimedOutException) {
            unlink($this->reportPath);
            $this->updateResult(MutationTestResult::Timeout);

            Facade::instance()->emitter()->mutationTimedOut($this);

            $this->finish = microtime(true);

            $this->record(null, null, MutationJournal::summary($this->process->getOutput()));

            return true;
        }

        $report = file_get_contents($this->reportPath);
        unlink($this->reportPath);
        $document = new DOMDocument;
        $output = $this->process->getOutput().$this->process->getErrorOutput();
        $ranNoTest = $report === false || $report === '' ||
            ! $document->loadXML($report, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) ||
            $document->getElementsByTagName('testcase')->length === 0;
        // The failed tests are counted in the child's report, not read from its output: a hook, a
        // shutdown function or a test can print a line like Pest's summary after it.
        $failedTests = $ranNoTest ? null : $document->getElementsByTagName('failure')->length + $document->getElementsByTagName('error')->length;
        // A child that exits 0 without reporting a test ran nothing, and is refused.
        // See UAMS-Web/patches-pest-plugin-mutate#27.
        if ($ranNoTest && $this->process->isSuccessful()) {
            throw new RuntimeException(
                'Mutation test process did not report any executed tests (exit '.$this->process->getExitCode().').'.PHP_EOL.
                $output
            );
        }

        // A child that fails before any test (a mutant that breaks loading a test file, such as
        // an eagerly built dataset) is a kill: the suite cannot run with that mutant. The summary
        // lists it with the child's first line, so a failure that is not the mutant's (it would
        // list every mutant) stays visible. A child that crashes mid-test prints its failed test
        // instead, and is an ordinary kill.
        $plainOutput = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        if ($ranNoTest && preg_match('/^\s*Tests:.*\b(?:failed|errors?)\b/mi', $plainOutput) !== 1) {
            $lines = array_values(array_filter(array_map(trim(...), explode("\n", $plainOutput)), fn (string $line): bool => $line !== ''));
            $this->failureBeforeTests = $lines[0] ?? 'exit '.$this->process->getExitCode();
        }

        if ($this->process->isSuccessful()) {
            $this->updateResult(MutationTestResult::Untested);

            Facade::instance()->emitter()->mutationEscaped($this);

            $this->finish = microtime(true);

            $this->record($this->process->getExitCode(), $failedTests, MutationJournal::summary($this->process->getOutput()));

            return true;
        }

        $this->updateResult(MutationTestResult::Tested);

        Facade::instance()->emitter()->mutationTested($this);

        $this->finish = microtime(true);

        $this->record($this->process->getExitCode(), $failedTests, MutationJournal::summary($this->process->getOutput()));

        return true;
    }

    public function duration(): float
    {
        if ($this->start === null) {
            return 0;
        }
        if ($this->finish === null) {
            return 0;
        }

        return $this->finish - $this->start;
    }

    /**
     * @param  array<string, string>  $results
     */
    public function lastRunResult(array $results): MutationTestResult
    {
        return MutationTestResult::from($results[$this->getId()] ?? 'none');
    }

    /**
     * Journals the result this test was scored with. A mutant without a child that exited (uncovered,
     * or timed out) has no exit code, one without a report that lists a test has no count of failed
     * tests, and one without a child has no summary.
     */
    private function record(?int $exitCode, ?int $failedTests, ?string $summary): void
    {
        MutationJournal::write([
            'event' => 'result',
            'id' => $this->mutation->id,
            'status' => $this->result->value,
            'exit_code' => $exitCode,
            'patterns' => $this->patterns,
            'filter' => $this->filterScope,
            'duration' => round($this->duration(), 3),
            'failed_tests' => $failedTests,
            'summary' => $summary,
        ]);
    }
}
