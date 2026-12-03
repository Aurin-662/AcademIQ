<?php

namespace Tests\Feature;

use App\Enums\Modality;
use App\Services\Biometrics\Capture\Capture;
use App\Services\Biometrics\Capture\CaptureException;
use App\Services\Biometrics\Capture\CaptureRequest;
use App\Services\Biometrics\Capture\CaptureSource;
use App\Services\Biometrics\Capture\HardwareBridgeSource;
use App\Services\Biometrics\Capture\SimulatedDatasetSource;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class CaptureSourceTest extends TestCase
{
    private const BANNER = 'SIMULATION MODE - images come from a dataset, not a scanner';

    private string $tmp;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/capture-test-'.Str::random(8);
        $this->root = $this->tmp.'/simulation';
        $this->addImage('fingerprint/sim-001/right_index__01.png', $this->png(10));
        $this->addImage('fingerprint/sim-001/left_index__01.png', $this->png(20));
        $this->addImage('fingerprint/sim-001/right_index__poor-blur.png', $this->png(30));
        $this->addImage('fingerprint/sim-002/right_index__01.png', $this->png(40));
        $this->addImage('iris/sim-001/left__01.png', $this->png(50));
        config(['academiq.biometric.simulation_path' => $this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function addImage(string $relative, string $bytes): void
    {
        $path = $this->root.'/'.$relative;
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $bytes);
    }

    private function png(int $shade): string
    {
        $img = imagecreatetruecolor(16, 16);
        imagefill($img, 0, 0, imagecolorallocate($img, $shade, $shade, $shade));
        ob_start();
        imagepng($img);

        return ob_get_clean();
    }

    private function source(): SimulatedDatasetSource
    {
        return app(SimulatedDatasetSource::class);
    }

    private function assertCaptureFails(CaptureRequest|callable $attempt, string $messagePart): void
    {
        try {
            $attempt instanceof CaptureRequest ? $this->source()->capture($attempt) : $attempt();
        } catch (CaptureException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage());

            return;
        }
        $this->fail('Expected CaptureException.');
    }

    public function test_simulation_is_the_default_mode(): void
    {
        $this->assertSame('simulation', config('academiq.biometric.capture_mode'));
        $source = app(CaptureSource::class);
        $this->assertInstanceOf(SimulatedDatasetSource::class, $source);
        $this->assertTrue($source->simulated());
    }

    public function test_hardware_mode_is_a_stub_that_fails_clearly(): void
    {
        config(['academiq.biometric.capture_mode' => 'hardware']);
        $source = app(CaptureSource::class);
        $this->assertInstanceOf(HardwareBridgeSource::class, $source);
        $this->assertFalse($source->simulated());
        $this->assertCaptureFails(
            fn () => $source->capture(CaptureRequest::fromScanner(Modality::Iris, 'left')),
            'Hardware capture is not implemented',
        );
    }

    public function test_unknown_mode_is_refused(): void
    {
        config(['academiq.biometric.capture_mode' => 'Simulatoin']);
        $this->assertCaptureFails(fn () => app(CaptureSource::class), 'BIOMETRIC_CAPTURE_MODE');
    }

    public function test_lists_people_and_their_images(): void
    {
        $this->addImage('fingerprint/sim-010/right_index__01.png', $this->png(1));
        $this->addImage('fingerprint/empty-person/notes.txt', 'x');
        $this->addImage('fingerprint/sim-001/unknown_finger__01.png', $this->png(2));
        $this->addImage('fingerprint/sim-001/readme.md', 'x');

        $this->assertSame(['sim-001', 'sim-002', 'sim-010'], $this->source()->persons(Modality::Fingerprint));
        $this->assertSame([
            ['position' => 'left_index', 'sample' => '01', 'poor' => false],
            ['position' => 'right_index', 'sample' => '01', 'poor' => false],
            ['position' => 'right_index', 'sample' => 'poor-blur', 'poor' => true],
        ], $this->source()->captures(Modality::Fingerprint, 'sim-001'));
        $this->assertSame(['sim-001'], $this->source()->persons(Modality::Iris));
    }

    public function test_missing_dataset_gives_empty_lists(): void
    {
        config(['academiq.biometric.simulation_path' => $this->tmp.'/nowhere']);
        $this->assertSame([], $this->source()->persons(Modality::Fingerprint));
        $this->assertSame([], $this->source()->captures(Modality::Fingerprint, 'sim-001'));
    }

    public function test_dataset_capture_returns_that_image_flagged_simulated(): void
    {
        $capture = $this->source()->capture(CaptureRequest::fromDataset(Modality::Fingerprint, 'right_index', 'sim-002', '01'));

        $this->assertSame($this->png(40), $capture->image());
        $this->assertTrue($capture->simulated);
        $this->assertSame('dataset', $capture->origin);
        $this->assertSame('right_index', $capture->position);
    }

    public function test_upload_is_accepted_and_flagged_simulated(): void
    {
        $capture = $this->source()->capture(CaptureRequest::fromUpload(Modality::Iris, 'right', $this->png(99)));

        $this->assertSame($this->png(99), $capture->image());
        $this->assertTrue($capture->simulated);
        $this->assertSame('upload', $capture->origin);
    }

    public function test_bad_uploads_and_requests_are_refused(): void
    {
        $this->assertCaptureFails(CaptureRequest::fromUpload(Modality::Iris, 'left', 'not an image'), 'not a supported image');
        $this->assertCaptureFails(CaptureRequest::fromUpload(Modality::Iris, 'left', ''), 'not a supported image');
        $this->assertCaptureFails(CaptureRequest::fromScanner(Modality::Iris, 'left'), 'Choose a person');
        $this->assertCaptureFails(CaptureRequest::fromDataset(Modality::Iris, 'left', 'sim-001', '99'), 'not in the simulation dataset');
        $this->assertCaptureFails(fn () => CaptureRequest::fromUpload(Modality::Iris, 'right_index', 'x'), 'Unknown finger or eye');

        config(['academiq.biometric.max_image_bytes' => 20]);
        $this->assertCaptureFails(CaptureRequest::fromUpload(Modality::Iris, 'left', $this->png(1)), 'too large');
        $this->assertCaptureFails(CaptureRequest::fromDataset(Modality::Iris, 'left', 'sim-001', '01'), 'too large');
    }

    public function test_path_traversal_is_refused(): void
    {
        file_put_contents($this->tmp.'/right_index__01.png', $this->png(7));

        foreach (['..', '../..', '../../..', 'sim-001/../..', '/etc', ''] as $person) {
            $this->assertSame([], $this->source()->captures(Modality::Fingerprint, $person), $person);
            $this->assertCaptureFails(
                CaptureRequest::fromDataset(Modality::Fingerprint, 'right_index', $person, '01'),
                'not in the simulation dataset',
            );
        }
        $this->assertCaptureFails(
            CaptureRequest::fromDataset(Modality::Fingerprint, 'right_index', 'sim-001', '../../01'),
            'not in the simulation dataset',
        );
    }

    public function test_links_leading_outside_the_dataset_are_ignored(): void
    {
        file_put_contents($this->tmp.'/secret.png', $this->png(8));
        File::ensureDirectoryExists($this->tmp.'/outside-person');
        file_put_contents($this->tmp.'/outside-person/right_index__01.png', $this->png(9));
        symlink($this->tmp.'/secret.png', $this->root.'/fingerprint/sim-001/right_thumb__link.png');
        symlink($this->tmp.'/outside-person', $this->root.'/fingerprint/sim-linked');

        $this->assertSame(['sim-001', 'sim-002'], $this->source()->persons(Modality::Fingerprint));
        $this->assertCaptureFails(
            CaptureRequest::fromDataset(Modality::Fingerprint, 'right_thumb', 'sim-001', 'link'),
            'not in the simulation dataset',
        );
        $this->assertCaptureFails(
            CaptureRequest::fromDataset(Modality::Fingerprint, 'right_index', 'sim-linked', '01'),
            'not in the simulation dataset',
        );
    }

    public function test_image_bytes_do_not_leak_through_json_dumps_or_serialisation(): void
    {
        $bytes = $this->png(123).'MARKER-IMAGE-BYTES';
        $request = CaptureRequest::fromUpload(Modality::Iris, 'left', $bytes);
        $capture = $this->source()->capture($request);
        $this->assertInstanceOf(Capture::class, $capture);

        foreach ([$request, $capture] as $object) {
            ob_start();
            var_dump($object);
            $dumped = ob_get_clean().print_r($object, true).json_encode(['context' => $object]);
            $this->assertStringNotContainsString('MARKER', $dumped);
            try {
                serialize($object);
                $this->fail('Serialisation should be refused.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('must not be serialised', $e->getMessage());
            }
        }
    }

    public function test_every_biometric_screen_shows_the_simulation_banner(): void
    {
        $this->withoutVite();
        $this->actingAs($this->makeUser('student'));

        $html = Blade::render('<x-biometric.layout title="Check">screen body</x-biometric.layout>');
        $this->assertStringContainsString(self::BANNER, $html);
        $this->assertStringContainsString('screen body', $html);
    }

    public function test_banner_is_hidden_outside_simulation_mode(): void
    {
        config(['academiq.biometric.capture_mode' => 'hardware']);
        $this->assertStringNotContainsString(self::BANNER, Blade::render('<x-biometric.simulation-banner />'));
    }
}
