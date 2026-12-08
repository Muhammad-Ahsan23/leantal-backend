<?php

namespace App\Http\Requests\Emails;

use Illuminate\Foundation\Http\FormRequest;

// Bulk "Send Email" on the Jobs Kanban: one message to up to 100 selected applications, sent in the background.
class BulkSendEmailRequest extends FormRequest
{
    public const MAX_IDS = 100;

    public function authorize(): bool
    {
        return true; // checked per application in the controller, like the other bulk actions
    }

    public function messages(): array
    {
        return [
            'attachments.max' => 'You can attach at most '.ComposeEmailRequest::MAX_FILES.' files.',
            'attachments.*.max' => 'Each file must be 3 MB or smaller.',
            'attachments.*.mimes' => 'This file type cannot be attached. Use PDF, Word, Excel, PowerPoint, text, CSV or an image.',
            'attachments.*.uploaded' => 'A file could not be uploaded. Please try again.',
        ];
    }

    public function rules(): array
    {
        return [
            'application_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_IDS],
            'application_ids.*' => ['required', 'uuid', 'distinct'],
            // send_personal = the acting user's own connected Gmail/Outlook (normal bulk email).
            // send_system   = LeanTal's no-reply address (PRD Section 55: rejection emails), same as the single rejection email.
            'mode' => ['required', 'in:send_personal,send_system'],
            'template_id' => ['nullable', 'uuid'],
            'subject' => ['nullable', 'string', 'max:255', 'required_without:template_id'],
            'body' => ['nullable', 'string', 'max:10000', 'required_without:template_id'],
            // Same limits as a single email (SendEmailRequest). Files go out only from the user's own mailbox.
            'attachments' => ['nullable', 'array', 'max:'.ComposeEmailRequest::MAX_FILES],
            'attachments.*' => ['file', 'max:'.ComposeEmailRequest::MAX_KB, 'mimes:'.ComposeEmailRequest::ALLOWED_TYPES],
        ];
    }
}
