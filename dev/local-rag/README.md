# Local RAG for connector tests

A small RAG server that speaks the OpenAI Files and Vector Stores endpoints the plugin's
third-party RAG connector uses (Bearer key, POST /v1/files, /v1/vector_stores,
/v1/vector_stores/{id}/files, .../search). Embeddings come from Ollama, so the server runs
next to a GPU. Storage is in memory.

## Setup on the GPU machine

1. Install Ollama and pull an embedding model, for example `ollama pull nomic-embed-text`.
2. Run the server: `EMBED_BASE_URL=http://127.0.0.1:11434/v1 EMBED_MODEL=nomic-embed-text python3 dev/local-rag/server.py 8098`.
   Other embedding endpoints work the same way: set `EMBED_BASE_URL` (OpenAI-compatible base URL, `/embeddings` is appended), `EMBED_MODEL`, and `EMBED_API_KEY` from the environment, never in a file in the repo.
3. Plugin RAG tab: provider "Third-party service", base URL `http://<host>:8098`, any non-empty key, vector store ID empty.

Inference stays on KI:connect.nrw. The RAG only supplies the passages.

Not production: no auth check beyond the presence of a bearer key, no persistence, keyword-free cosine search over all chunks.
