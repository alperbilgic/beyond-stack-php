<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Profile\CvTextExtractor;
use App\Services\Profile\UnreadableCvException;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;

/**
 * One of three CV sources: an uploaded PDF, pasted text or a built-in sample.
 */
final class ImportCvRequest extends FormRequest
{
    /** @var array<string, string> sample slug => button label */
    public const SAMPLES = [
        'django-api-builder' => 'Django API Builder',
        'api-consumer' => 'API Consumer',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'cv_file' => ['nullable', 'required_without_all:cv_text,sample', 'file', 'mimes:pdf', 'max:5120'],
            'cv_text' => ['nullable', 'string', 'max:50000'],
            'sample' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::SAMPLES))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cv_file.required_without_all' => 'Upload a PDF, paste your CV text or pick a sample CV.',
            'cv_file.uploaded' => 'The file could not be uploaded. Use a PDF of 5 MB or less.',
        ];
    }

    /**
     * The text of the chosen source. It is never stored or flashed.
     *
     * @throws UnreadableCvException
     */
    public function cvText(CvTextExtractor $extractor): string
    {
        $file = $this->file('cv_file');
        if ($file instanceof UploadedFile) {
            return $extractor->fromUpload($file);
        }

        if ($this->filled('cv_text')) {
            return $this->string('cv_text')->toString();
        }

        return (string) file_get_contents(resource_path('cv-samples/'.$this->string('sample')->toString().'.txt'));
    }

    /**
     * The default redirect flashes all input, which would keep pasted CV text
     * in the session store (D2). This one flashes the errors only.
     */
    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(
            redirect()->route('profile.import')->withErrors($validator)->with('cv_recovery', true),
        );
    }
}
