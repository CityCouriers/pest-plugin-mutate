<?php

declare(strict_types=1);

use Pest\Mutate\Support\StreamWrapper;

/**
 * Runs $callback with the stream wrapper registered, and returns its result and the warnings it raised.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return array{0: T, 1: list<string>}
 */
function underStreamWrapper(Closure $callback): array
{
    $warnings = [];
    set_error_handler(function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });
    StreamWrapper::start(__FILE__, __FILE__);

    try {
        $result = $callback();
    } finally {
        StreamWrapper::disable();
        restore_error_handler();
    }

    return [$result, $warnings];
}

/**
 * What a child reads from its stdin when started with the given ['file', ...] descriptor.
 */
function childStdin(string $path): array
{
    $process = proc_open(
        [PHP_BINARY, '-r', 'echo stream_get_contents(STDIN);'],
        [0 => ['file', $path, 'r'], 1 => ['pipe', 'w']],
        $pipes,
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [$output, proc_close($process)];
}

it('gives a child started with a file descriptor a working stdin', function (string $path, string $expected): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'pest-mutate-stdin-');
    file_put_contents($file, 'content');

    try {
        [$result, $warnings] = underStreamWrapper(fn (): array => childStdin($path === 'file' ? $file : $path));
    } finally {
        unlink($file);
    }

    expect($warnings)->toBe([])
        ->and($result)->toBe([$expected, 0]);
})->with([
    'the null device' => [DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', ''],
    'a file' => ['file', 'content'],
]);

it('seeks a file through the wrapper', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'pest-mutate-seek-');
    file_put_contents($file, 'content');

    try {
        [$result, $warnings] = underStreamWrapper(function () use ($file): array {
            $stream = fopen($file, 'r');
            $seek = fseek($stream, 3);
            $rest = fread($stream, 10);
            fclose($stream);

            return [$seek, $rest];
        });
    } finally {
        unlink($file);
    }

    expect($warnings)->toBe([])
        ->and($result)->toBe([0, 'tent']);
});

it('answers a seek on a device as the device does, without a warning', function (): void {
    $device = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $seekable = stream_get_meta_data(fopen($device, 'r'))['seekable'];

    [$result, $warnings] = underStreamWrapper(fn (): int => fseek(fopen($device, 'r'), 10));

    expect($warnings)->toBe([])
        ->and($result)->toBe($seekable ? 0 : -1);
});

it('closes a file it opened, so the file can be removed', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'pest-mutate-close-');

    [, $warnings] = underStreamWrapper(function () use ($file): void {
        $stream = fopen($file, 'w');
        fwrite($stream, 'content');
        fclose($stream);
    });

    expect($warnings)->toBe([])
        ->and(unlink($file))->toBeTrue();
});
