<?php

declare(strict_types=1);

namespace Pest\Mutate\Support;

use RuntimeException;

/**
 * The journal of a mutation run, for a caller that has to account for every mutant by its id.
 *
 * When PEST_MUTATION_JOURNAL names a file, every mutant the run generates appends one JSON line
 * (`"event": "generated"`), and every result it scores appends another (`"event": "result"`). A
 * mutant with a `generated` line and no `result` line was not scored: the run stopped early or
 * refused it. A line that cannot be appended stops the run, so a journal cannot silently miss one.
 */
final class MutationJournal
{
    public const string ENV = 'PEST_MUTATION_JOURNAL';

    /**
     * @param  array<string, int|float|string|null>  $entry
     *
     * @throws RuntimeException When the line cannot be appended
     */
    public static function write(array $entry): void
    {
        $path = getenv(self::ENV);

        if ($path === false || $path === '') {
            return;
        }

        $line = json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        // A handler of its own rather than `@`, because a test runner's handler still records a
        // warning `@` suppressed. The warning becomes part of the exception instead.
        $error = null;
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });

        try {
            $written = file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
        } finally {
            restore_error_handler();
        }

        // PHP warns on every failed or short write, so $error names the reason.
        if ($written !== strlen($line)) {
            throw new RuntimeException('Cannot append to the mutation journal '.$path.': '.$error);
        }
    }

    /**
     * The text of the last `Tests:` line of a mutant child's standard output, or null when it printed
     * none. A `Tests:` line that a failed assertion's diff or a test printed before Pest's own summary
     * is not taken for it. Output that a hook, a shutdown function or a test prints after it still
     * is, so the summary is for display: the journal counts the failed tests in the child's report.
     */
    public static function summary(string $stdout): ?string
    {
        $plain = preg_replace('/\e\[[0-9;]*m/', '', $stdout) ?? $stdout;

        preg_match_all('/^[ \t]*Tests:[ \t]+(\S[^\r\n]*?)[ \t\r]*$/m', $plain, $matches);

        return array_pop($matches[1]);
    }
}
