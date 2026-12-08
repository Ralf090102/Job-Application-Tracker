# Backlog

- Education section in the tailored resume: v2 never included it and v3 is a repoint only.
- Bare-name embed resolution (`![[Profile#X]]` without a path) in `EruNoteResolver`: no template uses it today.
- Carried from Eru's JAT note (Someday): deployment; an agentic red-flag check with a `search_company_reviews` tool; Ollama/JSearch retry and backoff plus `OllamaClient`/`ProteusPdfRenderer` tests; Telegram notifications and multiple search profiles.
- SOURCE 2 leaks vault-internal detail: Lex's intro carries ``writeup `Eru-Files/Papers/…pdf` `` and "Private repo", which the LLM could copy onto a resume. Strip backticked `Eru-Files/` paths from SOURCE 2 intros (critic, 2026-12-08).
- The spliced-block heading-drop in 02 drops any heading directly after another one. Today only `### Certifications and Honors` → `#### Awards` triggers it; narrow the rule if a template ever nests a real subheading under Skills.
