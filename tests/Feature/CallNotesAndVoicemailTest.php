<?php

namespace EasyAI\LaravelVoice\Tests\Feature;

use EasyAI\LaravelVoice\Events\CallNotesReady;
use EasyAI\LaravelVoice\Events\VoicemailReceived;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Models\VoiceTurn;
use EasyAI\LaravelVoice\Support\CallNotes;
use EasyAI\LaravelVoice\Support\CommandRunner;
use EasyAI\LaravelVoice\Tests\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** v0.6.0: after-call notes and AI voicemail. */
class CallNotesAndVoicemailTest extends TestCase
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
        Voice::registerAgent('phone-desk', fn ($agent) => $agent->stt('openai')->tts('openai')->llm('openai')->limits(10, 3600));
        CommandRunner::fake(fn (array $c) => $c[0] === 'ffprobe' ? [0, "20.5\n", ''] : [0, '', '']);
    }

    protected function tearDown(): void
    {
        CommandRunner::fake(null);
        parent::tearDown();
    }

    protected function fakeNotes(string $content): void
    {
        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'আমার লাইন বন্ধ, কাল সকালে কল দিন। নাম্বার ০১৭১১০০০০০০', 'duration' => 20.5]),
            'api.openai.com/v1/chat/completions' => Http::response(['model' => 'gpt-4o-mini', 'choices' => [['message' => ['content' => $content]]], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5]]),
        ]);
    }

    protected function sessionWithTurns(): VoiceSession
    {
        $session = Voice::agent('phone-desk')->startSession(['channel' => 'phone', 'language' => 'bn']);
        VoiceTurn::query()->create(['voice_session_id' => $session->id, 'sequence' => 0, 'speaker' => 'user', 'transcript' => 'My internet is down since morning', 'status' => 'completed']);
        VoiceTurn::query()->create(['voice_session_id' => $session->id, 'sequence' => 1, 'speaker' => 'assistant', 'transcript' => 'A technician will come by 4 pm.', 'status' => 'completed']);

        return $session;
    }

    public function test_notes_are_made_from_the_transcript_and_saved(): void
    {
        Event::fake([CallNotesReady::class]);
        $this->fakeNotes("Sure:\n```json\n{\"summary\":\"Internet down; technician by 4 pm.\",\"topic\":\"Outage\",\"sentiment\":\"NEGATIVE\",\"follow_up\":\"yes\",\"action_items\":[\"Technician: visit by 4 pm\",{\"who\":\"Billing\",\"what\":\"check dues\"}]}\n```");
        $session = $this->sessionWithTurns();

        $notes = Voice::callNotes($session);

        $this->assertSame('Internet down; technician by 4 pm.', $notes['summary']);
        $this->assertSame('Outage', $notes['topic']);
        $this->assertSame('negative', $notes['sentiment']);
        $this->assertTrue($notes['follow_up']);
        $this->assertSame(['Technician: visit by 4 pm', 'Billing: check dues'], $notes['action_items']);
        $this->assertEquals($notes, $session->fresh()->metadata['call_notes']);   // MySQL JSON may reorder keys
        Event::assertDispatched(CallNotesReady::class, fn ($e) => $e->session->is($session));

        $body = Http::recorded()[0][0]->data();
        $this->assertSame(['type' => 'json_object'], $body['response_format']);
        $prompt = end($body['messages'])['content'];
        $this->assertStringContainsString("Caller: My internet is down since morning\nAgent: A technician will come by 4 pm.", $prompt);
        $this->assertStringContainsString('"bn"', $prompt);
    }

    public function test_odd_replies_still_give_notes_of_the_same_shape(): void
    {
        $this->assertSame(['summary', 'topic', 'sentiment', 'follow_up', 'action_items', 'generated_at'], array_keys(CallNotes::normalize(null, 'just text')));
        $n = CallNotes::normalize(null, 'The caller asked about a bill.');
        $this->assertSame(['The caller asked about a bill.', null, 'neutral', false, []], [$n['summary'], $n['topic'], $n['sentiment'], $n['follow_up'], $n['action_items']]);
        $this->assertTrue(CallNotes::normalize(['summary' => 's', 'action_items' => ['call back']])['follow_up']);
    }

    public function test_notes_follow_the_end_of_a_call_only_when_switched_on(): void
    {
        $this->fakeNotes('{"summary":"ok","sentiment":"neutral","follow_up":false,"action_items":[]}');

        $off = $this->sessionWithTurns();
        Voice::agent('phone-desk')->endSession($off);
        $this->assertArrayNotHasKey('call_notes', $off->fresh()->metadata ?? []);
        Http::assertNothingSent();

        config(['voice.call_notes.enabled' => true]);
        $on = $this->sessionWithTurns();
        Voice::agent('phone-desk')->endSession($on);
        $this->assertSame('ok', $on->fresh()->metadata['call_notes']['summary']);

        $silent = Voice::agent('phone-desk')->startSession(['channel' => 'phone']);
        Voice::agent('phone-desk')->endSession($silent);
        $this->assertArrayNotHasKey('call_notes', $silent->fresh()->metadata ?? []);
    }

    public function test_a_failing_ai_never_breaks_the_end_of_the_call(): void
    {
        config(['voice.call_notes.enabled' => true]);
        Http::fake(['api.openai.com/*' => Http::response(['error' => 'down'], 500)]);
        $session = $this->sessionWithTurns();

        Voice::agent('phone-desk')->endSession($session);

        $this->assertSame('ended', $session->fresh()->status);
        $this->assertNotEmpty($session->fresh()->metadata['call_notes_error']);
    }

    protected function postVoicemail(array $extra = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json'])
            ->post('/voice/telephony/voicemail', $extra + [
                'audio' => UploadedFile::fake()->createWithContent('voicemail.wav', str_repeat("\1", 4000)),
                'caller' => '+880 1711-000000', 'call_id' => '1703.9', 'reason' => 'no-answer',
            ]);
    }

    public function test_voicemail_is_404_while_off_and_needs_the_pbx_token(): void
    {
        $this->postVoicemail()->assertStatus(404);
        config(['voice.voicemail.enabled' => true]);
        $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->post('/voice/telephony/voicemail', [])->assertStatus(401);
    }

    public function test_a_voicemail_is_saved_written_to_text_given_notes_and_announced(): void
    {
        config(['voice.voicemail.enabled' => true]);
        Event::fake([VoicemailReceived::class, CallNotesReady::class]);
        $this->fakeNotes('{"summary":"Line down, call back tomorrow morning.","topic":"Outage","sentiment":"negative","follow_up":true,"action_items":["Support: call back in the morning"]}');

        $id = $this->postVoicemail(['language' => 'bn'])->assertStatus(201)->assertJson(['status' => 'received'])->json('session_id');

        $session = VoiceSession::query()->findOrFail($id);
        $this->assertSame(['phone', 'ended', 'phone-desk', 'bn'], [$session->channel, $session->status, $session->agent, $session->language]);
        $meta = $session->metadata;
        $this->assertTrue($meta['voicemail']);
        $this->assertSame(['done', 'no-answer', '+8801711000000', '1703.9'], [$meta['voicemail_status'], $meta['voicemail_reason'], $meta['caller'], $meta['call_id']]);
        Storage::disk('local')->assertExists($meta['voicemail_audio_path']);
        $turn = $session->turns()->first();
        $this->assertSame(['user', 20500], [$turn->speaker, $turn->audio_duration_ms]);
        $this->assertStringContainsString('কাল সকালে কল দিন', $turn->transcript);
        $this->assertTrue($meta['call_notes']['follow_up']);
        $this->assertStringContainsString('a voicemail a caller left', end(Http::recorded()[1][0]->data()['messages'])['content']);
        Event::assertDispatched(VoicemailReceived::class, fn ($e) => $e->session->id === $id && str_contains($e->transcript, 'কাল সকালে') && $e->notes['topic'] === 'Outage');
    }

    public function test_the_voicemail_event_fires_even_when_the_text_fails(): void
    {
        config(['voice.voicemail.enabled' => true]);
        Event::fake([VoicemailReceived::class]);
        Http::fake(['api.openai.com/*' => Http::response(['error' => 'no credit'], 429)]);

        $id = $this->postVoicemail()->assertStatus(201)->json('session_id');

        $meta = VoiceSession::query()->findOrFail($id)->metadata;
        $this->assertSame('failed', $meta['voicemail_status']);
        $this->assertNotEmpty($meta['voicemail_error']);
        Storage::disk('local')->assertExists($meta['voicemail_audio_path']);
        Event::assertDispatched(VoicemailReceived::class, fn ($e) => $e->transcript === null);
    }

    public function test_voicemail_refuses_other_files(): void
    {
        config(['voice.voicemail.enabled' => true]);
        $this->postVoicemail(['audio' => UploadedFile::fake()->createWithContent('x.php', '<?php')])->assertStatus(422);
        $this->assertSame(0, VoiceSession::query()->count());
    }
}
