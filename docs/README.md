# Multi-Tenant AI Business Assistant — Documentation Index

This index organizes repository documentation into **Current Documentation** (active architecture, references, and core product/technical specs) and **Archive** (historical phase audits and point-in-time reports).

> **Note:** Active codebase reality always takes precedence over older planning specs. See [AGENT.md](../AGENT.md) for engineering invariants.

---

## 1. Current Documentation

### Architecture & Boundaries
| Document | Description |
| :--- | :--- |
| [architecture/CURRENT_RUNTIME.md](./architecture/CURRENT_RUNTIME.md) | 1-page map of Customer support flow, Virtual CFO flow, 3 LLM entry points (`deepseek-chat`), and `app/` vs `app/AI/` boundaries. |
| [00_PRODUCT_SCOPE_AND_ENGINEERING_BOUNDARIES.md](./00_PRODUCT_SCOPE_AND_ENGINEERING_BOUNDARIES.md) | Definitive system boundaries, tenant isolation rules, dual-pipeline routing, and privacy matrices. |

### Operations & Engineering References
| Document | Description |
| :--- | :--- |
| [reference/CONFIG_AND_ENV.md](./reference/CONFIG_AND_ENV.md) | Active keys across `config/ai.php`, `config/retrieval.php`, `config/analytics.php`, and `python-ai-service/app/config.py`. |
| [reference/TESTING_WITHOUT_DEEPSEEK.md](./reference/TESTING_WITHOUT_DEEPSEEK.md) | How to run offline unit/feature PHPUnit suites using `LLMClient::fake()` and `OwnerBusinessAgent::fake()` with zero API cost. |
| [reference/DEPLOY_CHECKLIST.md](./reference/DEPLOY_CHECKLIST.md) | Deployment checklist for PSR-4 namespace refactors, autoload regeneration, cache clears, and queue restarts. |
| [operations/DISASTER_RECOVERY.md](./operations/DISASTER_RECOVERY.md) | Recovery and backup verification procedures. |

### Core Baseline Specifications
| Document | Description |
| :--- | :--- |
| [01_PRD.md](./01_PRD.md) | Product Requirement Document for the multi-source AI chatbot SaaS. |
| [02_AppFlow.md](./02_AppFlow.md) | End-to-end user and system flow architecture. |
| [03_UI_Spec.md](./03_UI_Spec.md) | Admin dashboard, simulator, and knowledge base UI specifications. |
| [04_TRD.md](./04_TRD.md) | Technical Requirement Document (note: active repo runs Laravel 12 with `UnifiedDecisionEngine`). |
| [05_Schema.md](./05_Schema.md) | Core MySQL database schema design. |

---

## 2. Archive (Historical Audits, Phase Reports & Research)

These documents preserve historical context and point-in-time implementation reports; some file paths or framework versions (e.g. `HybridRouter`, `app/Services/AI/`, Laravel 11) reflect earlier milestones prior to the December 2026 cleanup.

- **2026-11 Phase & Status Reports (`docs/archive/2026-11/`)**:
  - [09_PHASE_2_3_CROSS_SHEET_RELATIONSHIP_DISCOVERY_ARCHITECTURE.md](./archive/2026-11/09_PHASE_2_3_CROSS_SHEET_RELATIONSHIP_DISCOVERY_ARCHITECTURE.md)
  - [10_PHASE_2_3_CROSS_SHEET_RELATIONSHIP_IMPLEMENTATION_REPORT.md](./archive/2026-11/10_PHASE_2_3_CROSS_SHEET_RELATIONSHIP_IMPLEMENTATION_REPORT.md)
  - [11_PHASE_2_3_INDEPENDENT_AUDIT_AND_VERIFICATION_REPORT.md](./archive/2026-11/11_PHASE_2_3_INDEPENDENT_AUDIT_AND_VERIFICATION_REPORT.md)
  - [12_LARAVEL_FULL_SYSTEM_CLEANUP_REPORT.md](./archive/2026-11/12_LARAVEL_FULL_SYSTEM_CLEANUP_REPORT.md)
  - [53_BO2_BUSINESS_OWNER_INTELLIGENCE_IMPLEMENTATION_AND_VERIFICATION_REPORT.md](./archive/2026-11/53_BO2_BUSINESS_OWNER_INTELLIGENCE_IMPLEMENTATION_AND_VERIFICATION_REPORT.md)
  - [CURRENT_IMPLEMENTATION_STATUS.md](./archive/2026-11/CURRENT_IMPLEMENTATION_STATUS.md)
  - [DEVELOPMENT_ROADMAP.md](./archive/2026-11/DEVELOPMENT_ROADMAP.md)
  - [ULTIMATE_PRODUCT_SCOPE.md](./archive/2026-11/ULTIMATE_PRODUCT_SCOPE.md)
- **Historical Security & Database Audits (`docs/security/`)**:
  - [08A_PHASE_2_2_SECURITY_AUDIT.md](./security/08A_PHASE_2_2_SECURITY_AUDIT.md)
  - [08B_PHASE_2_2_SECURITY_CLOSEOUT_AUDIT.md](./security/08B_PHASE_2_2_SECURITY_CLOSEOUT_AUDIT.md)
  - [08C_PRODUCTION_SAFETY_AND_DATABASE_VERIFICATION_REPORT.md](./security/08C_PRODUCTION_SAFETY_AND_DATABASE_VERIFICATION_REPORT.md)
- **Product Strategy & Competitive Research (`docs/product-audit/`)**:
  - [central-ai/](./product-audit/central-ai/), [our-saas/](./product-audit/our-saas/), [existing-feature-improvements/](./product-audit/existing-feature-improvements/), [product-strategy/](./product-audit/product-strategy/)
