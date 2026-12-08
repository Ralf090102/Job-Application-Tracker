---
name: jat-auto-apply
description: Preflight-checks and dispatches into jat-review-queue's Job Application Tracker auto-apply review flow — makes sure the always-on n8n ingest container and Ollama are running, verifies the Laravel API is up (starting it if not), that claude-in-chrome is connected and already logged into Indeed, that today's submission cap isn't exhausted, and that the ready_for_review queue isn't empty, before handing off. Invoke as /jat-auto-apply as the single command to run a review session, instead of manually checking each prerequisite first.
---

# jat-auto-apply

Single on-demand entry point for a review session. You're at the machine
and want to run today's batch without separately remembering to start the
Laravel server, check you're logged into Indeed, and check whether
there's anything queued. This skill never reviews, fills, or submits
anything itself — every step below only decides whether to hand off to
`jat-review-queue`, unchanged. If any check fails, stop and report; never
try to route around a failed check.

## Prerequisites
- Same `.env` values as `jat-review-queue`: `APP_URL`, `AUTO_APPLY_INGEST_TOKEN`,
  `ERU_VAULT_PATH`.
- `claude-in-chrome` extension installed (connectivity itself is checked
  in Step 2, not assumed).
- Run from the repo root, so a `php artisan serve` started in Step 1 picks
  up the right working directory.

## Step 0 — Background services (best-effort, non-blocking)

The n8n ingest workflow (`automation/n8n/jat-auto-apply-ingest.json`) runs
on its own daily Schedule Trigger, and ingest-time resume tailoring needs
Ollama — neither is exercised by a review session itself, but both need
to be alive for `ready_for_review` to keep restocking on its own between
sessions. This step only makes sure those background services are up; it
does **not** trigger an ingest run (the workflow has no webhook, only a
daily cron — forcing an on-demand run isn't in scope here).

- **n8n**: check for a running container off the `n8nio/n8n` image (no
  docker-compose file ships in this repo — see `automation/n8n/README.md`
  — so there's no compose shortcut):
  ```
  docker ps --filter ancestor=n8nio/n8n --format "{{.Names}} {{.Status}}"
  ```
  If Docker Desktop itself isn't running, start it and wait for the
  daemon to come up before retrying. If Docker's up but no matching
  container is running, `docker start <name>` (check `docker ps -a` for a
  stopped one first, rather than assuming a name).
- **Ollama**: `GET {OLLAMA_URL}/api/tags` (default `http://localhost:11434`,
  from `.env`/`config/services.php`). If unreachable, start `ollama serve`
  as a background process.
- Either check failing isn't a hard stop — report what you found (started
  it, couldn't confirm, etc.) and continue to Step 1 regardless. Reviewing
  candidates already sitting in `ready_for_review` doesn't need either
  service; only *future* ingest/tailoring does.

## Step 1 — Laravel API reachability

```
GET {APP_URL}/api/auto-apply/candidates/cap-status
Header: X-Ingest-Token: {AUTO_APPLY_INGEST_TOKEN}
```

Use a short timeout (~3s) — this is just a liveness probe, not the real
call.

- **Reachable**: keep the response, it's reused in Step 3. Continue.
- **Not reachable** (connection refused/timeout): start it yourself —
  `php artisan serve` from the repo root, as a background process.
  Re-probe the same endpoint every ~2s, up to ~15s total. If it comes up
  within that window, continue. If it still hasn't after ~15s: tell the
  human the server failed to start, show whatever output the process
  produced, and stop. Don't retry beyond this one window, and don't fall
  back to any other way of reaching the API.

## Step 2 — claude-in-chrome connected and logged into Indeed

- If `claude-in-chrome` itself isn't connected/reachable: tell the human
  and stop.
- Otherwise open (or reuse) a tab at `indeed.com` and read the page for a
  signed-in indicator (account name/menu) vs. a "Sign in" link.
  - **Logged in**: leave the tab open — `jat-review-queue` reuses it
    rather than opening a second one — and continue.
  - **Not logged in**: tell the human they need to log into Indeed in
    that browser session first, and stop. Never attempt to log in on
    their behalf — this mirrors `jat-review-queue`'s own assumption, just
    checked instead of assumed.

## Step 2b — Eru resume templates and archive notes

From the repo root, run each of:

```
php artisan eru:resolve 02-Areas/Career/Resumes/Resume-SD.md
php artisan eru:resolve 02-Areas/Career/Resumes/Resume-PE.md
php artisan eru:resolve 02-Areas/Career/Resumes/Resume-PE2.md
```

Each must exit 0. Then `eru` `read_note` on
`04-Archive/Areas/Career/Job-Applications.md` and on
`04-Archive/Areas/Career/Screening-QA-Bank.md` must both succeed.

If any of these fails: tell the human which path failed and stop. Never
try to route around it — `jat-review-queue` reads the same paths.

## Step 3 — Daily cap check

Reuse the Step 1 response — don't call `cap-status` a second time. It
returns `{"cap": N, "submitted_today": N, "remaining": N}`.

If `remaining` is already 0: tell the human today's submission cap is
exhausted and stop here — don't hand off to `jat-review-queue` at all
today, even just to review/reject without submitting. (Reviewing at cap 0
is harmless in `jat-review-queue` itself, but there's no point starting a
session for it — if the human wants to review anyway, they can invoke
`/jat-review-queue` directly.)

## Step 4 — Queue non-empty check

```
GET {APP_URL}/api/auto-apply/candidates?status=ready_for_review
Header: X-Ingest-Token: {AUTO_APPLY_INGEST_TOKEN}
```

If `data` is empty: tell the human there's nothing to review right now
and stop.

## Step 5 — Hand off

All five checks passed. Tell the human how many candidates are queued and
how much cap remains today, then continue directly into
`jat-review-queue`'s Step 2 (presenting the first candidate) using the
queue data already fetched in Step 4 — don't re-run `jat-review-queue`'s
own Step 1, it would just repeat the same two calls this skill already
made.
