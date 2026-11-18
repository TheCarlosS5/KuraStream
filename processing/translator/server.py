"""Loopback-only, bounded LibreTranslate-compatible API backed by an offline Argos model."""
import argparse
import hmac
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
import os
from pathlib import Path
import re
import sys
from urllib.parse import urlsplit

from install_model import configure

MAX_BODY = 256 * 1024
MAX_BATCH = 128
MAX_TEXT = 32 * 1024
TAG = re.compile(r"(\{\{KURA_TAG_[0-9]+\}\})")


def translate_text(engine, text: str) -> str:
    # Keep client-protected ASS/HTML tokens byte-for-byte; never ask the model to translate them.
    parts = TAG.split(text)
    result = []
    for part in parts:
        if TAG.fullmatch(part) or not part.strip():
            result.append(part)
            continue
        lines = re.split(r"(\r\n|\r|\n)", part)
        for line in lines:
            if not line.strip():
                result.append(line)
                continue
            match = re.fullmatch(r"(\s*)(.*?)(\s*)", line, re.DOTALL)
            result.append(match[1] + engine.translate(match[2]) + match[3])
    return "".join(result)


class Handler(BaseHTTPRequestHandler):
    server_version = "KuraLocalTranslator"
    sys_version = ""

    def setup(self):
        super().setup()
        self.connection.settimeout(10)

    def log_message(self, _format, *args):
        # Request URLs, API keys and subtitle dialogue do not belong in access logs.
        pass

    def reply(self, status: int, value: dict) -> None:
        body = json.dumps(value, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("X-Content-Type-Options", "nosniff")
        self.end_headers()
        self.wfile.write(body)

    def valid_host(self) -> bool:
        try:
            host = urlsplit("//" + self.headers.get("Host", ""))
            return host.hostname in ("127.0.0.1", "localhost") and host.port == self.server.server_port and not host.username
        except ValueError:
            return False

    def do_GET(self):
        if not self.valid_host():
            self.reply(403, {"error": "Invalid local host"})
        elif self.path == "/health":
            self.reply(200, {"status": "ready", "engine": "argos", "source": "en", "target": "es"})
        else:
            self.reply(404, {"error": "Not found"})

    def do_POST(self):
        if not self.valid_host():
            self.reply(403, {"error": "Invalid local host"})
            return
        if self.path != "/translate":
            self.reply(404, {"error": "Not found"})
            return
        if self.headers.get("Content-Type", "").split(";", 1)[0].strip().lower() != "application/json":
            self.reply(415, {"error": "JSON required"})
            return
        try:
            raw_length = self.headers.get("Content-Length", "")
            if not raw_length.isdecimal() or not 0 < int(raw_length) <= MAX_BODY:
                self.reply(413, {"error": "Invalid request size"})
                return
            data = json.loads(self.rfile.read(int(raw_length)).decode("utf-8"))
            if not isinstance(data, dict):
                raise ValueError()
            if self.server.api_key:
                supplied = data.get("api_key")
                if not isinstance(supplied, str) or not hmac.compare_digest(supplied.encode("utf-8"), self.server.api_key.encode("utf-8")):
                    self.reply(403, {"error": "Invalid API key"})
                    return
            if data.get("source") != "en" or data.get("target") != "es" or data.get("format", "text") != "text":
                raise ValueError()
            original = data.get("q")
            texts = [original] if isinstance(original, str) else original
            if not isinstance(texts, list) or not 0 < len(texts) <= MAX_BATCH:
                raise ValueError()
            if any(not isinstance(text, str) or len(text) > MAX_TEXT for text in texts):
                raise ValueError()
            translated = [translate_text(self.server.engine, text) for text in texts]
            self.reply(200, {"translatedText": translated[0] if isinstance(original, str) else translated})
        except (ValueError, UnicodeError, json.JSONDecodeError):
            self.reply(400, {"error": "Invalid translation request"})
        except Exception:
            self.reply(503, {"error": "Local translation failed"})


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--port", type=int, default=5000)
    parser.add_argument("--model-dir", type=Path, default=Path(__file__).resolve().parents[2] / ".tools" / "argos-models")
    args = parser.parse_args()
    if not 1 <= args.port <= 65535:
        parser.error("port must be between 1 and 65535")
    configure(args.model_dir.resolve())
    import argostranslate.translate
    languages = argostranslate.translate.get_installed_languages()
    source = next((language for language in languages if language.code == "en"), None)
    target = next((language for language in languages if language.code == "es"), None)
    if source is None or target is None:
        sys.exit("English-Spanish model missing; run install_model.py first")
    engine = source.get_translation(target)
    server = HTTPServer(("127.0.0.1", args.port), Handler)
    server.engine = engine
    server.api_key = os.environ.get("SUBTITLE_TRANSLATE_KEY", "")
    print(json.dumps({"status": "ready", "url": f"http://127.0.0.1:{args.port}/translate"}), flush=True)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
