<?php

namespace EasyAI\LaravelVoice\Support;

/**
 * Runs a local program (ffmpeg, ffprobe, whisper-cli) without a shell: the arguments go to the program as they are,
 * so a file name can never become a command. Kills the program when it runs past $timeout seconds.
 * Tests swap it with CommandRunner::fake(fn (array $command) => [exit code, stdout, stderr]).
 */
class CommandRunner
{
    /** @var (callable(array): array{0: int, 1: string, 2: string})|null */
    protected static $fake = null;

    public static function fake(?callable $handler): void
    {
        static::$fake = $handler;
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    public static function run(array $command, int $timeout = 600): array
    {
        $command = array_values(array_map('strval', $command));

        if (static::$fake !== null) {
            return (static::$fake)($command);
        }

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            return [127, '', 'could not start '.$command[0]];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = $err = '';
        $deadline = microtime(true) + max(1, $timeout);
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                break;
            }
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                return [124, $out, $err."\n{$command[0]} was stopped after {$timeout} seconds"];
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
