"""Protocol regression tests; real model inference is a separate installation check."""
import http.client
import json
import threading
import unittest

from server import Handler, HTTPServer, MAX_BATCH, translate_text


class Engine:
    def translate(self, text):
        return {"Hello": "Hola", "world": "mundo"}.get(text, text)


class TranslatorProtocolTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = HTTPServer(("127.0.0.1", 0), Handler)
        cls.server.engine = Engine()
        cls.server.api_key = "local-key"
        cls.thread = threading.Thread(target=cls.server.serve_forever, daemon=True)
        cls.thread.start()

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.thread.join()
        cls.server.server_close()

    def request(self, value, *, host=None, content_type="application/json", path="/translate"):
        connection = http.client.HTTPConnection("127.0.0.1", self.server.server_port, timeout=3)
        body = json.dumps(value).encode("utf-8")
        headers = {"Content-Type": content_type}
        if host:
            headers["Host"] = host
        connection.request("POST", path, body, headers)
        response = connection.getresponse()
        result = response.status, json.loads(response.read())
        self.assertEqual(response.getheader("Cache-Control"), "no-store")
        self.assertIsNone(response.getheader("Access-Control-Allow-Origin"))
        connection.close()
        return result

    def payload(self, **changes):
        return dict(q="Hello", source="en", target="es", api_key="local-key", **changes)

    def test_string_and_batch(self):
        self.assertEqual(self.request(self.payload()), (200, {"translatedText": "Hola"}))
        value = self.payload()
        value["q"] = ["Hello", "world"]
        self.assertEqual(self.request(value), (200, {"translatedText": ["Hola", "mundo"]}))

    def test_unicode_wrong_key_is_forbidden(self):
        value = self.payload()
        value["api_key"] = "contraseña inválida"
        self.assertEqual(self.request(value)[0], 403)

    def test_host_rebinding_is_forbidden(self):
        self.assertEqual(self.request(self.payload(), host="example.org")[0], 403)
        self.assertEqual(self.request(self.payload(), host="user@localhost:123")[0], 403)

    def test_limits_and_types(self):
        for invalid in ([], ["x"] * (MAX_BATCH + 1), [123], "x" * (32 * 1024 + 1)):
            value = self.payload()
            value["q"] = invalid
            self.assertEqual(self.request(value)[0], 400)
        self.assertEqual(self.request([])[0], 400)

    def test_only_english_to_spanish_text(self):
        for field, invalid in (("source", "es"), ("target", "fr"), ("format", "html")):
            value = self.payload()
            value[field] = invalid
            self.assertEqual(self.request(value)[0], 400)

    def test_content_type_and_unknown_route(self):
        self.assertEqual(self.request(self.payload(), content_type="text/plain")[0], 415)
        self.assertEqual(self.request(self.payload(), path="/other")[0], 404)

    def test_tags_whitespace_and_timing_lines(self):
        text = " Hello {{KURA_TAG_0}}world{{KURA_TAG_1}}\n\n Hello "
        self.assertEqual(translate_text(Engine(), text), " Hola {{KURA_TAG_0}}mundo{{KURA_TAG_1}}\n\n Hola ")


if __name__ == "__main__":
    unittest.main()
