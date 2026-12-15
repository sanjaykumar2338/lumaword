<?php

namespace App\Http\Requests\Api\V1;

use App\Models\SermonCompanion;
use App\Rules\ValidSermonCompanionDocx;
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
        $kind = $this->string('kind')->toString();
        $extension = strtolower(pathinfo($this->file('file')?->getClientOriginalName() ?? '', PATHINFO_EXTENSION));

        return [
            'kind' => ['required', 'in:image,audio,document'],
            'language' => ['nullable', 'regex:/^[a-z]{2}$/'],
            'file' => [
                'required',
                match (true) {
                    $kind === 'document' && $extension === 'docx' => new ValidSermonCompanionDocx((int) config('sermon_companion.upload.max_kb', 25600)),
                    $kind === 'document' => File::types(['pdf', 'txt'])->max((int) config('sermon_companion.upload.max_kb', 25600)),
                    $kind === 'image' => File::types(['jpg', 'jpeg', 'png', 'webp'])->max((int) config('sermon_companion.upload.max_kb', 25600)),
                    $kind === 'audio' => File::types(['mp3', 'm4a', 'wav', 'aac'])->max((int) config('sermon_companion.upload.max_kb', 25600)),
                    default => File::types([])->max((int) config('sermon_companion.upload.max_kb', 25600)),
                },
            ],
        ];
    }
}
