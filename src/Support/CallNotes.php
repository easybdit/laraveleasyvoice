<?php

namespace EasyAI\LaravelVoice\Support;

use EasyAI\LaravelAI\Facades\AI;
use EasyAI\LaravelVoice\Events\CallNotesReady;
use EasyAI\LaravelVoice\Models\VoiceSession;

/**
 * After-call notes from a session's transcript (Voice::callNotes()): summary, topic, sentiment, follow_up and
 * action_items, saved in metadata['call_notes']. Works with any LaravelEasyAI provider, also local Ollama: the reply
 * is asked for as JSON and read leniently, so a model that adds a sentence around it still gives notes.
 */
class CallNotes
{
    public const SENTIMENTS = ['positive', 'neutral', 'negative'];

    /** Makes, saves and announces the notes. Null when the session has nothing the caller said. */
    public static function forSession(VoiceSession $session, array $options = []): ?array
    {
        $lines = [];
        foreach ($session->turns()->get() as $turn) {
            $text = trim((string) $turn->transcript);
            if ($text !== '') {
                $lines[] = ($turn->speaker === 'user' ? 'Caller' : 'Agent').': '.$text;
            }
        }
        if (! $session->turns()->where('speaker', 'user')->whereNotNull('transcript')->where('transcript', '!=', '')->exists()) {
            return null;
        }

        $notes = static::forTranscript(implode("\n", $lines), $options + [
            'provider' => config('voice.call_notes.provider') ?: $session->provider_llm,
            'language' => config('voice.call_notes.language') ?: $session->language,
            'voicemail' => ! empty($session->metadata['voicemail']),
        ]);

        $session->refresh();
        $session->update(['metadata' => array_merge($session->metadata ?? [], ['call_notes' => $notes])]);
        event(new CallNotesReady($session, $notes));

        return $notes;
    }

    /**
     * @param array{provider?: ?string, model?: ?string, language?: ?string, voicemail?: bool} $options
     * @return array{summary: string, topic: ?string, sentiment: string, follow_up: bool, action_items: string[], generated_at: string}
     */
    public static function forTranscript(string $transcript, array $options = []): array
    {
        $transcript = trim($transcript);
        $manager = app('laravel-ai');
        // very long calls: LaravelEasyAI 2.24+ cuts and summarizes them first, older versions get the last part
        if (mb_strlen($transcript) > 12000) {
            $transcript = method_exists($manager, 'summarize')
                ? $manager->summarize($transcript, array_filter(['style' => 'meeting', 'provider' => $options['provider'] ?? null, 'model' => $options['model'] ?? null]))
                : mb_substr($transcript, -12000);
        }

        $language = trim((string) ($options['language'] ?? ''));
        $what = ! empty($options['voicemail']) ? 'a voicemail a caller left' : 'a phone / voice call between a caller and an agent';
        $prompt = "Below is the transcript of {$what}. Write notes for the team as JSON only, with exactly these keys:\n"
            .'"summary": 1 to 3 short sentences on what the caller wanted and what happened; '
            .'"topic": 2 to 5 words; "sentiment": "positive", "neutral" or "negative" (how the caller felt); '
            .'"follow_up": true if someone must still call back or do something, else false; '
            .'"action_items": a list of short tasks ("who: what"), empty if none. '
            .'Use only what the transcript says, never invent names, numbers or promises. '
            .($language !== '' ? "Write the text values in the language with code or name \"{$language}\"." : 'Write the text values in the language of the call.')
            ."\n\nTRANSCRIPT:\n{$transcript}";

        $driver = clone AI::provider($options['provider'] ?? null);
        if (! empty($options['model'] ?? config('voice.call_notes.model'))) {
            $driver->model((string) ($options['model'] ?? config('voice.call_notes.model')));
        }
        $content = $driver->temperature(0.1)->format('json')->chat([['role' => 'user', 'content' => $prompt]])->getContent();

        return static::normalize(static::decode($content), $content);
    }

    public static function decode(string $content): ?array
    {
        $content = trim($content);
        if (preg_match('/```(?:json)?\s*(.+?)```/is', $content, $m)) {
            $content = trim($m[1]);
        }
        $data = json_decode($content, true);
        if (! is_array($data) && preg_match('/\{.*\}/s', $content, $m)) {
            $data = json_decode($m[0], true);
        }

        return is_array($data) ? $data : null;
    }

    /** Always the same shape, whatever the model sent. */
    public static function normalize(?array $data, string $raw = ''): array
    {
        $data ??= [];
        $sentiment = strtolower(trim((string) ($data['sentiment'] ?? '')));
        $items = array_values(array_filter(array_map(
            fn ($i) => is_scalar($i) ? trim((string) $i) : (is_array($i) ? trim(implode(': ', array_filter(array_map('strval', array_filter($i, 'is_scalar'))))) : ''),
            is_array($data['action_items'] ?? null) ? $data['action_items'] : [],
        )));
        $followUp = $data['follow_up'] ?? null;

        return [
            'summary' => trim((string) (is_scalar($data['summary'] ?? null) ? $data['summary'] : ($data === [] ? mb_substr(trim($raw), 0, 2000) : ''))),
            'topic' => is_scalar($data['topic'] ?? null) && trim((string) $data['topic']) !== '' ? trim((string) $data['topic']) : null,
            'sentiment' => in_array($sentiment, self::SENTIMENTS, true) ? $sentiment : 'neutral',
            'follow_up' => is_bool($followUp) ? $followUp : in_array(strtolower((string) $followUp), ['true', 'yes', '1'], true) || $items !== [],
            'action_items' => $items,
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
