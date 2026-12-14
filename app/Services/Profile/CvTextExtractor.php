<?php

declare(strict_types=1);

namespace App\Services\Profile;

use Illuminate\Http\UploadedFile;
use Smalot\PdfParser\Parser;
use Throwable;

final class CvTextExtractor
{
    public function __construct(private readonly Parser $parser) {}

    /** @throws UnreadableCvException */
    public function fromUpload(UploadedFile $file): string
    {
        $path = $file->getRealPath();
        if (! $file->isValid() || $path === false) {
            throw new UnreadableCvException;
        }

        try {
            $text = trim($this->parser->parseFile($path)->getText());
        } catch (Throwable) {
            // Parser exceptions may contain document data or the temporary path.
            throw new UnreadableCvException;
        }

        if (preg_match('/[^\p{Z}\p{C}\s]/u', $text) !== 1) {
            throw new UnreadableCvException;
        }

        return $text;
    }
}
