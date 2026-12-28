<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Company\DeleteCompanyRequest;
use App\Http\Requests\Company\TransferOwnershipRequest;
use App\Http\Requests\Company\UpdateCompanyRequest;
use App\Models\Company;
use App\Models\User;
use App\Services\CompanyPurgeService;
use App\Support\CacheVersion;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class CompanyController extends Controller
{
    /**
     * PRD Section 68 — any authenticated user can VIEW their company's
     * profile (needed for basic UI display) — only editing is Owner-only.
     */
    public function show(Request $request)
    {
        $user = $request->user();
        $connection = $user->getConnectionName();
        $company = Company::on($connection)->find($user->company_id);

        $payload = $company ? $this->payload($company) : null;
        if ($payload && $company->past_due_since) {
            // When the failed-payment grace period ends (the banner shows this date).
            $payload['past_due_grace_ends_at'] = $company->past_due_since
                ->copy()->addDays((int) config('billing.past_due_grace_days', 7))->toIso8601String();
        }

        return response()->json(['company' => $payload]);
    }

    /**
     * PRD Section 68 — "Company (Owner only): Company name, website,
     * location, careers slug." Explicit role check here rather than
     * routing through CompanyPolicy — this endpoint's scope is narrow
     * and PRD-quoted directly, so it's clearer to assert it inline than
     * trust a policy method whose exact rule can drift unnoticed.
     */
    public function update(UpdateCompanyRequest $request)
    {
        $user = $request->user();
        $connection = $user->getConnectionName();

        if ($user->role !== 'owner') {
            return response()->json(['message' => 'Only the Owner can update company settings.'], 403);
        }

        $company = Company::on($connection)->find($user->company_id);
        $data = $request->validated();

        // The careers page address (slug) is locked once the company exists: changing it would break every shared job
        // link and the search-engine listings of its jobs. Sending the unchanged value is harmless; a different one is refused.
        if (isset($data['slug'])) {
            if ($data['slug'] !== $company->slug) {
                return response()->json([
                    'message' => 'The careers page address is locked and cannot be changed.',
                    'errors' => ['slug' => ['Locked.']],
                ], 422);
            }
            unset($data['slug']);
        }

        $company->update($data);

        // The public careers page shows the company's name, website and description. Bumping the "jobs" cache version makes
        // the server's 60-second copy of that page unreachable at once (and clears Cloudflare's copy), so an edit shows
        // immediately instead of up to a minute later.
        if ($company->wasChanged(['name', 'website', 'careers_description'])) {
            CacheVersion::bump("company:{$company->id}:jobs");
        }

        return response()->json(['company' => $this->payload($company->fresh())]);
    }

    /**
     * The company as the app needs it: the record plus the limits that really apply today. seat_limit / job_limit
     * already include any Super Admin override (null = unlimited), so the frontend never has to know the plan table.
     */
    protected function payload(Company $company): array
    {
        return $company->toArray() + [
            'seat_limit' => $company->seatLimit(),
            'job_limit' => $company->jobLimit(),
            'candidate_limit' => $company->candidateLimit(),
        ];
    }

    /**
     * PRD Section 69 — Ownership Transfer. "Exactly one Owner exists at
     * all times" — the outgoing Owner is demoted, never left without a
     * role. ASSUMPTION: demoted to 'hiring_manager' (the highest non-
     * owner role) since PRD doesn't state what they become, only that
     * they stop being Owner — flag for client confirmation if a
     * different landing role is intended.
     */
    public function transferOwnership(TransferOwnershipRequest $request)
    {
        $user = $request->user();
        $connection = $user->getConnectionName();

        if ($user->role !== 'owner') {
            return response()->json(['message' => 'Only the current Owner can transfer ownership.'], 403);
        }

        if ($blocked = $this->passwordNotConfirmed($request, $user)) {
            return $blocked;
        }

        $data = $request->validated();

        $newOwner = User::on($connection)->where('company_id', $user->company_id)->find($data['new_owner_id']);
        if (!$newOwner) {
            return response()->json(['message' => 'That user was not found in your company.'], 422);
        }
        if ($newOwner->id === $user->id) {
            return response()->json(['message' => 'You are already the Owner.'], 422);
        }

        DB::connection($connection)->transaction(function () use ($user, $newOwner, $connection) {
            User::on($connection)->where('id', $user->id)->update(['role' => 'hiring_manager']);
            User::on($connection)->where('id', $newOwner->id)->update(['role' => 'owner']);

            DB::connection($connection)->table('activity')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'company_id' => $user->company_id,
                'actor_id' => $user->id,
                'action' => 'company.ownership_transferred',
                'object_type' => 'company',
                'object_id' => $user->company_id,
                'metadata' => json_encode(['from_user_id' => $user->id, 'to_user_id' => $newOwner->id]),
                'created_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Ownership transferred successfully.']);
    }

    /**
     * PRD Section 71 — permanent deletion. Client decision: no soft delete, no
     * retention options — the Owner's confirmation erases the company and ALL of
     * its data immediately (see CompanyPurgeService for exactly what that covers).
     */
    public function delete(DeleteCompanyRequest $request, CompanyPurgeService $purge)
    {
        $user = $request->user();
        $connection = $user->getConnectionName();

        if ($user->role !== 'owner') {
            return response()->json(['message' => 'Only the Owner can delete the company.'], 403);
        }

        // A Super Admin impersonating an Owner must never be able to destroy a
        // customer's company. NB: PersonalAccessToken::can() is true for ANY token
        // holding the '*' wildcard, so the ability list is checked directly.
        $abilities = $user->currentAccessToken()?->abilities ?? [];
        if (in_array('impersonation', $abilities, true)) {
            return response()->json(['message' => 'A company cannot be deleted while impersonating a user.'], 403);
        }

        if ($blocked = $this->passwordNotConfirmed($request, $user)) {
            return $blocked;
        }

        $company = Company::on($connection)->find($user->company_id);
        if (!$company) {
            return response()->json(['message' => 'Company not found.'], 404);
        }

        try {
            $purge->purge($company, $connection);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Company deletion failed', ['company_id' => $company->id, 'message' => $e->getMessage()]);

            return response()->json(['message' => 'Deleting the company failed and nothing was deleted. Please try again or contact support.'], 500);
        }

        return response()->json(['message' => 'Your company and all of its data have been permanently deleted.']);
    }

    /**
     * Security (audit R-01) — company deletion and ownership transfer need the Owner's current
     * password on top of the typed word. Returns a JSON error response when the password is
     * missing, wrong or the user has guessed too often, and null when it is correct.
     * Wrong guesses are limited to 5 per 15 minutes per user. 422 (not 401) is used for a wrong
     * password, like change-password does, so the app never treats it as an expired login.
     */
    private function passwordNotConfirmed(Request $request, User $user): ?JsonResponse
    {
        $key = 'company-danger:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            return response()->json(['message' => "Too many incorrect password attempts. Try again in {$minutes} minute(s)."], 429);
        }

        if (!Hash::check((string) $request->input('password'), (string) $user->password_hash)) {
            RateLimiter::hit($key, 900);

            return response()->json(['message' => 'Your password is incorrect.'], 422);
        }

        RateLimiter::clear($key);

        return null;
    }
}
