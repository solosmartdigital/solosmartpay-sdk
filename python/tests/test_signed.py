import base64
import hashlib
import json
import os
import sys
import unittest
import urllib.parse

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

from solosmartpay import Solosmartpay  # noqa: E402

try:
    from cryptography.hazmat.primitives import hashes, serialization
    from cryptography.hazmat.primitives.asymmetric import padding, rsa
except ImportError:  # optional dependency
    rsa = None


@unittest.skipIf(rsa is None, "cryptography is not installed")
class SignedModeTest(unittest.TestCase):
    def test_signs_the_exact_request_reuses_the_token_and_renews_on_401(self):
        key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
        pem = key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8,
                                serialization.NoEncryption()).decode()
        calls, tokens, reject = [], [], []

        def transport(method, url, headers, body):
            calls.append((method, url, headers, body))
            if url.endswith("/access-token"):
                tokens.append(1)
                return 200, json.dumps({"access_token": "ssp_access_%d" % len(tokens), "expires_in": 900, "sandbox": True}).encode()
            if reject:
                reject.pop()
                return 401, b"{}"
            return 200, json.dumps({"data": {"id": "x"}}).encode()

        ssp = Solosmartpay(base_url="https://pay.example.com/v1/", client_id="cid_1", client_secret="sec",
                           private_key=pem, transport=transport)
        ssp.create_qris(5000, idempotency_key="order-0001")
        ssp.get_qris("x?a")
        self.assertEqual(1, len(tokens))
        self.assertTrue(ssp.is_sandbox)
        for method, url, headers, body in calls:
            access = headers.get("Authorization", "")[7:]
            parts = urllib.parse.urlsplit(url)
            uri = parts.path + ("?" + parts.query if parts.query else "")
            canonical = "\n".join(["cid_1", method, uri, hashlib.sha256(body or b"").hexdigest(), headers["X-Timestamp"],
                                   headers["X-Nonce"], hashlib.sha256(access.encode()).hexdigest()])
            key.public_key().verify(base64.b64decode(headers["X-Signature"]), canonical.encode(), padding.PKCS1v15(), hashes.SHA256())
            self.assertNotIn("X-API-Token", headers)
        reject.append(1)
        ssp.get_qris("x")
        self.assertEqual(2, len(tokens))

    def test_merchant_id_goes_with_the_token_call_only_and_only_when_given(self):
        key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
        pem = key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8,
                                serialization.NoEncryption()).decode()
        seen = []

        def transport(method, url, headers, body):
            seen.append((url, headers.get("X-Merchant-ID")))
            if url.endswith("/access-token"):
                return 200, json.dumps({"access_token": "ssp_access_x", "expires_in": 900}).encode()
            return 200, json.dumps({"data": {"id": "x"}}).encode()

        Solosmartpay(base_url="https://pay.example.com/v1/", client_id="cid_1", client_secret="sec", private_key=pem,
                     merchant_id=4, transport=transport).get_qris("x")
        self.assertEqual("4", seen[0][1])
        self.assertIsNone(seen[1][1])
        seen.clear()
        Solosmartpay(base_url="https://pay.example.com/v1/", client_id="cid_1", client_secret="sec", private_key=pem,
                     transport=transport).get_qris("x")
        self.assertIsNone(seen[0][1])


if __name__ == "__main__":
    unittest.main()
