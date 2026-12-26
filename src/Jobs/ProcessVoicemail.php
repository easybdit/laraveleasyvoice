<?php

namespace EasyAI\LaravelVoice\Jobs;

use EasyAI\LaravelVoice\Events\VoicemailReceived;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Models\VoiceTurn;
use EasyAI\LaravelVoice\Support\CallNotes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;

/** Voicemail -> text (one 'user' turn) -> notes -> VoicemailReceived. The event fires even when a step fails. */
class ProcessVoicemail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $sessionId)
    {
        if ($c = config('voice.voicemail.connection')) {
            $this->onConnection($c);
        }
        if ($q = config('voice.voicemail.queue')) {
            $this->onQueue($q);
        }
    }

    public function handle(): void
    {
        $session = VoiceSession::query()->find($this->sessionId);
        if ($session === null || empty($session->metadata['voicemail'])) {
            return;
        }
        $path = (string) ($session->metadata['voicemail_audio_path'] ?? '');
        $disk = Storage::disk(config('voice.storage.disk', 'local'));
        $transcript = null;
        $notes = null;
        $error = null;
        $local = null;

        try {
            if ($path === '' || ! $disk->exists($path)) {
                throw new \RuntimeException('The voicemail recording is missing.');
            }
            $local = tempnam(sys_get_temp_dir(), 'voice_vm_').'.'.(pathinfo($path, PATHINFO_EXTENSION) ?: 'wav');
            file_put_contents($local, $disk->get($path));

            $result = Voice::transcribeLong($local, array_filter(['language' => $session->language]), config('voice.voicemail.stt') ?: null);
            $transcript = trim($result->text);

            VoiceTurn::query()->create([
                'voice_session_id' => $session->id,
                'sequence' => 0,
                'speaker' => 'user',
                'transcript' => $transcript,
                'audio_path' => $path,
                'audio_duration_ms' => $result->durationSeconds !== null ? (int) round($result->durationSeconds * 1000) : null,
                'status' => 'completed',
            ]);

            if ($transcript !== '' && config('voice.voicemail.notes', true)) {
                try {
                    $notes = CallNotes::forSession($session);
                } catch (\Throwable $e) {
                    report($e);
                    $error = 'notes: '.$e->getMessage();
                }
            }
        } catch (\Throwable $e) {
            report($e);
            $error = $e->getMessage();
        } finally {
            if ($local !== null) {
                @unlink($local);
            }
        }

        $session->refresh();
        $session->update(['metadata' => array_merge($session->metadata ?? [], array_filter([
            'voicemail_status' => $transcript === null ? 'failed' : 'done',
            'voicemail_error' => $error !== null ? mb_substr($error, 0, 500) : null,
        ]))]);

        event(new VoicemailReceived($session->fresh(), $transcript === '' ? null : $transcript, $notes));
    }
}
