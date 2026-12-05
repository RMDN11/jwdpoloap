# Google Contacts Auto-Save Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Automatically save valid incoming WhatsApp contacts from `webhook.php` to a single personal Gmail Google Contacts account (`hanrmdn11@gmail.com`) with atomic monthly labels (`P1 DES/26`, `P2 DES/26`, ...), non-blocking queue/cron sync, and a CRM management UI.

**Architecture:** `webhook.php` validates inbound numbers against existing CRM directories/guardrails, allocates an atomic monthly sequence (`P{N} {BULAN}/{YY}`) in MySQL (`crm_contact_sequences` + `crm_google_contacts`), and optionally fires a short-timeout non-blocking dispatch while `crm/actions/contact-sync-cron.php` handles reliable delivery and retry backoff. PHP communicates over HTTPS JSON with a dedicated Google Apps Script Web App Bridge (`docs/google-apps-script/crm-contacts-bridge.gs`) backed by Google's Apps Script People API Advanced Service (`People.People`), while `crm/pages/google-contacts.php` and `crm/actions/google-contacts.php` expose configuration, connection testing, retry controls, batch historical backfill, and `.vcf` export.

**Tech Stack:** PHP 8.4+ (`mysqli`, `curl`, `json`), MySQL 8/InnoDB, Google Apps Script (People API Advanced Service v1), cPanel cron (`cron_token`), plain PHP CLI tests in `crm/tests/`.

