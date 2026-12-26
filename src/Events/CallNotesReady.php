<?php

namespace EasyAI\LaravelVoice\Events;

use EasyAI\LaravelVoice\Models\VoiceSession;

/** The after-call notes are in $session->metadata['call_notes'] (also given as $notes). */
final class CallNotesReady
{
    public function __construct(public readonly VoiceSession $session, public readonly array $notes)
    {
    }
}
