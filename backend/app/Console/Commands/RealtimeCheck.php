<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Broadcast;

/**
 * Tells an operator why chat messages report `broadcasted: false` without needing the
 * log: which host/port/scheme Laravel publishes to, and what that endpoint answers.
 * Secrets are never printed. Read-only: it only lists channels, it publishes nothing.
 */
class RealtimeCheck extends Command
{
    protected $signature = 'realtime:check';

    protected $description = 'Check that Laravel can reach the Reverb server it publishes broadcasts to';

    public function handle(): int
    {
        $driver = (string) config('broadcasting.default');
        $this->line("Broadcast driver: {$driver}");

        if ($driver !== 'reverb') {
            $this->warn('BROADCAST_CONNECTION is not "reverb"; real-time delivery is off (clients fall back to polling).');

            return self::FAILURE;
        }

        $options = (array) config('broadcasting.connections.reverb.options');
        $target = sprintf(
            '%s://%s:%s%s',
            $options['scheme'] ?? '?',
            $options['host'] ?? '?',
            $options['port'] ?? '?',
            $options['path'] ?? '',
        );
        $this->line("Publish target: {$target}");
        $this->line('App id set: '.(config('broadcasting.connections.reverb.app_id') ? 'yes' : 'NO'));
        $this->line('App key set: '.(config('broadcasting.connections.reverb.key') ? 'yes' : 'NO'));
        $this->line('App secret set: '.(config('broadcasting.connections.reverb.secret') ? 'yes' : 'NO'));

        if (in_array($options['host'] ?? null, [null, '', 'localhost', '127.0.0.1'], true) === false) {
            $this->warn('REVERB_HOST is a public host. Laravel should publish to the local Reverb (127.0.0.1) over http; a public host must reverse-proxy /apps/* to Reverb or the publish returns 404.');
        }

        try {
            $result = Broadcast::connection('reverb')->getPusher()->get('/channels');
        } catch (\Throwable $e) {
            $this->error('Reverb did not answer: '.$e->getMessage());
            $this->line('404 = the target path is not routed to Reverb; connection refused/timeout = Reverb is not running or the host/port is wrong; 401 = app id/key/secret mismatch.');

            return self::FAILURE;
        }

        $status = is_object($result) && isset($result->status) ? $result->status : 'ok';
        $this->info("Reverb answered ({$status}). Publishing from Laravel should work.");

        return self::SUCCESS;
    }
}