**Spec:** [2026-12-03-google-contacts-auto-save-design.md](file:///Users/macbookair/jwdpoloap/docs/superpowers/specs/2026-12-03-google-contacts-auto-save-design.md)

## Global Constraints

- PHP 8.4+ and MySQL (`mysqli`) only; zero Composer or Node dependencies (`composer.json` / `package.json` do not exist).
- Compatible with cPanel shared hosting and `cron_token` CLI/HTTP runner pattern (`crm/actions/automation-followup-cron.php`).
- Target Google account is a single personal Gmail (`hanrmdn11@gmail.com`) via Google Apps Script Web App Bridge using People API Advanced Service (`People.People.*`, `People.ContactGroups.*`) — never deprecated `ContactsApp`.
- Contact naming format is strictly `P{N} {BULAN}/{YY}` (e.g., `P1 DES/26`), using Indonesian 3-letter months (`JAN`, `FEB`, `MAR`, `APR`, `MEI`, `JUN`, `JUL`, `AGU`, `SEP`, `OKT`, `NOV`, `DES`) in `Asia/Jakarta`, resetting `N = 1` each month.
- Normalized phone numbers (`62...`, 9–15 digits) must never be duplicated in `crm_google_contacts` or Google Contacts, and `(period_key, seq_no)` must be uniquely allocated via atomic MySQL sequence.
- Must skip `is_from_me`, `is_group`, unmapped `@lid` / invalid phone lengths, internal/operational numbers (`crmChatRoutingIsInternalNumber`, `crmAutomationIsOperationalNumber`), teacher numbers (`crmChatIsTeacherNumber`), and blocked numbers (`crmAutomationIsBlocked`).
- `webhook.php` must remain non-blocking: bridge failures or slow responses must never prevent `log_wa`, `crm_messages`, auto-reply, or follow-up scheduling.

## Review Focus

- **Parallel webhook/cron race conditions:** Concurrent inbound messages or overlapping cron runs must not produce duplicate `P{N} BULAN/YY` labels or double-POST the same `pending` row to Google; covered by atomic `LAST_INSERT_ID` SQL + cron lock/claim tests in Task 2 and Task 3.
- **Malformed phone formats and `@lid` JIDs:** Inputs like `0812-345-6789`, `+62 812...`, `620812...`, `248232064090227@lid`, or short/long numeric noise (< 9 or > 15 digits) must normalize cleanly or be rejected before enqueue; covered in Task 1.
- **Apps Script 302 redirects and non-JSON HTML error pages:** Misconfigured Web App permissions return HTML login/error pages or HTTP 302 redirects; the PHP client must follow redirects (`CURLOPT_FOLLOWLOCATION => true`) and treat non-JSON/HTML payloads as `failed` with truncated diagnostic errors; covered in Task 3.
- **Webhook isolation when bridge fails or feature is disabled:** If `enabled = 0`, `bridge_url` is empty, or bridge throws/times out, `webhook.php` must still complete message storage and auto-reply/follow-up cleanly; covered in Task 4.
- **Retry cap & vCard escaping:** Exhausted retry attempts (`>= 5`) must stay `failed` with `next_retry_at = NULL` until manual retry, and `.vcf` export must safely escape/strip control characters and newlines; covered in Task 2 and Task 3.

---

### Task 1: Phone Normalization, Monthly Label Formatting & Guardrail Filters

**Files:**
- Create: `crm/config/google-contacts.php`
- Test: `crm/tests/google-contacts-config-test.php`

**Interfaces:**
- Consumes: `crmChatRoutingIsInternalNumber(string $nowa): bool`, `crmChatIsTeacherNumber(mysqli $conn, string $nowa): bool`, `crmAutomationIsOperationalNumber(string $nowa): bool`, `crmAutomationIsBlocked(mysqli $conn, string $nowa): bool` (all loaded if available).
- Produces:
  - `crmContactSyncNormalizePhone(string $raw): string`
  - `crmContactSyncFormatPhonePlus(string $normalized): string`
  - `crmContactSyncPeriodKey(?int $timestamp = null): string`
  - `crmContactSyncFormatLabel(int $seqNo, string $periodKey): string`
  - `crmContactSyncEvaluateEligibility(mysqli $conn, array $payload, array $config): array` returning `['eligible' => bool, 'reason' => string, 'nowa' => string]`

- [ ] **Step 1: Write the failing test**

Create `crm/tests/google-contacts-config-test.php` with pure helper assertions (plus minimal mysqli stub for eligibility checks):

```php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/google-contacts.php';

function assertSameGc($expected, $actual, string $label): void {
    if ($expected !== $actual) {
        throw new RuntimeException("{$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

// 1. Phone normalization & validation
assertSameGc('6281234567890', crmContactSyncNormalizePhone('0812-3456-7890'), 'local 08');
assertSameGc('6281234567890', crmContactSyncNormalizePhone('+62 812 3456 7890'), 'plus 62');
assertSameGc('6281234567890', crmContactSyncNormalizePhone('62081234567890'), '620 prefix');
assertSameGc('6281234567890', crmContactSyncNormalizePhone('6281234567890@s.whatsapp.net'), 'jid suffix');
assertSameGc('', crmContactSyncNormalizePhone('12345'), 'too short');
assertSameGc('', crmContactSyncNormalizePhone('24823206409022701234'), 'too long');
assertSameGc('', crmContactSyncNormalizePhone('123456@lid'), 'raw lid rejected');
assertSameGc('+6281234567890', crmContactSyncFormatPhonePlus('6281234567890'), 'plus prefix');

// 2. Indonesian month formatting
$tsDec = strtotime('2026-12-05 08:00:00 Asia/Jakarta');
assertSameGc('202612', crmContactSyncPeriodKey($tsDec), 'period key Dec 2026');
assertSameGc('P1 DES/26', crmContactSyncFormatLabel(1, '202612'), 'P1 DES/26');
assertSameGc('P42 AGU/27', crmContactSyncFormatLabel(42, '202708'), 'P42 AGU/27');
assertSameGc('P3 MEI/26', crmContactSyncFormatLabel(3, '202605'), 'P3 MEI/26');

echo "google-contacts-config-test: OK\n";
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-config-test.php`
Expected: FAIL (`Failed opening required '.../crm/config/google-contacts.php'`)

- [ ] **Step 3: Implement normalization, label formatting, and eligibility check in `crm/config/google-contacts.php`**

Implement:
- `crmContactSyncNormalizePhone(string $raw): string`: reject strings ending in `@lid` or `@g.us`; strip non-digits; convert `620...` -> `62...`, `0...` -> `62...`; return `''` if digit length `< 9` or `> 15`.
- `crmContactSyncFormatPhonePlus(string $normalized): string`: returns `'+' . $normalized` when non-empty.
- `crmContactSyncPeriodKey(?int $timestamp = null): string`: uses `DateTimeImmutable('@' . ($timestamp ?? time()))` in `Asia/Jakarta` timezone, returns `Ym`.
- `crmContactSyncFormatLabel(int $seqNo, string $periodKey): string`: maps `01..12` to `['01'=>'JAN','02'=>'FEB','03'=>'MAR','04'=>'APR','05'=>'MEI','06'=>'JUN','07'=>'JUL','08'=>'AGU','09'=>'SEP','10'=>'OKT','11'=>'NOV','12'=>'DES']`, returns `"P{$seqNo} {$month}/{$yy}"`.
- `crmContactSyncEvaluateEligibility(mysqli $conn, array $payload, array $config): array`: checks `enabled`, `is_from_me`, `is_group`, `crmContactSyncNormalizePhone`, operational/internal (`crmAutomationIsOperationalNumber`, `crmChatRoutingIsInternalNumber`), teacher (`crmChatIsTeacherNumber`), blocked (`crmAutomationIsBlocked`), and optional `skip_existing_peserta` against `peserta`.

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-config-test.php`
Expected: `google-contacts-config-test: OK`

- [ ] **Step 5: Commit**

```bash
cd ~/jwdpoloap && git add crm/config/google-contacts.php crm/tests/google-contacts-config-test.php && git commit -m "feat(crm): add Google Contacts normalization, label format, and guardrail helpers"
```

---

### Task 2: Database Schema, Atomic Sequence Allocation, Enqueue, Backfill & vCard Builder

**Files:**
- Modify: `crm/config/google-contacts.php`
- Test: `crm/tests/google-contacts-config-test.php` (extend with SQLite/mock-mysqli harness or schema + behavior tests)

**Interfaces:**
- Consumes: Task 1 helpers in `crm/config/google-contacts.php`.
- Produces:
  - `crmContactSyncEnsureTables(mysqli $conn): bool`
  - `crmContactSyncGetConfig(mysqli $conn): array`
  - `crmContactSyncSaveConfig(mysqli $conn, array $input): bool`
  - `crmContactSyncAllocateSequence(mysqli $conn, string $periodKey): int`
  - `crmContactSyncEnqueue(mysqli $conn, string $rawPhone, ?string $pushName = null, string $source = 'webhook', ?int $timestamp = null): array`
  - `crmContactSyncEnqueueFromWebhook(mysqli $conn, array $payload): array`
  - `crmContactSyncBackfillBatch(mysqli $conn, int $limit = 50): array`
  - `crmContactSyncBuildVcard(array $contacts): string`

- [ ] **Step 1: Add failing tests for schema tokens, atomic enqueue idempotency, and vCard escaping**

Append tests to `crm/tests/google-contacts-config-test.php` asserting:
- `crm_contact_sequences`, `crm_google_contacts`, `crm_contact_sync_config` DDL declarations exist in `crm/config/google-contacts.php` (`UNIQUE KEY uniq_period_seq`, `LAST_INSERT_ID`).
- `crmContactSyncBuildVcard([['contact_label' => 'P1 DES/26', 'nowa' => '6281234567890', 'push_name' => "Budi;\nTest"]])` outputs `BEGIN:VCARD`, `VERSION:3.0`, `FN:P1 DES/26`, `TEL;TYPE=CELL:+6281234567890`, escaped `NOTE:` without raw unescaped newlines, and `END:VCARD`.
- `crmContactSyncNormalizeConfigInput` / `crmContactSyncGetConfig` defaults include `'contact_group_name' => 'CRM Prospek'`, `'skip_existing_peserta' => 0`, `'max_batch_per_run' => 20`.

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-config-test.php`
Expected: FAIL (`Call to undefined function crmContactSyncBuildVcard()`)

- [ ] **Step 3: Implement schema, config, atomic sequence, enqueue, backfill & vCard builder in `crm/config/google-contacts.php`**

Implementation notes:
- `crmContactSyncEnsureTables`: creates `crm_contact_sequences`, `crm_google_contacts`, `crm_contact_sync_config` with `CREATE TABLE IF NOT EXISTS`, cached per request with static flag.
- `crmContactSyncAllocateSequence`: runs `INSERT INTO crm_contact_sequences (period_key, last_seq, updated_at) VALUES (?, 1, NOW()) ON DUPLICATE KEY UPDATE last_seq = LAST_INSERT_ID(last_seq + 1), updated_at = NOW()` and reads `SELECT LAST_INSERT_ID() AS seq_no`.
- `crmContactSyncEnqueue`: checks if normalized `nowa` already exists in `crm_google_contacts` first (returns `['status' => 'already_queued', ...]`); otherwise starts transaction (`begin_transaction()`), allocates `seq_no` for `$periodKey`, formats `$label`, inserts row with `status = 'pending'`, commits (rolls back on exception).
- `crmContactSyncBackfillBatch`: queries `crm_conversations` not yet in `crm_google_contacts` (`LIMIT ?`), skips invalid/internal/teacher/blocked (and `peserta` if configured), uses `strtotime($row['created_at'])` for `period_key` so historical contacts get their original month's `P{N} BULAN/YY`.
- `crmContactSyncBuildVcard`: escapes `\`, `;`, `,`, and converts `\r`/`\n` to `\n` in `NOTE` field per RFC 6350/vCard 3.0.

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-config-test.php`
Expected: `google-contacts-config-test: OK`

- [ ] **Step 5: Commit**

```bash
cd ~/jwdpoloap && git add crm/config/google-contacts.php crm/tests/google-contacts-config-test.php && git commit -m "feat(crm): add Google Contacts schema, atomic queue, backfill, and vCard builder"
```

---

### Task 3: Google Apps Script Bridge Script & PHP Client / Queue Processor

**Files:**
- Create: `docs/google-apps-script/crm-contacts-bridge.gs`
- Create: `crm/lib/google-contacts-client.php`
- Test: `crm/tests/google-contacts-client-test.php`

**Interfaces:**
- Consumes: `crm/config/google-contacts.php` (`crmContactSyncEnsureTables`, `crmContactSyncGetConfig`, `crmContactSyncFormatPhonePlus`).
- Produces:
  - `crmContactSyncCallBridge(string $bridgeUrl, string $secret, string $action, array $payload, int $timeoutSec = 8, ?callable $transport = null): array`
  - `crmContactSyncDispatchSingle(mysqli $conn, int $rowId, ?callable $transport = null): array`
  - `crmContactSyncProcessPendingQueue(mysqli $conn, int $limit = 0, ?callable $transport = null): array`
  - `crmContactSyncRetryById(mysqli $conn, int $rowId, ?callable $transport = null): array`
  - `crmContactSyncTestConnection(mysqli $conn, ?callable $transport = null): array`

- [ ] **Step 1: Write the failing test**

Create `crm/tests/google-contacts-client-test.php` testing `crmContactSyncCallBridge` and `crmContactSyncComputeBackoffMinutes`:
- Mock transport returning `http_code = 200` and valid JSON `{"ok":true,"status":"created","resourceName":"people/c123"}` -> returns `['ok' => true, 'status' => 'created', 'resource_name' => 'people/c123']`.
- Mock transport returning `http_code = 200` and HTML sign-in page `<html><body>Sign in</body></html>` (Apps Script misconfiguration) -> returns `['ok' => false, 'error' => '...']` without fatal error.
- Mock transport returning `http_code = 403` / curl error -> returns `['ok' => false, 'error' => '...']`.
- Verify `docs/google-apps-script/crm-contacts-bridge.gs` uses `People.People.searchContacts`, `People.People.createContact`, `People.ContactGroups`, `BRIDGE_SECRET`, and does **not** use `ContactsApp`.
- Verify `crmContactSyncComputeBackoffMinutes(1..5)` returns increasing minutes (`1, 5, 15, 60, 0` where `0` after max attempts means no more automatic retries).

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-client-test.php`
Expected: FAIL (`Failed opening required '.../crm/lib/google-contacts-client.php'`)

- [ ] **Step 3: Create `docs/google-apps-script/crm-contacts-bridge.gs` and implement `crm/lib/google-contacts-client.php`**

- `docs/google-apps-script/crm-contacts-bridge.gs`:
  - `doPost(e)`: parses JSON, verifies `payload.secret === BRIDGE_SECRET`, routes `action === 'ping'` and `action === 'upsert_contact'`.
  - Uses `People.People.searchContacts({ query, readMask: 'names,phoneNumbers' })` checking `+62...`, `62...`, and `0...` variants; returns `{ ok: true, status: 'already_exists', resourceName }` if matched.
  - Otherwise ensures contact group `payload.groupName` via `People.ContactGroups.list` / `create`, calls `People.People.createContact({ names: [{ givenName: payload.label }], phoneNumbers: [{ value: payload.phonePlus, type: 'mobile' }], biographies: [{ value: payload.note, contentType: 'TEXT_PLAIN' }], memberships: ... })`, returns `{ ok: true, status: 'created', resourceName }`.
- `crm/lib/google-contacts-client.php`:
  - `crmContactSyncCallBridge`: cURL POST with `CURLOPT_FOLLOWLOCATION => true` (Apps Script 302 redirect!), `CURLOPT_TIMEOUT => $timeoutSec`, validates JSON + `$decoded['ok']`.
  - `crmContactSyncProcessPendingQueue`: acquires MySQL advisory lock `GET_LOCK('crm_google_contacts_sync', 0)` (releases in `finally`), picks `pending` or `failed` rows where `attempts < 5 AND (next_retry_at IS NULL OR next_retry_at <= NOW())`, claims row (`status = 'syncing'`), dispatches with small inter-request delay, updates `synced` / `already_exists` / `failed` with backoff.

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-client-test.php`
Expected: `google-contacts-client-test: OK`

- [ ] **Step 5: Commit**

```bash
cd ~/jwdpoloap && git add docs/google-apps-script/crm-contacts-bridge.gs crm/lib/google-contacts-client.php crm/tests/google-contacts-client-test.php && git commit -m "feat(crm): add Apps Script People API bridge and PHP sync client"
```

---

### Task 4: Webhook Integration & Cron Runner

**Files:**
- Modify: `webhook.php:92-100,220-265`
- Create: `crm/actions/contact-sync-cron.php`
- Test: `crm/tests/google-contacts-webhook-cron-test.php`

**Interfaces:**
- Consumes: `crmContactSyncEnqueueFromWebhook`, `crmContactSyncProcessPendingQueue`, `crmContactSyncDispatchSingle`.
- Produces: Non-blocking enqueue + fast 2s dispatch hook in `webhook.php`, CLI/HTTP `cron_token` endpoint `crm/actions/contact-sync-cron.php`.

- [ ] **Step 1: Write the failing test**

Create `crm/tests/google-contacts-webhook-cron-test.php` verifying:
- `webhook.php` requires `crm/config/google-contacts.php` and `crm/lib/google-contacts-client.php`, invokes `crmContactSyncEnqueueFromWebhook` wrapped in `try { ... } catch (Throwable $e)`, and keeps `log_wa`/`crmChatStoreMessage`/auto-reply intact even when bridge fails; response JSON includes `'contact_sync'`.
- `crm/actions/contact-sync-cron.php` checks `php_sapi_name() === 'cli'` or `CRM_CRON_TOKEN`, calls `crmContactSyncProcessPendingQueue($conn)`, and emits `[CRM_CONTACT_SYNC]` summary line.

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-webhook-cron-test.php`
Expected: FAIL (`webhook.php must call crmContactSyncEnqueueFromWebhook`)

- [ ] **Step 3: Wire `webhook.php` and create `crm/actions/contact-sync-cron.php`**

- In `webhook.php`:
  - Require `crm/config/google-contacts.php` and `crm/lib/google-contacts-client.php`.
  - For inbound messages (`!$isFromMe && !$isGroup`), inside `try/catch (Throwable $e)`, call `crmContactSyncEnqueueFromWebhook($conn, [...])`; if `status === 'enqueued'` and `fast_dispatch` is enabled, attempt a 2-second-timeout `crmContactSyncDispatchSingle($conn, $rowId)` (failures stay `failed` for cron retry without affecting webhook status `200`).
- In `crm/actions/contact-sync-cron.php`:
  - Mirror `crm/actions/automation-followup-cron.php` (`cron_token` check, `Asia/Jakarta`, `crmContactSyncProcessPendingQueue($conn)`).

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-webhook-cron-test.php`
Expected: `google-contacts-webhook-cron-test: OK`

- [ ] **Step 5: Commit**

```bash
cd ~/jwdpoloap && git add webhook.php crm/actions/contact-sync-cron.php crm/tests/google-contacts-webhook-cron-test.php && git commit -m "feat(crm): wire webhook contact enqueue and cron sync runner"
```

---

### Task 5: CRM Actions, Google Contacts Management Page, Routing & `More` Menu

**Files:**
- Create: `crm/actions/google-contacts.php`
- Create: `crm/pages/google-contacts.php`
- Create: `crm/assets/css/google-contacts.css`
- Modify: `crm/index.php:6-27,75-85`
- Modify: `crm/pages/more.php:6-15`
- Test: `crm/tests/google-contacts-ui-wiring-test.php`

**Interfaces:**
- Consumes: `crm/config/bootstrap.php` (`crmCsrfToken`, `crmVerifyCsrf`, `$_SESSION['crm_flash']`), `crm/config/google-contacts.php`, `crm/lib/google-contacts-client.php`.
- Produces: Accessible CRM route `crm/index.php?page=google-contacts` linked from `crm/pages/more.php`.

- [ ] **Step 1: Write the failing test**

Create `crm/tests/google-contacts-ui-wiring-test.php` checking:
- `crm/index.php` includes `'google-contacts'` in `$allowedPages`, handles POST/export action before HTML output via `crm/actions/google-contacts.php`, and loads `assets/css/google-contacts.css`.
- `crm/pages/more.php` includes `'Google Contacts'` linking to `'index.php?page=google-contacts'`.
- `crm/actions/google-contacts.php` verifies CSRF via `crmVerifyCsrf` and supports `save_config`, `test_connection`, `retry_one`, `retry_failed`, `backfill`, and `export_vcf`.
- `crm/pages/google-contacts.php` shows `hanrmdn11@gmail.com` setup instructions, Bridge URL & Secret fields, status summary cards, filterable sync log table, and Apps Script code copy/view section.
- Existing `crm/tests/more-workspace-test.php` continues to pass.

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-ui-wiring-test.php`
Expected: FAIL (`Missing file: .../crm/pages/google-contacts.php`)

- [ ] **Step 3: Implement `crm/actions/google-contacts.php`, `crm/pages/google-contacts.php`, `crm/assets/css/google-contacts.css`, and wire `crm/index.php` & `crm/pages/more.php`**

- Ensure `export_vcf` streams `Content-Type: text/vcard; charset=utf-8` + `Content-Disposition: attachment; filename="crm-contacts-..."` before any HTML output in `crm/index.php` (handling both POST and `export=vcf` inside the `google-contacts` pre-HTML dispatch).
- Include clear 3-step Apps Script setup instructions referencing `docs/google-apps-script/crm-contacts-bridge.gs` and `hanrmdn11@gmail.com` right in `crm/pages/google-contacts.php`.

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd ~/jwdpoloap && php crm/tests/google-contacts-ui-wiring-test.php && php crm/tests/more-workspace-test.php`
Expected: Both print OK / passed.

- [ ] **Step 5: Commit**

```bash
cd ~/jwdpoloap && git add crm/actions/google-contacts.php crm/pages/google-contacts.php crm/assets/css/google-contacts.css crm/index.php crm/pages/more.php crm/tests/google-contacts-ui-wiring-test.php && git commit -m "feat(crm): add Google Contacts management UI, actions, and routing"
```

---

### Task 6: Full Regression Verification & Knowledge Graph Update

**Files:**
- Modify: `graphify-out/` (via `graphify update .` per project rule)

- [ ] **Step 1: PHP lint check across all new and modified PHP files**

Run: `cd ~/jwdpoloap && for f in webhook.php crm/index.php crm/pages/more.php crm/pages/google-contacts.php crm/actions/google-contacts.php crm/actions/contact-sync-cron.php crm/config/google-contacts.php crm/lib/google-contacts-client.php; do php -l "$f"; done`
Expected: `No syntax errors detected` for every file.

- [ ] **Step 2: Run all Google Contacts tests + related existing CRM regression tests**

Run:
```bash
cd ~/jwdpoloap && php crm/tests/google-contacts-config-test.php && php crm/tests/google-contacts-client-test.php && php crm/tests/google-contacts-webhook-cron-test.php && php crm/tests/google-contacts-ui-wiring-test.php && php crm/tests/more-workspace-test.php && php crm/tests/automation-followup-webhook-e2e-test.php
```
Expected: All 6 test scripts exit 0 with OK / passed.

- [ ] **Step 3: Update graphify knowledge graph**

Run: `cd ~/jwdpoloap && graphify update .`
Expected: Graph updated cleanly without errors.
