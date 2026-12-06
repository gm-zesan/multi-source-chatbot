# Post-Namespace-Refactor Deployment Checklist

Follow these steps when deploying namespace and folder updates (e.g., `App\AI\Authorization\*`, `App\AI\CFO\*`, `App\AI\Context\BanglaCommerceLexicon`, `App\AI\LLM\AgentOutputParser`, `App\AI\Tools\AnalyticsDatePeriodResolver`, `App\AI\Orchestration\LeadIntelligenceService`, `App\Services\Spreadsheet\Security\SpreadsheetDataClassification`).

## 1. Pre-Deploy Verification (CI / Staging)
1. Validate strict PSR-4 mapping with zero case mismatches:
   ```bash
   composer dump-autoload --strict-psr --no-interaction
   ```
2. Verify PHP syntax across `app/` and `config/` (`php -l`).
3. Confirm Laravel bootstraps cleanly (`php artisan about` and `php artisan route:list`).
4. Run the offline AI/CFO/Spreadsheet regression suites (`docs/reference/TESTING_WITHOUT_DEEPSEEK.md`).

## 2. Production Rollout Steps
1. Pull updated code (`multi-source-chatbot` + `python-ai-service` if updated).
2. Regenerate autoloader and clear compiled Laravel caches:
   ```bash
   composer dump-autoload --optimize --no-dev
   php artisan optimize:clear
   ```
3. Restart queue workers and Horizon/Supervisor processes so serialized jobs reload fresh class maps:
   ```bash
   php artisan queue:restart
   ```
4. Reload PHP-FPM / OPcache if enabled, and verify `storage/logs/laravel.log` shows zero `Class "..." not found` errors.

## 3. Follow-Up Cleanup (After Queue Drain)
- Once all legacy queued jobs from prior deployments have finished and external callers are updated, remove the temporary `class_alias` mappings from `App\Providers\AppServiceProvider::registerLegacyArchitectureAliases()` to avoid eager class loading at `boot()`.
