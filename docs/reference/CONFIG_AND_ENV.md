# Configuration & Environment Reference

All runtime AI and retrieval configuration resides in the files below.

## 1. Laravel `config/ai.php`
- **Default Provider / Model:** `LLM_PROVIDER` (fallback `AI_DEFAULT_PROVIDER`, default `'deepseek'`) and `LLM_MODEL` (fallback `AI_DEFAULT_MODEL`, default `'deepseek-chat'`).
- **Fallback Provider / Model:** `AI_FALLBACK_PROVIDER` (`'openrouter'`), `AI_FALLBACK_MODEL` (`'openrouter/free'`).
- **Provider Credentials:**
  - DeepSeek: `LLM_API_KEY` / `DEEPSEEK_API_KEY`, base URL `LLM_BASE_URL` / `DEEPSEEK_URL` (`https://api.deepseek.com`).
  - OpenRouter: `LLM_API_KEY` / `OPENROUTER_API_KEY`, base URL `LLM_BASE_URL` / `OPENROUTER_URL` (`https://openrouter.ai/api/v1`).
  - Also supports `openai`, `anthropic`, `gemini`, `ollama`, and `openai-compatible`.
- **Token, Cache & Memory Caps:** `AI_MAX_TOKENS` (`1024`), `AI_CHAT_MAX_TOKENS` (`1024`), `AI_MEMORY_MAX_MESSAGES` (`16`), `AI_MEMORY_MAX_CHARS` (`1000`), `AI_CACHE_STORE` (cache store override for AI state), `AI_CLARIFICATION_TTL_SECONDS` (`600`).

## 2. Laravel `config/retrieval.php` (Python Retrieval Bridge)
- `PYTHON_RETRIEVAL_URL` (default `http://127.0.0.1:8001`)
- `PYTHON_RETRIEVAL_API_KEY` (default `''`)
- `PYTHON_RETRIEVAL_TIMEOUT` (default `15` seconds)
- `PYTHON_RETRIEVAL_TOP_K` (default `5`)

## 3. Laravel `config/analytics.php`
- `PYTHON_ANALYTICS_URL` (falls back to `PYTHON_RETRIEVAL_URL`, default `http://localhost:8001`)
- `PYTHON_ANALYTICS_API_KEY` (falls back to `PYTHON_RETRIEVAL_API_KEY`)
- `PYTHON_ANALYTICS_TIMEOUT` (default `30` seconds)
- `ANALYTICS_SECRET_KEY` (falls back to `API_KEY`)

## 4. Python AI Service (`python-ai-service/app/config.py`)
- **Server & Security:** `HOST` (`127.0.0.1`), `PORT` (`8001`), `API_KEY`, `ALLOW_UNAUTHENTICATED_DEV` (`false`).
- **Typesense & Embeddings:** `MODEL_NAME` (`paraphrase-multilingual-mpnet-base-v2`), `TYPESENSE_HOST`, `TYPESENSE_PORT` (`8108`), `TYPESENSE_API_KEY`, `TYPESENSE_COLLECTION` (`faqs`), `TYPESENSE_ANALYTICS_COLLECTION` (`analytics_catalog`).
- **Query Expansion:** `RETRIEVAL_EXPANSION_THRESHOLD` (configured default `0.65`; `retrieval_engine.py` skips expansion whenever `first_pass_top_score >= 0.60`, making `0.60` the effective gate).
- **LLM Expansion:** `RETRIEVAL_LLM_PROVIDER` (`deepseek`), `RETRIEVAL_LLM_MODEL` (`deepseek-chat` via `LLM_MODEL`), `LLM_API_KEY`, `LLM_BASE_URL`.
- **SQLite / Analytics Guards:** `ANALYTICS_MAX_SHEETS` (`10`), `ANALYTICS_MAX_ROWS_PER_SHEET` (`100000`), `ANALYTICS_QUERY_TIMEOUT_SECONDS` (`15.0`), `ANALYTICS_MAX_UPLOAD_SIZE_BYTES` (`20971520`).

## 5. Laravel `config/services.php` — `memory_service` (Python Memory Bridge)
- `PYTHON_MEMORY_SERVICE_URL` (default `http://127.0.0.1:8002`)
- `PYTHON_MEMORY_SERVICE_API_KEY` (default `''`)
- `MEMORY_SERVICE_TIMEOUT` (default `10` seconds)
