<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Candidate;
use App\Models\Job;
use App\Models\Task;
use App\Support\Roles;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * GET /dashboard/summary?since=<ISO date>&today=<YYYY-MM-DD>
     *
     * The numbers on the Home dashboard, in ONE light request. They used to come from six separate list calls
     * (jobs, candidates, new applicants, overdue tasks, tasks due today, candidates waiting for review), each of which
     * loaded a page of rows plus their relations just so the browser could read `meta.total`. Here every number is a
     * plain COUNT, built from the same scopes and filters those list endpoints use, so a person sees exactly the
     * same totals as before and nothing more:
     *
     *  - active_jobs        published jobs the person can see (a Recruiter: only their own, via Job::visibleTo)
     *  - candidates_total   active candidates the person can see (what GET /candidates returns by default)
     *  - new_applicants     (Owner / Hiring Manager) active candidates created or applied since `since`
     *  - awaiting_review    (Owner / Hiring Manager) active candidates with an application in the "Applied" stage
     *  - overdue_tasks      (Owner / Hiring Manager) the person's own open tasks due before `today`
     *  - due_today_tasks    (Owner / Hiring Manager) the person's own open tasks due on `today`
     *
     * `today` is the viewer's own calendar day (the browser sends it), because "overdue" depends on their time zone.
     * The four Owner / Hiring Manager numbers are null for a Recruiter: their dashboard does not show them, so they are
     * not computed.
     */
    public function summary(Request $request)
    {
        $request->validate([
            'since' => ['nullable', 'date'],
            'today' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $user = $request->user();
        $connection = $user->getConnectionName();
        $isManager = in_array($user->role, Roles::MANAGEMENT, true);
        $since = $request->query('since') ?: now()->subDays(7)->toIso8601String();
        $today = $request->query('today') ?: now()->toDateString();

        $summary = [
            'active_jobs' => Job::on($connection)->visibleTo($user)->where('status', 'published')->count(),
            'candidates_total' => $this->activeCandidates($connection, $user)->count(),
            'new_applicants' => null,
            'awaiting_review' => null,
            'overdue_tasks' => null,
            'due_today_tasks' => null,
        ];

        if ($isManager) {
            $summary['new_applicants'] = $this->activeCandidates($connection, $user)
                ->where(function ($q) use ($since) {
                    $q->where('created_at', '>=', $since)
                        ->orWhereHas('applications', fn ($a) => $a->where('applied_at', '>=', $since));
                })
                ->count();

            $summary['awaiting_review'] = $this->activeCandidates($connection, $user)
                ->whereHas('applications', fn ($a) => $a->whereHas('stage', fn ($s) => $s->where('name', 'ilike', 'Applied')))
                ->count();

            // Both task numbers in one query: the person's own open tasks, split by due date.
            $row = Task::on($connection)->visibleTo($user)->assignedTo($user->id)->toBase()
                ->where('status', '!=', 'done')
                ->selectRaw('coalesce(sum(case when due_date::date < ?::date then 1 else 0 end), 0) as overdue', [$today])
                ->selectRaw('coalesce(sum(case when due_date::date = ?::date then 1 else 0 end), 0) as due_today', [$today])
                ->first();

            $summary['overdue_tasks'] = (int) ($row->overdue ?? 0);
            $summary['due_today_tasks'] = (int) ($row->due_today ?? 0);
        }

        return response()->json($summary);
    }

    /**
     * The candidates the person can see, limited to "active" ones: the same rule as the Candidates list
     * (CandidateController::index), where "active" also covers a record with no status yet.
     */
    private function activeCandidates(string $connection, $user)
    {
        return Candidate::on($connection)->visibleTo($user)->where(function ($q) {
            $q->where('status', 'active')->orWhereNull('status');
        });
    }
}
