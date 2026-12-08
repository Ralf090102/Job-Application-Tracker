# Board

v1 and v2 shipped before the ticket gate existed (2026-08/09); their record is in Eru's `01-Projects/JAT/JAT.md`.

## v3: repoint to Eru's new Career layout

| Ticket | Status | Depends on | Wave | Evidence |
| --- | --- | --- | --- | --- |
| 01-embed-resolver | done | | 1 | `php artisan test --filter='EruNoteResolver\|EruResolveCommand'` → 27/27 pass. Broken variant (truncation N+1) → 3 truncation cases fail, reverted. Live `eru:resolve` exit 0 on SD/PE/PE2/Profile/Profile-Projects; 0 `![[` in templates (only the backticked line 9 in Profile/Profile-Projects); PE2 `#### Erudition` 3 bullets, SD `#### JAT` 2. Full suite 95/96 (known Ollama flake). inline · coordinator |
| 02-tailoring-from-templates | ready | 01 | 2 | |
| 03-review-queue-eru-paths | ready | 01 | 2 | |
| 03-vault (coordinator, Eru edits) | ready | | 2 | |
| 04-smoke-run | ready | 01, 02, 03, 03-vault | 3 | |
