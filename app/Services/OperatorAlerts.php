<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\OperatorAlert;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends an OperatorAlert to every operator (users.is_operator). An alert never breaks the job that raised it: a mail
 * failure is reported to the log and the guardian's error counter, and the bell copy is still written where it can be.
 */
final class OperatorAlerts
{
    public static function send(string $kind, string $title, string $body, string $action, string $url): int
    {
        try {
            $operators = User::query()->where('is_operator', true)->get();
        } catch (Throwable $e) {
            report($e); // the database itself may be what failed; the job's own result still stands

            return 0;
        }

        foreach ($operators as $operator) {
            try {
                Notification::send($operator, new OperatorAlert($title, $body, $action, $url, $kind));
            } catch (Throwable $e) {
                report($e);

                // The mailer can throw after the bell row was already written. Only write the bell row now if it is not there yet,
                // so a failing mailer never doubles the bell entry (EA-10).
                try {
                    $alreadyThere = $operator->notifications()
                        ->where('type', OperatorAlert::class)
                        ->where('created_at', '>=', now()->subMinute())
                        ->where('data', 'like', '%'.substr(json_encode($title), 1, -1).'%')
                        ->exists();

                    if (! $alreadyThere) {
                        Notification::sendNow($operator, new OperatorAlert($title, $body, $action, $url, $kind), ['database']);
                    }
                } catch (Throwable $inner) {
                    report($inner);
                }
            }
        }

        return $operators->count();
    }
}
