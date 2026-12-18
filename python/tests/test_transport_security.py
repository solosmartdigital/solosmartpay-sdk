import http.server
import os
import sys
import threading
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

from solosmartpay import Solosmartpay  # noqa: E402

TOKEN = "ssp_" + "a" * 40


class TransportSecurityTest(unittest.TestCase):
    def test_plain_http_is_refused_except_for_localhost(self):
        for bad in ("http://pay.example.com/v1", "ftp://pay.example.com/v1", "pay.example.com/v1", "https:///v1"):
            with self.assertRaises(ValueError, msg=bad):
                Solosmartpay(token=TOKEN, base_url=bad)
        Solosmartpay(token=TOKEN, base_url="https://pay.example.com/v1")
        Solosmartpay(token=TOKEN, base_url="http://localhost:8000/v1")
        Solosmartpay(token=TOKEN, base_url="http://127.0.0.1:8000/v1")

    def test_a_redirect_is_not_followed(self):
        seen = []

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_GET(self):
                seen.append(self.path)
                if self.path.startswith("/v1/payment-methods"):
                    self.send_response(302)
                    self.send_header("Location", "/elsewhere")
                    self.end_headers()
                else:
                    self.send_response(200)
                    self.end_headers()
                    self.wfile.write(b"[]")

            def log_message(self, *args):
                pass

        server = http.server.HTTPServer(("127.0.0.1", 0), Handler)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        try:
            ssp = Solosmartpay(token=TOKEN, base_url="http://127.0.0.1:%d/v1" % server.server_port, max_retries=0)
            with self.assertRaises(Exception):
                ssp.methods.all()
            self.assertNotIn("/elsewhere", seen)
        finally:
            server.shutdown()


if __name__ == "__main__":
    unittest.main()
