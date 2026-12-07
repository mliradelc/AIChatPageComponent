#!/usr/bin/env python3
"""
Small local RAG that speaks the OpenAI Files and Vector Stores endpoints the plugin's
third-party connector uses. Embeddings come from Ollama (/api/embed); the chat model is
not part of this server: point the plugin's Custom provider at Ollama's OpenAI-compatible
endpoint (http://<host>:11434/v1) for answers. Embeddings: see EMBED_BASE_URL below.

Storage is in memory: restarting the server loses the uploaded files.
"""
import json
import math
import os
import re
import shutil
import subprocess
import sys
import threading
import urllib.request
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

# Embeddings come from any OpenAI-compatible /v1/embeddings endpoint: local Ollama by default,
# or e.g. the KI:connect embedding model. The key is read from the environment only.
EMBED_BASE_URL = os.environ.get("EMBED_BASE_URL", "http://127.0.0.1:11434/v1").rstrip("/")
EMBED_MODEL = os.environ.get("EMBED_MODEL", "nomic-embed-text")
EMBED_API_KEY = os.environ.get("EMBED_API_KEY", "ollama")
CHUNK_CHARS = int(os.environ.get("CHUNK_CHARS", "900"))
CHUNK_OVERLAP = int(os.environ.get("CHUNK_OVERLAP", "150"))

LOCK = threading.Lock()
FILES = {}   # file_id -> {"filename": str, "chunks": [{"text": str, "vec": [float]}]}
STORES = {}  # store_id -> {"name": str, "files": {file_id: {"attributes": dict}}}


def extract_text(filename, data):
    """Text of a file: pdftotext for PDFs when installed, otherwise the bytes as UTF-8."""
    if filename.lower().endswith(".pdf") and shutil.which("pdftotext"):
        path = f"/tmp/rag-{uuid.uuid4().hex}.pdf"
        with open(path, "wb") as fh:
            fh.write(data)
        try:
            out = subprocess.run(["pdftotext", "-layout", path, "-"], capture_output=True, timeout=120)
            return out.stdout.decode("utf-8", "replace")
        finally:
            os.remove(path)
    return data.decode("utf-8", "replace")


def chunk_text(text):
    text = re.sub(r"[ \t]+", " ", text).strip()
    chunks, start = [], 0
    while start < len(text):
        piece = text[start:start + CHUNK_CHARS].strip()
        if piece:
            chunks.append(piece)
        if start + CHUNK_CHARS >= len(text):
            break
        start += CHUNK_CHARS - CHUNK_OVERLAP
    return chunks


def embed(texts):
    """Embeddings of texts from the OpenAI-compatible /v1/embeddings endpoint; raises on error."""
    payload = json.dumps({"model": EMBED_MODEL, "input": texts}).encode()
    req = urllib.request.Request(f"{EMBED_BASE_URL}/embeddings", data=payload, headers={
        "Content-Type": "application/json",
        "Authorization": f"Bearer {EMBED_API_KEY}",
    })
    with urllib.request.urlopen(req, timeout=300) as resp:
        data = json.loads(resp.read())
    items = sorted(data.get("data") or [], key=lambda item: item.get("index", 0))
    vectors = [item["embedding"] for item in items]
    if len(vectors) != len(texts):
        raise RuntimeError("embedding count does not match the input")
    return vectors


def cosine(a, b):
    dot = sum(x * y for x, y in zip(a, b))
    na = math.sqrt(sum(x * x for x in a))
    nb = math.sqrt(sum(y * y for y in b))
    return dot / (na * nb) if na and nb else 0.0


def parse_multipart(body, content_type):
    """{name: (filename or None, bytes)} of a multipart/form-data body."""
    m = re.search(r'boundary=(?:"([^"]+)"|([^;]+))', content_type)
    if not m:
        return {}
    boundary = (m.group(1) or m.group(2)).encode()
    fields = {}
    for part in body.split(b"--" + boundary):
        head, sep, content = part.partition(b"\r\n\r\n")
        if not sep:
            continue
        if content.endswith(b"\r\n"):
            content = content[:-2]
        disp = re.search(rb'name="([^"]*)"(?:; filename="([^"]*)")?', head)
        if disp:
            filename = disp.group(2).decode() if disp.group(2) is not None else None
            fields[disp.group(1).decode()] = (filename, content)
    return fields


def matches(attributes, flt):
    """The filter subset the plugin uses: eq, and, or."""
    if not flt:
        return True
    kind = flt.get("type")
    if kind == "eq":
        return attributes.get(flt.get("key")) == flt.get("value")
    if kind == "and":
        return all(matches(attributes, f) for f in flt.get("filters", []))
    if kind == "or":
        return any(matches(attributes, f) for f in flt.get("filters", []))
    return False


