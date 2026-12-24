<?php

namespace EasyAI\LaravelVoice\Tests\Feature;

use EasyAI\LaravelVoice\Agent\VoiceAgent;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Providers\Stt\OpenAiSttProvider;
use EasyAI\LaravelVoice\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class VoiceLanguageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    protected function register(?string $language = null): void
    {
        Voice::registerAgent('helpdesk', function (VoiceAgent $agent) use ($language) {
            $agent->stt('openai')->tts('openai')->llm('openai');
            if ($language !== null) {
                $agent->language($language);
            }
        });
    }

    protected function fakeAll(): void
    {
        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'আমার বিল কত?']),
            'api.openai.com/v1/chat/completions' => Http::response([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['content' => 'আপনার বিল ৫০০ টাকা।']]],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5],
            ]),
            'api.openai.com/v1/audio/speech' => Http::response('mp3', 200, ['Content-Type' => 'audio/mpeg']),
        ]);
    }

    protected function runTurn(array $sessionAttributes = [], array $options = []): void
    {
        $agent = Voice::agent('helpdesk');
        $session = $agent->startSession(array_merge(['user_id' => 1], $sessionAttributes));

        $path = tempnam(sys_get_temp_dir(), 'voice_lang_').'.mp3';
        file_put_contents($path, 'fake-audio');

        try {
            $agent->handleTurn($session, $path, $options);
        } finally {
            @unlink($path);
        }
    }

    protected static function multipartField(Request $request, string $name): ?string
    {
        if (preg_match('/name="'.preg_quote($name, '/').'"\r\n(?:[^\r\n]+\r\n)*\r\n(.*?)\r\n--/s', $request->body(), $m)) {
            return $m[1];
        }

        return null;
    }

    protected function sentSttLanguage(): ?string
    {
        $language = 'not-sent';

        Http::assertSent(function (Request $request) use (&$language) {
            if (str_contains($request->url(), '/audio/transcriptions')) {
                $language = self::multipartField($request, 'language');

                return true;
            }

            return false;
        });

        return $language;
    }

    protected function sentTtsBody(): array
    {
        $body = [];

        Http::assertSent(function (Request $request) use (&$body) {
            if (str_contains($request->url(), '/audio/speech')) {
                $body = $request->data();

                return true;
            }

            return false;
        });

        return $body;
    }

    public function test_no_language_anywhere_sends_no_language_hint(): void
    {
        $this->register();
        $this->fakeAll();

        $this->runTurn();

        $this->assertNull($this->sentSttLanguage());
    }

    public function test_session_language_reaches_stt(): void
    {
        $this->register();
        $this->fakeAll();

        $this->runTurn(['language' => 'bn']);

        $this->assertSame('bn', $this->sentSttLanguage());
    }

    public function test_agent_language_is_used_when_the_session_has_none(): void
    {
        $this->register('bn');
        $this->fakeAll();

        $this->runTurn();

        $this->assertSame('bn', $this->sentSttLanguage());
    }

    public function test_session_language_wins_over_agent_language(): void
    {
        $this->register('bn');
        $this->fakeAll();

        $this->runTurn(['language' => 'en']);

        $this->assertSame('en', $this->sentSttLanguage());
    }

    public function test_config_language_is_the_last_fallback(): void
    {
        config(['voice.language' => 'bn']);
        $this->register();
        $this->fakeAll();

        $this->runTurn();

        $this->assertSame('bn', $this->sentSttLanguage());
    }

    public function test_per_call_option_wins_over_everything(): void
    {
        config(['voice.language' => 'hi']);
        $this->register('bn');
        $this->fakeAll();

        $this->runTurn(['language' => 'ur'], ['stt' => ['language' => 'en']]);

        $this->assertSame('en', $this->sentSttLanguage());
    }

    public function test_regional_tag_is_cut_to_iso_639_1_for_whisper(): void
    {
        $this->register('bn-BD');
        $this->fakeAll();

        $this->runTurn();

        $this->assertSame('bn', $this->sentSttLanguage());
        $this->assertSame('bn', OpenAiSttProvider::isoLanguage('bn-BD'));
        $this->assertSame('bn', OpenAiSttProvider::isoLanguage('BN_bd'));
        $this->assertNull(OpenAiSttProvider::isoLanguage(''));
        $this->assertNull(OpenAiSttProvider::isoLanguage(null));
    }

    public function test_session_voice_reaches_tts_and_unknown_language_option_is_not_sent_to_openai(): void
    {
        $this->register('bn');
        $this->fakeAll();

        $this->runTurn(['voice' => 'nova']);

        $body = $this->sentTtsBody();
        $this->assertSame('nova', $body['voice']);
        $this->assertArrayNotHasKey('language', $body);
    }

    public function test_per_call_tts_voice_wins_over_session_voice(): void
    {
        $this->register();
        $this->fakeAll();

        $this->runTurn(['voice' => 'nova'], ['tts' => ['voice' => 'echo']]);

        $this->assertSame('echo', $this->sentTtsBody()['voice']);
    }

    public function test_without_session_voice_the_configured_voice_is_unchanged(): void
    {
        $this->register();
        $this->fakeAll();

        $this->runTurn();

        $this->assertSame('alloy', $this->sentTtsBody()['voice']);
    }

    public function test_audio_extension_follows_the_mime_type(): void
    {
        $this->assertSame('mp3', VoiceAgent::extensionForMime('audio/mpeg'));
        $this->assertSame('wav', VoiceAgent::extensionForMime('audio/wav'));
        $this->assertSame('ogg', VoiceAgent::extensionForMime('audio/ogg; codecs=opus'));
        $this->assertSame('ogg', VoiceAgent::extensionForMime('audio/opus'));
        $this->assertSame('pcm', VoiceAgent::extensionForMime('audio/pcm'));
        $this->assertSame('audio', VoiceAgent::extensionForMime('application/octet-stream'));
    }
}
