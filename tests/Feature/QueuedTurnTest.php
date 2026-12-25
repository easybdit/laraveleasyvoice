<?php

namespace EasyAI\LaravelVoice\Tests\Feature;

use EasyAI\LaravelVoice\Agent\VoiceAgent;
use EasyAI\LaravelVoice\Exceptions\VoiceException;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Jobs\ProcessVoiceTurn;
use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Models\VoiceTurn;
use EasyAI\LaravelVoice\Tests\Support\FakeUser;
use EasyAI\LaravelVoice\Tests\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

class QueuedTurnTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('voice.routes.enabled', true);
        $app['config']->set('voice.routes.middleware', ['web', 'auth']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        Voice::registerAgent('receptionist', function ($agent) {
            $agent->stt('openai')->tts('openai')->llm('openai')->limits(50, 3600);
        });
    }

    protected function fakeProviders(int $chatStatus = 200): void
    {
        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Is my line up?']),
            'api.openai.com/v1/chat/completions' => $chatStatus === 200
                ? Http::response([
                    'model' => 'gpt-4o-mini',
                    'choices' => [['message' => ['content' => 'Yes, your line is up.']]],
                    'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4],
                ])
                : Http::response(['error' => 'down'], $chatStatus),
            'api.openai.com/v1/audio/speech' => Http::response('mp3', 200, ['Content-Type' => 'audio/mpeg']),
        ]);
    }

    protected function audio(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'voice_q_').'.webm';
        file_put_contents($path, 'webm-audio');

        return $path;
    }

    protected function newSession(int $userId = 7): VoiceSession
    {
        return Voice::agent('receptionist')->startSession(['user_id' => $userId]);
    }

    /** @return ProcessVoiceTurn[] */
    protected function pushedJobs(): array
    {
        $jobs = [];
        Queue::assertPushed(ProcessVoiceTurn::class, function (ProcessVoiceTurn $job) use (&$jobs) {
            $jobs[] = $job;

            return true;
        });

        return $jobs;
    }

    public function test_queue_turn_stores_the_audio_dispatches_one_job_and_reports_queued(): void
    {
        Queue::fake();
        $session = $this->newSession();
        $path = $this->audio();

        $key = Voice::agent('receptionist')->queueTurn($session, $path);
        @unlink($path);

        $this->assertNotSame('', $key);
        $jobs = $this->pushedJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame($key, $jobs[0]->idempotencyKey);
        $this->assertStringEndsWith('.webm', $jobs[0]->audioPath);
        Storage::disk('local')->assertExists($jobs[0]->audioPath);
        $this->assertSame(['status' => 'queued'], VoiceAgent::turnStatus($session, $key));
        $this->assertSame(['status' => 'unknown'], VoiceAgent::turnStatus($session, 'other-key'));
    }

    public function test_the_same_key_twice_queues_only_one_job(): void
    {
        Queue::fake();
        $session = $this->newSession();
        $path = $this->audio();

        $agent = Voice::agent('receptionist');
        $first = $agent->queueTurn($session, $path, ['idempotency_key' => 'k-1']);
        $second = $agent->queueTurn($session, $path, ['idempotency_key' => 'k-1']);
        @unlink($path);

        $this->assertSame('k-1', $first);
        $this->assertSame('k-1', $second);
        Queue::assertPushed(ProcessVoiceTurn::class, 1);
    }

    public function test_an_ended_session_cannot_queue(): void
    {
        Queue::fake();
        $session = $this->newSession();
        Voice::agent('receptionist')->endSession($session);
        $path = $this->audio();

        try {
            $this->expectException(VoiceException::class);
            Voice::agent('receptionist')->queueTurn($session, $path);
        } finally {
            @unlink($path);
            Queue::assertNothingPushed();
        }
    }

    public function test_queue_connection_and_name_come_from_config(): void
    {
        Queue::fake();
        config(['voice.queue.connection' => 'redis', 'voice.queue.queue' => 'voice']);
        $path = $this->audio();

        Voice::agent('receptionist')->queueTurn($this->newSession(), $path);
        @unlink($path);

        Queue::assertPushed(ProcessVoiceTurn::class, fn ($job) => $job->connection === 'redis' && $job->queue === 'voice');
    }

    public function test_running_the_job_completes_the_turn_and_removes_the_upload(): void
    {
        Queue::fake();
        $this->fakeProviders();
        $session = $this->newSession();
        $path = $this->audio();
        $key = Voice::agent('receptionist')->queueTurn($session, $path);
        @unlink($path);
        $job = $this->pushedJobs()[0];

        $job->handle();

        $status = VoiceAgent::turnStatus($session, $key);
        $this->assertSame('completed', $status['status']);
        $this->assertSame('Yes, your line is up.', $status['turn']->transcript);
        Storage::disk('local')->assertMissing($job->audioPath);

        // The STT request got the file with its real extension.
        Http::assertSent(fn ($r) => str_contains($r->url(), '/audio/transcriptions') && str_contains($r->body(), '.webm"'));
    }

    public function test_a_job_that_runs_twice_does_not_bill_twice(): void
    {
        Queue::fake();
        $this->fakeProviders();
        $session = $this->newSession();
        $path = $this->audio();
        $key = Voice::agent('receptionist')->queueTurn($session, $path);
        $job = $this->pushedJobs()[0];

        $job->handle();
        $sent = count(Http::recorded());

        // A duplicate delivery: the upload is put back as if the first
        // run's cleanup never happened.
        Storage::disk('local')->put($job->audioPath, 'webm-audio');
        $job->handle();
        @unlink($path);

        $this->assertSame($sent, count(Http::recorded()));
        $this->assertSame(1, VoiceTurn::query()->where('idempotency_key', $key)->count());
    }

    public function test_a_failed_turn_reports_failed_and_failed_cleans_the_upload(): void
    {
        Queue::fake();
        $this->fakeProviders(500);
        $session = $this->newSession();
        $path = $this->audio();
        $key = Voice::agent('receptionist')->queueTurn($session, $path);
        @unlink($path);
        $job = $this->pushedJobs()[0];

        try {
            $job->handle();
            $this->fail('expected the LLM failure to surface');
        } catch (\Throwable $e) {
            $job->failed($e);
        }

        $this->assertSame('failed', VoiceAgent::turnStatus($session, $key)['status']);
        Storage::disk('local')->assertMissing($job->audioPath);
    }

    public function test_a_real_sync_queue_runs_the_serialized_job_end_to_end(): void
    {
        config(['queue.default' => 'sync']);
        $this->fakeProviders();
        $session = $this->newSession();
        $path = $this->audio();

        $key = Voice::agent('receptionist')->queueTurn($session, $path);
        @unlink($path);

        $status = VoiceAgent::turnStatus($session, $key);
        $this->assertSame('completed', $status['status']);
        $this->assertSame([], Storage::disk('local')->files("voice/{$session->id}/incoming"));
    }

    // ---- HTTP ---------------------------------------------------------------

    protected function postTurn(int $sessionId, array $extra = [], array $headers = [])
    {
        return $this->withHeaders($headers)->post("/voice/sessions/{$sessionId}/turns", array_merge([
            'audio' => UploadedFile::fake()->createWithContent('turn.webm', 'webm-audio'),
        ], $extra), ['Accept' => 'application/json']);
    }

    public function test_http_async_is_refused_when_the_queue_is_off(): void
    {
        Queue::fake();
        $this->actingAs(new FakeUser(7));
        $session = $this->newSession();

        $this->postTurn($session->id, ['async' => '1'])->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_http_async_turn_answers_202_and_the_status_url_follows_it(): void
    {
        Queue::fake();
        config(['voice.queue.enabled' => true]);
        $this->fakeProviders();
        $this->actingAs(new FakeUser(7));
        $session = $this->newSession();

        $response = $this->postTurn($session->id, ['async' => '1'], ['Idempotency-Key' => 'client-key-1']);

        $response->assertStatus(202)->assertJsonPath('status', 'queued')->assertJsonPath('idempotency_key', 'client-key-1');
        $statusUrl = $response->json('status_url');
        $this->assertStringContainsString("/voice/sessions/{$session->id}/queued-turns/client-key-1", $statusUrl);

        $this->getJson($statusUrl)->assertStatus(202)->assertJsonPath('status', 'queued');

        $this->pushedJobs()[0]->handle();

        $this->getJson($statusUrl)
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('transcript', 'Yes, your line is up.')
            ->assertJsonStructure(['id', 'transcript', 'audio_url', 'tool_calls', 'latency_ms']);
    }

    public function test_http_status_is_private_to_the_session_owner_and_unknown_keys_are_404(): void
    {
        Queue::fake();
        config(['voice.queue.enabled' => true]);
        $session = $this->newSession(7);

        $this->actingAs(new FakeUser(8));
        $this->getJson("/voice/sessions/{$session->id}/queued-turns/anything")->assertStatus(403);

        $this->actingAs(new FakeUser(7));
        $this->getJson("/voice/sessions/{$session->id}/queued-turns/nope")->assertStatus(404);
    }

    public function test_http_without_async_is_still_synchronous(): void
    {
        Queue::fake();
        config(['voice.queue.enabled' => true]);
        $this->fakeProviders();
        $this->actingAs(new FakeUser(7));
        $session = $this->newSession();

        $this->postTurn($session->id)->assertOk()->assertJsonPath('transcript', 'Yes, your line is up.');
        Queue::assertNothingPushed();
    }
}
