"""Loopback-only OIDC provider used by security_http_smoke.py."""

from base64 import urlsafe_b64encode
from contextlib import contextmanager
from hashlib import sha256
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
from pathlib import Path
import secrets
import subprocess
from tempfile import TemporaryDirectory
from threading import Thread
from time import time
from urllib.parse import parse_qs, urlencode, urlsplit


def b64(data):
    return urlsafe_b64encode(data).rstrip(b"=").decode()


@contextmanager
def provider(port, callback):
    issuer = f"http://127.0.0.1:{port}"
    client_id = "recipe-client"
    codes = {}
    with TemporaryDirectory() as directory:
        key = Path(directory) / "key.pem"
        subprocess.run(
            ["openssl", "genpkey", "-algorithm", "RSA", "-out", key,
             "-pkeyopt", "rsa_keygen_bits:2048"],
            check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        modulus = subprocess.check_output(
            ["openssl", "rsa", "-in", key, "-noout", "-modulus"], text=True
        ).strip().split("=", 1)[1]

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, *_):
                pass

            def send_json(self, payload):
                data = json.dumps(payload).encode()
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(data)))
                self.end_headers()
                self.wfile.write(data)

            def do_GET(self):
                request = urlsplit(self.path)
                if request.path == "/.well-known/openid-configuration":
                    self.send_json({
                        "issuer": issuer, "authorization_endpoint": issuer + "/authorize",
                        "token_endpoint": issuer + "/token", "jwks_uri": issuer + "/keys",
                        "code_challenge_methods_supported": ["S256"],
                        "token_endpoint_auth_methods_supported": ["client_secret_post"],
                    })
                    return
                if request.path == "/keys":
                    self.send_json({"keys": [{
                        "kid": "recipe", "kty": "RSA", "alg": "RS256",
                        "n": b64(bytes.fromhex(modulus)), "e": "AQAB",
                    }]})
                    return
                if request.path != "/authorize":
                    self.send_error(404)
                    return
                query = parse_qs(request.query)
                subject = self.headers.get("X-Recipe-Subject")
                if (subject not in {"recipe-admin", "recipe-a", "recipe-b"}
                        or query.get("client_id") != [client_id]
                        or query.get("redirect_uri") != [callback]
                        or query.get("code_challenge_method") != ["S256"]):
                    self.send_error(400)
                    return
                next_code = secrets.token_urlsafe(24)
                codes[next_code] = (subject, query["nonce"][0], query["code_challenge"][0])
                self.send_response(302)
                self.send_header("Location", callback + "?" + urlencode({
                    "code": next_code, "state": query["state"][0],
                }))
                self.end_headers()

            def do_POST(self):
                if self.path != "/token":
                    self.send_error(404)
                    return
                query = parse_qs(self.rfile.read(int(self.headers["Content-Length"])).decode())
                grant = codes.pop(query.get("code", [""])[0], None)
                verifier = query.get("code_verifier", [""])[0].encode()
                if grant is None or b64(sha256(verifier).digest()) != grant[2]:
                    self.send_error(400)
                    return
                subject, nonce, _ = grant
                now = int(time())
                segments = [b64(json.dumps(part).encode()) for part in (
                    {"alg": "RS256", "kid": "recipe", "typ": "JWT"},
                    {"iss": issuer, "sub": subject, "aud": client_id, "iat": now,
                     "exp": now + 60, "nonce": nonce, "name": subject},
                )]
                unsigned = ".".join(segments)
                signature = subprocess.check_output(
                    ["openssl", "dgst", "-sha256", "-sign", key], input=unsigned.encode()
                )
                self.send_json({"access_token": secrets.token_urlsafe(24), "token_type": "Bearer",
                                "id_token": unsigned + "." + b64(signature)})

        with ThreadingHTTPServer(("127.0.0.1", port), Handler) as server:
            thread = Thread(target=server.serve_forever, daemon=True)
            thread.start()
            try:
                yield issuer
            finally:
                server.shutdown()
                thread.join()
