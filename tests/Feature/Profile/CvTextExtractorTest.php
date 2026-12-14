<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Services\Profile\CvTextExtractor;
use App\Services\Profile\UnreadableCvException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CvTextExtractorTest extends TestCase
{
    public function test_pdf_text_extraction(): void
    {
        $text = app(CvTextExtractor::class)->fromUpload($this->fixture('cv-text.pdf'));

        $this->assertStringContainsString('Django', $text);
    }

    public function test_image_only_pdf_throws_unreadable(): void
    {
        $this->expectException(UnreadableCvException::class);

        app(CvTextExtractor::class)->fromUpload($this->fixture('cv-image-only.pdf'));
    }

    public function test_corrupt_pdf_throws_unreadable(): void
    {
        $file = UploadedFile::fake()->createWithContent('cv.pdf', 'This is not a PDF.');

        $this->expectException(UnreadableCvException::class);

        app(CvTextExtractor::class)->fromUpload($file);
    }

    public function test_upload_is_not_stored(): void
    {
        $disk = Storage::fake('local');
        $file = $this->fixture('cv-text.pdf');

        app(CvTextExtractor::class)->fromUpload($file);

        $this->assertSame([], $disk->allFiles());
    }

    private function fixture(string $name): UploadedFile
    {
        return new UploadedFile(base_path('tests/Fixtures/'.$name), $name, 'application/pdf', test: true);
    }
}
