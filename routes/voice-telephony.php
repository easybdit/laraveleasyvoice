<?php

use EasyAI\LaravelVoice\Http\Controllers\VoiceTelephonyController;
use Illuminate\Support\Facades\Route;

Route::prefix(config('voice.telephony.prefix', 'voice/telephony'))->name('voice.telephony.')->group(function () {
    Route::post('calls', [VoiceTelephonyController::class, 'start'])->name('start');
    Route::post('calls/{session}/turns', [VoiceTelephonyController::class, 'turn'])->name('turn');
    Route::get('calls/{session}/audio/{turn}', [VoiceTelephonyController::class, 'audio'])->name('audio');
    Route::post('calls/{session}/end', [VoiceTelephonyController::class, 'end'])->name('end');
    Route::post('voicemail', [VoiceTelephonyController::class, 'voicemail'])->name('voicemail');
});
