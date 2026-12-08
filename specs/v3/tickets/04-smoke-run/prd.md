# 04: Smoke run on the real setup

## Behaviour
Run the shipped code the way an installed copy would, against the live vault, and read the results.

On this Mac (Claude-runs):
1. Run `composer install` and `php artisan test` (the full suite), with the known Ollama flake named.
2. Run `eru:resolve` on all three templates. Read each output and confirm it reads as a resume, not a template.
3. Run the 02 live group (`JAT_LIVE_ERU_VAULT=... php artisan test --group=live`). Read the dumped SOURCE 1 and SOURCE 2 for one variant end to end, and confirm every fact traces to `Profile` or `Profile-Projects`.
4. Run the `/jat-auto-apply` preflight's Eru checks (03 check 5).

On Windows (User-checks; there is no Ollama or Proteus on the Mac):
5. Run `php artisan queue:restart`, then re-run tailoring on one existing `matched` or `ready_for_review` candidate. The status should reach `ready_for_review`. Skim the PDF.

## Non-goals
A real Indeed submission.

## May touch
Nothing in the repo.

## Depends on
01, 02, 03, 03-vault.
