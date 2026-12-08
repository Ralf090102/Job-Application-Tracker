# 02 eval

1. **Claude-runs:** `php artisan test --filter=ResumeTailoringService` passes on the rewritten fixture vault. It asserts:
   - Summaries come from `## Summary`, and a separate test covers the `## Goal` fallback.
   - The `tailor()` resume argument (SOURCE 1) has no `![[`, no Summary or Related text, no Skills, no reference-only block, and no paragraph trailing an entry's bullets. An SD-shaped fixture keeps its `### Projects` heading after the trim.
   - The `tailor()` portfolio argument (SOURCE 2) starts with `## Contact`, contains the fixture contact email, contains a `Framing:` line for a named project, and excludes a project the resume never names.
   - A `Paper-grade` paragraph in the fixture Profile-Projects is absent from both arguments.
   - The spliced Skills keeps a `### Certifications and Honors` block from an SD fixture verbatim, without the redundant embedded heading directly under it.
   - A fixture template with a broken embed leaves the candidate `matched`, `tailor()` is never called, and a warning containing the exception message is logged.
   - Every existing regression test still passes: reference-only stripping, sanitize, and the Experience/Projects dedupe.
2. **Claude-runs:** the full suite (`php artisan test`) is green, apart from `AutoApplyIngestTest::test_hybrid_criteria_work_mode_does_not_reject_every_posting`. That test calls the real Ollama matcher unmocked, so it fails on any machine without Ollama, and it failed in the Mac baseline before v3.
3. **Claude-runs:** `JAT_LIVE_ERU_VAULT=/Users/ralfhernandez/GitHub/Eru php artisan test --group=live` passes for SD, PE and PE2. It asserts:
   - Neither captured argument contains `![[`.
   - SOURCE 2's Contact block contains `Ralf Wadee L. Hernandez` and the Gmail address from Profile.
   - `Paper-grade` is absent from both arguments.
   - The spliced Skills is non-empty.
   - SOURCE 1 contains `Anito-3DBenchmark`.
   
   The test prints, or writes to `storage/logs`, SOURCE 1 and SOURCE 2 for one variant so the coordinator can read them.
4. **Claude-runs:** two broken variants, each shown failing once:
   - the SOURCE 1 trailing-prose trim disabled, which fails the trailing-paragraph assertion;
   - the SOURCE 2 `Framing:`-only filter disabled, which fails the `Paper-grade` assertion on SOURCE 2.

**Done when** 1–3 pass on the merged tree and 4 has been shown.
