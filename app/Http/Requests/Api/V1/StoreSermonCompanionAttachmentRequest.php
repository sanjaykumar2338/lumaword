<?php

namespace App\Http\Requests\Api\V1;

use App\Models\SermonCompanion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\File;

class StoreSermonCompanionAttachmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $companion = $this->route('sermon_companion');

        return $companion instanceof SermonCompanion && $this->user()?->id === $companion->user_id;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:image,audio,document'],
            'language' => ['nullable', 'regex:/^[a-z]{2}$/'],
            'file' => [
                'required',
                File::types(match ($this->string('kind')->toString()) {
                    'image' => ['jpg', 'jpeg', 'png', 'webp'],
                    'audio' => ['mp3', 'm4a', 'wav', 'aac'],
                    'document' => ['pdf', 'docx', 'txt'],
                    default => [],
                })->max((int) config('sermon_companion.upload.max_kb', 25600)),
            ],
        ];
    }
}
