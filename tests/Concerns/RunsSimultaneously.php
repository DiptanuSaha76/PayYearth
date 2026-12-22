<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Runs callbacks in parallel processes, each with its own database connection.
 * For MySQL only: SQLite has no row locks or concurrent writers, so passing
 * there would prove nothing about InnoDB.
 */
trait RunsSimultaneously
{
    protected function requireParallelMysql(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires MySQL and pcntl for independent processes.');
        }
    }

    /**
     * Each callback receives $meet and must call it exactly once, at the point
     * where the race should happen. It returns only when every process has got
     * there, so the overlap occurs on every run instead of depending on timing.
     *
     * @param  list<callable(callable(): void): mixed>  $callbacks
     * @return list<mixed> what each callback returned, via JSON
     */
    protected function simultaneously(array $callbacks): array
    {
        DB::disconnect();
        $children = [];
        foreach ($callbacks as $callback) {
            [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'Could not fork a process.');
            if ($pid === 0) {
                fclose($ours);
                stream_set_timeout($theirs, 20);
                try {
                    DB::purge();
                    $result = $callback(function () use ($theirs): void {
                        fwrite($theirs, "ready\n");
                        fgets($theirs);
                    });
                } catch (\Throwable $e) {
                    $result = ['exception' => $e::class];
                }
                fwrite($theirs, json_encode($result)."\n");
                exit(0);
            }
            fclose($theirs);
            stream_set_timeout($ours, 20);
            $children[$pid] = $ours;
        }

        try {
            foreach ($children as $socket) {
                $this->assertSame("ready\n", fgets($socket), 'Every process must reach the race before any may continue.');
            }
            foreach ($children as $socket) {
                fwrite($socket, "go\n");
            }

            return array_values(array_map(fn ($socket) => json_decode((string) fgets($socket), true), $children));
        } finally {
            foreach ($children as $pid => $socket) {
                fclose($socket);
                pcntl_waitpid($pid, $status);
            }
            DB::purge();
        }
    }
}
