<?php

namespace Tests\Feature;

use App\Contracts\PdfRenderer;
use App\Contracts\ResumeTailor;
use App\Enums\AutoApplyCandidateStatus;
use App\Models\AutoApplyCandidate;
use App\Services\ResumeTailoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Runs the tailoring service against the real Eru vault (read-only), with
 * the LLM and the PDF renderer mocked to capture what they would receive.
 * Skipped unless JAT_LIVE_ERU_VAULT points at the vault, so the default
 * suite never depends on a machine-specific path. The fixture vault can't
 * catch drift in the real notes (new embed forms, renamed headings); this
 * can. Spec: specs/v3/tickets/02-tailoring-from-templates/eval.md check 3.
 */
#[Group('live')]
class ResumeTailoringLiveVaultTest extends TestCase
{
    use RefreshDatabase;

    private string $vault;

    protected function setUp(): void
    {
        parent::setUp();

        $vault = getenv('JAT_LIVE_ERU_VAULT');

        if (! $vault || ! is_dir($vault)) {
            $this->markTestSkipped('Set JAT_LIVE_ERU_VAULT to the Eru vault path to run the live-vault checks.');
        }

        $this->vault = $vault;
        Storage::fake('local');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function variants(): array
    {
        return ['SD' => ['SD'], 'PE' => ['PE'], 'PE2' => ['PE2']];
    }

    #[DataProvider('variants')]
    public function test_variant_tailors_from_the_live_vault(string $variant): void
    {
        config(['services.eru.vault_path' => $this->vault]);

        $captured = [];

        $this->mock(ResumeTailor::class, function ($mock) use ($variant, &$captured) {
            $mock->shouldReceive('selectVariant')->once()->andReturn(['variant' => $variant, 'reason' => 'Live vault check.']);
            $mock->shouldReceive('tailor')->once()->andReturnUsing(function ($role, $company, $posting, $source1, $source2) use (&$captured) {
                $captured = ['source1' => $source1, 'source2' => $source2];

                return "## Experience\n- Placeholder.\n\n## Projects\n- Placeholder.";
            });
        });
        $this->mock(PdfRenderer::class, fn ($mock) => $mock->shouldReceive('render')->once());

        $candidate = AutoApplyCandidate::factory()->create([
            'company' => 'Acme Corp',
            'role' => 'Backend Developer',
            'posting_text' => 'Backend Developer role.',
            'status' => AutoApplyCandidateStatus::Matched,
            'tailored_resume_path' => null,
        ]);

        app(ResumeTailoringService::class)->process($candidate);

        $this->assertNotEmpty($captured, "tailor() was never called for {$variant}: the run failed before reaching the LLM.");
        ['source1' => $source1, 'source2' => $source2] = $captured;

        $this->assertStringNotContainsString('![[', $source1);
        $this->assertStringNotContainsString('![[', $source2);
        $this->assertStringNotContainsString('Paper-grade', $source1);
        $this->assertStringNotContainsString('Paper-grade', $source2);
        $this->assertStringStartsWith('## Contact', $source2);
        $this->assertStringContainsString('Ralf Wadee L. Hernandez', $source2);
        $this->assertStringContainsString('@gmail.com', $source2);
        $this->assertStringContainsString('Anito-3DBenchmark', $source1);

        $saved = Storage::disk('local')->get("auto-apply/{$candidate->id}/resume.md");
        $this->assertMatchesRegularExpression('/^#{2,3}\s*Skills\b[^\n]*\n+\S/m', $saved, 'Spliced Skills block is empty.');

        // For the coordinator to read: exactly what the LLM would be sent.
        file_put_contents(
            storage_path("logs/live-vault-{$variant}.md"),
            "# Live vault capture: {$variant}\n\n## SOURCE 1\n\n{$source1}\n\n## SOURCE 2\n\n{$source2}\n",
        );
    }
}
