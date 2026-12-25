<?php

namespace EasyAI\LaravelVoice\Http\Controllers;

use EasyAI\LaravelVoice\Agent\VoiceAgent;
use EasyAI\LaravelVoice\Exceptions\ConnectionException;
use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Exceptions\VoiceException;
use EasyAI\LaravelVoice\Exceptions\VoiceLimitExceededException;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Http\Controllers\Concerns\AuthorizesVoiceSession;
use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Models\VoiceTurn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VoiceTurnController extends Controller
{
    use AuthorizesVoiceSession;

    public function store(Request $request, VoiceSession $session): JsonResponse
    {
        $this->authorizeVoiceSession($request, $session);

        $maxKb = (int) config('voice.routes.max_upload_kb', 25600);

        $request->validate([
            'audio' => ['required', 'file', 'mimes:mp3,mpga,wav,m4a,webm,ogg,flac', "max:{$maxKb}"],
        ]);

        $uploadedAudio = $request->file('audio');

        // UploadedFile::getRealPath() is PHP's raw upload tmp file - on this
        // OS that's a bare "phpXXXX.tmp" path, and on others it's often
        // extensionless entirely. Both STT providers infer the audio
        // container from this path's extension (the multipart filename for
        // OpenAI-compatible endpoints, the Content-Type header for
        // Deepgram) - handing them a ".tmp"/extensionless path silently
        // breaks that detection ("Unsupported or corrupted audio format")
        // even though the actual bytes are a perfectly valid upload. Copying
        // to a path with the real (already `mimes`-validated) extension
        // fixes this at the source rather than in each provider.
        $extension = $uploadedAudio->getClientOriginalExtension() ?: $uploadedAudio->extension() ?: 'webm';
        $audioFilePath = $uploadedAudio->getRealPath().'.'.$extension;
        copy($uploadedAudio->getRealPath(), $audioFilePath);

        // Optional - identifies one logical turn attempt. A retry (client
        // timeout, double-submit) sent with the same header never re-runs
        // STT/LLM/tools/TTS or charges usage twice; see VoiceAgent::
        // handleTurn()'s own docblock for the exact contract. Omitted
        // entirely, behavior is unchanged from before this existed.
        $idempotencyKey = $request->header('Idempotency-Key');

        if ($request->boolean('async')) {
            return $this->queue($session, $audioFilePath, $idempotencyKey);
        }

        try {
            $turn = Voice::agent($session->agent)->handleTurn($session, $audioFilePath, [
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (VoiceLimitExceededException $e) {
            return response()->json(['error' => $e->getMessage()], 429);
        } catch (ProviderException|ConnectionException $e) {
            report($e);

            return response()->json(['error' => 'The voice provider is temporarily unavailable.'], 502);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (VoiceException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        } finally {
            @unlink($audioFilePath);
        }

        return response()->json(self::turnPayload($session, $turn));
    }

    /**
     * async=1: queue the turn and answer 202 at once. Only when
     * voice.queue.enabled is on - otherwise a caller asking for async
     * would silently get a slow synchronous turn, or none at all.
     */
    protected function queue(VoiceSession $session, string $audioFilePath, ?string $idempotencyKey): JsonResponse
    {
        try {
            if (! config('voice.queue.enabled', false)) {
                return response()->json(['error' => 'Queued voice turns are not enabled on this server.'], 422);
            }

            $key = Voice::agent($session->agent)->queueTurn($session, $audioFilePath, [
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (VoiceException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        } finally {
            @unlink($audioFilePath);
        }

        return response()->json([
            'status' => 'queued',
            'idempotency_key' => $key,
            'status_url' => route('voice.sessions.queued-turns.show', ['session' => $session->id, 'key' => $key]),
        ], 202);
    }

    /**
     * Where a queued turn is. "completed" carries the same fields as a
     * synchronous turn response.
     */
    public function status(Request $request, VoiceSession $session, string $key): JsonResponse
    {
        $this->authorizeVoiceSession($request, $session);

        $status = VoiceAgent::turnStatus($session, $key);

        return match ($status['status']) {
            'completed' => response()->json(['status' => 'completed'] + self::turnPayload($session, $status['turn'])),
            'failed' => response()->json(['status' => 'failed', 'error' => 'The voice turn failed.']),
            'unknown' => response()->json(['status' => 'unknown'], 404),
            default => response()->json(['status' => $status['status']], 202),
        };
    }

    public static function turnPayload(VoiceSession $session, VoiceTurn $turn): array
    {
        return [
            'id' => $turn->id,
            'transcript' => $turn->transcript,
            'audio_url' => $turn->audio_path
                ? route('voice.turns.audio', ['session' => $session->id, 'turn' => $turn->id])
                : null,
            'tool_calls' => $turn->tool_calls,
            'latency_ms' => $turn->latency_ms,
        ];
    }

    public function audio(Request $request, VoiceSession $session, VoiceTurn $turn): StreamedResponse
    {
        $this->authorizeVoiceSession($request, $session);

        if ((int) $turn->voice_session_id !== (int) $session->id || ! $turn->audio_path) {
            abort(404);
        }

        $disk = config('voice.storage.disk', 'local');

        abort_unless(Storage::disk($disk)->exists($turn->audio_path), 404);

        return Storage::disk($disk)->response($turn->audio_path);
    }
}
