<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The random token inside a user's Reply-To address (reply+<token>@<inbound domain>).
 * It tells LeanTal whose private Inbox an inbound reply belongs to — see the
 * rework_email_reply_tokens migration for the reasoning.
 */
class EmailReplyToken extends Model
{
    use HasUuids;

    const UPDATED_AT = null; // migration only has created_at

    protected $table = 'email_reply_tokens';

    protected $fillable = ['user_id', 'token'];

    /**
     * The user's token, created on first use. 20 random hex characters (80 bits): lowercase only,
     * because an email local-part is not reliably case-preserved on its way back to us.
     */
    public static function forUser(string $connection, string $userId): self
    {
        $existing = static::on($connection)->where('user_id', $userId)->first();
        if ($existing) {
            return $existing;
        }

        try {
            return static::on($connection)->create([
                'user_id' => $userId,
                'token' => bin2hex(random_bytes(10)),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Two emails sent at the same instant: the other request created it first.
            $raced = static::on($connection)->where('user_id', $userId)->first();
            if ($raced) {
                return $raced;
            }

            throw $e;
        }
    }

    /** reply+<token>@<inbound domain> */
    public function address(string $domain): string
    {
        return 'reply+'.$this->token.'@'.$domain;
    }
}
