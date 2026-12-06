# Running Tests Without DeepSeek API Spend

Laravel PHPUnit unit and feature suites run offline using in-memory/mocked fakes so they do not call DeepSeek or spend API tokens.

## Core Offline Suites (No Network / No API Calls)
```bash
php artisan test \
  tests/Unit/AI/Agent/ToolAuthorizationPolicyTest.php \
  tests/Unit/AI/Agent/Tools/KnowledgeRetrievalFailureSemanticsTest.php \
  tests/Feature/AI/OwnerAiChatControllerTest.php \
  tests/Unit/AI/SemanticAnswerabilityGateTest.php \
  tests/Feature/AI/UnifiedDecisionEngineTest.php \
  tests/Feature/AI/GovernedSpreadsheetAnalyticsMigrationTest.php \
  tests/Feature/AI/MerchantReadyAgentsVerificationTest.php \
  tests/Unit/AI/Agent/Tools/OperationalToolsTest.php \
  tests/Unit/AI/Agent/AgentContextTest.php \
  tests/Feature/AI/Agent/BO2/OwnerBusinessAgentAuditTest.php \
  tests/Feature/AI/Agent/BO2/OwnerBusinessAgentIntegrationTest.php \
  tests/Feature/AI/OwnerBusinessRealisticQuestionsE2ETest.php \
  tests/Feature/Round10BugFixesRegressionTest.php \
  tests/Feature/ChatSimulatorControllerTest.php
```

## How Test Isolation Works
- **CFO / Native Agents:** Call `OwnerBusinessAgent::fake([...])` before hitting `/owner-ai/ask` or `AgentRuntimeEngine`. Throwing a `RuntimeException` inside the fake callback verifies deterministic fallback safety.
- **LLM Decision & Response Layer:** Call `LLMClient::fake([...])` and reset with `LLMClient::resetFake()` in `tearDown()`.
- **Retrieval Layer:** Mock `RetrievalClientInterface` or use `Http::fake()` in feature tests when verifying `SemanticAnswerabilityGate` or `KnowledgeRetrievalTool`.

## Live-Network Caveat
- Avoid running `GoldBenchmark600EvaluationTest` in offline CI: it invokes live HTTPS LLM endpoints and can block or consume quota.
- Ensure test DB/config uses isolated SQLite/test connections (`phpunit.xml`) and never points at production `chatbot_core` or live webhook secrets.
