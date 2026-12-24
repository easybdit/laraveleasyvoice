<?php

namespace EasyAI\LaravelVoice\Tests\Feature;

use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Providers\Stt\GoogleSttProvider;
use EasyAI\LaravelVoice\Providers\Stt\OpenAiSttProvider;
use EasyAI\LaravelVoice\Providers\Tts\AzureTtsProvider;
use EasyAI\LaravelVoice\Providers\Tts\GoogleTtsProvider;
use EasyAI\LaravelVoice\Providers\Tts\OpenAiTtsProvider;
use EasyAI\LaravelVoice\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class NewProvidersTest extends TestCase
{
    /** @var string[] */
    protected array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    protected function audioFile(string $extension = 'mp3', string $contents = 'fake-audio'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'voice_np_').'.'.$extension;
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    // ---- driver map -------------------------------------------------------

    public function test_groq_entry_uses_the_openai_class_with_its_own_url_key_and_model(): void
    {
        config(['voice.stt.providers.groq.api_key' => 'gsk-test']);
        Http::fake(['api.groq.com/*' => Http::response(['text' => 'hello', 'duration' => 1.5])]);

        $this->assertInstanceOf(OpenAiSttProvider::class, Voice::stt('groq'));

        $result = Voice::stt('groq')->transcribe($this->audioFile());

        $this->assertSame('hello', $result->text);
        $this->assertSame(1.5, $result->durationSeconds);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.groq.com/openai/v1/audio/transcriptions'
            && $r->hasHeader('Authorization', 'Bearer gsk-test')
            && str_contains($r->body(), 'whisper-large-v3-turbo'));
    }

    public function test_local_entry_sends_no_authorization_header_when_it_has_no_key(): void
    {
        Http::fake(['127.0.0.1:8000/*' => Http::response(['text' => 'local'])]);

        Voice::stt('local')->transcribe($this->audioFile());

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'http://127.0.0.1:8000/v1/audio/transcriptions')
            && ! $r->hasHeader('Authorization'));
    }

    public function test_local_tts_entry_uses_the_openai_class(): void
    {
        Http::fake(['127.0.0.1:8000/*' => Http::response('mp3-bytes', 200)]);

        $this->assertInstanceOf(OpenAiTtsProvider::class, Voice::tts('local'));
        $audio = Voice::tts('local')->synthesize('hi');

        $this->assertSame('mp3-bytes', $audio->binary);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://127.0.0.1:8000/v1/audio/speech' && ! $r->hasHeader('Authorization'));
    }

    public function test_any_named_entry_can_pick_its_driver(): void
    {
        config(['voice.stt.providers.my-proxy' => [
            'driver' => 'openai', 'api_key' => 'k', 'url' => 'https://proxy.example.com/v1', 'model' => 'whisper-1', 'retries' => 1,
        ]]);
        Http::fake(['proxy.example.com/*' => Http::response(['text' => 'via proxy'])]);

        $this->assertSame('via proxy', Voice::stt('my-proxy')->transcribe($this->audioFile())->text);
    }

    public function test_an_unknown_driver_still_fails_clearly(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Voice::stt('no-such-provider');
    }

    public function test_the_shipped_openai_entry_still_sends_its_bearer_key(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['text' => 'x'])]);

        Voice::stt('openai')->transcribe($this->audioFile());

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer test-key'));
    }

    // ---- Azure TTS ---------------------------------------------------------

    protected function azure(array $overrides = []): void
    {
        config(['voice.tts.providers.azure' => array_merge(config('voice.tts.providers.azure'), [
            'api_key' => 'az-key', 'region' => 'southeastasia', 'retries' => 1, 'retry_sleep_ms' => 0,
        ], $overrides)]);
    }

    public function test_azure_picks_the_bangla_voice_by_language_and_sends_ssml(): void
    {
        $this->azure();
        Http::fake(['southeastasia.tts.speech.microsoft.com/*' => Http::response('azure-mp3', 200)]);

        $audio = Voice::tts('azure')->synthesize('আপনার বিল ৫০০ টাকা।', ['language' => 'bn']);

        $this->assertSame('azure-mp3', $audio->binary);
        $this->assertSame('audio/mpeg', $audio->mimeType);
        Http::assertSent(function (Request $r) {
            return $r->url() === 'https://southeastasia.tts.speech.microsoft.com/cognitiveservices/v1'
                && $r->hasHeader('Ocp-Apim-Subscription-Key', 'az-key')
                && $r->hasHeader('X-Microsoft-OutputFormat', 'audio-24khz-48kbitrate-mono-mp3')
                && str_contains($r->body(), "xml:lang='bn-BD'")
                && str_contains($r->body(), "name='bn-BD-NabanitaNeural'")
                && str_contains($r->body(), 'আপনার বিল ৫০০ টাকা।');
        });
    }

    public function test_azure_regional_language_falls_back_to_its_base_language_voice(): void
    {
        $this->azure();
        Http::fake(['*' => Http::response('a', 200)]);

        Voice::tts('azure')->synthesize('hello', ['language' => 'bn-BD']);

        Http::assertSent(fn (Request $r) => str_contains($r->body(), 'bn-BD-NabanitaNeural'));
    }

    public function test_azure_explicit_voice_wins_and_default_voice_is_used_without_language(): void
    {
        $this->azure();
        Http::fake(['*' => Http::response('a', 200)]);

        Voice::tts('azure')->synthesize('one', ['voice' => 'bn-BD-PradeepNeural', 'language' => 'en']);
        Voice::tts('azure')->synthesize('two');

        $bodies = collect(Http::recorded())->map(fn ($pair) => $pair[0]->body())->all();
        $this->assertStringContainsString('bn-BD-PradeepNeural', $bodies[0]);
        $this->assertStringContainsString("name='en-US-JennyNeural'", $bodies[1]);
    }

    public function test_azure_escapes_text_so_it_cannot_break_the_ssml(): void
    {
        $ssml = AzureTtsProvider::ssml('a < b & "c" </voice><voice name=\'x\'>', 'en-US-JennyNeural');

        $this->assertStringNotContainsString('</voice><voice', $ssml);
        $this->assertStringContainsString('a &lt; b &amp; &quot;c&quot;', $ssml);
        $this->assertNotFalse(@simplexml_load_string($ssml));
    }

    public function test_azure_needs_a_key_and_a_region(): void
    {
        $this->azure(['api_key' => '']);
        Http::fake();

        try {
            Voice::tts('azure')->synthesize('hi');
            $this->fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('VOICE_AZURE_SPEECH_KEY', $e->getMessage());
        }

        $this->azure(['region' => null]);
        app()->forgetInstance(\EasyAI\LaravelVoice\Managers\TextToSpeechManager::class);

        try {
            (new AzureTtsProvider(config('voice.tts.providers.azure')))->synthesize('hi');
            $this->fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('VOICE_AZURE_SPEECH_REGION', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_azure_error_response_is_a_provider_exception(): void
    {
        $this->azure();
        Http::fake(['*' => Http::response('Unauthorized', 401)]);

        $this->expectException(ProviderException::class);
        Voice::tts('azure')->synthesize('hi');
    }

    // ---- Google TTS --------------------------------------------------------

    protected function googleTts(array $overrides = []): void
    {
        config(['voice.tts.providers.google' => array_merge(config('voice.tts.providers.google'), [
            'api_key' => 'g-key', 'retries' => 1, 'retry_sleep_ms' => 0,
        ], $overrides)]);
    }

    public function test_google_tts_maps_bn_to_bn_in_and_decodes_audio(): void
    {
        $this->googleTts();
        Http::fake(['texttospeech.googleapis.com/*' => Http::response(['audioContent' => base64_encode('google-mp3')])]);

        $audio = Voice::tts('google')->synthesize('নমস্কার', ['language' => 'bn']);

        $this->assertSame('google-mp3', $audio->binary);
        $this->assertSame('audio/mpeg', $audio->mimeType);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://texttospeech.googleapis.com/v1/text:synthesize'
            && $r->hasHeader('X-Goog-Api-Key', 'g-key')
            && $r['voice'] === ['languageCode' => 'bn-IN']
            && $r['audioConfig'] === ['audioEncoding' => 'MP3']
            && $r['input'] === ['text' => 'নমস্কার']);
    }

    public function test_google_tts_voice_name_sets_its_own_language(): void
    {
        $this->googleTts();
        Http::fake(['*' => Http::response(['audioContent' => base64_encode('x')])]);

        Voice::tts('google')->synthesize('hi', ['voice' => 'bn-IN-Wavenet-A', 'language' => 'en']);

        Http::assertSent(fn (Request $r) => $r['voice'] === ['languageCode' => 'bn-IN', 'name' => 'bn-IN-Wavenet-A']);
    }

    public function test_google_tts_limit_counts_bytes_not_letters(): void
    {
        $this->googleTts(['max_input_bytes' => 30]);
        Http::fake();

        // 12 Bangla letters = 36 bytes: over the 30-byte cap.
        $this->expectException(\InvalidArgumentException::class);
        Voice::tts('google')->synthesize(str_repeat('ক', 12));
    }

    public function test_google_tts_without_audio_content_is_a_provider_exception(): void
    {
        $this->googleTts();
        Http::fake(['*' => Http::response(['error' => 'x'])]);

        $this->expectException(ProviderException::class);
        (new GoogleTtsProvider(config('voice.tts.providers.google')))->synthesize('hi');
    }

    // ---- Google STT --------------------------------------------------------

    protected function googleStt(array $overrides = []): void
    {
        config(['voice.stt.providers.google' => array_merge(config('voice.stt.providers.google'), [
            'api_key' => 'g-key', 'retries' => 1, 'retry_sleep_ms' => 0,
        ], $overrides)]);
    }

    public function test_google_stt_sends_webm_as_opus_48k_in_bn_bd_and_joins_results(): void
    {
        $this->googleStt();
        Http::fake(['speech.googleapis.com/*' => Http::response([
            'results' => [
                ['alternatives' => [['transcript' => 'আমার লাইন']], 'languageCode' => 'bn-bd'],
                ['alternatives' => [['transcript' => 'বন্ধ']]],
            ],
            'totalBilledTime' => '3.5s',
        ])]);

        $result = Voice::stt('google')->transcribe($this->audioFile('webm', 'opus-bytes'), ['language' => 'bn']);

        $this->assertSame('আমার লাইন বন্ধ', $result->text);
        $this->assertSame('bn-bd', $result->language);
        $this->assertSame(3.5, $result->durationSeconds);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://speech.googleapis.com/v1/speech:recognize'
            && $r['config']['encoding'] === 'WEBM_OPUS'
            && $r['config']['sampleRateHertz'] === 48000
            && $r['config']['languageCode'] === 'bn-BD'
            && $r['audio']['content'] === base64_encode('opus-bytes'));
    }

    public function test_google_stt_reads_the_rate_of_wav_from_its_header(): void
    {
        $this->googleStt();
        Http::fake(['*' => Http::response(['results' => []])]);

        $result = Voice::stt('google')->transcribe($this->audioFile('wav'));

        $this->assertSame('', $result->text);
        $this->assertNull($result->durationSeconds);
        Http::assertSent(fn (Request $r) => $r['config']['encoding'] === 'LINEAR16'
            && ! isset($r['config']['sampleRateHertz'])
            && $r['config']['languageCode'] === 'en-US');
    }

    public function test_google_stt_rejects_m4a_before_any_request(): void
    {
        $this->googleStt();
        Http::fake();

        try {
            (new GoogleSttProvider(config('voice.stt.providers.google')))->transcribe($this->audioFile('m4a'));
            $this->fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('.m4a', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_google_stt_needs_a_key_and_reports_errors(): void
    {
        $this->googleStt(['api_key' => null]);
        Http::fake(['*' => Http::response(['error' => ['message' => 'bad']], 400)]);

        try {
            Voice::stt('google')->transcribe($this->audioFile('flac'));
            $this->fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('VOICE_GOOGLE_API_KEY', $e->getMessage());
        }

        $this->expectException(ProviderException::class);
        (new GoogleSttProvider(array_merge(config('voice.stt.providers.google'), ['api_key' => 'k'])))->transcribe($this->audioFile('flac'));
    }
}
