<?php

namespace EasyAI\LaravelVoice\Jobs;

use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Models\VoiceSession;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Runs one queued voice turn (see VoiceAgent::queueTurn()).
 *
 * The turn carries an idempotency key, so a job that runs twice - a
 * retry, a worker that died mid-turn - never bills the same turn twice:
 * the second run gets the stored result, or resumes a stale turn, through
 * the same idempotency/recovery path the HTTP retry uses.
 *
 * The agent is rebuilt from its Voice::registerAgent() factory inside the
 * worker, so register agents in a service provider's boot(), not inside a
 * controller.
 */
class ProcessVoiceTurn implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries;

    public int $timeout;

    public function __construct(
        public int $sessionId,
        public string $audioPath,
        public string $idempotencyKey,
        public array $options = [],
    ) {
        $this->tries = max(1, (int) config('voice.queue.tries', 1));
        $this->timeout = max(1, (int) config('voice.queue.timeout', 280));
    }

    public function handle(): void
    {
        $session = VoiceSession::query()->find($this->sessionId);

        if ($session === null) {
            $this->deleteAudio();

            return;
        }

        $disk = Storage::disk(config('voice.storage.disk', 'local'));

        if (! $disk->exists($this->audioPath)) {
            return;
        }

        $extension = pathinfo($this->audioPath, PATHINFO_EXTENSION) ?: 'webm';
        $local = tempnam(sys_get_temp_dir(), 'voice_job_').'.'.$extension;
        file_put_contents($local, $disk->get($this->audioPath));

        try {
            Voice::agent($session->agent)->handleTurn($session, $local, array_merge($this->options, [
                'idempotency_key' => $this->idempotencyKey,
            ]));
        } finally {
            @unlink($local);
        }

        $this->deleteAudio();
    }

    /**
     * The turn's own row already records the failure (status 'failed'
     * and its error message), which is what turnStatus() reports. Only
     * the uploaded audio is cleaned up here.
     */
    public function failed(?\Throwable $e = null): void
    {
        $this->deleteAudio();
    }

    protected function deleteAudio(): void
    {
        Storage::disk(config('voice.storage.disk', 'local'))->delete($this->audioPath);
    }
}
