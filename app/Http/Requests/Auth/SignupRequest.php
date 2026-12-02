<?php

namespace App\Http\Requests\Auth;

use App\Models\Company;
use App\Support\Countries;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SignupRequest extends FormRequest
{
    /** Countries nobody can sign up from (the signup dropdown leaves them out too; this stops a direct API call). */
    public const BLOCKED_COUNTRIES = ['IN', 'PK'];

    public function authorize(): bool
    {
        return true; // public endpoint — anyone can sign up
    }

    /**
     * Owners type "acme.com" as often as "https://acme.com" (signup accepts both), so a bare domain
     * must not make saving the company settings fail. Add https:// when there is no scheme.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('country_code'))) {
            $this->merge(['country_code' => strtoupper(trim($this->input('country_code')))]);
        }

        $website = $this->input('company_website');

        if (is_string($website)) {
            $website = trim($website);
            if ($website !== '' && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $website)) {
                $website = 'https://'.ltrim($website, '/');
            }
            $this->merge(['company_website' => $website]);
        }
    }

    public function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'max:255'],
            'owner_name' => ['required', 'string', 'max:255'],
            'company_email' => ['required', 'email', 'max:255'],
            // NOTE: PRD Section 15 mandates Argon2id hashing but does not
            // state a password complexity rule — min:10 is a reasonable
            // assumption (matches what we used in the frontend prototype),
            // flagged here as an assumption rather than a stated PRD rule.
            'password' => ['required', 'string', 'min:10'],
            'company_website' => ['required', 'string', 'max:255'],
            // "Company location" (PRD Section 12) — location is the free-text
            // display value, country_code is what the region resolver
            // actually needs (matches the country dropdown in the frontend).
            'location' => ['required', 'string', 'max:255'],
            // Must be a real ISO country: it decides the data region (PRD Section 73), so a made-up code
            // must not silently fall through to the US database.
            'country_code' => ['required', 'string', 'size:2', Rule::in(Countries::codes()), Rule::notIn(self::BLOCKED_COUNTRIES)],
            // The plan the visitor picked. The free trial runs on it. Optional so a page that was opened before
            // this field existed still signs up (it gets the first sold plan); an unknown value is refused.
            'plan' => ['nullable', 'string', Rule::in(Company::signupPlanKeys())],
            'captcha_token' => ['required', 'string'],
            // The "I agree to the Terms and Privacy Policy" checkbox: must be ticked (true / 1 / "on" / "yes").
            'terms_accepted' => ['accepted'],
        ];
    }

    /**
     * PRD Section 12 — "The Owner's email domain must match the company
     * website domain." Applies ONLY at signup (Owner can invite any email
     * domain afterward). Checked here, not in rules(), because it compares
     * two fields together.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $email = $this->input('company_email');
            $website = $this->input('company_website');

            if (!$email || !$website) {
                return; // let the required/email rules report those errors first
            }

            $emailDomain = strtolower(trim(explode('@', $email)[1] ?? ''));
            $websiteDomain = strtolower(trim(preg_replace('#^https?://#', '', $website)));
            $websiteDomain = preg_replace('#^www\.#', '', $websiteDomain);
            $websiteDomain = explode('/', $websiteDomain)[0]; // strip any path

            if ($emailDomain !== $websiteDomain) {
                $validator->errors()->add(
                    'company_email',
                    'Your email domain must match your company website domain.'
                );
            } elseif (Company::websiteDomainTaken($website)) {
                // One free trial per company website. Colleagues join through the Owner's invitation instead.
                $validator->errors()->add(
                    'company_website',
                    'A LeanTal workspace already exists for this website. Ask your account owner to invite you.'
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'country_code.not_in' => 'Please select a valid country.',
            'terms_accepted.accepted' => 'You must agree to the Terms and Conditions to create an account.',
        ];
    }
}
