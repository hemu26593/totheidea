<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\VisitorReportApprovalService;
use App\Domain\Visitors\Reporting\VisitorReportExportService;
use App\Domain\Visitors\Reporting\VisitorReportFigures;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Enums\AuditAction;
use App\Jobs\DraftVisitorReportJob;
use App\Models\User;
use App\Models\VisitorReportArtifact;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\RecordingAiProvider;
use Tests\TestCase;

/**
 * The two files, and the rule that they are internal.
 *
 * Both exports read the same stored figures, so the test that matters most
 * here is not that either renders — it is that they agree, and that neither
 * can be fetched without the permission to fetch it.
 */
class VisitorReportExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        $this->superAdmin(['email' => 'seed@totheidea.test']);
        $this->seed(ManufacturingHealthCheckSeeder::class);

        config([
            'ai.visitor_reports.provider' => 'null',
            'ai.provider' => 'null',
            'ai.visitor_reports.disk' => 'visitor-reports-test',
        ]);

        Storage::fake('visitor-reports-test');
        Queue::fake();
    }

    private function approved(): VisitorReportVersion
    {
        $scenario = new VisitorReportScenario($this->ratingsForScenario());
        $narrative = $scenario->narrativeJson();

        $this->app->when(VisitorReportService::class)
            ->needs(AiProvider::class)
            ->give(fn (): AiProvider => new RecordingAiProvider($narrative));

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        app(VisitorReportApprovalService::class)->approve($version->fresh(), $this->admin());

        return $version->fresh();
    }

    /**
     * Varied ratings, so the numbers in the files are distinguishable from each
     * other and a mismatch between the two exports cannot hide behind a
     * uniform score.
     *
     * @return array<int, int>
     */
    private function ratingsForScenario(): array
    {
        $version = app(ManufacturingHealthCheck::class)->publishedVersion();

        return $version->questions()->orderBy('position')->get()
            ->mapWithKeys(fn ($q, $i): array => [(int) $q->getKey() => $i % 6])
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Rendering
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function an_approved_version_exports_a_pdf_and_a_pptx(): void
    {
        $version = $this->approved();
        $exports = app(VisitorReportExportService::class);
        $actor = $this->admin();

        $pdf = $exports->export($version, VisitorReportArtifact::FORMAT_PDF, $actor);
        $pptx = $exports->export($version, VisitorReportArtifact::FORMAT_PPTX, $actor);

        $disk = Storage::disk('visitor-reports-test');

        foreach ([$pdf, $pptx] as $artifact) {
            $this->assertTrue($disk->exists($artifact->path));
            $this->assertSame(
                hash('sha256', (string) $disk->get($artifact->path)),
                $artifact->checksum_sha256,
            );
            $this->assertSame(strlen((string) $disk->get($artifact->path)), $artifact->byte_size);
            $this->assertSame((int) $actor->getKey(), (int) $artifact->generated_by);
        }

        $this->assertStringStartsWith('%PDF-1.4', (string) $disk->get($pdf->path));
        $this->assertStringStartsWith('PK', (string) $disk->get($pptx->path));
        $this->assertSame('application/pdf', $pdf->mediaType());
        $this->assertStringContainsString('presentationml', $pptx->mediaType());
    }

    #[Test]
    public function exporting_twice_reuses_the_one_artifact(): void
    {
        $version = $this->approved();
        $exports = app(VisitorReportExportService::class);
        $actor = $this->admin();

        $first = $exports->export($version, VisitorReportArtifact::FORMAT_PDF, $actor);
        $second = $exports->export($version, VisitorReportArtifact::FORMAT_PDF, $this->admin());

        $this->assertSame((int) $first->getKey(), (int) $second->getKey());
        $this->assertSame(1, VisitorReportArtifact::query()->where('format', 'pdf')->count());
    }

    #[Test]
    public function a_draft_that_is_not_approved_cannot_be_exported(): void
    {
        $scenario = new VisitorReportScenario(3);
        $narrative = $scenario->narrativeJson();

        $this->app->when(VisitorReportService::class)
            ->needs(AiProvider::class)
            ->give(fn (): AiProvider => new RecordingAiProvider($narrative));

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $this->expectException(RuntimeException::class);

        app(VisitorReportExportService::class)
            ->export($version->fresh(), VisitorReportArtifact::FORMAT_PDF, $this->admin());
    }

    #[Test]
    public function an_unknown_format_is_refused(): void
    {
        $version = $this->approved();

        $this->expectException(\InvalidArgumentException::class);

        app(VisitorReportExportService::class)->export($version, 'docx', $this->admin());
    }

    #[Test]
    public function the_filename_names_the_business_and_the_version(): void
    {
        $version = $this->approved();
        $exports = app(VisitorReportExportService::class);

        $name = $exports->filenameFor($version, VisitorReportArtifact::FORMAT_PPTX);

        $this->assertStringContainsString('patel-precision-components', $name);
        $this->assertStringContainsString('v1', $name);
        $this->assertStringEndsWith('.pptx', $name);
    }

    /*
    |--------------------------------------------------------------------------
    | Both files agree
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_pdf_and_the_pptx_carry_the_same_figures(): void
    {
        $version = $this->approved();
        $exports = app(VisitorReportExportService::class);
        $actor = $this->admin();

        $disk = Storage::disk('visitor-reports-test');
        $pdfBytes = (string) $disk->get(
            $exports->export($version, VisitorReportArtifact::FORMAT_PDF, $actor)->path
        );
        $pptxBytes = (string) $disk->get(
            $exports->export($version, VisitorReportArtifact::FORMAT_PPTX, $actor)->path
        );

        $figures = $version->figures;

        // The PDF streams are not compressed by this writer, so the text is
        // readable; the pptx is a zip, so its slide XML is read back out.
        $pptxText = $this->pptxText($pptxBytes);

        $expected = [
            (string) $figures['overall']['raw'],
            (string) $figures['overall']['max'],
            $figures['overall']['band'],
            $figures['business_name'],
            // The date is formatted in one place for both files. It was not,
            // once: the deck printed 2026-12-21 where the PDF printed
            // 21 Dec 2026, and a reader had to work out they were the same day.
            VisitorReportFigures::fromArray($figures)
                ->readableAssessmentDate(),
        ];

        foreach ($expected as $needle) {
            $this->assertStringContainsString($needle, $pdfBytes, "The PDF should carry {$needle}.");
            $this->assertStringContainsString($needle, $pptxText, "The PPTX should carry {$needle}.");
        }

        foreach ($figures['departments'] as $line) {
            $this->assertStringContainsString($line['dimension'], $pptxText);
            $this->assertStringContainsString((string) $line['raw'], $pptxText);
        }

        // And the approved wording itself.
        $headline = $version->content['executive_summary']['headline'];
        $this->assertStringContainsString($headline, $pptxText);
    }

    /**
     * Pull the visible text out of a .pptx by reading its slide parts.
     */
    private function pptxText(string $bytes): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pptx');
        file_put_contents($file, $bytes);

        $text = '';

        // No ext-zip on the target host, so the archive is read the same way it
        // was written: by hand, from the central directory.
        foreach ($this->zipEntries($bytes) as $name => $contents) {
            if (str_starts_with($name, 'ppt/slides/slide')) {
                $text .= strip_tags(str_replace('</a:t>', '</a:t> ', $contents));
            }
        }

        @unlink($file);

        return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * @return array<string, string>
     */
    private function zipEntries(string $bytes): array
    {
        $entries = [];
        $offset = 0;

        while (($position = strpos($bytes, "PK\x03\x04", $offset)) !== false) {
            $header = unpack('vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnamelen/vextralen', substr($bytes, $position + 4, 26));
            $name = substr($bytes, $position + 30, $header['namelen']);
            $dataAt = $position + 30 + $header['namelen'] + $header['extralen'];
            $raw = substr($bytes, $dataAt, $header['csize']);

            $entries[$name] = $header['method'] === 8 ? (string) gzinflate($raw) : $raw;
            $offset = $dataAt + $header['csize'];
        }

        return $entries;
    }

    /*
    |--------------------------------------------------------------------------
    | Downloads are internal
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function an_authorized_user_can_download_both_files(): void
    {
        $version = $this->approved();
        $actor = $this->admin();

        foreach (['pdf', 'pptx'] as $format) {
            $response = $this->actingAs($actor)
                ->get(route('visitors.reports.download', ['reportVersion' => $version->getKey(), 'format' => $format]));

            $response->assertOk();
            $response->assertHeader('content-type', VisitorReportArtifact::MEDIA_TYPES[$format]);
            $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('cache-control'));
            $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
            $this->assertNotEmpty($response->getContent());
        }

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::VisitorReportDownloaded->value,
            'actor_id' => $actor->getKey(),
        ]);
    }

    #[Test]
    public function a_signed_out_visitor_cannot_download_a_report(): void
    {
        $version = $this->approved();

        $this->get(route('visitors.reports.download', ['reportVersion' => $version->getKey(), 'format' => 'pdf']))
            ->assertRedirect(route('login'));
    }

    #[Test]
    public function staff_without_export_permission_cannot_download_an_unexported_report(): void
    {
        $version = $this->approved();
        $staff = $this->staff();

        $this->assertTrue($staff->can('reports.view'));
        $this->assertFalse($staff->can('reports.export'));

        $this->actingAs($staff)
            ->get(route('visitors.reports.download', ['reportVersion' => $version->getKey(), 'format' => 'pdf']))
            ->assertForbidden();

        $this->assertSame(0, VisitorReportArtifact::query()->count());
    }

    #[Test]
    public function a_user_without_visitor_access_is_refused_outright(): void
    {
        $version = $this->approved();

        $this->actingAs(User::factory()->create())
            ->get(route('visitors.reports.download', ['reportVersion' => $version->getKey(), 'format' => 'pdf']))
            ->assertForbidden();
    }

    #[Test]
    public function an_unapproved_version_is_not_downloadable(): void
    {
        $scenario = new VisitorReportScenario(3);
        unset($scenario);

        $version = VisitorReportVersion::query()->sole();

        $this->actingAs($this->admin())
            ->get(route('visitors.reports.download', ['reportVersion' => $version->getKey(), 'format' => 'pdf']))
            ->assertStatus(500);
    }

    #[Test]
    public function an_unknown_format_is_not_routed(): void
    {
        $version = $this->approved();

        $this->actingAs($this->admin())
            ->get('/visitors/reports/'.$version->getKey().'/docx')
            ->assertNotFound();
    }

    #[Test]
    public function a_tampered_artifact_is_refused_rather_than_served(): void
    {
        $version = $this->approved();
        $artifact = app(VisitorReportExportService::class)
            ->export($version, VisitorReportArtifact::FORMAT_PDF, $this->admin());

        Storage::disk('visitor-reports-test')->put($artifact->path, 'not the report that was approved');

        $this->expectException(RuntimeException::class);

        app(VisitorReportExportService::class)->contents($artifact->fresh(), $this->admin());
    }

    #[Test]
    public function export_is_authorized_for_the_actor_not_the_request(): void
    {
        $version = $this->approved();

        $this->assertTrue(Gate::forUser($this->admin())->allows('export', $version));
        $this->assertFalse(Gate::forUser($this->staff())->allows('export', $version));
        $this->assertTrue(Gate::forUser($this->staff())->allows('download', $version));
    }
}
