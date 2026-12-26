<?php

namespace EasyAI\LaravelVoice\Http\Controllers;

use EasyAI\LaravelVoice\Agent\VoiceAgent;
use EasyAI\LaravelVoice\Exceptions\ConnectionException;
use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Exceptions\VoiceException;
use EasyAI\LaravelVoice\Exceptions\VoiceLimitExceededException;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Jobs\ProcessVoicemail;
use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Models\VoiceTurn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The PBX side of a phone call (see resources/asterisk/voice-agent.agi).
 * Every route is behind VerifyTelephonyRequest (shared Bearer token,
 * optional IP allow-list), and only ever touches sessions on the
 * 'phone' channel.
 */
class VoiceTelephonyController extends Controller
{
    /**
     * A call was answered: start a session and, if a greeting is set,
     * return its audio for the PBX to play first.
     */
    public function start(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'caller' => ['nullable', 'string', 'max:64'],
            'call_id' => ['nullable', 'string', 'max:100'],
            'agent' => ['nullable', 'string', 'max:100'],
            'language' => ['nullable', 'string', 'max:10'],
        ]);

        $agentName = $validated['agent'] ?? config('voice.telephony.agent');

        if (! is_string($agentName) || $agentName === '') {
            return response()->json(['error' => 'No agent: send "agent" or set VOICE_TELEPHONY_AGENT.'], 422);
        }

        try {
            $agent = Voice::agent($agentName);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }

        $caller = self::normalizeNumber($validated['caller'] ?? null);

        $metadata = array_filter([
            'call_id' => $validated['call_id'] ?? null,
            'caller' => config('voice.telephony.store_caller_number', true) ? $caller : null,
        ], fn ($v) => $v !== null && $v !== '');

        $session = $agent->startSession([
            'channel' => 'phone',
            // Same caller, same guest identity: memory tools work across
            // calls. Keyed with the app key so the hash is not a lookup
            // table for phone numbers.
            'guest_token' => $caller !== null ? substr(hash_hmac('sha256', 'tel:'.$caller, (string) config('app.key')), 0, 64) : null,
            'language' => $validated['language'] ?? config('voice.telephony.language'),
            'metadata' => $metadata ?: null,
        ]);

        $greetingUrl = null;
        $greeting = trim((string) config('voice.telephony.greeting', ''));

        if ($greeting !== '') {
            try {
                $audio = Voice::tts($agent->ttsDriverName())->synthesize($greeting, array_filter([
                    'language' => $session->language,
                ]) + (array) config('voice.telephony.tts_options', []));

                $path = "voice/{$session->id}/greeting.".VoiceAgent::extensionForMime($audio->mimeType);
                Storage::disk(config('voice.storage.disk', 'local'))->put($path, $audio->binary);
                $session->update(['metadata' => array_merge($session->metadata ?? [], ['greeting_audio_path' => $path])]);
                $greetingUrl = route('voice.telephony.audio', ['session' => $session->id, 'turn' => 'greeting']);
            } catch (\Throwable $e) {
                // A broken greeting must not drop the call; the PBX just
                // starts listening.
                report($e);
            }
        }

        return response()->json([
            'session_id' => $session->id,
            'greeting_text' => $greeting !== '' ? $greeting : null,
            'greeting_audio_url' => $greetingUrl,
        ], 201);
    }

    /**
     * One caller turn: audio in, the reply (text + audio URL) out, plus
     * what the PBX should do next (hang up, transfer).
     */
    public function turn(Request $request, VoiceSession $session): JsonResponse
    {
        $this->ensurePhoneSession($session);

        $maxKb = (int) config('voice.telephony.max_upload_kb', 10240);
        $request->validate([
            'audio' => ['required', 'file', "max:{$maxKb}"],
        ]);

        $upload = $request->file('audio');
        $extension = strtolower($upload->getClientOriginalExtension() ?: 'wav');

        if (! in_array($extension, ['wav', 'mp3', 'ogg', 'flac', 'webm', 'gsm', 'ulaw', 'sln'], true)) {
            return response()->json(['error' => 'Send wav, mp3, ogg, flac or webm audio.'], 422);
        }

        $path = $upload->getRealPath().'.'.$extension;
        copy($upload->getRealPath(), $path);

        try {
            $turn = Voice::agent($session->agent)->handleTurn($session, $path, [
                'idempotency_key' => $request->header('Idempotency-Key'),
                'tts' => (array) config('voice.telephony.tts_options', []),
            ]);
        } catch (VoiceLimitExceededException $e) {
            return response()->json(['error' => $e->getMessage(), 'hangup' => true], 429);
        } catch (ProviderException|ConnectionException $e) {
            report($e);

            return response()->json(['error' => 'The voice provider is temporarily unavailable.', 'hangup' => false], 502);
        } catch (\InvalidArgumentException $e) {
            // Usually silence: the PBX recorded nothing usable.
            return response()->json(['error' => $e->getMessage(), 'hangup' => false], 422);
        } catch (VoiceException $e) {
            return response()->json(['error' => $e->getMessage(), 'hangup' => true], 409);
        } finally {
            @unlink($path);
        }

        $session->refresh();
        $metadata = $session->metadata ?? [];
        $userTurn = VoiceTurn::query()->where('voice_session_id', $session->id)->where('sequence', $turn->sequence - 1)->first();
        $transferTo = ! empty($metadata['handoff_requested']) ? config('voice.telephony.transfer_to') : null;

        return response()->json([
            'turn_id' => $turn->id,
            'caller_said' => $userTurn?->transcript,
            'transcript' => $turn->transcript,
            'audio_url' => $turn->audio_path
                ? route('voice.telephony.audio', ['session' => $session->id, 'turn' => $turn->id])
                : null,
            'hangup' => $session->status !== 'active' || ! empty($metadata['end_call']),
            'transfer_to' => $transferTo ?: null,
        ]);
    }

    public function audio(VoiceSession $session, string $turn): Response
    {
        $this->ensurePhoneSession($session);

        if ($turn === 'greeting') {
            $path = $session->metadata['greeting_audio_path'] ?? null;
        } else {
            $model = VoiceTurn::query()->whereKey((int) $turn)->where('voice_session_id', $session->id)->first();
            $path = $model?->audio_path;
        }

        $disk = Storage::disk(config('voice.storage.disk', 'local'));
        abort_unless(is_string($path) && $path !== '' && $disk->exists($path), 404);

        return $disk->response($path);
    }

    public function end(VoiceSession $session): JsonResponse
    {
        $this->ensurePhoneSession($session);

        Voice::agent($session->agent)->endSession($session);

        return response()->json(['session_id' => $session->id, 'status' => $session->fresh()->status]);
    }

    /**
     * A recorded voicemail from the PBX (voice-agent.agi mode=voicemail). Saved at once as an ended 'phone' session
     * with metadata.voicemail = true; text, notes and Events\VoicemailReceived follow in ProcessVoicemail.
     * 404 while config('voice.voicemail.enabled') is off.
     */
    public function voicemail(Request $request): JsonResponse
    {
        abort_unless(config('voice.voicemail.enabled', false), 404);

        $maxKb = (int) config('voice.voicemail.max_upload_kb', 20480);
        $validated = $request->validate([
            'audio' => ['required', 'file', "max:{$maxKb}"],
            'caller' => ['nullable', 'string', 'max:64'],
            'call_id' => ['nullable', 'string', 'max:100'],
            'agent' => ['nullable', 'string', 'max:100'],
            'language' => ['nullable', 'string', 'max:10'],
            'reason' => ['nullable', 'string', 'max:40'],
        ]);

        $upload = $request->file('audio');
        $extension = strtolower($upload->getClientOriginalExtension() ?: 'wav');
        if (! in_array($extension, ['wav', 'mp3', 'ogg', 'flac', 'webm', 'gsm'], true)) {
            return response()->json(['error' => 'Send wav, mp3, ogg, flac or webm audio.'], 422);
        }

        $caller = self::normalizeNumber($validated['caller'] ?? null);
        $agent = $validated['agent'] ?? config('voice.telephony.agent');
        $session = VoiceSession::query()->create([
            'agent' => is_string($agent) && $agent !== '' ? $agent : null,
            'provider_stt' => config('voice.voicemail.stt') ?: config('voice.stt.default'),
            'language' => $validated['language'] ?? config('voice.voicemail.language') ?? config('voice.telephony.language'),
            'channel' => 'phone',
            'status' => 'ended',
            'guest_token' => $caller !== null ? substr(hash_hmac('sha256', 'tel:'.$caller, (string) config('app.key')), 0, 64) : null,
            'started_at' => now(),
            'ended_at' => now(),
            'metadata' => array_filter([
                'voicemail' => true,
                'voicemail_status' => 'pending',
                'voicemail_reason' => $validated['reason'] ?? null,
                'call_id' => $validated['call_id'] ?? null,
                'caller' => config('voice.telephony.store_caller_number', true) ? $caller : null,
            ], fn ($v) => $v !== null && $v !== ''),
        ]);

        $path = "voice/{$session->id}/voicemail.{$extension}";
        Storage::disk(config('voice.storage.disk', 'local'))->put($path, (string) file_get_contents($upload->getRealPath()));
        $session->update(['metadata' => array_merge($session->metadata ?? [], ['voicemail_audio_path' => $path])]);

        ProcessVoicemail::dispatch($session->id);

        return response()->json(['session_id' => $session->id, 'status' => 'received'], 201);
    }

    protected function ensurePhoneSession(VoiceSession $session): void
    {
        // The PBX token must never reach web/app sessions.
        abort_unless($session->channel === 'phone', 404);
    }

    /**
     * Keeps digits and a leading "+" only: "+880 1711-000000" -> "+8801711000000".
     */
    public static function normalizeNumber(?string $number): ?string
    {
        if ($number === null) {
            return null;
        }

        $clean = preg_replace('/[^\d+]/', '', $number) ?? '';
        $clean = ($clean !== '' && $clean[0] === '+' ? '+' : '').str_replace('+', '', $clean);

        return in_array($clean, ['', '+'], true) ? null : $clean;
    }
}
