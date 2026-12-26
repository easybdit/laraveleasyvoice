<?php

namespace EasyAI\LaravelVoice;

use EasyAI\LaravelVoice\Console\DoctorCommand;
use EasyAI\LaravelVoice\Console\InstallCommand;
use EasyAI\LaravelVoice\Console\UsageCommand;
use EasyAI\LaravelVoice\Managers\SpeechToTextManager;
use EasyAI\LaravelVoice\Managers\TextToSpeechManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class VoiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/voice.php', 'voice');

        $this->app->singleton(SpeechToTextManager::class, fn ($app) => new SpeechToTextManager($app));
        $this->app->singleton(TextToSpeechManager::class, fn ($app) => new TextToSpeechManager($app));

        $this->app->singleton('laravel-voice', fn ($app) => new VoiceManager(
            $app->make(SpeechToTextManager::class),
            $app->make(TextToSpeechManager::class),
        ));

        $this->app->alias('laravel-voice', VoiceManager::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // After-call notes: off unless voice.call_notes.enabled (read per call, so it can be switched at runtime)
        \Illuminate\Support\Facades\Event::listen(\EasyAI\LaravelVoice\Events\SessionEnded::class, function ($event) {
            if (config('voice.call_notes.enabled', false) && empty($event->session->metadata['voicemail'])) {
                \EasyAI\LaravelVoice\Jobs\GenerateCallNotes::dispatch($event->session->id);
            }
        });

        $middleware = array_merge(
            config('voice.routes.middleware', ['web', 'auth']),
            ['throttle:'.config('voice.routes.throttle', '30,1')],
        );

        if (config('voice.routes.enabled', false)) {
            Route::middleware($middleware)->group(__DIR__.'/../routes/voice.php');
        }

        // Independent toggle from voice.routes.enabled - a host app may
        // want the realtime token endpoint without the full turn-based
        // session/turn API, or vice versa.
        if (config('voice.realtime.enabled', false)) {
            Route::middleware($middleware)->group(__DIR__.'/../routes/voice-realtime.php');
        }

        // Own middleware stack: no web session, no 'auth' - the PBX proves
        // itself with the shared token (see VerifyTelephonyRequest).
        if (config('voice.telephony.enabled', false)) {
            Route::middleware([
                \EasyAI\LaravelVoice\Http\Middleware\VerifyTelephonyRequest::class,
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
                'throttle:'.config('voice.telephony.throttle', '120,1'),
            ])->group(__DIR__.'/../routes/voice-telephony.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/voice.php' => config_path('voice.php'),
            ], 'voice-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'voice-migrations');

            $this->publishes([
                __DIR__.'/../resources/js/voice-widget.js' => public_path('vendor/laraveleasyvoice/voice-widget.js'),
                __DIR__.'/../resources/js/voice-realtime.js' => public_path('vendor/laraveleasyvoice/voice-realtime.js'),
                __DIR__.'/../resources/js/voice-realtime-deepgram.js' => public_path('vendor/laraveleasyvoice/voice-realtime-deepgram.js'),
            ], 'voice-assets');

            $this->publishes([
                __DIR__.'/../resources/asterisk/voice-agent.agi' => base_path('asterisk/voice-agent.agi'),
                __DIR__.'/../resources/asterisk/extensions_voice.conf' => base_path('asterisk/extensions_voice.conf'),
            ], 'voice-asterisk');

            $this->commands([InstallCommand::class, DoctorCommand::class, UsageCommand::class]);
        }
    }
}
