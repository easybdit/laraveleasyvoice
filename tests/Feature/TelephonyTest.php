<?php

namespace EasyAI\LaravelVoice\Tests\Feature;

use EasyAI\LaravelVoice\Agent\Tools\EndCallTool;
use EasyAI\LaravelVoice\Agent\Tools\TransferToHumanTool;
use EasyAI\LaravelVoice\Events\HandoffRequested;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Http\Controllers\VoiceTelephonyController;
use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Tests\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class TelephonyTest extends TestCase
{
    protected const TOKEN = 'pbx-secret-token';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('voice.telephony.enabled', true);
        $app['config']->set('voice.telephony.token', self::TOKEN);
        $app['config']->set('voice.telephony.agent', 'phone-desk');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        Gate::define('voice-end-call', fn ($user = null) => true);
        Gate::define('voice-transfer-call', fn ($user = null) => true);

        Voice::registerAgent('phone-desk', function ($agent) {
            $agent->stt('openai')->tts('openai')->llm('openai')
                ->tools([EndCallTool::make(), TransferToHumanTool::make()])
                ->limits(10, 3600);
        });
    }

    protected function pbx(): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json']);
    }

    protected function fakeProviders(array $toolCalls = [], string $reply = 'আপনার বিল ৫০০ টাকা।'): void
    {
        $chat = $toolCalls === []
            ? [Http::response(['model' => 'gpt-4o-mini', 'choices' => [['message' => ['content' => $reply]]], 'usage' => ['prompt_tokens' => 2, 'completion_tokens' => 2]])]
            : [
                Http::response(['model' => 'gpt-4o-mini', 'choices' => [['message' => ['content' => null, 'tool_calls' => $toolCalls]]], 'usage' => ['prompt_tokens' => 2, 'completion_tokens' => 2]]),
                Http::response(['model' => 'gpt-4o-mini', 'choices' => [['message' => ['content' => $reply]]], 'usage' => ['prompt_tokens' => 2, 'completion_tokens' => 2]]),
            ];

        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'আমার বিল কত?']),
            'api.openai.com/v1/chat/completions' => Http::sequence($chat),
            'api.openai.com/v1/audio/speech' => Http::response('reply-mp3', 200, ['Content-Type' => 'audio/mpeg']),
        ]);
    }

    protected function toolCall(string $name, array $args = []): array
    {
        return [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode((object) $args)]]];
    }

    protected function startCall(array $payload = ['caller' => '+880 1711-000000', 'call_id' => '1703.42']): int
    {
        return $this->pbx()->postJson('/voice/telephony/calls', $payload)->assertStatus(201)->json('session_id');
    }

    protected function sendTurn(int $sessionId, array $headers = [])
    {
        return $this->pbx()->withHeaders($headers)->post("/voice/telephony/calls/{$sessionId}/turns", [
            'audio' => UploadedFile::fake()->createWithContent('turn.wav', str_repeat("\1", 4000)),
        ]);
    }

    // ---- access -----------------------------------------------------------

    public function test_no_token_or_a_wrong_token_is_refused(): void
    {
        $this->postJson('/voice/telephony/calls', [])->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer wrong'])->postJson('/voice/telephony/calls', [])->assertStatus(401);
    }

    public function test_an_empty_configured_token_fails_closed(): void
    {
        config(['voice.telephony.token' => '']);

        $this->withHeaders(['Authorization' => 'Bearer '])->postJson('/voice/telephony/calls', [])->assertStatus(503);
    }

    public function test_the_ip_allow_list_is_enforced(): void
    {
        config(['voice.telephony.allowed_ips' => '10.0.0.5, 192.168.1.0/24']);

        $this->pbx()->postJson('/voice/telephony/calls', [])->assertStatus(403);

        $this->pbx()->withServerVariables(['REMOTE_ADDR' => '192.168.1.40'])
            ->postJson('/voice/telephony/calls', ['caller' => '100'])->assertStatus(201);
    }

    public function test_the_pbx_token_cannot_reach_a_web_session(): void
    {
        $web = Voice::agent('phone-desk')->startSession(['user_id' => 7]);

        $this->sendTurn($web->id)->assertStatus(404);
        $this->pbx()->postJson("/voice/telephony/calls/{$web->id}/end")->assertStatus(404);
    }

    public function test_routes_are_absent_when_telephony_is_off(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('voice.telephony.start'));

        $this->refreshApplicationWithTelephony(false);

        $this->assertFalse(\Illuminate\Support\Facades\Route::has('voice.telephony.start'));
    }

    protected function refreshApplicationWithTelephony(bool $enabled): void
    {
        $this->afterApplicationCreated(fn () => null);
        $this->app['config']->set('voice.telephony.enabled', $enabled);
        $this->app['router']->setRoutes(new \Illuminate\Routing\RouteCollection);
        (new \EasyAI\LaravelVoice\VoiceServiceProvider($this->app))->boot();
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    // ---- a call -----------------------------------------------------------

    public function test_starting_a_call_makes_a_phone_session_keyed_to_the_caller(): void
    {
        $id = $this->startCall();
        $session = VoiceSession::find($id);

        $this->assertSame('phone', $session->channel);
        $this->assertSame('phone-desk', $session->agent);
        $this->assertNull($session->user_id);
        $this->assertSame(64, strlen($session->guest_token));
        $this->assertSame('+8801711000000', $session->metadata['caller']);
        $this->assertSame('1703.42', $session->metadata['call_id']);

        // The same caller gets the same guest identity on the next call.
        $again = VoiceSession::find($this->startCall(['caller' => '+8801711000000']));
        $this->assertSame($session->guest_token, $again->guest_token);
        $other = VoiceSession::find($this->startCall(['caller' => '+8801811000000']));
        $this->assertNotSame($session->guest_token, $other->guest_token);
    }

    public function test_the_caller_number_can_be_left_out_of_metadata(): void
    {
        config(['voice.telephony.store_caller_number' => false]);

        $session = VoiceSession::find($this->startCall());

        $this->assertArrayNotHasKey('caller', $session->metadata ?? []);
        $this->assertNotNull($session->guest_token);
    }

    public function test_a_greeting_is_synthesized_once_and_served_with_the_token(): void
    {
        config(['voice.telephony.greeting' => 'আসসালামু আলাইকুম। এই কলটি একটি স্বয়ংক্রিয় সহকারী গ্রহণ করছে।', 'voice.telephony.language' => 'bn']);
        $this->fakeProviders();

        $response = $this->pbx()->postJson('/voice/telephony/calls', ['caller' => '100'])->assertStatus(201);

        $url = $response->json('greeting_audio_url');
        $this->assertNotNull($url);
        $this->assertSame('bn', VoiceSession::find($response->json('session_id'))->language);

        $this->flushHeaders()->get($url)->assertStatus(401);
        $this->assertSame('reply-mp3', $this->pbx()->get($url)->assertOk()->streamedContent());
    }

    public function test_a_broken_greeting_does_not_drop_the_call(): void
    {
        config(['voice.telephony.greeting' => 'Hello']);
        Http::fake(['*' => Http::response('down', 500)]);

        $this->pbx()->postJson('/voice/telephony/calls', ['caller' => '100'])
            ->assertStatus(201)->assertJsonPath('greeting_audio_url', null);
    }

    public function test_a_turn_returns_the_reply_and_its_audio(): void
    {
        $this->fakeProviders();
        $id = $this->startCall();

        $response = $this->sendTurn($id)->assertOk()
            ->assertJsonPath('caller_said', 'আমার বিল কত?')
            ->assertJsonPath('transcript', 'আপনার বিল ৫০০ টাকা।')
            ->assertJsonPath('hangup', false)
            ->assertJsonPath('transfer_to', null);

        $this->assertSame('reply-mp3', $this->pbx()->get($response->json('audio_url'))->assertOk()->streamedContent());
    }

    public function test_the_end_call_tool_makes_the_turn_say_hangup(): void
    {
        $this->fakeProviders($this->toolCall('end_call'), 'ধন্যবাদ, আল্লাহ হাফেজ।');
        $id = $this->startCall();

        $this->sendTurn($id)->assertOk()->assertJsonPath('hangup', true)->assertJsonPath('transcript', 'ধন্যবাদ, আল্লাহ হাফেজ।');
    }

    public function test_the_transfer_tool_returns_the_configured_destination(): void
    {
        Event::fake([HandoffRequested::class]);
        config(['voice.telephony.transfer_to' => 'PJSIP/support']);
        $this->fakeProviders($this->toolCall('transfer_to_human', ['reason' => 'billing dispute']), 'একজন কর্মীর কাছে দিচ্ছি।');
        $id = $this->startCall();

        $this->sendTurn($id)->assertOk()->assertJsonPath('transfer_to', 'PJSIP/support')->assertJsonPath('hangup', false);

        Event::assertDispatched(HandoffRequested::class, fn ($e) => $e->reason === 'billing dispute');
        $this->assertSame('billing dispute', VoiceSession::find($id)->metadata['handoff_reason']);
    }

    public function test_a_tool_whose_gate_refuses_guests_is_not_run(): void
    {
        Gate::define('voice-end-call', fn ($user) => true); // not nullable: a guest is refused
        $this->fakeProviders($this->toolCall('end_call'), 'OK.');
        $id = $this->startCall();

        $this->sendTurn($id)->assertOk()->assertJsonPath('hangup', false);
    }

    public function test_a_retried_turn_with_the_same_key_is_not_billed_twice(): void
    {
        $this->fakeProviders();
        $id = $this->startCall();

        $first = $this->sendTurn($id, ['Idempotency-Key' => 'call-1-turn-1'])->assertOk()->json();
        $sent = count(Http::recorded());
        $second = $this->sendTurn($id, ['Idempotency-Key' => 'call-1-turn-1'])->assertOk()->json();

        $this->assertSame($first['turn_id'], $second['turn_id']);
        $this->assertSame($sent, count(Http::recorded()));
    }

    public function test_reaching_the_turn_limit_says_hangup(): void
    {
        Voice::registerAgent('phone-desk', fn ($a) => $a->stt('openai')->tts('openai')->llm('openai')->limits(1, 3600));
        $this->fakeProviders();
        $id = $this->startCall();

        $this->sendTurn($id)->assertOk();
        $this->sendTurn($id)->assertStatus(429)->assertJsonPath('hangup', true);
    }

    public function test_bad_audio_and_provider_failures(): void
    {
        $id = $this->startCall();

        $this->pbx()->post("/voice/telephony/calls/{$id}/turns", [
            'audio' => UploadedFile::fake()->createWithContent('turn.exe', 'x'),
        ])->assertStatus(422);

        Http::fake(['*' => Http::response('down', 500)]);
        $this->sendTurn($id)->assertStatus(502)->assertJsonPath('hangup', false)
            ->assertJsonMissing(['error' => 'down']);
    }

    public function test_ending_a_call_ends_the_session(): void
    {
        $id = $this->startCall();

        $this->pbx()->postJson("/voice/telephony/calls/{$id}/end")->assertOk()->assertJsonPath('status', 'ended');
    }

    public function test_an_unknown_agent_and_a_missing_agent_are_clear_errors(): void
    {
        $this->pbx()->postJson('/voice/telephony/calls', ['agent' => 'nope'])->assertStatus(404);

        config(['voice.telephony.agent' => null]);
        $this->pbx()->postJson('/voice/telephony/calls', [])->assertStatus(422);
    }

    public function test_phone_numbers_are_normalized(): void
    {
        $this->assertSame('+8801711000000', VoiceTelephonyController::normalizeNumber('+880 1711-000000'));
        $this->assertSame('01711000000', VoiceTelephonyController::normalizeNumber('(017) 11 000000'));
        $this->assertSame('+12', VoiceTelephonyController::normalizeNumber('+1+2'));
        $this->assertNull(VoiceTelephonyController::normalizeNumber('anonymous'));
        $this->assertNull(VoiceTelephonyController::normalizeNumber(null));
    }
}
