<?php

namespace EasyAI\LaravelVoice\Agent\Tools;

use EasyAI\LaravelAI\Agent\Tool;
use EasyAI\LaravelVoice\Agent\AuthorizedTool;
use EasyAI\LaravelVoice\Events\HandoffRequested;
use EasyAI\LaravelVoice\Support\CurrentVoiceSession;

/**
 * Lets the agent hand the caller to a person. It records the request
 * (metadata handoff_requested / handoff_reason) and fires
 * HandoffRequested; on a phone call the telephony turn response then
 * carries transfer_to (voice.telephony.transfer_to) for the PBX to dial.
 */
final class TransferToHumanTool
{
    public static function make(string $ability = 'voice-transfer-call', mixed $gateArguments = null): Tool
    {
        return AuthorizedTool::make(
            name: 'transfer_to_human',
            description: 'Transfer the caller to a human staff member, when they ask for a person or you cannot help.',
            parameters: [
                'type' => 'object',
                'properties' => [
                    'reason' => ['type' => 'string', 'description' => 'One short sentence: why the caller needs a person.'],
                ],
            ],
            ability: $ability,
            handler: function (array $arguments) {
                $session = CurrentVoiceSession::get();

                if ($session === null) {
                    return ['error' => 'No active voice session.'];
                }

                $reason = (string) ($arguments['reason'] ?? '');

                $session->update(['metadata' => array_merge($session->metadata ?? [], [
                    'handoff_requested' => true,
                    'handoff_reason' => $reason,
                ])]);

                event(new HandoffRequested($session, $reason));

                return ['transferring' => true];
            },
            gateArguments: $gateArguments,
            tier: AuthorizedTool::TIER_WRITE,
        );
    }
}
