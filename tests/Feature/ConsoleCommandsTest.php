<?php

namespace EasyAI\LaravelVoice\Tests\Feature;

use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Models\VoiceTurn;
use EasyAI\LaravelVoice\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

class ConsoleCommandsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Artisan::output() is empty on Laravel 10 while console output
        // is mocked (the default in tests).
        $this->withoutMockingConsoleOutput();
    }

    protected function doctor(array $args = ['--offline' => true]): array
    {
        $code = Artisan::call('voice:doctor', $args);

        return [$code, Artisan::output()];
    }

    public function test_doctor_passes_offline_on_the_test_setup_but_warns_about_tts_1_and_whisper_1(): void
    {
        [$code, $out] = $this->doctor();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Voice tables are migrated', $out);
        $this->assertStringContainsString('private disk [local]', $out);
        $this->assertStringContainsString('model tts-1 shuts down on 2027-01-06', $out);
        $this->assertStringContainsString('model whisper-1 shuts down on 2027-02-26', $out);
        Http::assertNothingSent();
    }

    public function test_doctor_fails_on_a_missing_key(): void
    {
        config(['voice.tts.default' => 'deepgram', 'voice.tts.providers.deepgram.api_key' => null]);

        [$code, $out] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('TTS [deepgram] (default): no API key', $out);
    }

    public function test_doctor_checks_providers_used_by_registered_agents(): void
    {
        Voice::registerAgent('bangla', fn ($a) => $a->stt('google')->tts('azure'));

        [$code, $out] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('STT [google] (agent bangla): no API key', $out);
        $this->assertStringContainsString('TTS [azure] (agent bangla): no API key', $out);
    }

    public function test_doctor_needs_no_key_for_a_local_server_and_wants_an_azure_region(): void
    {
        config([
            'voice.stt.default' => 'local',
            'voice.tts.default' => 'azure',
            'voice.tts.providers.azure.api_key' => 'k',
            'voice.tts.providers.azure.region' => null,
        ]);

        [$code, $out] = $this->doctor();

        $this->assertStringContainsString('STT [local] (default): key set', $out);
        $this->assertStringContainsString('TTS [azure] (default): no region', $out);
        $this->assertSame(1, $code);
    }

    public function test_doctor_warns_about_a_public_disk_and_open_guest_routes(): void
    {
        config([
            'voice.storage.disk' => 'public',
            'filesystems.disks.public' => ['driver' => 'local', 'root' => storage_path('app/public'), 'visibility' => 'public'],
            'voice.routes.enabled' => true,
            'voice.routes.middleware' => ['web'],
            'voice.routes.allow_guest' => true,
        ]);

        [$code, $out] = $this->doctor();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Disk [public] is public', $out);
        $this->assertStringContainsString('open to guests', $out);
    }

    public function test_doctor_warns_about_a_sync_queue_and_a_short_stale_window(): void
    {
        config([
            'voice.queue.enabled' => true,
            'queue.default' => 'sync',
            'queue.connections.sync' => ['driver' => 'sync'],
            'voice.queue.timeout' => 600,
            'voice.turn_recovery.stale_after_seconds' => 300,
        ]);

        [, $out] = $this->doctor();

        $this->assertStringContainsString('is sync', $out);
        $this->assertStringContainsString('below the job timeout', $out);
    }

    public function test_doctor_online_makes_only_free_read_only_requests(): void
    {
        Http::fake([
            'api.openai.com/v1/models' => Http::response(['data' => []]),
        ]);

        [$code, $out] = $this->doctor([]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('STT [openai] (default): reachable', $out);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r->url() === 'https://api.openai.com/v1/models');
    }

    public function test_doctor_online_reports_a_refused_key(): void
    {
        Http::fake(['*' => Http::response(['error' => 'no'], 401)]);

        [$code, $out] = $this->doctor([]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('the key was refused (HTTP 401)', $out);
    }

    public function test_doctor_reports_unmigrated_tables(): void
    {
        \Illuminate\Support\Facades\Schema::drop('voice_memories');

        [$code, $out] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Missing tables: voice_memories', $out);
    }

    public function test_doctor_checks_the_telephony_settings(): void
    {
        config(['voice.telephony.enabled' => true, 'voice.telephony.token' => '', 'voice.telephony.agent' => 'ghost']);

        [$code, $out] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('VOICE_TELEPHONY_TOKEN is empty', $out);
        $this->assertStringContainsString('No PBX IP allow-list', $out);
        $this->assertStringContainsString('VOICE_TELEPHONY_AGENT [ghost] is not a registered agent', $out);

        config(['voice.telephony.token' => 'short', 'voice.telephony.allowed_ips' => '10.0.0.5', 'voice.telephony.agent' => null]);
        [, $out] = $this->doctor();
        $this->assertStringContainsString('is short (5 characters)', $out);
        $this->assertStringContainsString('PBX IP allow-list: 10.0.0.5', $out);
    }

    protected function seedUsage(): void
    {
        foreach ([['helpdesk', 60000, 0.01], ['helpdesk', 30000, 0.02], ['sales', 120000, null]] as [$agent, $stt, $cost]) {
            $session = VoiceSession::create([
                'agent' => $agent, 'status' => 'ended', 'started_at' => now()->subDay(),
                'total_stt_ms' => $stt, 'total_tts_ms' => 6000, 'total_prompt_tokens' => 10,
                'total_completion_tokens' => 5, 'estimated_cost' => $cost,
            ]);
            VoiceTurn::create(['voice_session_id' => $session->id, 'sequence' => 1, 'speaker' => 'user', 'status' => 'completed']);
            VoiceTurn::create(['voice_session_id' => $session->id, 'sequence' => 2, 'speaker' => 'assistant', 'status' => 'completed', 'latency_ms' => 900]);
        }

        VoiceSession::create(['agent' => 'helpdesk', 'status' => 'ended', 'started_at' => now()->subDays(90), 'total_stt_ms' => 999999]);
    }

    public function test_usage_report_by_agent_in_json(): void
    {
        $this->seedUsage();

        Artisan::call('voice:usage', ['--by-agent' => true, '--json' => true]);
        $data = json_decode(Artisan::output(), true);

        $this->assertSame(2, $data['helpdesk']['sessions']);
        $this->assertSame(90000, $data['helpdesk']['total_stt_ms']);
        $this->assertEqualsWithDelta(0.03, $data['helpdesk']['estimated_cost'], 1e-9);
        $this->assertSame(1, $data['sales']['sessions']);
        $this->assertSame(900, $data['sales']['avg_turn_latency_ms']);
    }

    public function test_usage_all_time_and_agent_filter_and_table_output(): void
    {
        $this->seedUsage();

        Artisan::call('voice:usage', ['--days' => 0, '--agent' => 'helpdesk', '--json' => true]);
        $this->assertSame(3, json_decode(Artisan::output(), true)['all']['sessions']);

        $code = Artisan::call('voice:usage');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('last 30 days', $out);
        $this->assertStringContainsString('3.5', $out); // (60+30+120) s of STT = 3.5 min
    }
}
