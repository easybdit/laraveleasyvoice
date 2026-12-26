<?php

namespace EasyAI\LaravelVoice\Events;

use EasyAI\LaravelVoice\Models\VoiceSession;

/**
 * A caller left a voicemail. $transcript is null when the text could not be made ($session->metadata['voicemail_error']
 * says why) - the recording itself is always kept at $session->metadata['voicemail_audio_path'].
 */
final class VoicemailReceived
{
    public function __construct(
        public readonly VoiceSession $session,
        public readonly ?string $transcript,
        public readonly ?array $notes = null,
    ) {
    }
}
