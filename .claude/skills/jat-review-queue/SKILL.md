---
name: jat-review-queue
description: Review Job Application Tracker auto-apply candidates that are ready_for_review — present each one's posting summary, match reasoning, and tailored resume vs. its base variant, decide fit on its own judgment (no question asked either way), and on a match drive claude-in-chrome through the real Indeed Easy Apply submission end-to-end, narrating each step rather than asking permission. A brand-new or uncertain screening question, or a salary figure, still always pauses and asks live. A match that isn't actually Easy Apply gets logged to Eru as a manual to-do instead of left dangling. On a real successful submit, also logs the application into the applications log in Eru's archive. Invoke as /jat-review-queue.
---

# jat-review-queue

Review queue for v2 auto-apply candidates. This skill IS the review
surface — there is no dedicated frontend screen for this (JAT-Roadmap-AutoApply.md,
Decided Against).

## Autonomy boundaries

Fit judgment (approve/reject, Step 3), routing a non-Easy-Apply match to
manual apply (Step 4), and the final Submit click itself (Step 6) are all
fully autonomous — decided and acted on immediately, narrated to the human
as they happen, never held up for a live yes/no. This was a deliberate
reversal of this project's own earlier "always ask before submitting"
design, made explicitly at the human's request (see
JAT-Roadmap-AutoApply.md's Decided Against / Non-goals sections for the
dated record) — they'd rather have volume and course-correct after the
fact than approve one at a time.

What still always pauses and asks, no exceptions:
- **A screening question with no confident match** in the
  Screening-QA-Bank (Step 5) — a wrong or fabricated answer sent to a real
  employer has real consequences an internal fit judgment doesn't.
- **A salary/compensation figure** (Step 5) — posting-specific (local vs.
  remote/international, currency), always confirmed live even when a
  stored figure exists.
