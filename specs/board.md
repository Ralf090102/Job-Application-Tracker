# Board

v1 and v2 shipped before the ticket gate existed (2026-08/09); their record is in Eru's `01-Projects/JAT/JAT.md`.

## v3: repoint to Eru's new Career layout

| Ticket | Status | Depends on | Wave | Evidence |
| --- | --- | --- | --- | --- |
| 01-embed-resolver | done | | 1 | `php artisan test --filter='EruNoteResolver\|EruResolveCommand'` → 27/27 pass. Broken variant (truncation N+1) → 3 truncation cases fail, reverted. Live `eru:resolve` exit 0 on SD/PE/PE2/Profile/Profile-Projects; 0 `![[` in templates (only the backticked line 9 in Profile/Profile-Projects); PE2 `#### Erudition` 3 bullets, SD `#### JAT` 2. Full suite 95/96 (known Ollama flake). inline · coordinator |
| 02-tailoring-from-templates | done | 01 | 2 | Merged tree: `php artisan test` → 108 tests, 104 pass, 3 skipped (live group, no env var), 1 fail = known Ollama flake `test_hybrid_criteria_work_mode…`. `JAT_LIVE_ERU_VAULT=… php artisan test --group=live` → 3/3, 39 assertions. Broken variants (trim off; SOURCE 2 keep-all) each → 2 failures, confirmed by builder and critic. orchestrated · sonnet · 1 critic round · pass · 0 conflicts |
| 03-review-queue-eru-paths | done | 01 | 2 | Merged tree: check 1 grep → exit 1 (no hits; critic showed it matches a planted `{ERU_VAULT_PATH}/04-Archive` line). Check 2 → review-queue 1, auto-apply 3. Check 3 → 5/5 paths OK (FAIL on misspelled `Job-Aplications.md`). Check 5 → `eru:resolve` SD/PE/PE2 exit 0. orchestrated · sonnet · 1 critic round · pass · 0 conflicts |
| 03-vault (coordinator, Eru edits) | done | | 2 | `grep -c "October 2026\|Project-Portfolio"` → 0 in both archived notes; no `Sourced from…CV-Master`, no `02-Areas/Career/README`; Years-of-experience and start availability marked stale (ask live). inline · coordinator |
| 04-smoke-run | done (Claude-runs) | 01, 02, 03, 03-vault | 3 | Mac: full suite as above; `eru:resolve` on 3 templates exit 0, read as resumes; live dump `storage/logs/live-vault-PE2.md` read end to end, every line traces to Profile/Profile-Projects, no paper-grade numbers, Erudition cut to 3 bullets in SOURCE 1. Windows tailoring with Ollama + Proteus = User-check. |
