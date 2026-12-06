# Current Runtime Architecture

**Stack:** Laravel `^12.0` (`php ^8.2`) + Python FastAPI Retrieval & Analytics Service (`python-ai-service`, port `8001`) + Typesense (`8108`) + MySQL (`chatbot_core`).

```
                      ┌─────────────────────────────────────────┐
                      │         Client Channels / Widget        │
                      └───────────────┬───────────────┬─────────┘
                                      │               │
                        Customer Chat │               │ Owner / Staff Dashboard
                                      ▼               ▼
 ┌──────────────────────────────────────────┐   ┌──────────────────────────────────────┐
 │ App\AI\Orchestration\CustomerSupportService │   │ App\Http\Controllers\OwnerAiChatController │
 └────────────────────┬─────────────────────┘   └─────────────────┬────────────────────┘
                      │                                           │ (fail-closed workspace_id)
                      ▼                                           ▼
 ┌──────────────────────────────────────────┐   ┌──────────────────────────────────────┐
 │ App\AI\Decision\UnifiedOrchestrator      │   │ App\AI\CFO\OwnerCfoChatOrchestrator  │
 │  ├─ ContextualQueryBuilder               │   │  ├─ Greeting / OOS / Date validation │
 │  ├─ UnifiedDecisionEngine (preflight +   │   │  ├─ OwnerCfoDeterministicEngine      │
 │  │   structured JSON schema v1.0)        │   │  │   └─ Catalog / OrderInquiry Svcs   │
 │  ├─ DeterministicExecutionController     │   │  └─ Fallback: OwnerBusinessAgent     │
 │  │   ├─ ToolAuthorizationPolicy          │   │      (AgentRuntimeEngine)            │
 │  │   └─ SemanticAnswerabilityGate        │   └─────────────────┬────────────────────┘
 │  └─ FinalResponseGenerator               │                     │
 └────────────────────┬─────────────────────┘                     │
                      │                                           │
                      ▼                                           ▼
 ┌─────────────────────────────────────────────────────────────────────────────────────┐
 │                    Three Live LLM Entry Points (Default: deepseek-chat)             │
 │ 1. App\AI\LLM\LLMClient -> UnifiedDecisionEngine, FinalResponseGenerator,           │
 │    CustomerSupportService, ContextualQueryBuilder                                   │
 │ 2. App\AI\AgentRuntimeEngine -> Laravel AI SDK agents (OwnerBusinessAgent,          │
 │    KnowledgeSupportAgent, ConversationalSupportAgent)                               │
 │ 3. python-ai-service/app/retrieval_engine.py -> Query expansion (effective cutoff   │
 │    first_pass_top_score < 0.60; RETRIEVAL_EXPANSION_THRESHOLD env default 0.65)     │
 └─────────────────────────────────────────────────────────────────────────────────────┘
```

## Key Runtime Notes
- **Decision Routing (`App\AI\Decision\*`):** `UnifiedDecisionEngine` + `UnifiedOrchestrator` replaced legacy `HybridRouter`. Security guards run via `InboundQuerySecurityGuard` and `ToolAuthorizationPolicy` (`App\AI\Authorization\ToolAuthorizationPolicy`) with zero circular dependency on `CustomerSupportService`.
- **Virtual CFO (`App\AI\CFO\*`):** `OwnerAiChatController` validates auth/input and enforces strict `workspace_id` isolation (never defaulting to workspace `1`). Deterministic queries resolve sub-second against live MySQL models and `App\AI\Tools\*` without LLM cost; open-ended strategy queries call `OwnerBusinessAgent`.
- **Namespace Boundary (`app/` vs `app/AI/`):** AI-domain classes live under `App\AI\...`; shared cross-domain utilities (such as `BanglaText`) live under `App\Support\...`; AI tool authorization lives under `app/AI/Authorization/`, while general Laravel controllers, Eloquent models, and domain services (`app/Services/`) live in standard Laravel directories. Legacy `class_alias` bridges have been removed from `AppServiceProvider`.
