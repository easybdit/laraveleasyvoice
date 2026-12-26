<?php

namespace EasyAI\LaravelVoice;

use EasyAI\LaravelVoice\Agent\VoiceAgent;
use EasyAI\LaravelVoice\Contracts\SpeechToTextProvider;
use EasyAI\LaravelVoice\Contracts\TextToSpeechProvider;
use EasyAI\LaravelVoice\Managers\SpeechToTextManager;
use EasyAI\LaravelVoice\Managers\TextToSpeechManager;
use EasyAI\LaravelVoice\Models\VoiceSession;
use EasyAI\LaravelVoice\Support\CallNotes;
use EasyAI\LaravelVoice\Support\LongAudioTranscriber;
use EasyAI\LaravelVoice\Support\TranscriptionResult;

class VoiceManager
{
    /** @var array<string, \Closure> */
    protected array $agentFactories = [];

    public function __construct(
        protected SpeechToTextManager $sttManager,
        protected TextToSpeechManager $ttsManager,
    ) {
    }

    public function stt(?string $driver = null): SpeechToTextProvider
    {
        return $this->sttManager->driver($driver);
    }

    public function tts(?string $driver = null): TextToSpeechProvider
    {
        return $this->ttsManager->driver($driver);
    }

    /**
     * Registers a named agent. The factory configures a fresh VoiceAgent
     * builder (stt/tts/llm drivers, tools, system prompt, limits). This is
     * a runtime registration - call it from a service provider's boot(),
     * the same way you'd call Gate::define() or Route::get() - never from
     * config/voice.php, since tool handlers are closures and config files
     * get var_export()'d by `config:cache`, which cannot serialize a
     * Closure.
     */
    public function registerAgent(string $name, \Closure $factory): void
    {
        $this->agentFactories[$name] = $factory;
    }

    /**
     * @return string[] the names given to registerAgent()
     */
    public function registeredAgents(): array
    {
        return array_keys($this->agentFactories);
    }

    /**
     * Text of a recording of any length: providers with a size / length
     * limit get it in parts (see Support\LongAudioTranscriber and
     * config('voice.long_audio')). Options: language, prompt,
     * chunk_seconds, context (default true).
     */
    public function transcribeLong(string $audioFilePath, array $options = [], ?string $driver = null): TranscriptionResult
    {
        return (new LongAudioTranscriber($this->stt($driver), (array) config('voice.long_audio', [])))
            ->transcribe($audioFilePath, $options);
    }

    /**
     * After-call notes for a session (summary, topic, sentiment,
     * follow_up, action_items), saved in metadata['call_notes']; null
     * when the caller said nothing. See config('voice.call_notes').
     */
    public function callNotes(VoiceSession $session, array $options = []): ?array
    {
        return CallNotes::forSession($session, $options);
    }

    public function agent(string $name): VoiceAgent
    {
        if (! isset($this->agentFactories[$name])) {
            throw new \InvalidArgumentException("Voice agent [{$name}] is not registered. Register it with Voice::registerAgent().");
        }

        $agent = new VoiceAgent($name, $this);

        ($this->agentFactories[$name])($agent);

        return $agent;
    }
}
