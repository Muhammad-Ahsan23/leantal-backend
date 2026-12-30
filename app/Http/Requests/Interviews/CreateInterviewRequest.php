<?php

namespace App\Http\Requests\Interviews;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateInterviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // checked in controller
    }

    public function rules(): array
    {
        return [
            'candidate_id' => ['required', 'uuid'],
            'job_id' => ['required', 'uuid'],
            'organizer_id' => ['required', 'uuid'],
            'interview_type' => ['nullable', 'string', 'max:255'],
            // Schema's provider ENUM — video-conferencing only, per the
            // actual migration (no 'phone'/'onsite' option exists).
            // Microsoft Teams and Zoom are switched off for now (config/services.php: microsoft.enabled / zoom.enabled).
            'provider' => ['required', Rule::in($this->allowedProviders())],
            // No meeting_url here on purpose (PRD Section 61): the link is always created by LeanTal through
            // the organizer's calendar (see InterviewService), never typed in or pasted by a user.
            'start_time' => ['required', 'date'],
            'end_time' => ['required', 'date', 'after:start_time'],
        ];
    }

    /** Only the video providers that are switched on. Google Meet is always on. */
    protected function allowedProviders(): array
    {
        $providers = ['google_meet'];

        if (config('services.microsoft.enabled')) {
            $providers[] = 'microsoft_teams';
        }
        if (config('services.zoom.enabled')) {
            $providers[] = 'zoom';
        }

        return $providers;
    }
}
