<?php

namespace Tests\Feature;

use App\Contracts\PdfRenderer;
use App\Contracts\ResumeTailor;
use App\Enums\AutoApplyCandidateStatus;
use App\Exceptions\PdfRenderException;
use App\Exceptions\ResumeTailoringException;
use App\Models\AutoApplyCandidate;
use App\Services\Eru\EruNoteResolver;
use App\Services\ResumeTailoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResumeTailoringServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Isolated fake disk per test — without this, files written by one
        // test (and their real absolute paths) leak into the next, since
        // RefreshDatabase resets the DB but not the filesystem.
        Storage::fake('local');
    }

    private function useFixtureVault(): void
    {
        config(['services.eru.vault_path' => base_path('tests/Fixtures/eru-vault')]);
    }

    private function candidate(array $overrides = []): AutoApplyCandidate
    {
        return AutoApplyCandidate::factory()->create(array_merge([
            'company' => 'Acme Corp',
            'role' => 'Backend Developer',
            'posting_text' => 'Backend Developer role, PHP/Laravel.',
            'status' => AutoApplyCandidateStatus::Matched,
            // The factory's default is faker->optional()->filePath(), which
            // occasionally generates a real random path — pin to null so
            // "tailored_resume_path stayed unset" assertions aren't flaky.
            'tailored_resume_path' => null,
        ], $overrides));
    }

    public function test_does_nothing_when_vault_path_is_not_configured(): void
    {
        config(['services.eru.vault_path' => null]);

        $this->mock(ResumeTailor::class, function ($mock) {
            $mock->shouldNotReceive('selectVariant');
            $mock->shouldNotReceive('tailor');
        });

        $candidate = $this->candidate();

        app(ResumeTailoringService::class)->process($candidate);

        $this->assertSame(AutoApplyCandidateStatus::Matched, $candidate->fresh()->status);
    }

    public function test_selects_a_variant_tailors_and_renders_to_ready_for_review(): void
    {
        $this->useFixtureVault();

        $this->mock(ResumeTailor::class, function ($mock) {
            $mock->shouldReceive('selectVariant')
                ->once()
                ->withArgs(function ($role, $company, $postingText, $summaries) {
                    return $role === 'Backend Developer'
                        && $company === 'Acme Corp'
                        && array_keys($summaries) === ['SD', 'PE', 'PE2']
                        // Pulled from the fixture note's own "## Goal" section.
                        && str_contains($summaries['SD'], 'Software Development / Software Engineer roles');
                })
                ->andReturn(['variant' => 'SD', 'reason' => 'Best general full-stack fit.']);

            $mock->shouldReceive('tailor')
                ->once()
                ->withArgs(function ($role, $company, $postingText, $experienceAndProjects, $portfolioMarkdown) {
                    return str_contains($portfolioMarkdown, 'test@example.com')
                        // Summary/Related meta-commentary is gone, and the
                        // template's embeds arrive already expanded...
                        && ! str_contains($experienceAndProjects, 'Summary text must never')
                        && ! str_contains($experienceAndProjects, 'must never leak')
                        && ! str_contains($experienceAndProjects, '![[')
                        // ...Skills trimmed off entirely (spliced in
                        // verbatim afterward instead — see splitOffSkills)...
                        && ! str_contains($experienceAndProjects, 'Full-Stack Development')
                        // ...and anything marked reference-only is stripped
                        // deterministically before the LLM ever sees it — see
                        // stripReferenceOnlyBlocks(). Previously this content
                        // survived extraction and relied on the model to
                        // exclude it per the prompt's own instructions; a
                        // real live run (2026-09-10 smoke test) showed a
                        // local model doesn't reliably honor that.
                        && ! str_contains($experienceAndProjects, 'Cut Project')
                        // ...but the actual current content survives.
                        && str_contains($experienceAndProjects, 'WiQAS');
                })
                ->andReturn("# Test Candidate\ntest@example.com\n\n## Experience\n- Built things.\n\n## Projects\n- Shipped things.");
        });

        $this->mock(PdfRenderer::class, function ($mock) {
            $mock->shouldReceive('render')->once();
        });

        $candidate = $this->candidate();

        app(ResumeTailoringService::class)->process($candidate);

        $fresh = $candidate->fresh();
        $this->assertSame(AutoApplyCandidateStatus::ReadyForReview, $fresh->status);
        $this->assertSame('SD', $fresh->resume_variant);
        $this->assertSame('Best general full-stack fit.', $fresh->resume_variant_reason);
        $this->assertNotNull($fresh->tailored_resume_path);

        $saved = Storage::disk('local')->get("auto-apply/{$candidate->id}/resume.md");
        Storage::disk('local')->assertExists("auto-apply/{$candidate->id}/resume.md");
        $this->assertStringContainsString('## Experience', $saved);
        // The Skills section wasn't part of the mocked tailor() return —
        // it must have come from the verbatim splice, straight from the
        // fixture's own Skills line.
        $this->assertStringContainsString('## Skills', $saved);
        $this->assertStringContainsString('PHP (Laravel), React, Python', $saved);
    }

    public function test_leaves_candidate_at_matched_when_the_llm_call_fails(): void
    {
        $this->useFixtureVault();

        $this->mock(ResumeTailor::class, function ($mock) {
            $mock->shouldReceive('selectVariant')->once()->andThrow(
                new ResumeTailoringException("Couldn't reach Ollama.")
            );
        });

        $this->mock(PdfRenderer::class, function ($mock) {
            $mock->shouldNotReceive('render');
        });

        $candidate = $this->candidate();

        app(ResumeTailoringService::class)->process($candidate);

        $fresh = $candidate->fresh();
        $this->assertSame(AutoApplyCandidateStatus::Matched, $fresh->status);
        $this->assertNull($fresh->tailored_resume_path);
        Storage::disk('local')->assertMissing("auto-apply/{$candidate->id}/resume.md");
    }

    public function test_leaves_candidate_at_tweaked_when_pdf_render_fails(): void
    {
        $this->useFixtureVault();

        $this->mock(ResumeTailor::class, function ($mock) {
            $mock->shouldReceive('selectVariant')->once()->andReturn(['variant' => 'PE', 'reason' => 'Fits.']);
            $mock->shouldReceive('tailor')->once()->andReturn('# Resume content');
        });

        $this->mock(PdfRenderer::class, function ($mock) {
            $mock->shouldReceive('render')->once()->andThrow(
                new PdfRenderException('Proteus is not installed.')
            );
        });

        $candidate = $this->candidate();

        app(ResumeTailoringService::class)->process($candidate);

        $fresh = $candidate->fresh();
        $this->assertSame(AutoApplyCandidateStatus::Tweaked, $fresh->status);
        $this->assertSame('PE', $fresh->resume_variant);
        $this->assertNull($fresh->tailored_resume_path);
    }

    public function test_logs_a_warning_when_resume_heading_structure_is_not_found(): void
    {
        // Regression: this fallback used to be silent, so the safety trim
        // (private Status/TODO notes stripped, prompt kept under the
        // measured timeout threshold) could quietly stop working with no
        // signal that it had (/bug-sweep 2026-09-04).
        Log::shouldReceive('warning')
            ->once()
            ->with(\Mockery::pattern('/expected heading structure not found/'));

        $service = app(ResumeTailoringService::class);
        $method = new \ReflectionMethod($service, 'extractCoreResumeSections');
        $method->setAccessible(true);

        $malformed = "# Just a title\n\nNo matching headings here at all.";
        $result = $method->invoke($service, $malformed);

        // Still falls back to sending the whole note, just no longer silently.
        $this->assertSame($malformed, $result);
    }

    public function test_strips_reference_only_blocks_regardless_of_heading_level(): void
    {
        // Regression for the 2026-09-10 smoke-test finding: a real tailored
        // resume (candidate #33) shipped two nonprofit-site entries twice
        // (once correctly merged, once again from a "(reference — merged
        // above)" sub-entry) because extraction sent both to the LLM and
        // trusted it to exclude the second per the prompt's own
        // instructions — it didn't. Covers a "###"-level heading too, not
        // just "####", since the real bug involved both levels.
        $note = <<<'MD'
            ### Experience

            #### Kept Entry
            - This one has no reference marker and must survive.

            #### Old Entry (Private Repo) *(reference — merged above)*
            - This one must never reach the LLM.

            ### Projects

            ### Also Cut *(kept here for reference/future re-tailoring)*
            - A "###"-level reference block must be stripped too.

            #### Still Kept
            - This one comes after a stripped block and must survive.

            ## Open questions / TODO
            - [ ] Must never leak either.
            MD;

        $service = app(ResumeTailoringService::class);
        $method = new \ReflectionMethod($service, 'extractCoreResumeSections');
        $method->setAccessible(true);

        $result = $method->invoke($service, $note);

        $this->assertStringContainsString('Kept Entry', $result);
        $this->assertStringContainsString('Still Kept', $result);
        $this->assertStringNotContainsString('Old Entry', $result);
        $this->assertStringNotContainsString('Also Cut', $result);
        $this->assertStringNotContainsString('Open questions', $result);
    }

    public function test_sanitizes_a_fenced_response_with_a_fabricated_trailing_skills_section(): void
    {
        // Regression for the 2026-09-10 smoke-test finding: a real
        // re-tailoring run (candidate #33) wrapped its output in a code
        // fence, then appended its own fabricated "## Skills" section
        // after the closing fence with skills lifted from the posting's
        // own wording rather than the candidate's real ones. Both must be
        // dropped — the real Skills section is spliced in separately by
        // the caller, verbatim from the source, never from the model.
        $llmOutput = <<<'MD'
            ```
            # Test Candidate
            test@example.com

            ## Experience
            - Built things.

            ## Projects
            - Shipped things.
            ```
            The skills section is:

            ## Skills
            - React Native
            - Generative AI tools
            MD;

        $service = app(ResumeTailoringService::class);
        $method = new \ReflectionMethod($service, 'sanitizeTailoredOutput');
        $method->setAccessible(true);

        $result = $method->invoke($service, $llmOutput);

        $this->assertStringContainsString('## Experience', $result);
        $this->assertStringContainsString('## Projects', $result);
        $this->assertStringNotContainsString('```', $result);
        $this->assertStringNotContainsString('React Native', $result);
        $this->assertStringNotContainsString('Generative AI tools', $result);
        $this->assertStringNotContainsString('The skills section is', $result);
    }

    public function test_sanitize_is_a_no_op_on_a_well_formed_response(): void
    {
        $service = app(ResumeTailoringService::class);
        $method = new \ReflectionMethod($service, 'sanitizeTailoredOutput');
        $method->setAccessible(true);

        $wellFormed = "# Test Candidate\ntest@example.com\n\n## Experience\n- Built things.\n\n## Projects\n- Shipped things.";

        $this->assertSame($wellFormed, $method->invoke($service, $wellFormed));
    }

    public function test_drops_an_entry_duplicated_into_experience_from_projects(): void
    {
        // Regression for the 2026-09-10 smoke-test finding: a real
        // re-tailoring run (candidate #33) duplicated "Job Application
        // Tracker" into both Experience and Projects, despite the prompt
        // explicitly saying an entry belongs in only one section. Experience
        // is the side that must lose the duplicate — it's the stronger
        // claim (paid work vs. a personal project).
        $llmOutput = <<<'MD'
            # Test Candidate
            test@example.com

            ## Experience

            #### Real Job — Backend Intern (2025)
            - Built a backend feature.

            #### Job Application Tracker (Aug 2026)
            - Built a full-stack job-application tracker.

            ## Projects

            #### WiQAS *(Outstanding Thesis Award)*
            - Designed and built a RAG-based QA system.

            #### Job Application Tracker
            - Built a full-stack job-application tracker.
            MD;

        $service = app(ResumeTailoringService::class);
        $method = new \ReflectionMethod($service, 'sanitizeTailoredOutput');
        $method->setAccessible(true);

        $result = $method->invoke($service, $llmOutput);

        $this->assertSame(1, substr_count($result, 'Job Application Tracker'));
        $this->assertStringContainsString('Real Job', $result);
        $this->assertStringContainsString('WiQAS', $result);
        // The surviving copy must be the Projects one, not Experience's.
        $projectsPos = strpos($result, '## Projects');
        $jatPos = strpos($result, 'Job Application Tracker');
        $this->assertGreaterThan($projectsPos, $jatPos);
    }

    /**
     * Runs process() against a fixture vault with both collaborators
     * mocked, capturing what the LLM would have been sent.
     *
     * @return array{source1: string, source2: string, saved: string, candidate: AutoApplyCandidate}
     */
    private function runTailoring(string $variant): array
    {
        $this->useFixtureVault();

        $captured = [];

        $this->mock(ResumeTailor::class, function ($mock) use ($variant, &$captured) {
            $mock->shouldReceive('selectVariant')->once()->andReturn(['variant' => $variant, 'reason' => 'Fits.']);
            $mock->shouldReceive('tailor')->once()->andReturnUsing(function ($role, $company, $posting, $source1, $source2) use (&$captured) {
                $captured = ['source1' => $source1, 'source2' => $source2];

                return "## Experience\n- Built things.\n\n## Projects\n- Shipped things.";
            });
        });

        $this->mock(PdfRenderer::class, fn ($mock) => $mock->shouldReceive('render')->once());

        $candidate = $this->candidate();
        app(ResumeTailoringService::class)->process($candidate);

        $this->assertNotEmpty($captured, 'tailor() was never called');

        return $captured + [
            'saved' => Storage::disk('local')->get("auto-apply/{$candidate->id}/resume.md"),
            'candidate' => $candidate,
        ];
    }

    public function test_variant_summaries_come_from_summary_with_goal_as_fallback(): void
    {
        $this->useFixtureVault();
        $seen = [];

        $this->mock(ResumeTailor::class, function ($mock) use (&$seen) {
            $mock->shouldReceive('selectVariant')->once()->andReturnUsing(function ($r, $c, $p, $summaries) use (&$seen) {
                $seen = $summaries;

                throw new ResumeTailoringException('stop after capturing the summaries');
            });
        });

        app(ResumeTailoringService::class)->process($this->candidate());

        $this->assertStringContainsString('Software Development / Software Engineer roles', $seen['SD']);
        $this->assertStringContainsString('Prompt Engineering resume', $seen['PE']);
        // PE2's fixture still has the old "## Goal" heading, no Summary.
        $this->assertStringContainsString('old Goal heading', $seen['PE2']);
    }

    public function test_variant_summary_is_null_without_a_top_level_summary_or_goal_section(): void
    {
        $service = app(ResumeTailoringService::class);
        $method = new \ReflectionMethod($service, 'extractSummary');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($service, "# Resume\n\n### Experience\n- x"));
        // A "###" Summary heading is not the note's own summary section.
        $this->assertNull($method->invoke($service, "# Resume\n\n### Summary\nnested, not the note's"));
    }

    public function test_source_one_is_resolved_and_free_of_template_and_policy_material(): void
    {
        $s1 = $this->runTailoring('SD')['source1'];

        $this->assertStringNotContainsString('![[', $s1);
        $this->assertStringNotContainsString('Summary text must never', $s1);
        $this->assertStringNotContainsString('must never leak', $s1);
        $this->assertStringNotContainsString('Full-Stack Development', $s1);
        $this->assertStringNotContainsString('Cut Project', $s1);
        // Trailing prose after an entry's bullets: the Team Sites team
        // detail and WiQAS's Paper-grade paragraph. Lyra's third bullet is
        // cut by the template's "first two bullets" embed.
        $this->assertStringNotContainsString('ClientA', $s1);
        $this->assertStringNotContainsString('Paper-grade', $s1);
        $this->assertStringNotContainsString('third bullet', $s1);
        // Entry headings, bullets and the Projects heading survive the trim.
        $this->assertStringContainsString('#### Team Sites', $s1);
        $this->assertStringContainsString('Implemented CI/CD pipelines', $s1);
        $this->assertStringContainsString("\n### Projects\n", "\n".$s1);
        $this->assertStringContainsString('#### WiQAS', $s1);
        $this->assertStringContainsString('Continuation line of the second bullet.', $s1);
        // Intro line before the first bullet is kept.
        $this->assertStringContainsString('RAG-based QA system, undergraduate thesis', $s1);
    }

    public function test_source_two_is_contact_plus_framing_only_blocks_for_named_projects(): void
    {
        $s2 = $this->runTailoring('SD')['source2'];

        $this->assertStringStartsWith("## Contact\n\n", $s2);
        $this->assertStringContainsString('test@example.com', $s2);
        $this->assertStringContainsString('Framing: began as a node canvas', $s2);
        $this->assertStringContainsString('### WiQAS', $s2);
        $this->assertStringContainsString('Continuation line of the second bullet.', $s2);
        $this->assertStringContainsString('RAG-based QA system, undergraduate thesis', $s2);
        // Zephyr is never named by the resume: its block (and Framing) stay out.
        $this->assertStringNotContainsString('Zephyr', $s2);
        // Paper-grade numbers are resume-policy material: out of both sources.
        $this->assertStringNotContainsString('Paper-grade', $s2);
        $this->assertStringNotContainsString('9,872', $s2);
        $this->assertStringNotContainsString('![[', $s2);
    }

    public function test_source_two_is_contact_only_when_no_project_is_named(): void
    {
        $service = app(ResumeTailoringService::class);
        $method = new \ReflectionMethod($service, 'buildPortfolioContext');
        $method->setAccessible(true);

        $resolver = new EruNoteResolver(base_path('tests/Fixtures/eru-vault'));
        $projects = file_get_contents(base_path('tests/Fixtures/eru-vault/02-Areas/Career/Profile-Projects.md'));

        $result = $method->invoke($service, $resolver, $projects, "#### Something Else\n- Unrelated.");

        $this->assertStringStartsWith('## Contact', $result);
        $this->assertStringNotContainsString('###', $result);
        $this->assertStringNotContainsString('Paper-grade', $result);
    }

    public function test_spliced_skills_keeps_certifications_without_the_redundant_embedded_heading(): void
    {
        $run = $this->runTailoring('SD');

        $this->assertStringContainsString('### Skills', $run['saved']);
        $this->assertStringContainsString('PHP (Laravel), React, Python', $run['saved']);
        // Verbatim, with the Awards bullets directly under the section heading.
        $this->assertStringContainsString(
            "### Certifications and Honors\n\n- Fixture Thesis Award, Example University, AY 2025-2026\n- Fixture Honors List",
            $run['saved'],
        );
        $this->assertStringNotContainsString('#### Awards', $run['saved']);
        // Skills and Certifications never went to the LLM.
        $this->assertStringNotContainsString('Fixture Thesis Award', $run['source1']);
    }

    public function test_inline_lines_after_an_embed_stay_inside_that_entry(): void
    {
        // PE/PE2 shape: bold role line plus one bullet follow the embed with
        // no heading of their own. Their bullet is the entry's last bullet,
        // so nothing of theirs is trimmed as trailing prose.
        $run = $this->runTailoring('PE');

        $this->assertStringContainsString('**Intern**, *Example Lab*, Project-Inline', $run['source1']);
        $this->assertStringContainsString('Developed an inline-authored fixture platform.', $run['source1']);
        $this->assertStringContainsString('Built a rendering benchmark', $run['source1']);
        $this->assertStringNotContainsString('Paper-grade', $run['source1']);
        $this->assertStringNotContainsString('Paper-grade', $run['source2']);
    }

    public function test_a_broken_embed_leaves_the_candidate_matched_and_logs_the_exception_message(): void
    {
        config(['services.eru.vault_path' => base_path('tests/Fixtures/eru-vault-broken')]);

        $this->mock(ResumeTailor::class, function ($mock) {
            $mock->shouldReceive('selectVariant')->once()->andReturn(['variant' => 'SD', 'reason' => 'Fits.']);
            $mock->shouldNotReceive('tailor');
        });
        $this->mock(PdfRenderer::class, fn ($mock) => $mock->shouldNotReceive('render'));

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn ($message, $context = []) => $message === 'Resume tailoring failed'
                && str_contains($context['error'] ?? '', 'No Such Heading'));

        $candidate = $this->candidate();
        app(ResumeTailoringService::class)->process($candidate);

        $fresh = $candidate->fresh();
        $this->assertSame(AutoApplyCandidateStatus::Matched, $fresh->status);
        $this->assertNull($fresh->tailored_resume_path);
        Storage::disk('local')->assertMissing("auto-apply/{$candidate->id}/resume.md");
    }

    public function test_trailing_prose_trim_keeps_headings_and_entries_without_bullets(): void
    {
        $sections = <<<'MD'
            Text before the first entry stays.

            #### With Bullets
            Intro stays.
            - Bullet one.
              continuation stays.
            - Bullet two.

            Trailing paragraph goes.

            #### No Bullets
            Prose with no bullets is left alone.

            #### Another
            - Only bullet.
            Lazy trailing line goes.

            ### Projects

            Paragraph under a section heading, outside any entry.
            MD;

        $service = app(ResumeTailoringService::class);
        $method = new \ReflectionMethod($service, 'trimTrailingProse');
        $method->setAccessible(true);

        $result = $method->invoke($service, $sections);

        $this->assertStringContainsString('Text before the first entry stays.', $result);
        $this->assertStringContainsString('continuation stays.', $result);
        $this->assertStringContainsString('Bullet two.', $result);
        $this->assertStringNotContainsString('Trailing paragraph goes', $result);
        $this->assertStringContainsString('Prose with no bullets is left alone.', $result);
        $this->assertStringNotContainsString('Lazy trailing line goes', $result);
        $this->assertStringContainsString('### Projects', $result);
        $this->assertStringContainsString('Paragraph under a section heading, outside any entry.', $result);
        $this->assertStringNotContainsString("\n\n\n", $result);
    }
}
