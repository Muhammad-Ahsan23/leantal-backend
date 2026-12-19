<?php
// Gmail reply-sync WITHOUT the restricted gmail.readonly scope.
//
// An email sent from a user's connected Gmail carries
//   Reply-To: <their own Gmail>, reply+<token>@<inbound domain>
// A candidate's reply is received by the inbound mailbox, which hands it to LeanTal together with that token.
// This table is how LeanTal turns the token back into the user whose private Inbox the reply belongs to.
//
// One token per USER (not per candidate): Compose can send one message to several people and to people who are not
// candidates, and the sender of the reply is matched exactly like the old Gmail sync did (a candidate of the company,
// or an address this user composed to), so the token only has to say WHOSE Inbox.
//
// This replaces the earlier per-(user, candidate) draft of this table. dropIfExists makes it safe whether or not
// the draft migration (2026_12_19_000001) was ever run.
// Runs on every regional database (--database=pgsql_us / pgsql_eu / pgsql_uk), like the other tenant migrations.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('email_reply_tokens');

        Schema::create('email_reply_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token', 32)->unique();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_reply_tokens');
    }
};
