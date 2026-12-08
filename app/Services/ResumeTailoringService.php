<?php

namespace App\Services;

use App\Contracts\PdfRenderer;
use App\Contracts\ResumeTailor;
use App\Enums\AutoApplyCandidateStatus;
use App\Models\AutoApplyCandidate;
use App\Services\Eru\EruNoteResolver;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Orchestrates Phase 3: pick a resume variant, tailor it against a
 * candidate's posting, render it to PDF via Proteus. Reads source material
 * from the Eru vault (ERU_VAULT_PATH) — never writes back to it; output
 * goes to this project's own storage
 * (storage/app/private/auto-apply/{candidate_id}/), never the canonical
 * Eru resumes (JAT-Roadmap-AutoApply.md Phase 3).
 *
 * Deliberately never throws — a tailoring or render failure just leaves
 * the candidate at whatever status it reached (matched/tweaked), logged,
 * rather than aborting the ingest batch it's called from. Both catch
 * blocks below are deliberately broad (bare Throwable) to actually
 * guarantee that: a narrower catch previously let a Storage/DB failure
 * escape uncaught, contradicting this exact promise (found via
 * /bug-sweep 2026-09-04).
 */
class ResumeTailoringService
{
    /**
     * Known resume variants: key => vault-relative path, under
     * 02-Areas/Career/Resumes/ in the Eru vault. Each note is a template
     * of `![[Profile#Entry]]` embeds, expanded by EruNoteResolver before
     * use. Its own "## Summary" section (older notes: "## Goal") is the
     * short summary for variant selection — see extractSummary().
     */
    private const VARIANTS = [
        'SD' => 'Resume-SD.md',
        'PE' => 'Resume-PE.md',
        'PE2' => 'Resume-PE2.md',
    ];

    private const RESUMES_DIR = '02-Areas/Career/Resumes/';

    // Project write-ups (SOURCE 2's projects) and the facts note whose
    // Contact section is SOURCE 2's header.
    private const PORTFOLIO_PATH = '02-Areas/Career/Profile-Projects.md';

    private const PROFILE_PATH = '02-Areas/Career/Profile.md';

    public function __construct(
        private ResumeTailor $tailor,
        private PdfRenderer $renderer,
    ) {}

