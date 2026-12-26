<?php

namespace EasyAI\LaravelVoice\Jobs;

use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Support\CallNotes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Notes for one ended session. A failure is reported and saved as metadata['call_notes_error'], never thrown into the call. */
class GenerateCallNotes implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $sessionId)
    {
        if ($c = config('voice.call_notes.connection')) {
            $this->onConnection($c);
        }
        if ($q = config('voice.call_notes.queue')) {
            $this->onQueue($q);
        }
    }

    public function handle(): void
    {
        $session = VoiceSession::query()->find($this->sessionId);
        if ($session === null || isset($session->metadata['call_notes'])) {
            return;
        }

        try {
            CallNotes::forSession($session);
        } catch (\Throwable $e) {
            report($e);
            $session->refresh();
            $session->update(['metadata' => array_merge($session->metadata ?? [], ['call_notes_error' => mb_substr($e->getMessage(), 0, 500)])]);
        }
    }
}
