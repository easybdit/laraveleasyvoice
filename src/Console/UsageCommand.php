<?php

namespace EasyAI\LaravelVoice\Console;

use EasyAI\LaravelVoice\Analytics\VoiceUsage;
use Illuminate\Console\Command;

/**
 * `php artisan voice:usage` - a quick usage report from the voice tables:
 * sessions, turns, speech minutes, tokens, estimated cost and latency,
 * overall or per agent. Read-only.
 */
class UsageCommand extends Command
{
    protected $signature = 'voice:usage
        {--days=30 : Sessions started in the last N days (0 = all time)}
        {--agent= : Only this agent}
        {--tenant= : Only this tenant id}
        {--by-agent : One row per agent}
        {--json : Print JSON instead of a table}';

    protected $description = 'Show voice usage: sessions, turns, speech minutes, tokens and cost';

    public function handle(): int
    {
        $days = (int) $this->option('days');

        $base = function () use ($days) {
            $query = VoiceUsage::query();
            if ($days > 0) {
                $query->where('started_at', '>=', now()->subDays($days));
            }
            if ($this->option('agent')) {
                $query->where('agent', $this->option('agent'));
            }
            if ($this->option('tenant') !== null && $this->option('tenant') !== '') {
                $query->where('tenant_id', $this->option('tenant'));
            }

            return $query;
        };

        $rows = [];

        if ($this->option('by-agent')) {
            foreach ($base()->distinct()->orderBy('agent')->pluck('agent') as $agent) {
                $rows[(string) $agent] = VoiceUsage::summary($base()->where('agent', $agent));
            }
        } else {
            $rows['all'] = VoiceUsage::summary($base());
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line($days > 0 ? "Voice usage, last {$days} days" : 'Voice usage, all time');

        $this->table(
            ['Agent', 'Sessions', 'Turns', 'Failed turns', 'STT min', 'TTS min', 'Tokens in/out', 'Est. cost', 'Avg reply ms'],
            array_map(fn ($name, $u) => [
                $name,
                $u['sessions'],
                $u['turns'],
                $u['failed_turns'],
                number_format($u['total_stt_ms'] / 60000, 1),
                number_format($u['total_tts_ms'] / 60000, 1),
                $u['total_prompt_tokens'].' / '.$u['total_completion_tokens'],
                number_format($u['estimated_cost'], 4),
                $u['avg_turn_latency_ms'],
            ], array_keys($rows), $rows)
        );

        return self::SUCCESS;
    }
}