    public function process(AutoApplyCandidate $candidate): void
    {
        $vaultPath = config('services.eru.vault_path');

        if (! $vaultPath) {
            Log::warning('Resume tailoring skipped: ERU_VAULT_PATH is not configured.');

            return;
        }

        try {
            $variantSummaries = $this->loadVariantSummaries($vaultPath);
            $selection = $this->tailor->selectVariant(
                $candidate->role,
                $candidate->company,
                $candidate->posting_text ?? '',
                $variantSummaries,
            );

            // The resume notes are templates of embeds, so the raw note
            // would hand the LLM `![[...]]` lines instead of resume
            // content. Resolve first. A broken embed throws and lands in
            // the catch below: a half-resolved template reaching the LLM
            // is how fabricated resumes happened before (v3 plan).
            $resolver = new EruNoteResolver($vaultPath);
            $resolvedResume = $resolver->resolve(self::RESUMES_DIR.self::VARIANTS[$selection['variant']]);

            // Trimmed, not the full resolved note — a real live test measured
            // the full-note prompt (~9k tokens) failing to complete even at
            // a 10-minute timeout on local CPU inference. Cutting to just
            // the actual resume content (Experience/Projects/Skills, no
            // Summary/Related noise) and only the portfolio sections for
            // projects the resume already names cuts the prompt to a
            // fraction of that size — also removes the risk of the model
            // picking up meta-commentary as if it were resume content.
            $resumeSections = $this->extractCoreResumeSections($resolvedResume);

            // Skills is handled separately from the LLM call entirely — a
            // real live test produced fabricated skills (Azure, Angular,
            // Power Automate, GraphQL/Relay — none present in either
            // source) that the model had pulled from the target posting's
            // own requirements rather than the candidate's actual skills.
            // Experience/Projects, by contrast, were fully truthful in that
            // same test — a bounded "select from these existing bullets"
            // task, not open-ended like writing a skills line. So: only
            // Experience/Projects go through the LLM; Skills is spliced in
            // afterward verbatim, straight from the source, no generation.
            [$experienceAndProjects, $skillsSection] = $this->splitOffSkills($resumeSections);

            // After the Skills split on purpose: the trim treats a "###"
            // heading as the end of an entry, and must never touch the
            // verbatim Skills/Certifications block.
            $experienceAndProjects = $this->trimTrailingProse($experienceAndProjects);

            // SOURCE 2 is matched against the trimmed text, so a project
            // named only in dropped prose doesn't pull its block in.
            $portfolioMarkdown = $this->buildPortfolioContext(
                $resolver,
                $this->readVaultFile($vaultPath, self::PORTFOLIO_PATH),
                $experienceAndProjects,
            );

            $tailoredExperienceAndProjects = $this->sanitizeTailoredOutput($this->tailor->tailor(
                $candidate->role,
                $candidate->company,
                $candidate->posting_text ?? '',
                $experienceAndProjects,
                $portfolioMarkdown,
            ));

            $tailored = trim($tailoredExperienceAndProjects)."\n\n".$skillsSection;

            $mdRelativePath = "auto-apply/{$candidate->id}/resume.md";
            Storage::disk('local')->put($mdRelativePath, $tailored);

            $candidate->update([
                'resume_variant' => $selection['variant'],
                'resume_variant_reason' => $selection['reason'],
                'status' => AutoApplyCandidateStatus::Tweaked,
            ]);
        } catch (Throwable $e) {
            // Bare Throwable, deliberately — see class docblock. Storage
            // writes (Flysystem 3.x throws UnableToWriteFile, not a bool
            // return) and ->update() (QueryException) previously sat
            // outside this catch, so a failure here could still 500 the
            // whole ingest batch despite the "never throws" promise.
            Log::warning('Resume tailoring failed', ['candidate_id' => $candidate->id, 'error' => $e->getMessage()]);

            return;
        }

        $mdAbsolutePath = Storage::disk('local')->path($mdRelativePath);
        $pdfAbsolutePath = Storage::disk('local')->path("auto-apply/{$candidate->id}/resume.pdf");

        try {
            $this->renderer->render($mdAbsolutePath, $pdfAbsolutePath);

            $candidate->update([
                'tailored_resume_path' => $pdfAbsolutePath,
                'status' => AutoApplyCandidateStatus::ReadyForReview,
            ]);
        } catch (Throwable $e) {
            Log::warning('Resume PDF render failed', ['candidate_id' => $candidate->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @return array<string, string> variant key => its note's "## Summary" section text
     */
    private function loadVariantSummaries(string $vaultPath): array
    {
        $summaries = [];

        foreach (self::VARIANTS as $key => $filename) {
            // Read raw, not resolved: the summary is the note's own
            // wording, and resolving would pull in every embedded entry.
            $content = $this->readVaultFile($vaultPath, self::RESUMES_DIR.$filename);
            $summaries[$key] = $this->extractSummary($content) ?? "Resume variant {$key}.";
        }

        return $summaries;
    }

    /**
     * Pulls just the "## Summary" section (older notes: "## Goal") out of a
     * resume note — each note states its own target audience there in a
     * clean single paragraph, unlike the rest of the note. Keeps the
     * variant-selection prompt small and clean. Anchored to a line start
     * and exactly two hashes so a nested "### Summary" isn't mistaken for
     * the note's own.
     */
    private function extractSummary(string $noteContent): ?string
    {
        foreach (['Summary', 'Goal'] as $heading) {
            if (preg_match('/^##[ \t]+'.$heading.'[ \t]*\n(.*?)(?=\n##[ \t]|\z)/ms', $noteContent, $matches) && trim($matches[1]) !== '') {
                return trim($matches[1]);
            }
        }

        return null;
    }

    /**
     * Cuts a resolved resume note down to its "### Experience" through
     * Skills block — the actual resume content — dropping everything before
     * it (Summary, Header, Education) and after it (Open questions/TODO,
     * Related). Cut/kept annotations for individual bullets (e.g. "cut
     * from the final 1-page PDF") live inline within this block itself, so
     * they're preserved — only the surrounding planning-note scaffolding is
     * removed. Reference-only sub-entries are then stripped separately —
     * see stripReferenceOnlyBlocks().
     */
    private function extractCoreResumeSections(string $noteContent): string
    {
        if (preg_match('/^###\s*Experience.*?(?=\n##\s*(?:Open questions|Related)|\z)/ims', $noteContent, $matches)) {
            return $this->stripReferenceOnlyBlocks(trim($matches[0]));
        }

        // Fallback: the expected heading structure wasn't found — send the
        // whole note rather than silently sending nothing to the LLM. Logged
        // (not silent) because this safety trim exists specifically to keep
        // private Status/TODO notes out of the outbound LLM call and the
        // prompt under the timeout threshold measured in process() — if a
        // resume note's headings ever drift and this fallback engages, that
        // protection has quietly stopped working (found via /bug-sweep
        // 2026-09-04).
        Log::warning('Resume tailoring: expected heading structure not found, sending untrimmed note to the LLM.');

        return $this->stripReferenceOnlyBlocks($noteContent);
    }

    /**
     * Drops any heading-level sub-entry whose own heading line is marked as
     * reference-only (e.g. "(reference — merged above)", "kept here for
     * reference/future re-tailoring") — background material for interview
     * prep that the source note's own annotations say was never part of
     * what actually shipped. The tailoring prompt already tells the model
     * to ignore these ("Never use anything explicitly marked cut, dropped,
     * deferred, or superseded" / "kept here for reference only"), but a
     * real live run (2026-09-10 smoke test, candidate #33) showed the local
     * model doesn't reliably honor that: it copied the GGCN and GABAY
     * "(reference — merged above)" sub-entries into the output verbatim,
     * on top of the correctly-merged entry already covering them, and would
     * have done the same for the cut Orion project. Same pattern as the
     * Skills-splice and Contact-section fixes elsewhere in this file: don't
     * trust the model to reliably follow a subtle exclusion rule when a
     * deterministic filter can guarantee it before the content ever reaches
     * the prompt.
     */
    private function stripReferenceOnlyBlocks(string $sections): string
    {
        return trim(preg_replace('/\n#{2,6}[^\n]*\breference\b[^\n]*\n.*?(?=\n#{1,6}\s|\z)/is', '', "\n{$sections}"));
    }

    /**
     * Drops the prose that trails an entry's bullet list (SOURCE 1). Entries
     * in Profile carry resume-policy material after their bullets, such as
     * a team-detail paragraph; the Career rule is not to mix that into a
     * resume. The prompt can't be trusted to leave it out, the same
     * lesson as stripReferenceOnlyBlocks(), so a deterministic filter
     * removes it before the LLM sees it.
     *
     * An entry is a "####" (or deeper) heading plus every line up to the
     * next heading of level 4 or higher, so a "### Projects" line always
     * ends the entry before it. Within an entry, non-blank lines after the
     * last top-level bullet and its indented continuation lines are
     * dropped. Headings are never dropped, and an entry with no bullets or
     * text before the first entry is left alone.
     */
    private function trimTrailingProse(string $sections): string
    {
        $lines = explode("\n", $sections);
        $drop = [];
        $entryStart = null;

        $closeEntry = function (int $end) use (&$entryStart, &$lines, &$drop): void {
            if ($entryStart === null) {
                return;
            }

            $lastBulletEnd = null;
            for ($i = $entryStart + 1; $i < $end; $i++) {
                if (str_starts_with($lines[$i], '- ')) {
                    $lastBulletEnd = $i;
                    while ($i + 1 < $end && preg_match('/^ {2,}\S/', $lines[$i + 1])) {
                        $i++;
                        $lastBulletEnd = $i;
                    }
                }
            }

            if ($lastBulletEnd !== null) {
                for ($i = $lastBulletEnd + 1; $i < $end; $i++) {
                    if (trim($lines[$i]) !== '' && ! preg_match('/^#{1,6}\s/', $lines[$i])) {
                        $drop[$i] = true;
                    }
                }
            }

            $entryStart = null;
        };

        foreach ($lines as $i => $line) {
            if (! preg_match('/^(#{1,6})\s/', $line, $m)) {
                continue;
            }

            if (strlen($m[1]) <= 4) {
                $closeEntry($i);
            }
            if ($entryStart === null && strlen($m[1]) >= 4) {
                $entryStart = $i;
            }
        }
        $closeEntry(count($lines));

        $kept = array_filter($lines, fn ($i) => ! isset($drop[$i]), ARRAY_FILTER_USE_KEY);

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)));
    }

    /**
     * Builds SOURCE 2: the Contact section from Profile, then the project
     * blocks from Profile-Projects that the (trimmed) resume text names.
     * Profile-Projects is parsed raw, never resolved, because it is the
     * source the template embeds from. Each kept block is re-emitted as its
     * heading, intro, bullets and "Framing:" paragraphs only. Every other
     * paragraph (notably "Paper-grade numbers") is dropped: the Career
     * rule says not to mix a paper's numbers into a resume, and a model
     * handed them will use them. Same deterministic-filter reasoning as
     * stripReferenceOnlyBlocks().
     *
     * With no matching project, SOURCE 2 is the Contact block alone,
     * never the whole file: the whole file is how the paper-grade numbers
     * would get in.
     */
    private function buildPortfolioContext(EruNoteResolver $resolver, string $projectsNote, string $resumeSections): string
    {
        $parts = ["## Contact\n\n".$resolver->section(self::PROFILE_PATH, 'Contact')];

        $blocks = [];
        $current = null;
        foreach (explode("\n", str_replace("\r\n", "\n", $projectsNote)) as $line) {
            if (preg_match('/^###[ \t]+(.+?)[ \t]*$/', $line, $m)) {
                $current = count($blocks);
                $blocks[$current] = ['name' => $m[1], 'body' => []];

                continue;
            }
            if (preg_match('/^##[ \t]/', $line)) {
                $current = null;

                continue;
            }
            if ($current !== null) {
                $blocks[$current]['body'][] = $line;
            }
        }

        foreach ($blocks as $block) {
            // Same substring rule as v2: a short name that appears inside
            // another entry's text gets included too.
            if (stripos($resumeSections, $block['name']) === false) {
                continue;
            }

            $parts[] = trim("### {$block['name']}\n".$this->filterProjectBody($block['body']));
        }

        return implode("\n\n", $parts);
    }

    /**
     * Keeps a project block's intro (lines before its first top-level
     * bullet), its bullets with continuation lines, and any paragraph
     * starting "Framing:"; drops every other paragraph.
     *
     * @param  list<string>  $body
     */
    private function filterProjectBody(array $body): string
    {
        $firstBullet = null;
        foreach ($body as $i => $line) {
            if (str_starts_with($line, '- ')) {
                $firstBullet = $i;
                break;
            }
        }

        $out = array_slice($body, 0, $firstBullet ?? count($body));

        if ($firstBullet !== null) {
            $keep = true;
            $previousBlank = false;

            foreach (array_slice($body, $firstBullet) as $line) {
                if (trim($line) === '') {
                    $out[] = '';
                    $previousBlank = true;

                    continue;
                }

                if (str_starts_with($line, '- ')) {
                    $keep = true;
                } elseif ($previousBlank && ! preg_match('/^ {2,}\S/', $line)) {
                    $keep = str_starts_with($line, 'Framing:');
                }
                $previousBlank = false;

                if ($keep) {
                    $out[] = $line;
                }
            }
        }

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)));
    }

    /**
     * Defensive post-processing on the model's raw Experience/Projects
     * output. The prompt tells the model to "Stop after Projects" and never
     * write a Skills section itself (Skills is spliced in separately,
     * verbatim — see splitOffSkills()), but a real live run (2026-09-10
     * smoke test, candidate #33 re-tailoring) showed it doesn't reliably
     * stop there: it wrapped its output in a markdown code fence, then
     * appended its own fabricated "## Skills" section after the closing
     * fence — inventing skills lifted from the target posting's own
     * wording ("React Native", "Generative AI tools") rather than the
     * candidate's real skills. Same fabrication class Phase 3's original
     * Skills-splice fix was built to prevent, just recurring past a
     * different instruction ("stop here") instead of "don't invent
     * skills". Two independent deterministic trims, not another prompt
     * tweak: unwrap a code fence if present (drops anything outside it),
     * then hard-truncate at the first "## Skills" heading the model
     * produces on its own, if either survives.
     */
    private function sanitizeTailoredOutput(string $output): string
    {
        if (preg_match('/```(?:markdown)?\s*\n(.*?)\n```/is', $output, $matches)) {
            $output = $matches[1];
        }

        $output = preg_replace('/\n##\s*Skills\b.*\z/is', '', $output);

        return $this->dedupeExperienceAgainstProjects(trim($output));
    }

    /**
     * Drops any Experience entry whose heading also appears under Projects,
     * keeping the Projects copy only. The prompt explicitly says an entry
     * belongs in only one of the two sections and that a self-directed
     * project is never paid work, but a real live run (2026-09-10 smoke
     * test, candidate #33) showed the model still duplicated "Job
     * Application Tracker" into both — plausibly padding a thin Experience
     * section once posting-relevance filtering left it short. Experience is
     * the side that gets dropped on a match: it's the stronger claim (paid
     * work vs. a personal project), so it's the one worth being wrong about
     * removing rather than keeping.
     */
    private function dedupeExperienceAgainstProjects(string $output): string
    {
        if (! preg_match('/\n(##\s*Projects\b.*)\z/is', $output, $split, PREG_OFFSET_CAPTURE)) {
            return $output;
        }

        $experiencePart = substr($output, 0, $split[1][1]);
        $projectsPart = $split[1][0];

        preg_match_all('/^####\s+(.+)$/m', $projectsPart, $projectHeadings);
        $projectNames = array_map($this->headingCoreName(...), $projectHeadings[1]);

        $experiencePart = preg_replace_callback(
            '/\n####[ \t]+([^\n]+)\n(?:(?!\n#{2,4}[ \t])[\s\S])*/i',
            fn ($block) => in_array($this->headingCoreName($block[1]), $projectNames, true) ? '' : $block[0],
            $experiencePart,
        );

        return rtrim($experiencePart)."\n\n".trim($projectsPart);
    }

    /**
     * A heading's name with any trailing date/annotation dropped — e.g.
     * "Job Application Tracker (Aug 2026)" and "Job Application Tracker"
     * both reduce to "job application tracker" — so a duplicate is caught
     * even when the model appends slightly different framing per section.
     */
    private function headingCoreName(string $heading): string
    {
        return strtolower(trim(preg_split('/\s*[—(]/u', trim($heading))[0]));
    }

    /**
     * Splits the trimmed resume sections (Experience + Projects + Skills)
     * into the LLM-facing part (Experience + Projects only) and the Skills
     * block, kept verbatim — see the fabrication finding in process().
     * The split is at the first "##" or "###" Skills heading (the templates
     * use "###"), and the spliced block runs to the end of the core text, so
     * for SD it carries "### Certifications and Honors" too.
     *
     * @return array{0: string, 1: string} [experienceAndProjects, skillsSection]
     */
    private function splitOffSkills(string $resumeSections): array
    {
        if (preg_match('/(?:^|\n)(#{2,3}[ \t]*Skills\b.*)\z/is', $resumeSections, $matches, PREG_OFFSET_CAPTURE)) {
            $skills = $this->dropRedundantHeadings(trim($matches[1][0]));
            $rest = trim(substr($resumeSections, 0, $matches[1][1]));

            return [$rest, $skills];
        }

        // No Skills header found — nothing to split off or append.
        return [$resumeSections, ''];
    }

    /**
     * Drops a heading line that directly follows another heading (only
     * blank lines between). An embed expands to its own heading, so
     * "### Certifications and Honors" embedding Profile's "Awards" comes
     * out as a second, redundant "#### Awards" right under it.
     */
    private function dropRedundantHeadings(string $block): string
    {
        $out = [];
        $previousWasHeading = false;

        foreach (explode("\n", $block) as $line) {
            if (trim($line) === '') {
                $out[] = $line;

                continue;
            }

            $isHeading = (bool) preg_match('/^#{1,6}\s/', $line);
            if (! ($isHeading && $previousWasHeading)) {
                $out[] = $line;
            }
            $previousWasHeading = $isHeading;
        }

        return implode("\n", $out);
    }

    private function readVaultFile(string $vaultPath, string $relativePath): string
    {
        $path = rtrim($vaultPath, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

        if (! is_file($path)) {
            throw new RuntimeException("Eru vault file not found: {$path}");
        }

        return file_get_contents($path);
    }
}
