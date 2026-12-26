"""
Tests for resources/asterisk/voice-agent.agi with a fake Asterisk (the AGI
pipe) and a fake Laravel app (a local HTTP server). Standard library only.

    python3 -m unittest discover -s tests/agi
"""

import json
import signal
import math
import os
import struct
import subprocess
import sys
import tempfile
import threading
import unittest
import wave
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "resources", "asterisk", "voice-agent.agi")
TOKEN = "pbx-token"


def write_wav(path, seconds=1.0, loud=True, rate=8000):
    frames = int(rate * seconds)
    with wave.open(path, "wb") as w:
        w.setnchannels(1)
        w.setsampwidth(2)
        w.setframerate(rate)
        data = b"".join(
            struct.pack("<h", int(8000 * math.sin(2 * math.pi * 440 * i / rate)) if loud else 0)
            for i in range(frames)
        )
        w.writeframes(data)


def wav_bytes(seconds=0.3):
    fd, path = tempfile.mkstemp(suffix=".wav")
    os.close(fd)
    write_wav(path, seconds)
    with open(path, "rb") as handle:
        data = handle.read()
    os.unlink(path)
    return data


class FakeApp:
    """Plays the Laravel side. `replies` is a list of (status, json) for
    each turn, in order."""

    def __init__(self, replies, start_status=201, greeting=True):
        self.replies = list(replies)
        self.start_status = start_status
        self.greeting = greeting
        self.requests = []
        app = self

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, *args):
                pass

            def _send(self, status, body, content_type="application/json"):
                data = body if isinstance(body, bytes) else json.dumps(body).encode()
                self.send_response(status)
                self.send_header("Content-Type", content_type)
                self.send_header("Content-Length", str(len(data)))
                self.end_headers()
                self.wfile.write(data)

            def do_GET(self):
                app.requests.append(("GET", self.path, dict(self.headers), b""))
                if self.headers.get("Authorization") != "Bearer " + TOKEN:
                    return self._send(401, {"error": "no"})
                self._send(200, wav_bytes(), "audio/wav")

            def do_POST(self):
                body = self.rfile.read(int(self.headers.get("Content-Length", 0)))
                app.requests.append(("POST", self.path, dict(self.headers), body))
                if self.headers.get("Authorization") != "Bearer " + TOKEN:
                    return self._send(401, {"error": "no"})
                if self.path.endswith("/calls"):
                    return self._send(app.start_status, {
                        "session_id": 9,
                        "greeting_audio_url": app.base + "/calls/9/audio/greeting" if app.greeting else None,
                    })
                if self.path.endswith("/end"):
                    return self._send(200, {"status": "ended"})
                status, reply = app.replies.pop(0) if app.replies else (200, {"hangup": True})
                self._send(status, reply)

        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.base = "http://127.0.0.1:%d/voice/telephony" % self.server.server_address[1]
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def close(self):
        self.server.shutdown()
        self.server.server_close()

    def posts(self, suffix):
        return [r for r in self.requests if r[0] == "POST" and r[1].endswith(suffix)]


class FakeAsterisk:
    """Runs the AGI script and answers its commands. `speech` says, per
    RECORD, whether the caller spoke (True), stayed silent (False) or hung
    up (None)."""

    def __init__(self, base_url, speech, extra_config=""):
        self.dir = tempfile.mkdtemp()
        self.config = os.path.join(self.dir, "voice-agent.conf")
        with open(self.config, "w") as handle:
            handle.write("[voice-agent]\nbase_url = %s\ntoken = %s\nagent = helpdesk\nwork_dir = %s\n%s"
                         % (base_url, TOKEN, os.path.join(self.dir, "work"), extra_config))
        self.speech = list(speech)
        self.commands = []

    def run(self):
        proc = subprocess.Popen(
            [sys.executable, SCRIPT] + getattr(self, "args", []),
            stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
            env=dict(os.environ, VOICE_AGI_CONFIG=self.config), text=True,
        )
        proc.stdin.write("agi_request: voice-agent.agi\nagi_callerid: +8801711000000\nagi_uniqueid: 1703.42\n\n")
        proc.stdin.flush()
        hung_up = False
        for line in proc.stdout:
            command = line.strip()
            self.commands.append(command)
            if hung_up:
                reply = "511 result=-1 Command Not Permitted on a dead channel"
            elif command.startswith("RECORD FILE"):
                path = command.split()[2] + ".wav"
                spoke = self.speech.pop(0) if self.speech else None
                if spoke is None:
                    # What Asterisk does when the caller hangs up: SIGHUP to
                    # the script, then a HANGUP notice and a -1 result.
                    hung_up = True
                    proc.send_signal(signal.SIGHUP)
                    reply = "HANGUP\n200 result=-1 (hangup) endpos=0"
                else:
                    write_wav(path, 1.5, loud=spoke)
                    reply = "200 result=0 (silence) endpos=12000"
            else:
                reply = "200 result=0"
            proc.stdin.write(reply + "\n")
            proc.stdin.flush()
        proc.wait(timeout=30)
        self.stderr = proc.stderr.read()
        for pipe in (proc.stdin, proc.stdout, proc.stderr):
            pipe.close()
        return proc.returncode

    def played(self):
        return [c.split()[2] for c in self.commands if c.startswith("STREAM FILE")]