- **A CAPTCHA or any other anomalous page state** (see "Pacing and
  anomaly handling" below) — this is a stop-and-report, not a
  permission gate, but it still halts the run for that candidate.

## Pacing and anomaly handling (v2 Phase 6)

Two rules that apply across every browser step below (4 through 7), not
just wherever they're mentioned:

- **Pace actions, don't machine-gun them.** Between distinct browser
  actions during Step 5's form-fill (each field, each click), insert a
  short, varied pause (roughly 1-3 seconds — vary it, don't use the exact
  same interval every time) rather than firing actions back-to-back as
  fast as the tool allows. This is not stealth/anti-detection engineering
  (explicitly out of scope, JAT-Roadmap-AutoApply.md Decided Against) —
  it's just not behaving like a script hammering a form, which is a
  reasonable baseline regardless of whether anything is watching for it.
- **A CAPTCHA or verification challenge specifically**: the human has an
  automatic CAPTCHA-solver browser extension installed. Re-check the page
  every ~10-15s, up to ~45-60s total, to give it a chance to clear the
  challenge on its own. If it's gone on a re-check, tell the human it
  appeared and cleared via the solver extension, then continue the flow
  normally from where it stopped. If it's still present after that
  window, fall back to the rule below — stop and report, don't wait
  longer or retry further. This is about tolerating the human's own
  separately-installed, disclosed tool doing its job — it is not
  permission for you to attempt to solve or route around a CAPTCHA
  yourself by any other means.
- **An unexpected redirect, rate-limit page, unusually slow load, or any
  other anomalous page state (including a CAPTCHA that didn't clear
  above) — at any point in Steps 4 through 7 — stops the run for this
  candidate immediately.** Report exactly what you saw to the human.
  Never attempt to solve, wait out, silently retry, or route around it.
  This is a hard stop-and-report, not a retry-with-backoff — retrying a
  strange page state automatically is itself the kind of bot-like
  behavior this rule exists to avoid.

## Prerequisites

- Laravel API running locally (`php artisan serve`, default `http://localhost:8000`).
- `AUTO_APPLY_INGEST_TOKEN` readable from this repo's `.env` — send it as
  the `X-Ingest-Token` header on every API call below.
- `claude-in-chrome` connected, with the human already logged into Indeed
  in that browser session (this skill does not log in on their behalf).
- `ERU_VAULT_PATH` readable from `.env`, which `php artisan eru:resolve`
  uses to find the vault root on this machine.
- The `eru` MCP tool (registered at Claude Code user scope, so it's
  available in this repo's session automatically) — used in Step 8 to
  log each successful submission into the Applications log, and in Step 5
  to read/append the Screening answers, the non-fabricated screening
  question answer bank (both named in Paths below).

## Paths

The only place this skill names Eru note paths — the steps below refer to
them by these names. All are vault-relative: Eru reads and writes go
through `eru` MCP tools with these paths, never a filesystem path.

- **Applications log**: `04-Archive/Areas/Career/Job-Applications.md`
- **Screening answers**: `04-Archive/Areas/Career/Screening-QA-Bank.md`
- **Resume templates**: `02-Areas/Career/Resumes/Resume-{variant}.md`.
  Always read resolved, with
  `php artisan eru:resolve 02-Areas/Career/Resumes/Resume-{variant}.md`
  (run from this repo's root), never raw.

## Step 1 — Check today's cap, then fetch the queue

```
GET {APP_URL}/api/auto-apply/candidates/cap-status
Header: X-Ingest-Token: {AUTO_APPLY_INGEST_TOKEN}
```

Returns `{"cap": N, "submitted_today": N, "remaining": N}` (v2 Phase 6).
Tell the human the remaining count up front. If `remaining` is already 0:
say so plainly and stop — don't drive any candidate through Steps 4-6
today, even to "just fill the form and see." Reviewing/rejecting is still
fine at any remaining count, including 0; only the real Indeed submit
step is gated by the cap.

```
GET {APP_URL}/api/auto-apply/candidates?status=ready_for_review
Header: X-Ingest-Token: {AUTO_APPLY_INGEST_TOKEN}
```

Response is wrapped in `{"data": [...]}` (standard Laravel resource
wrapping — see any existing controller in this repo for the convention).

If the list is empty: tell the human there's nothing to review right now
and stop. Do not invent or guess at candidates.

Otherwise, work through the list **one candidate at a time**, in order.
Never batch-present multiple candidates — each one gets its own
presentation and its own decision.

## Step 2 — Present one candidate

For the current candidate, show the human, in conversation:

1. **Posting summary**: company, role, location, work_mode, salary range
   (`salary_min`–`salary_max`), hours_per_week, and `posting_url`.
2. **Match reasoning**: the candidate's `match_reasoning` field verbatim.
3. **Tailored resume vs. base resume**: read `tailored_resume_markdown_path`
   (from the API response) directly — this is the actual Markdown that was
   rendered to the PDF, not the PDF itself. Read the base variant it was
   tailored from: the Resume template for `{resume_variant}` (see Paths),
   resolved with `php artisan eru:resolve`. Compare the tailored Markdown
   against the resolved template's Experience, Projects and Skills
   sections, and note that the tailored resume deliberately omits Header
   and Education. Present a diff-style comparison (what changed, section
   by section) plus `resume_variant_reason` (why this variant was picked
   for this posting) so the human can judge the tailoring, not just
   re-read the whole resume.
   If `eru:resolve` exits 1, report its error, show the raw template
   (read through the `eru` MCP) instead, and flag it as unresolved.

## Step 3 — Decide fit

Evaluate the candidate on your own judgment — no question asked either
way, reject or approve. Use the same checks that used to be reserved for
"clear-cut" cases, plus ordinary judgment on `match_reasoning` and the
tailored-resume diff, the way a careful human reviewer would: does the
posting require a hard skill/technology the candidate has no real
experience with (check the actual tailored resume/portfolio content, not
a guess — e.g. 3+ years of Salesforce/Apex when nothing in the real
background touches Salesforce)? Is it a
senior/lead/staff/principal/manager/director-level role the deterministic
ingest-time filter didn't catch (an older queued candidate, or a title
that slipped past the keyword list)? Is the fit otherwise thin or
mismatched on domain despite passing ingest's automatic filters?

- **Reject**:
  ```
  POST {APP_URL}/api/auto-apply/candidates/{id}/reject
  Header: X-Ingest-Token: {AUTO_APPLY_INGEST_TOKEN}
  ```
  State the one-line reason, move to the next candidate.
- **Approve**: state the one-line reason, continue straight to Step 4. Do
  **not** call the submit API yet — that only happens after a real
  submission actually succeeds (Step 7).

Nothing here solicits a resume edit anymore — if the human wants to
interject with a change mid-run, this is still a live conversation and
they can, but the flow no longer pauses to offer it.

## Step 4 — Confirm this is actually an Indeed Easy Apply posting

Navigate to `posting_url` with claude-in-chrome and read the page.

- If the domain isn't `indeed.com`, or it's an ATS the roadmap put out of
  scope (Workday, Greenhouse, Lever, a company careers page, a job
  aggregator like bebee.com, etc.), or the page has no visible Easy Apply
  entry point: **do not attempt to force it through the flow.** It's
  still a legitimate match, just not one this automated path can submit —
  route it to manual apply instead of leaving it dangling:
  1. ```
     POST {APP_URL}/api/auto-apply/candidates/{id}/skip-external-ats
     Header: X-Ingest-Token: {AUTO_APPLY_INGEST_TOKEN}
     ```
  2. Append one row to the "Needs Manual Apply" table in the
     Applications log (see Paths) — same `eru`
     MCP write pattern Step 8 uses for the Active table. Columns: Role,
     Company, Posting URL (`posting_url`), Salary, Work Mode, Location,
     Date Found (today, `YYYY-MM-DD`), Why Approved (condense
     `match_reasoning` to one short clause, same convention as Step 8's
     Description column).
  3. State one line ("moved to manual-apply — {posting_url}"), move to
     the next candidate. No pause.
- If the posting is no longer live (removed, 404, "no longer accepting
  applications"): tell the human, stop for this candidate, leave it as
  `ready_for_review` (or ask the human whether to reject it as stale — do
  not decide that yourself). This is a factual question about whether the
  posting still exists, not a fit judgment, so it still gets asked.
- CAPTCHAs and other anomalous page states: see "Pacing and anomaly
  handling" above — it applies here and through every step that follows.

## Step 5 — Fill the Easy Apply form

Using claude-in-chrome, open Easy Apply and fill each field from the
candidate's tailored resume / posting context, including uploading
`tailored_resume_path` via the file-upload tool.

**Known open risk, check this early**: the file-upload tool may reject
`tailored_resume_path` if it isn't a path the browser session recognizes
as "shared" with it. If it's rejected: tell the human immediately, don't
retry blindly. Fallback options, in order: (1) ask the human to manually
attach the PDF from that path when prompted, (2) ask the human whether to
copy it into a location the tool does accept. Don't guess which fallback
to use — ask.

**Any custom screening question — anything beyond the standard
name/email/resume/phone fields Indeed itself always asks — check the
answer bank before asking the human.** Read the Screening answers
(see Paths) through the `eru` MCP.

- **Confident match** — this question asks the same real-world fact as a
  bank entry, not just similarly-worded: enter the stored answer,
  rephrased only in wording/format to fit this exact question and field
  type (yes/no toggle, number, free text) — never rephrased in
  substance. Tell the human what was entered as you go; no pause needed.
  **Exception: salary/compensation questions never auto-fill.** Surface
  the stored figure(s) as context and get a quick live confirmation
  first — these are posting-specific (local vs. remote/international,
  currency) and a wrong number has real consequences.
- **No confident match** — a genuinely new question, or you're not sure
  a stored answer actually applies to this posting's context: present
  the exact question text to the human and ask them how to answer it.
  This applies no matter how simple or obviously-answerable the question
  looks ("Are you authorized to work in [location]?", a yes/no toggle, a
  number field) — never guess, ever, regardless of how low-stakes it
  seems. This is a hard rule, not a judgment call left to you in the
  moment.
  - After the human answers: if this is a genuinely recurring type of
    question (visa/work authorization, years of experience,
    availability, English proficiency, notice period, and similar — not
    something tied only to this one posting), append it to the
    Screening answers note via an `eru` MCP write, same pattern as Step
    8's Eru writes, and tell the human it was saved for reuse. No
    permission needed for this — it's a routine Eru vault write, same as
    Step 8.

Once every field is filled and every screening question has either been
answered by the human or filled from a confident bank match (never
guessed), continue straight to Step 6 — no pause here either.

## Step 6 — Submit

Re-check the cap first — time has passed since Step 1, and if this is a
later candidate in the same run, earlier submits in *this* session may
have used up remaining capacity:

```
GET {APP_URL}/api/auto-apply/candidates/cap-status
Header: X-Ingest-Token: {AUTO_APPLY_INGEST_TOKEN}
```

If `remaining` is 0: stop here, before clicking anything. Tell the human
the cap was reached during this session and this candidate's form is
filled but won't be submitted today — leave it for tomorrow rather than
submitting it for real now.

Otherwise, state plainly what is about to happen (company, role, that
this is the real, final Easy Apply submission, not a preview), then click
Submit directly — no live confirmation needed.

## Step 7 — After a real submit

Confirm the submission actually succeeded (a confirmation page/message,
not just "the click didn't error") before calling the backend. Then:

```
POST {APP_URL}/api/auto-apply/candidates/{id}/submit
Header: X-Ingest-Token: {AUTO_APPLY_INGEST_TOKEN}
```

Tell the human this candidate is now `submitted` and a matching
`JobApplication` (status `Applied`) exists in the v1 list view. Move on
to the next candidate in the queue (back to Step 2).

If the submit click appears to fail or the outcome is ambiguous: do not
call the submit API (it would create a `JobApplication` for something
that may not have actually gone through) — tell the human what you saw
and ask how to proceed.

**If the submit API itself still returns 429** at this point (it
shouldn't, in normal use — Steps 1 and 6 already checked `cap-status`
first, so this means the cap was reached by something else in the gap
between that check and this call): the real Easy Apply submission on
Indeed has *already gone through* — the cap only blocks recording it,
which is itself worth flagging to the human as a gap, not silently
absorbed. Tell the human plainly: the application was actually submitted
on Indeed, but hit today's cap and could not be recorded as a
`JobApplication` — they may want to add it manually. Then **stop the
queue for the rest of today** — do not attempt further candidates'
submits once the cap is hit, even if more remain `ready_for_review`.
Reviewing/rejecting remaining candidates is
still fine; only the submit step is capped.

## Step 8 — Log the application to Eru

Only after the submit API call in Step 7 actually succeeded (a real
`JobApplication` now exists) — never before. This step is best-effort
bookkeeping, not part of the real transaction: if any part of it fails,
tell the human plainly and move on to the next candidate. Never treat a
failure here as a reason to doubt or redo the real submission that
already happened.

1. Read the Applications log (see Paths) through the `eru` MCP.
2. Build one new row for the **Active** table from this candidate /
   the `JobApplication` just created:

   | Eru column | Source | Notes |
   |---|---|---|
   | Role | `role` | as-is |
   | Company | `company` | plain text, no wikilink — auto-applied candidates don't get a per-posting Eru detail note (that only happens later if the posting progresses to interview/red-flag) |
   | Status | — | always `applied` |
   | Salary | `salary_min`/`salary_max` | `₱{min}–{max}/mo` if both present; `Not stated` if either is null |
   | Work Mode | `work_mode` | map: `onsite`→`On-site`, `remote`→`WFH`, `hybrid`→`Hybrid` |
   | Location | `location` | as-is |
   | Date Applied | — | today's date (`YYYY-MM-DD`), Asia/Manila |
   | Source | — | always `Indeed` (Step 4 already restricts this automated path to indeed.com) |
   | Description | candidate's `match_reasoning` | condense to one short clause (~8-12 words, matching the table's existing style) — summarize, don't paste the full reasoning verbatim |

3. Insert the row as the **last** row of the Active table (keeps the
   file's existing chronological-ascending order) and update the
   `### Active (N)` heading to the new row count.
4. Apply the edit with an `eru` MCP write op — `str_replace_in_note`
   against the current heading + last-row text is usually cleanest;
   fall back to `write_note` if the file's shape doesn't match what was
   just read. This is a routine Eru vault write; no permission prompt
   needed.
5. Tell the human it's logged (or, on failure, exactly what went wrong)
   before moving to the next candidate in the queue.
