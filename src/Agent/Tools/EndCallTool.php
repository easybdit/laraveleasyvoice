<?php

namespace EasyAI\LaravelVoice\Agent\Tools;

use EasyAI\LaravelAI\Agent\Tool;
use EasyAI\LaravelVoice\Agent\AuthorizedTool;
use EasyAI\LaravelVoice\Support\CurrentVoiceSession;

/**
 * Lets the agent end a phone call once the caller is done ("that's all,
 * thanks"). It only marks the session; the telephony turn response then
 * says hangup: true and the PBX plays the goodbye and hangs up. The
 * system prompt should say when to use it.
 */
final class EndCallTool
{
    public static function make(string $ability = 'voice-end-call', mixed $gateArguments = null): Tool
    {
        return AuthorizedTool::make(
            name: 'end_call',
            description: 'End the phone call after saying goodbye, when the caller has nothing more to ask.',
            parameters: ['type' => 'object', 'properties' => []],
            ability: $ability,
            handler: function (array $arguments) {
                $session = CurrentVoiceSession::get();

                if ($session === null) {
                    return ['error' => 'No active voice session.'];
                }

                $session->update(['metadata' => array_merge($session->metadata ?? [], ['end_call' => true])]);

                return ['ending_call' => true];
            },
            gateArguments: $gateArguments,
        );
    }
}