class VoiceAgentAgiTest(unittest.TestCase):
    def setUp(self):
        self.app = None

    def tearDown(self):
        if self.app:
            self.app.close()

    def call(self, replies, speech, **kwargs):
        extra = kwargs.pop("extra_config", "")
        self.app = FakeApp(replies, **kwargs)
        pbx = FakeAsterisk(self.app.base, speech, extra)
        code = pbx.run()
        return pbx, code

    def test_a_full_call_greets_answers_and_hangs_up_when_told(self):
        pbx, code = self.call(
            [(200, {"caller_said": "আমার বিল কত?", "audio_url": None, "hangup": False}),
             (200, {"audio_url": None, "hangup": True})],
            [True, True],
        )
        self.assertEqual(0, code, pbx.stderr)
        self.assertEqual("ANSWER", pbx.commands[0])

        start = json.loads(self.app.posts("/calls")[0][3])
        self.assertEqual({"caller": "+8801711000000", "call_id": "1703.42", "agent": "helpdesk"}, start)
        self.assertEqual(2, len(self.app.posts("/turns")))
        self.assertEqual(1, len(self.app.posts("/end")))
        self.assertTrue(pbx.played()[0].endswith("/greeting"))

    def test_turns_carry_the_audio_the_token_and_an_idempotency_key(self):
        _, _ = self.call([(200, {"hangup": True})], [True])
        method, path, headers, body = self.app.posts("/turns")[0]
        self.assertEqual("/voice/telephony/calls/9/turns", path)
        self.assertEqual("Bearer " + TOKEN, headers["Authorization"])
        self.assertEqual("1703.42-1", headers["Idempotency-Key"])
        self.assertIn(b'name="audio"; filename="turn.wav"', body)
        self.assertIn(b"RIFF", body)

    def test_the_reply_audio_is_downloaded_with_the_token_and_played(self):
        pbx, _ = self.call([(200, {"audio_url": "", "hangup": False}),
                            (200, {"audio_url": None, "hangup": True})], [True, True])
        downloads = [r for r in self.app.requests if r[0] == "GET"]
        self.assertTrue(all(r[2]["Authorization"] == "Bearer " + TOKEN for r in downloads))

        self.app.close()
        self.app = FakeApp([(200, {"audio_url": "PLACEHOLDER", "hangup": True})], greeting=False)
        self.app.replies[0][1]["audio_url"] = self.app.base + "/calls/9/audio/5"
        pbx = FakeAsterisk(self.app.base, [True])
        self.assertEqual(0, pbx.run(), pbx.stderr)
        self.assertEqual(1, len(pbx.played()))
        self.assertTrue(pbx.played()[0].endswith("/reply-1"))

    def test_the_token_is_never_sent_to_another_host(self):
        pbx, code = self.call([(200, {"audio_url": "http://evil.example/steal", "hangup": True})], [True], greeting=False)
        self.assertEqual(1, code)
        self.assertIn("refusing to send the token", " ".join(pbx.commands))

    def test_silence_is_not_sent_and_ends_the_call_after_two_silent_turns(self):
        pbx, code = self.call([], [False, False])
        self.assertEqual(0, code, pbx.stderr)
        self.assertEqual([], self.app.posts("/turns"))
        self.assertEqual("vm-goodbye", pbx.played()[-1])
        self.assertEqual(1, len(self.app.posts("/end")))

    def test_one_silent_turn_then_speech_keeps_going(self):
        _, code = self.call([(200, {"hangup": True})], [False, True])
        self.assertEqual(0, code)
        self.assertEqual(1, len(self.app.posts("/turns")))

    def test_transfer_sets_the_channel_variable_and_returns(self):
        pbx, code = self.call([(200, {"transfer_to": "PJSIP/support", "hangup": False})], [True])
        self.assertEqual(0, code)
        self.assertIn('SET VARIABLE VOICE_TRANSFER "PJSIP/support"', pbx.commands)
        self.assertEqual(1, len(self.app.posts("/turns")))

    def test_a_caller_hanging_up_mid_call_still_ends_the_session(self):
        _, code = self.call([(200, {"hangup": False})], [True, None])
        self.assertEqual(0, code)
        self.assertEqual(1, len(self.app.posts("/end")))

    def test_a_server_error_is_retried_once_with_the_same_key(self):
        _, code = self.call([(502, {"error": "down"}), (200, {"hangup": True})], [True])
        self.assertEqual(0, code)
        keys = [r[2]["Idempotency-Key"] for r in self.app.posts("/turns")]
        self.assertEqual(["1703.42-1", "1703.42-1"], keys)

    def test_a_failed_start_plays_the_error_sound(self):
        pbx, code = self.call([], [True], start_status=500)
        self.assertEqual(1, code)
        self.assertEqual("an-error-has-occured", pbx.played()[-1])
        self.assertEqual([], self.app.posts("/turns"))

    def test_max_turns_stops_the_loop(self):
        _, code = self.call([(200, {"hangup": False})] * 5, [True] * 5, extra_config="max_turns = 2\n")
        self.assertEqual(0, code)
        self.assertEqual(2, len(self.app.posts("/turns")))

    def test_missing_settings_refuse_to_run(self):
        app = FakeApp([])
        try:
            pbx = FakeAsterisk("", [])
            self.assertEqual(1, pbx.run())
            self.assertEqual([], app.requests)
        finally:
            app.close()

    # ---- voicemail mode ------------------------------------------------

    def test_voicemail_records_with_a_beep_posts_the_message_and_thanks(self):
        pbx, code = self.call([(201, {"session_id": 12, "status": "received"})], [True],
                              extra_config="mode = voicemail\nreason = no-answer\nlanguage = bn\n")
        self.assertEqual(0, code, pbx.stderr)
        self.assertEqual("ANSWER", pbx.commands[0])
        self.assertEqual("vm-intro", pbx.played()[0])
        record = [c for c in pbx.commands if c.startswith("RECORD FILE")][0]
        self.assertIn("120000 0 BEEP s=5", record)
        method, path, headers, body = self.app.posts("/voicemail")[0]
        self.assertEqual("/voice/telephony/voicemail", path)
        self.assertEqual("Bearer " + TOKEN, headers["Authorization"])
        for field in (b'name="caller"\r\n\r\n+8801711000000', b'name="reason"\r\n\r\nno-answer',
                      b'name="language"\r\n\r\nbn', b'filename="voicemail.wav"', b"RIFF"):
            self.assertIn(field, body)
        self.assertEqual(["vm-intro", "auth-thankyou", "vm-goodbye"], pbx.played())
        self.assertEqual([], self.app.posts("/calls"))
        self.assertEqual([], self.app.posts("/end"))

    def test_a_silent_voicemail_is_not_sent(self):
        pbx, code = self.call([], [False], extra_config="mode = voicemail\n")
        self.assertEqual(0, code)
        self.assertEqual([], self.app.posts("/voicemail"))
        self.assertEqual("vm-goodbye", pbx.played()[-1])

    def test_a_failed_voicemail_upload_is_retried_once_then_plays_the_error(self):
        pbx, code = self.call([(503, {}), (500, {})], [True], extra_config="mode = voicemail\n")
        self.assertEqual(1, code)
        self.assertEqual(2, len(self.app.posts("/voicemail")))
        self.assertEqual("an-error-has-occured", pbx.played()[-1])

    def test_voicemail_mode_from_the_agi_argument(self):
        self.app = FakeApp([(201, {"session_id": 3})])
        pbx = FakeAsterisk(self.app.base, [True])
        pbx.args = ["mode=voicemail"]
        self.assertEqual(0, pbx.run(), pbx.stderr)
        self.assertEqual(1, len(self.app.posts("/voicemail")))


if __name__ == "__main__":
    unittest.main()