class Handler(BaseHTTPRequestHandler):
    server_version = "local-rag/1.0"

    def log_message(self, fmt, *args):
        sys.stderr.write("%s %s\n" % (self.command, self.path))

    def _auth_ok(self):
        auth = self.headers.get("Authorization", "")
        return auth.startswith("Bearer ") and len(auth) > len("Bearer ") + 3

    def _send(self, code, payload):
        body = json.dumps(payload).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _error(self, code, message):
        self._send(code, {"error": {"message": message, "type": "local_rag_error"}})

    def _body(self):
        length = int(self.headers.get("Content-Length") or 0)
        return self.rfile.read(length) if length else b""

    def _json(self):
        try:
            return json.loads(self._body() or b"{}")
        except json.JSONDecodeError:
            return None

    def do_GET(self):
        if not self._auth_ok():
            return self._error(401, "missing bearer token")
        path = self.path.split("?")[0]
        m = re.fullmatch(r"/v1/vector_stores/([^/]+)/files/([^/]+)", path)
        if m:
            with LOCK:
                store = STORES.get(m.group(1))
                entry = store and store["files"].get(m.group(2))
            if not entry:
                return self._error(404, "not found")
            return self._send(200, {"id": m.group(2), "object": "vector_store.file",
                                    "status": entry.get("status", "completed"),
                                    "last_error": entry.get("error")})
        self._error(404, "unknown path")

    def do_DELETE(self):
        if not self._auth_ok():
            return self._error(401, "missing bearer token")
        path = self.path.split("?")[0]
        m = re.fullmatch(r"/v1/vector_stores/([^/]+)/files/([^/]+)", path)
        if m:
            with LOCK:
                store = STORES.get(m.group(1))
                removed = bool(store and store["files"].pop(m.group(2), None))
            return self._send(200 if removed else 404, {"id": m.group(2), "deleted": removed})
        m = re.fullmatch(r"/v1/files/([^/]+)", path)
        if m:
            with LOCK:
                removed = FILES.pop(m.group(1), None) is not None
            return self._send(200 if removed else 404, {"id": m.group(1), "deleted": removed})
        self._error(404, "unknown path")

    def do_POST(self):
        if not self._auth_ok():
            return self._error(401, "missing bearer token")
        path = self.path.split("?")[0]

        if path == "/v1/files":
            fields = parse_multipart(self._body(), self.headers.get("Content-Type", ""))
            if "file" not in fields or fields.get("purpose", (None, b""))[1] != b"assistants":
                return self._error(400, "file and purpose=assistants are required")
            filename, data = fields["file"]
            filename = filename or "upload"
            try:
                chunks = [{"text": c, "vec": None} for c in chunk_text(extract_text(filename, data))]
            except Exception as exc:  # noqa: BLE001
                return self._error(400, f"could not read the file: {exc}")
            file_id = "file-" + uuid.uuid4().hex[:16]
            with LOCK:
                FILES[file_id] = {"filename": filename, "chunks": chunks}
            return self._send(200, {"id": file_id, "object": "file", "filename": filename,
                                    "bytes": len(data), "purpose": "assistants"})

        if path == "/v1/vector_stores":
            body = self._json() or {}
            store_id = "vs_" + uuid.uuid4().hex[:16]
            with LOCK:
                STORES[store_id] = {"name": body.get("name", ""), "files": {}}
            return self._send(200, {"id": store_id, "object": "vector_store", "name": body.get("name", "")})

        m = re.fullmatch(r"/v1/vector_stores/([^/]+)/files", path)
        if m:
            body = self._json()
            if body is None or "file_id" not in body:
                return self._error(400, "file_id is required")
            with LOCK:
                store = STORES.get(m.group(1))
                f = FILES.get(body["file_id"])
            if store is None:
                return self._error(404, "unknown vector store")
            if f is None:
                return self._error(404, "unknown file")
            try:
                # Embed the chunks now; the file is searchable once this returns
                vectors = embed([c["text"] for c in f["chunks"]]) if f["chunks"] else []
                for chunk, vec in zip(f["chunks"], vectors):
                    chunk["vec"] = vec
                status, error = "completed", None
            except Exception as exc:  # noqa: BLE001
                status, error = "failed", {"code": "embedding_failed", "message": str(exc)}
            with LOCK:
                store["files"][body["file_id"]] = {"attributes": body.get("attributes") or {},
                                                   "status": status, "error": error}
            return self._send(200, {"id": body["file_id"], "object": "vector_store.file", "status": status,
                                    "vector_store_id": m.group(1), "last_error": error})

        m = re.fullmatch(r"/v1/vector_stores/([^/]+)/search", path)
        if m:
            body = self._json()
            if body is None or not isinstance(body.get("query"), str):
                return self._error(400, "query is required")
            top = max(1, min(50, int(body.get("max_num_results") or 10)))
            try:
                query_vec = embed([body["query"]])[0]
            except Exception as exc:  # noqa: BLE001
                return self._error(502, f"embedding failed: {exc}")
            with LOCK:
                store = STORES.get(m.group(1))
                if store is None:
                    return self._error(404, "unknown vector store")
                scored = []
                for file_id, entry in store["files"].items():
                    if entry.get("status") != "completed" or not matches(entry["attributes"], body.get("filters")):
                        continue
                    f = FILES.get(file_id)
                    if f is None:
                        continue
                    for chunk in f["chunks"]:
                        if chunk["vec"] is None:
                            continue
                        scored.append((cosine(query_vec, chunk["vec"]), file_id, f["filename"],
                                       entry["attributes"], chunk["text"]))
            scored.sort(key=lambda row: row[0], reverse=True)
            data = [{
                "file_id": file_id, "filename": filename, "score": score, "attributes": attrs,
                "content": [{"type": "text", "text": text}],
            } for score, file_id, filename, attrs, text in scored[:top]]
            return self._send(200, {"object": "vector_store.search_results.page",
                                    "search_query": body["query"], "data": data})

        self._error(404, "unknown path")


if __name__ == "__main__":
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 8099
    print(f"local RAG on :{port}, embeddings from {EMBED_BASE_URL} ({EMBED_MODEL})", flush=True)
    ThreadingHTTPServer(("0.0.0.0", port), Handler).serve_forever()
