<?php

namespace EasyAI\LaravelVoice\Events;

use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Models\VoiceTurn;
use EasyAI\LaravelVoice\Support\AudioResult;

/**
 * Fired for each piece of a reply as soon as that piece's audio is ready,
 * when VoiceAgent::speakInChunks() is on. A broadcast listener can send
 * $audio->binary to the caller so playback starts before the whole reply
 * is synthesized. $index starts at 0; $total is the number of pieces.
 */
final class SpeechChunkSynthesized
{
    public function __construct(
        public readonly VoiceSession $session,
        public readonly VoiceTurn $turn,
        public readonly int $index,
        public readonly int $total,
        public readonly string $text,
        public readonly AudioResult $audio,
    ) {
    }
}
