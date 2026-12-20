<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

use SslPlugin\I18n\Lang;

/**
 * UAPI through cPanel's uapi command, for runs outside a page (the account job, the command line).
 * The command is started directly, without a shell, as the account that runs the plugin.
 *
 * The arguments go to the command as JSON on its standard input (--input=json), never on its command line: a
 * command line can be read by every account on the server, and the arguments hold private keys and tokens.
 * A cPanel whose uapi ignores that input (checked once per run with a harmless call) gets the arguments on the
 * command line as before.
 */
final class UapiCli implements Uapi
{
    /** whether this server's uapi reads its arguments from standard input; null = not checked yet */
    private static ?bool $readsInput = null;

    public function __construct(private readonly string $binary = '/usr/local/cpanel/bin/uapi', private readonly int $timeout = 120)
    {
    }

    public function call(string $module, string $function, array $arguments = []): mixed
    {
        $call = $module . '::' . $function;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $module) || !preg_match('/^[A-Za-z0-9_]+$/', $function)) {
            throw new \InvalidArgumentException('Invalid UAPI call name.');
        }
        $values = [];
        foreach ($arguments as $name => $value) {
            if (!preg_match('/^[A-Za-z0-9_.-]+$/', (string)$name)) {
                throw new \InvalidArgumentException('Invalid UAPI argument name.');
            }
            $values[(string)$name] = is_bool($value) ? (string)(int)$value : (string)$value;
        }

        if ($values === []) {
            $answer = $this->run($call, [$this->binary, '--output=json', $module, $function], null);
        } elseif ($this->readsInput()) {
            $answer = $this->run($call, [$this->binary, '--output=json', '--input=json', $module, $function], (string)json_encode($values, JSON_UNESCAPED_SLASHES));
        } else {
            $command = [$this->binary, '--output=json', $module, $function];
            foreach ($values as $name => $value) {
                // the command expects values URI-encoded
                $command[] = $name . '=' . rawurlencode($value);
            }
            $answer = $this->run($call, $command, null);
        }

        return UapiException::unwrap($call, is_array($answer) ? ($answer['result'] ?? null) : null);
    }

    /** One harmless call with its only, required argument on standard input: answered without an error = it was read. */
    private function readsInput(): bool
    {
        if (self::$readsInput === null) {
            try {
                $answer = $this->run('SSL::fetch_best_for_domain', [$this->binary, '--output=json', '--input=json', 'SSL', 'fetch_best_for_domain'], '{"domain":"input-check.invalid"}');
                self::$readsInput = (int)($answer['result']['status'] ?? 0) === 1;
            } catch (UapiException) {
                self::$readsInput = false;
            }
        }

        return self::$readsInput;
    }

    /** @param string[] $command @return mixed the decoded answer */
    private function run(string $call, array $command, ?string $input): mixed
    {
        $process = @proc_open($command, [0 => $input === null ? ['file', '/dev/null', 'r'] : ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new UapiException($call, [], Lang::t('cPanel could not be reached (the uapi command did not start).'));
        }
        if ($input !== null) {
            @fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out      = '';
        $deadline = microtime(true) + $this->timeout;
        while (true) {
            $out   .= (string)stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $out .= (string)stream_get_contents($pipes[1]);
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new UapiException($call, [], Lang::t('cPanel did not answer {call} in time.', ['call' => $call]));
            }
            usleep(20000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return json_decode($out, true);
    }
}
